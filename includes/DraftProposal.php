<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** A server-built, reviewable page change. Reference IDs are provenance, never authority. */
final class DraftProposal
{
    /** A verbatim copy of WP_Block_Parser::next_token()'s pattern (tests/Fixture/wordpress/class-wp-block-parser.php). */
    private const BLOCK_COMMENT = '/<!--[ \t\f\r\n]+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)[ \t\f\r\n]+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}[ \t\f\r\n]+\/?-->).)*+)?}[ \t\f\r\n]+)?(?P<void>\/)?-->/s';

    private function __construct(
        public readonly int $site,
        public readonly int $user,
        public readonly int $target,
        public readonly string $base,
        public readonly string $title,
        public readonly string $markup,
        public readonly array $references,
        public readonly array $inspection
    ) {}

    /** Used by the one-shot REST validator as well. Keep its response unchanged. */
    public static function validate(string $markup): array
    {
        $validator = new MarkupValidator(Plugin::get_manifest_store()->get(), Plugin::get_schema_oracle());
        return $validator->validate($markup);
    }

    /** Run before any model call, then repeat under the write lock. `$revisionDraft` is set only by the MCP draft writer after McpRevisions::mayEdit said yes. */
    public static function context(int $target, bool $revisionDraft = false): array
    {
        // Pages as always; a revision draft of another supported type (a post) is judged by that type's own edit capability.
        $cap = $revisionDraft && $target > 0 && get_post($target) ? McpRevisions::editCap((string) get_post_type($target)) : 'edit_pages';
        if (!ConversationRuntime::draftsAllowed() || $target < 0 || !current_user_can($cap) || !MarkupGenerator::user_can_generate()) {
            throw new \RuntimeException('Page conversations are unavailable or unauthorized.');
        }
        $base = '';
        if ($target) {
            $page = get_post($target);
            if (!$page || !($page->post_type === 'page' || ($revisionDraft && McpRevisions::supportsType($page->post_type))) || $page->post_status !== 'draft'
                || !current_user_can('edit_post', $target) || (!$revisionDraft && get_post_meta($target, '_tlx_rev_original', true))) { // a revision draft only through the MCP path that has checked it
                throw new \RuntimeException('Only ordinary editable page drafts are supported.');
            }
            // The flag is honoured only for a real revision draft that MCP may edit right now (this also runs again under the write lock).
            if ($revisionDraft && McpRevisions::mayEdit($target) !== null) {
                throw new \RuntimeException('Only ordinary editable page drafts are supported.');
            }
            // Even a lock held by this account can be another tab with unsaved work.
            $lock = (int) get_post_meta($target, '_edit_lock', true);
            if ($lock && $lock >= time() - (int) apply_filters('wp_check_post_lock_window', 150)) {
                throw new \RuntimeException('Close the active editor and retry after its lock expires.');
            }
            $meta = get_post_meta($target);
            ksort($meta);
            $base = hash('sha256', serialize([$page->to_array(), $meta]));
        } elseif (!current_user_can(get_post_type_object('page')->cap->create_posts)) {
            throw new \RuntimeException('Cannot create pages.');
        }
        HandoffWorkflow::current()->runtime()->pending_state_strict(get_current_user_id());
        HandoffWorkflow::current()->assert_no_pending($target, 'conversation generation');
        return ['site' => get_current_blog_id(), 'user' => get_current_user_id(), 'target' => $target,
            'base' => $base, 'parent' => get_template(), 'theme' => get_stylesheet(),
            'extended' => defined('TIMBERLAND_EXTENDED_FILE')] + ($revisionDraft && $target ? ['revision' => true] : []);
    }

