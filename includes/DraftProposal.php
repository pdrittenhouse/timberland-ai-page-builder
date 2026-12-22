<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** A server-built, reviewable page change. Reference IDs are provenance, never authority. */
final class DraftProposal
{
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

    /** Run before any model call, then repeat under the write lock. */
    public static function context(int $target): array
    {
        if (!ConversationRuntime::enabled() || $target < 0 || !current_user_can('edit_pages') || !MarkupGenerator::user_can_generate()) {
            throw new \RuntimeException('Page conversations are unavailable or unauthorized.');
        }
        $base = '';
        if ($target) {
            $page = get_post($target);
            if (!$page || $page->post_type !== 'page' || $page->post_status !== 'draft'
                || !current_user_can('edit_post', $target) || get_post_meta($target, '_tlx_rev_original', true)) {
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
            'extended' => defined('TIMBERLAND_EXTENDED_FILE')];
    }

    public static function inspect(array $context, string $title, string $markup, array $references = []): self
    {
        $target = $context['target'] ?? -1;
        if (self::context($target) !== $context) {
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
        $names = StructureContract::markup_blocks($markup);
        $validation = self::validate($markup);
        $registry = \WP_Block_Type_Registry::get_instance();
        foreach ($names as $name) {
            if (!$registry->is_registered($name)) {
                $validation['errors'][] = 'Unregistered block: ' . $name;
            }
        }
        $safe = wp_kses_post($markup);
        if ($safe !== $markup && self::normalizeVoidTags($safe) !== self::normalizeVoidTags($markup)) {
            $validation['errors'][] = 'Markup requires unsafe HTML filtering.';
        }
        if (str_contains($markup, '[') && preg_match('/' . get_shortcode_regex() . '/', $markup) !== 0) {
            $validation['errors'][] = 'Executable shortcodes are unsupported.';
        }
        $patterns = [];
        self::checkBlocks(parse_blocks($markup), $patterns, $validation['errors']);
        $validation['valid'] = $validation['valid'] && !$validation['errors'];
        return new self($context['site'], $context['user'], $target, $context['base'], $title, $markup, $references, [
            'version' => 1, 'context' => $context, 'blocks' => $names, 'patterns' => $patterns,
            'plan' => ['operation' => $target ? 'update-draft' : 'create-draft',
                'fields' => ['post_title', 'post_content'], 'references' => $references],
            'validation' => $validation, 'fidelity' => 'not-assessed', 'verification' => 'not-run',
        ]);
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