    /**
     * Everything inspect() learns from the markup itself, without a page or site context (the editor panel has none: the open editor is
     * authoritative there). Returns the canonical markup, its block names, the validation result and the pattern usage.
     *
     * With `$partial` the markup is a piece of a page (selected blocks), so the blocks at its top level are not judged against `parent` and
     * `ancestor` rules: where they really sit is not known here, and WordPress enforces it in the editor.
     *
     * @return array{markup:string,blocks:array,validation:array,patterns:array}
     */
    public static function analyze(string $markup, bool $partial = false): array
    {
        // Canonical block serialization (what core's kses pass would produce): spacing, escapes and `wp:core/` prefixes stop being a reason to reject.
        $canonicalErrors = [];
        $markup = self::canonicalize($markup, $canonicalErrors);
        $names = StructureContract::markup_blocks($markup);
        $validation = self::validate($markup);
        foreach ($canonicalErrors as $error) {
            $validation['errors'][] = $error;
        }
        $registry = \WP_Block_Type_Registry::get_instance();
        foreach ($names as $name) {
            if (!$registry->is_registered($name)) {
                $validation['errors'][] = 'Unregistered block: ' . $name;
            }
        }
        $safe = wp_kses_post($markup);
        if ($safe !== $markup && self::normalizeVoidTags($safe) !== self::normalizeVoidTags($markup)) {
            // An "&" inside a block's field data is the one cause a person can fix themselves, so name it: WordPress's filter rewrites it ("\u0026" becomes
            // "\u0026amp;") and the page would show the wrong text. Say so only when removing the ampersands from block comments makes the markup stable.
            $withoutAmp = preg_replace_callback('/<!--.*?-->/s', static fn(array $m): string => str_replace(['\\u0026', '&'], '', $m[0]), $markup) ?? $markup;
            $stable = wp_kses_post($withoutAmp);
            $ampOnly = $withoutAmp !== $markup && ($stable === $withoutAmp || self::normalizeVoidTags($stable) === self::normalizeVoidTags($withoutAmp));
            $validation['errors'][] = $ampOnly
                ? 'A block\'s data contains "&", which WordPress\'s HTML filter would turn into the wrong text when the page is saved. In a text field write "and"; in a URL leave "&" out (for a literal one use %26). "&" is fine in ordinary body text.'
                : 'Markup requires unsafe HTML filtering.';
        }
        if (str_contains($markup, '[') && (preg_match('/' . get_shortcode_regex() . '/', $markup) !== 0 || self::hasShortcodeText($markup, parse_blocks($markup)))) {
            $validation['errors'][] = 'Executable shortcodes are unsupported.';
        }
        $patterns = [];
        self::checkBlocks(parse_blocks($markup), $patterns, $validation['errors']);
        if ($partial) {
            $validation['errors'] = array_values(array_filter(
                $validation['errors'],
                static fn($e) => 1 !== preg_match('/^Block `[^`]+` may only (?:be placed inside|appear beneath) .*, but it is at the top level\.$/s', (string) $e)
            ));
            $validation['valid'] = !$validation['errors'];
        }
        $validation['valid'] = $validation['valid'] && !$validation['errors'];
        return ['markup' => $markup, 'blocks' => $names, 'validation' => $validation, 'patterns' => $patterns];
    }

    public static function inspect(array $context, string $title, string $markup, array $references = []): self
    {
        $target = $context['target'] ?? -1;
        if (self::context($target, !empty($context['revision'])) !== $context) { // the flag is part of the stored context, so only the MCP path that set it can repeat it
            throw new \RuntimeException('Draft or site context changed. Review a fresh proposal.');
        }
        if (count($references) > 12 || strlen($title) > 512 || trim($title) === '' || sanitize_text_field($title) !== $title) {
            throw new \InvalidArgumentException('Invalid title or reference count.');
        }
        foreach ($references as $reference) {
            if (!is_string($reference) || !preg_match('/^(figma|image|brief):[a-zA-Z0-9_:-]{1,128}$/D', $reference)) {
                throw new \InvalidArgumentException('Expected an opaque reference identity.');
            }
        }
        $analysis = self::analyze($markup);
        $markup = $analysis['markup'];
        // What WordPress will store for this user. The kses title filter expects slashed input and returns slashed output, as wp_insert_post() receives it.
        $stored = wp_unslash(sanitize_post_field('post_title', wp_slash($title), max(0, $target), 'db'));
        if (!is_string($stored) || trim($stored) === '') {
            throw new \InvalidArgumentException('Invalid title or reference count.');
        }
        if (strlen($stored) > 512) {
            throw new \InvalidArgumentException('Invalid title or reference count.'); // filtering can lengthen a title (& becomes &amp;)
        }
        $title = $stored;
        $names = $analysis['blocks'];
        $validation = $analysis['validation'];
        $patterns = $analysis['patterns'];
        return new self($context['site'], $context['user'], $target, $context['base'], $title, $markup, $references, [
            'version' => 1, 'context' => $context, 'blocks' => $names, 'patterns' => $patterns,
            'plan' => ['operation' => $target ? 'update-draft' : 'create-draft',
                'fields' => ['post_title', 'post_content'], 'references' => $references],
            'validation' => $validation, 'fidelity' => 'not-assessed', 'verification' => 'not-run',
        ]);
    }

    /**
     * Shortcodes that are not registered now (front-end only, or from a plugin activated later) still run when the page renders, so any text that
     * has the shape [name] or [name attr="x"] is refused, in the content and in block attribute strings. Only WordPress's literal form
     * `[[name]]` (doubled on both sides) is allowed. A failing regex refuses.
     */
    private static function looksLikeShortcode(string $text): bool
    {
        // Tag names follow core's rule (anything but < > & / [ ] = whitespace and control characters); attributes may contain `[`, but a literal `[[...]]` may not, so it cannot swallow a real shortcode.
        $literal = '/\[\[[^<>&\/\[\]\x00-\x20=][^\[\]]*\]\]/';
        // A literal's closing `]]` can supply the closing bracket of an enclosing shortcode (`[later [[b]]`), so it leaves one `]` behind.
        $text = preg_replace($literal, ']', $text);
        return null === $text || 0 !== preg_match('/\[\/?[^<>&\/\[\]\x00-\x20=][^\]]*\]/', $text);
    }

    private static function hasShortcodeText(string $markup, array $blocks): bool
    {
        // Only real block delimiters are removed (their attributes are scanned below); a `<!--` inside an HTML attribute value must not hide text.
        $text = preg_replace(self::BLOCK_COMMENT, '', $markup);
        if (null === $text || self::looksLikeShortcode($text)) {
            return true;
        }
        $found = false;
        $walk = static function (array $blocks) use (&$walk, &$found): void {
            foreach ($blocks as $block) {
                $attrs = $block['attrs'] ?? [];
                array_walk_recursive($attrs, static function ($value) use (&$found): void {
                    $found = $found || (is_string($value) && str_contains($value, '[') && self::looksLikeShortcode($value));
                });
                $walk($block['innerBlocks']);
            }
        };
        $walk($blocks);
        return $found;
    }

    /**
     * Re-serialises through core's block parser. Refuses attributes that are not valid JSON, because the parser would drop them silently.
     *
     * @param list<string> $errors set by this method
     */
    private static function canonicalize(string $markup, array &$errors): string
    {
        $errors = [];
        if (1 !== preg_match('/<!--\s+wp:/', $markup)) {
            return $markup;
        }
        // Whatever core's tokenizer takes as attributes must decode, or core drops them silently.
        $tokenizer = self::BLOCK_COMMENT;
        $matched = preg_match_all($tokenizer, $markup, $found);
        if (false === $matched) {
            $errors[] = 'Block attributes could not be checked.';
            return $markup;
        }
        foreach ($found['attrs'] as $json) {
            if ('' !== trim($json) && !is_array(json_decode(trim($json), true))) {
                $errors[] = 'Block attributes are not valid JSON.';
                return $markup;
            }
        }
        $canonical = serialize_blocks(parse_blocks($markup));
        // Canonical output must be stable, or the apply-time re-inspection would see a different proposal.
        if (serialize_blocks(parse_blocks($canonical)) !== $canonical) {
            $errors[] = 'Markup has no stable canonical form.';
            return $markup;
        }
        return $canonical;
    }

    /** WordPress may reorder quoted attributes and omit the optional slash on void tags.
     * Compare the exact attribute multiset. Never ignore removed attributes or changed values.
     */
    private static function normalizeVoidTags(string $markup): string
    {
        return preg_replace_callback(
            '~<(img|hr|br)((?:\s+[\w:-]+="[^"<>]*")*)\s*/?>~',
            static function (array $match): string {
                preg_match_all('~[\w:-]+="[^"<>]*"~', $match[2], $attributes);
                sort($attributes[0], SORT_STRING);
                return '<' . $match[1] . ' ' . implode(' ', $attributes[0]) . '>';
            },
            $markup
        ) ?? $markup;
    }

    private static function checkBlocks(array $blocks, array &$patterns, array &$errors): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'];
            if (!$name && trim($block['innerHTML']) !== '') {
                $errors[] = 'Freeform content outside blocks.';
            }
            if (in_array($name, ['core/navigation', 'core/pattern', 'core/template-part', 'core/shortcode', 'core/html'], true)
                || isset($block['attrs']['metadata']['bindings'])) {
                $errors[] = 'Unsupported dynamic reference or executable block.';
            }
            if ($name === 'core/block') {
                $id = $block['attrs']['ref'] ?? 0;
                $pattern = is_int($id) && $id > 0 ? get_post($id) : null;
                if (!$pattern || $pattern->post_type !== 'wp_block' || $pattern->post_status !== 'publish'
                    || !current_user_can('read_post', $id) || get_post_meta($id, 'wp_pattern_sync_status', true) === 'unsynced') {
                    $errors[] = 'Invalid synced pattern reference.';
                } else {
                    $patterns[] = ['type' => 'synced', 'id' => $id, 'hash' => hash('sha256', $pattern->post_content)];
                }
            }
            self::checkBlocks($block['innerBlocks'], $patterns, $errors);
        }
    }

    /** Bind the review step to a session and operation. The trusted caller still owns human consent. */
    public function reviewToken(string $requestId): string
    {
        if (!wp_is_uuid($requestId, 4) || $this->user !== get_current_user_id() || $this->site !== get_current_blog_id()) {
            throw new \RuntimeException('Invalid review context.');
        }
        return wp_create_nonce($this->action($requestId));
    }

    public function confirmed(string $requestId, string $token): bool
    {
        return false !== wp_verify_nonce($token, $this->action($requestId));
    }

    private function action(string $requestId): string
    {
        return 'taipb_review:' . strtolower($requestId) . ':' . $this->digest();
    }

    /** Integrity and identity only. */
    public function digest(): string
    {
        return hash('sha256', serialize((array) $this));
    }
}
