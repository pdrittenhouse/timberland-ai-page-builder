<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Saved-pattern writes (wp_block posts) for MCP. Always two steps (prepare, then apply with the id and a token) and never a guess:
 *  - the client must say synced or unsynced, and whether a change is to the saved pattern itself (these methods) or to one page (the page-draft path);
 *  - a change to a SYNCED pattern shows its known impact (a lower bound, with what was not scanned) and apply must echo the impact digest;
 *  - every write to an existing pattern first keeps a revision of the state it replaces (WordPress's own revisions hold only the NEW content), and
 *    is refused when revisions are unavailable, so recovery can always be offered;
 *  - new patterns start as DRAFTS (not offered in the inserter); making one available is its own explicit step;
 *  - code-registered patterns are never written: they can be duplicated into a saved pattern, and the refusal names who owns the original.
 * Off unless an administrator switched pattern writes on (McpRuntime::patternWritesEnabled). Nothing here calls a model.
 */
final class PatternWriter
{
    public const TITLE_MAX = 200;
    public const NOTES_MAX = 500;
    public const MARKUP_MAX = 120000;
    public const CATEGORIES_MAX = 10;
    public const SECTION_BLOCKS_MAX = 50;
    private const SYNC_META = 'wp_pattern_sync_status';
    private const NOTES_META = 'taipb_usage_notes';
    private const TAXONOMY = 'wp_pattern_category';
    private const CYCLE_LIMIT = 25;

    // ---------------------------------------------------------------- prepare

    /**
     * Create a new saved pattern from markup, or from top-level blocks of a page the person can edit.
     *
     * @param array<string,mixed> $in title, sync (synced|unsynced), markup | (source_page_id, block_indexes, fingerprint), categories, usage_notes
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepareCreate(array $in): array|\WP_Error
    {
        $gate = self::guard();
        if ($gate !== null) {
            return $gate;
        }
        if (!current_user_can((string) get_post_type_object('wp_block')->cap->create_posts)) {
            return new \WP_Error('taipb_mcp_pattern_forbidden', 'Your account cannot create saved patterns.', ['status' => 403]);
        }
        $sync = self::syncChoice($in['sync'] ?? '');
        if (is_wp_error($sync)) {
            return $sync;
        }
        $markup = (string) ($in['markup'] ?? '');
        $from = '';
        if (trim($markup) === '' && (int) ($in['source_page_id'] ?? 0) > 0) {
            $section = self::sectionMarkup((int) $in['source_page_id'], (array) ($in['block_indexes'] ?? []), (string) ($in['fingerprint'] ?? ''));
            if (is_wp_error($section)) {
                return $section;
            }
            $markup = $section;
            $from = 'page ' . (int) $in['source_page_id'];
        }
        return self::prepareNew('create', (string) ($in['title'] ?? ''), $sync, $markup, $in, $from);
    }

    /**
     * Duplicate a saved or code-registered pattern into a NEW saved pattern (the only way to change a code-registered pattern's content).
     *
     * @param array<string,mixed> $in source (synced|unsynced|registered), id, sync (of the copy), title (optional)
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepareDuplicate(array $in): array|\WP_Error
    {
        $gate = self::guard();
        if ($gate !== null) {
            return $gate;
        }
        if (!current_user_can((string) get_post_type_object('wp_block')->cap->create_posts)) {
            return new \WP_Error('taipb_mcp_pattern_forbidden', 'Your account cannot create saved patterns.', ['status' => 403]);
        }
        $sync = self::syncChoice($in['sync'] ?? '');
        if (is_wp_error($sync)) {
            return $sync;
        }
        $source = PatternLibrary::get((string) ($in['source'] ?? ''), (string) ($in['id'] ?? ''));
        if ($source === null) {
            return new \WP_Error('taipb_mcp_pattern_missing', 'No such pattern that you can read.', ['status' => 404]);
        }
        if (!empty($source['content_truncated'])) {
            return new \WP_Error('taipb_mcp_pattern_too_long', 'That pattern is too long to duplicate here.', ['status' => 422]);
        }
        $title = trim((string) ($in['title'] ?? '')) !== '' ? (string) $in['title'] : (string) $source['title'] . ' (copy)';
        // Categories of a code-registered pattern are registered category names, which are often not saved-pattern categories: copy only those that exist, and say which were left out.
        $dropped = [];
        if (!array_key_exists('categories', $in)) {
            $keep = [];
            foreach ((array) ($source['category_slugs'] ?? []) as $slug) {
                term_exists((string) $slug, self::TAXONOMY) ? $keep[] = (string) $slug : $dropped[] = (string) $slug;
            }
            $in['categories'] = $keep;
        }
        $in['usage_notes'] = $in['usage_notes'] ?? (string) ($source['usage_notes'] ?? '');
        $out = self::prepareNew('duplicate', $title, $sync, (string) $source['content'], $in, ($source['source'] === 'registered' ? 'code-registered pattern ' : 'saved pattern ') . $source['id']);
        if (is_array($out) && $dropped !== []) {
            $out['warnings'][] = 'These categories were not copied because they are not saved-pattern categories on this site: ' . implode(', ', array_slice($dropped, 0, 10)) . '.';
        }
        return $out;
    }

    /**
     * Change the saved pattern itself: title, blocks, categories, usage notes. The sync kind cannot be changed here.
     *
     * @param array<string,mixed> $in pattern_id, fingerprint, title?, markup?, categories?, usage_notes?
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepareEdit(array $in): array|\WP_Error
    {
        $ready = self::existing($in);
        if (is_wp_error($ready)) {
            return $ready;
        }
        [$post, $uid] = $ready;
        $title = array_key_exists('title', $in) ? self::title((string) $in['title']) : (string) $post->post_title;
        $markup = array_key_exists('markup', $in) ? (string) $in['markup'] : (string) $post->post_content;
        $cats = array_key_exists('categories', $in) ? self::categories((array) $in['categories']) : self::currentCategories($post->ID);
        $notes = array_key_exists('usage_notes', $in) ? self::notes((string) $in['usage_notes']) : (string) get_post_meta($post->ID, self::NOTES_META, true);
        foreach ([$title, $cats, $notes] as $part) {
            if (is_wp_error($part)) {
                return $part;
            }
        }
        $checked = self::checkMarkup($markup, $post->ID);
        if (is_wp_error($checked)) {
            return $checked;
        }
        $same = $title === (string) $post->post_title && $checked['markup'] === (string) $post->post_content && $cats === self::currentCategories($post->ID) && $notes === (string) get_post_meta($post->ID, self::NOTES_META, true);
        if ($same) {
            return new \WP_Error('taipb_mcp_pattern_nochange', 'Nothing would change.', ['status' => 422]);
        }
        return self::finish('edit', $uid, $post, ['title' => $title, 'markup' => $checked['markup'], 'categories' => $cats, 'notes' => $notes], $checked['warnings']);
    }

    /**
     * Put the saved pattern back to one of its revisions (for example the one named by a write's `restore_revision_id`).
     *
     * @param array<string,mixed> $in pattern_id, revision_id, fingerprint
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepareRestore(array $in): array|\WP_Error
    {
        $ready = self::existing($in);
        if (is_wp_error($ready)) {
            return $ready;
        }
        [$post, $uid] = $ready;
        $revision = get_post((int) ($in['revision_id'] ?? 0));
        if (!$revision || $revision->post_type !== 'revision' || (int) $revision->post_parent !== $post->ID || wp_is_post_autosave($revision)) {
            return new \WP_Error('taipb_mcp_revision_missing', 'That revision does not belong to this pattern.', ['status' => 404]);
        }
        $checked = self::checkMarkup((string) $revision->post_content, $post->ID);
        if (is_wp_error($checked)) {
            return new \WP_Error('taipb_mcp_revision_invalid', 'That revision no longer passes validation, so it will not be put back.', ['status' => 422, 'errors' => $checked->get_error_data()['errors'] ?? []]);
        }
        if ($checked['markup'] === (string) $post->post_content && (string) $revision->post_title === (string) $post->post_title) {
            return new \WP_Error('taipb_mcp_pattern_nochange', 'The pattern already matches that revision.', ['status' => 422]);
        }
        return self::finish('restore', $uid, $post, ['title' => (string) $revision->post_title, 'markup' => $checked['markup'], 'categories' => self::currentCategories($post->ID),
            'notes' => (string) get_post_meta($post->ID, self::NOTES_META, true), 'revision' => (int) $revision->ID], $checked['warnings']);
    }

    /**
     * Make a draft pattern available (published, so the inserter and synced references work). Its own step on purpose.
     *
     * @param array<string,mixed> $in pattern_id, fingerprint
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepareAvailable(array $in): array|\WP_Error
    {
        $ready = self::existing($in, true);
        if (is_wp_error($ready)) {
            return $ready;
        }
        [$post, $uid] = $ready;
        if ($post->post_status !== 'draft') {
            return new \WP_Error('taipb_mcp_pattern_state', 'Only a draft pattern can be made available.', ['status' => 422]);
        }
        if (!current_user_can((string) get_post_type_object('wp_block')->cap->create_posts)) {
            return new \WP_Error('taipb_mcp_pattern_forbidden', 'Your account cannot publish saved patterns.', ['status' => 403]);
        }
        return self::finish('available', $uid, $post, ['title' => (string) $post->post_title, 'markup' => (string) $post->post_content,
            'categories' => self::currentCategories($post->ID), 'notes' => (string) get_post_meta($post->ID, self::NOTES_META, true)], []);
    }

    // ------------------------------------------------------------------ apply

    /**
     * @return array<string,mixed>|\WP_Error
     */
    public static function apply(string $id, string $token, string $impactDigest = ''): array|\WP_Error
    {
        $gate = self::guard();
        if ($gate !== null) {
            return $gate;
        }
        $uid = get_current_user_id();
        $id = strtolower($id);
        if (!wp_is_uuid($id, 4)) {
            return new \WP_Error('taipb_mcp_input', 'prepared_id is not valid.', ['status' => 400]);
        }
        $done = self::outcome($uid, $id);
        $rec = McpPrepared::get($uid, $id);
        if ($rec === null || ($rec['family'] ?? '') !== 'pattern') {
            if ($done['post_id'] > 0 && self::mayRead($done['post_id'])) {
                return self::result((int) $done['post_id'], (string) $done['kind'], (int) $done['revision'], true);
            }
            return new \WP_Error('taipb_mcp_prepared_missing', 'That prepared change has expired or does not exist. Prepare it again.', ['status' => 404]);
        }
        if ($done['exists'] && !hash_equals($done['digest'], (string) $rec['digest'])) {
            return new \WP_Error('taipb_request_reused', 'That prepared id was used for something else. Prepare the change again.', ['status' => 409]);
        }
        if ($done['post_id'] > 0) {
            return self::mayRead($done['post_id']) ? self::result((int) $done['post_id'], (string) $rec['kind'], (int) $done['revision'], true)
                : new \WP_Error('taipb_mcp_forbidden', 'The earlier result is no longer accessible to you.', ['status' => 403]);
        }
        if (false === wp_verify_nonce($token, self::action($id, (string) $rec['digest']))) {
            return new \WP_Error('taipb_mcp_token', 'The review token does not match this prepared change.', ['status' => 403]);
        }
        $kind = (string) $rec['kind'];
        $target = (int) $rec['pattern_id'];
        if ($kind !== 'create' && $kind !== 'duplicate') {
            $post = self::editable($target);
            if (is_wp_error($post)) {
                return $post;
            }
            if (!hash_equals(self::fingerprint($post), (string) $rec['fingerprint'])) {
                return new \WP_Error('taipb_mcp_stale', 'The pattern changed since this change was prepared. Read it again and prepare a new one.', ['status' => 409]);
            }
            if ($kind === 'available' && !current_user_can((string) get_post_type_object('wp_block')->cap->create_posts)) {
                return new \WP_Error('taipb_mcp_pattern_forbidden', 'Your account cannot publish saved patterns.', ['status' => 403]);
            }
            if ($kind !== 'available' && !self::revisionsAvailable($post)) {
                return new \WP_Error('taipb_mcp_pattern_no_revisions', 'Saved patterns do not keep enough revisions on this site (at least 2 are needed), so the pattern cannot be changed here.', ['status' => 422]);
            }
            if ((string) $rec['impact_digest'] !== '') {
                $now = self::impact($post);
                if (!hash_equals((string) $rec['impact_digest'], (string) $now['digest'])) {
                    return new \WP_Error('taipb_mcp_impact_changed', 'Where this shared pattern is used changed since you prepared the change. Prepare it again.', ['status' => 409]);
                }
                if (!hash_equals((string) $rec['impact_digest'], $impactDigest)) {
                    return new \WP_Error('taipb_mcp_impact_ack', 'This changes a shared pattern. Send the impact_digest from prepare to confirm you have read where it is used.', ['status' => 400]);
                }
            }
        } else {
            if (!current_user_can((string) get_post_type_object('wp_block')->cap->create_posts)) {
                return new \WP_Error('taipb_mcp_pattern_forbidden', 'Your account cannot create saved patterns.', ['status' => 403]);
            }
            $bad = self::categories((array) $rec['categories']);
            if (is_wp_error($bad)) {
                return $bad;
            }
        }
        if (McpPrepared::overLimit($uid)) {
            return new \WP_Error('taipb_rate_limited', 'Too many changes made in the last hour. Please wait.', ['status' => 429]);
        }
        $still = McpGate::authorize();
        if (is_wp_error($still)) {
            return $still;
        }
        $written = self::write($uid, $id, $rec);
        if (is_wp_error($written)) {
            return $written;
        }
        McpPrepared::forget($uid, $id);
        McpPrepared::countWrite($uid);
        $event = ['create' => 'pattern_created', 'duplicate' => 'pattern_created', 'edit' => 'pattern_changed', 'restore' => 'pattern_restored', 'available' => 'pattern_available'][$kind];
        McpAccess::audit($event, (int) $written['post_id'], $uid, $kind . ' digest ' . substr((string) $rec['digest'], 0, 12));
        return self::result((int) $written['post_id'], $kind, (int) $written['revision'], false);
    }

    // ----------------------------------------------------------------- detach

    /**
     * Replace every reference to a synced pattern in a page's markup with the pattern's own blocks, so the page keeps an independent copy. Built
     * here, not by the model. Refuses references that carry overrides (their values would be lost). The caller sends the result through the page-draft
     * prepare, whose diff shows the change.
     *
     * @return array{markup:string,replaced:int}|\WP_Error
     */
    public static function detach(string $pageMarkup, int $patternId): array|\WP_Error
    {
        $pattern = get_post($patternId);
        if (!$pattern || $pattern->post_type !== 'wp_block' || !current_user_can('read_post', $patternId)) {
            return new \WP_Error('taipb_mcp_pattern_missing', 'No such saved pattern that you can read.', ['status' => 404]);
        }
        if (get_post_meta($patternId, self::SYNC_META, true) === 'unsynced') {
            return new \WP_Error('taipb_mcp_pattern_unsynced', 'That pattern is not synced, so there is nothing to detach: pages hold their own copy.', ['status' => 422]);
        }
        $inner = parse_blocks((string) $pattern->post_content);
        $replaced = 0;
        $refusal = null;
        $walk = static function (array $blocks) use (&$walk, $patternId, $inner, &$replaced, &$refusal): array {
            $out = [];
            foreach ($blocks as $block) {
                if (($block['blockName'] ?? '') === 'core/block' && (int) ($block['attrs']['ref'] ?? 0) === $patternId) {
                    if (count($block['attrs']) > 1 || !empty($block['attrs']['content'])) {
                        $refusal = 'A use of this pattern carries overrides or other settings that detaching would lose, so it is left as it is.';
                    }
                    $replaced++;
                    array_push($out, ...$inner);
                    continue;
                }
                $block['innerBlocks'] = $walk((array) ($block['innerBlocks'] ?? []));
                $out[] = $block;
            }
            return $out;
        };
        $blocks = $walk(parse_blocks($pageMarkup));
        if ($refusal !== null) {
            return new \WP_Error('taipb_mcp_pattern_overrides', $refusal, ['status' => 422]);
        }
        if ($replaced === 0) {
            return new \WP_Error('taipb_mcp_pattern_not_used', 'This page does not use that pattern.', ['status' => 422]);
        }
        return ['markup' => serialize_blocks($blocks), 'replaced' => $replaced];
    }

    // --------------------------------------------------------------- internals

    /** @return \WP_Error|null */
    private static function guard(): ?\WP_Error
    {
        if (!McpRuntime::patternWritesEnabled()) {
            return new \WP_Error('taipb_mcp_pattern_writes_off', 'Pattern writes over MCP are switched off on this site.', ['status' => 403]);
        }
        if (!ConversationStore::ready()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The write tables are not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        return null;
    }

    /** The review token for a stored prepared change, for the current user (used when a reviewer's approval is applied). */
    public static function tokenFor(string $id, string $digest): string
    {
        return wp_create_nonce(self::action($id, $digest));
    }

    public static function tokenValid(string $token, string $id, string $digest): bool
    {
        return false !== wp_verify_nonce($token, self::action($id, $digest));
    }

    private static function action(string $id, string $digest): string
    {
        return 'taipb_pattern:' . $id . ':' . $digest;
    }

    /** @return 'synced'|'unsynced'|\WP_Error */
    private static function syncChoice(mixed $value): string|\WP_Error
    {
        if ($value === 'synced' || $value === 'unsynced') {
            return $value;
        }
        // Never defaulted: a shared pattern and a copy behave very differently, so the client has to say which it means.
        return new \WP_Error('taipb_mcp_pattern_sync', 'Say whether the pattern is "synced" (one shared definition, used by reference) or "unsynced" (each page gets its own copy).', ['status' => 400]);
    }

    /** @return string|\WP_Error */
    private static function title(string $title): string|\WP_Error
    {
        $clean = trim(sanitize_text_field($title));
        if ($clean === '' || mb_strlen($clean) > self::TITLE_MAX) {
            return new \WP_Error('taipb_mcp_input', 'Send a title (up to ' . self::TITLE_MAX . ' characters).', ['status' => 400]);
        }
        return $clean;
    }

    /** @return string|\WP_Error */
    private static function notes(string $notes): string|\WP_Error
    {
        $clean = trim(wp_strip_all_tags($notes));
        if (mb_strlen($clean) > self::NOTES_MAX) {
            return new \WP_Error('taipb_mcp_input', 'Usage notes can be up to ' . self::NOTES_MAX . ' characters.', ['status' => 400]);
        }
        return $clean;
    }

    /**
     * Existing category slugs only: creating categories is not offered here.
     *
     * @param array<mixed> $slugs
     * @return list<string>|\WP_Error
     */
    private static function categories(array $slugs): array|\WP_Error
    {
        $out = [];
        $unknown = [];
        foreach ($slugs as $slug) {
            $slug = sanitize_title((string) $slug);
            if ($slug === '') {
                continue;
            }
            if (!term_exists($slug, self::TAXONOMY)) {
                $unknown[] = $slug;
            }
            $out[$slug] = $slug;
        }
        if ($unknown !== [] || count($out) > self::CATEGORIES_MAX) {
            return new \WP_Error('taipb_mcp_input', $unknown !== [] ? 'Unknown pattern categories: ' . implode(', ', array_slice($unknown, 0, 10)) . '. Only existing categories can be used.' : 'At most ' . self::CATEGORIES_MAX . ' categories.', ['status' => 422]);
        }
        $list = array_values($out);
        sort($list);
        return $list;
    }

    /** @return list<string> */
    private static function currentCategories(int $id): array
    {
        $terms = wp_get_object_terms($id, self::TAXONOMY, ['fields' => 'slugs']);
        $list = is_wp_error($terms) ? [] : array_values(array_map('strval', $terms));
        sort($list);
        return $list;
    }

    private static function syncOf(\WP_Post $post): string
    {
        return get_post_meta($post->ID, self::SYNC_META, true) === 'unsynced' ? 'unsynced' : 'synced';
    }

    /** What a later write must quote to prove it was prepared against the pattern as it is now. */
    public static function fingerprint(\WP_Post $post): string
    {
        $tuple = [(int) $post->ID, (string) $post->post_status, (string) $post->post_title, (string) $post->post_content, (string) $post->post_modified_gmt,
            self::syncOf($post), self::currentCategories($post->ID), (string) get_post_meta($post->ID, self::NOTES_META, true)];
        return substr(hash('sha256', (string) wp_json_encode($tuple)), 0, 24);
    }

    /** @return \WP_Post|\WP_Error */
    private static function editable(int $id): \WP_Post|\WP_Error
    {
        $post = get_post($id);
        // One answer for "missing" and "you may not edit it": existence is not disclosed.
        if (!$post || $post->post_type !== 'wp_block' || !current_user_can('edit_post', $id)) {
            return new \WP_Error('taipb_mcp_pattern_missing', 'No such saved pattern that you can edit.', ['status' => 404]);
        }
        if (!in_array($post->post_status, ['publish', 'draft'], true)) {
            return new \WP_Error('taipb_mcp_pattern_state', 'Only published or draft patterns can be changed here.', ['status' => 422]);
        }
        return $post;
    }

    private static function mayRead(int $id): bool
    {
        return current_user_can('edit_post', $id);
    }

    private static function revisionsAvailable(\WP_Post $post): bool
    {
        if (!post_type_supports('wp_block', 'revisions')) {
            return false;
        }
        $keep = (int) wp_revisions_to_keep($post);
        // 0 = off. With a limit of 1, WordPress's own revision of the new content would prune the snapshot of the old state in the same write.
        return $keep < 0 || $keep >= 2;
    }

    /**
     * Shared start of every change to an existing pattern.
     *
     * @param array<string,mixed> $in
     * @return array{0:\WP_Post,1:int}|\WP_Error
     */
    private static function existing(array $in, bool $revisionsNotNeeded = false): array|\WP_Error
    {
        $gate = self::guard();
        if ($gate !== null) {
            return $gate;
        }
        $post = self::editable((int) ($in['pattern_id'] ?? 0));
        if (is_wp_error($post)) {
            return $post;
        }
        $current = self::fingerprint($post);
        if (!hash_equals($current, (string) ($in['fingerprint'] ?? ''))) {
            return new \WP_Error('taipb_mcp_stale', 'The pattern changed since you read it. Read it again and prepare the change from the new version.', ['status' => 409, 'current_fingerprint' => $current]);
        }
        if (!$revisionsNotNeeded && !self::revisionsAvailable($post)) {
            return new \WP_Error('taipb_mcp_pattern_no_revisions', 'Saved patterns do not keep enough revisions on this site (at least 2 are needed), so the pattern cannot be changed here: a change could not be undone.', ['status' => 422]);
        }
        if (McpPrepared::full(get_current_user_id())) {
            return new \WP_Error('taipb_mcp_too_many', 'You have ' . McpPrepared::MAX_PENDING . ' prepared changes waiting. Applying one frees its place; the rest expire after ' . (int) (McpPrepared::TTL / 60) . ' minutes.', ['status' => 429]);
        }
        return [$post, get_current_user_id()];
    }

    /**
     * Valid blocks for a pattern: the site's markup rules (as a piece of a page), no overrides, and no pattern that would contain itself.
     *
     * @return array{markup:string,warnings:list<string>}|\WP_Error
     */
    private static function checkMarkup(string $markup, int $selfId): array|\WP_Error
    {
        if (trim($markup) === '' || mb_strlen($markup) > self::MARKUP_MAX) {
            return new \WP_Error('taipb_mcp_input', 'Send block markup (up to ' . self::MARKUP_MAX . ' characters).', ['status' => 400]);
        }
        try {
            $analysis = DraftProposal::analyze($markup, true);
        } catch (\RuntimeException $e) {
            return new \WP_Error('taipb_mcp_unreadable', 'The markup could not be read as blocks.', ['status' => 422]);
        }
        $validation = (array) $analysis['validation'];
        $errors = array_map('strval', (array) ($validation['errors'] ?? []));
        $blocks = parse_blocks((string) $analysis['markup']);
        if (count(array_filter($blocks, static fn(array $b): bool => !empty($b['blockName']))) === 0) {
            $errors[] = 'A pattern needs at least one block.';
        }
        self::scanReferences($blocks, $selfId, $errors);
        if ($errors !== [] || empty($validation['valid'])) {
            return new \WP_Error('taipb_mcp_invalid', 'The markup did not pass validation, so nothing was prepared.', ['status' => 422, 'errors' => array_slice($errors ?: ['Validation failed.'], 0, 25)]);
        }
        return ['markup' => (string) $analysis['markup'], 'warnings' => array_slice(array_map('strval', (array) ($validation['warnings'] ?? [])), 0, 25)];
    }

    /** @param list<array<string,mixed>> $blocks @param list<string> $errors */
    private static function scanReferences(array $blocks, int $selfId, array &$errors): void
    {
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'core/block') {
                $attrs = (array) ($block['attrs'] ?? []);
                $ref = (int) ($attrs['ref'] ?? 0);
                if (count($attrs) > 1 || !empty($attrs['content'])) {
                    $errors[] = 'A synced pattern is used with overrides or extra settings. Pattern overrides are not supported here, so this is left unchanged.';
                }
                if ($selfId > 0 && $ref > 0 && self::reaches($ref, $selfId)) {
                    $errors[] = 'This would make the pattern contain itself (directly or through another shared pattern).';
                }
            }
            self::scanReferences((array) ($block['innerBlocks'] ?? []), $selfId, $errors);
        }
    }

    /** Whether the shared pattern $from contains $target, following references (bounded). */
    private static function reaches(int $from, int $target): bool
    {
        $seen = [];
        $queue = [$from];
        while ($queue !== [] && count($seen) < self::CYCLE_LIMIT) {
            $id = (int) array_shift($queue);
            if ($id === $target) {
                return true;
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $post = get_post($id);
            if (!$post || $post->post_type !== 'wp_block') {
                continue;
            }
            $walk = static function (array $blocks) use (&$walk, &$queue): void {
                foreach ($blocks as $b) {
                    if (($b['blockName'] ?? '') === 'core/block' && (int) ($b['attrs']['ref'] ?? 0) > 0) {
                        $queue[] = (int) $b['attrs']['ref'];
                    }
                    $walk((array) ($b['innerBlocks'] ?? []));
                }
            };
            $walk(parse_blocks((string) $post->post_content));
        }
        return count($seen) >= self::CYCLE_LIMIT; // too deep to prove it is safe: treat as a loop
    }

    /**
     * @param list<mixed> $indexes
     * @return string|\WP_Error
     */
    private static function sectionMarkup(int $pageId, array $indexes, string $fingerprint): string|\WP_Error
    {
        $page = get_post($pageId);
        if (!$page || $page->post_type !== 'page' || !current_user_can('edit_post', $pageId)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
        }
        if (!hash_equals(McpRestController::fingerprint($page), $fingerprint)) {
            return new \WP_Error('taipb_mcp_stale', 'The page changed since you read it. Read it again first.', ['status' => 409, 'current_fingerprint' => McpRestController::fingerprint($page)]);
        }
        $top = array_values(array_filter(parse_blocks((string) $page->post_content), static fn(array $b): bool => !empty($b['blockName']) || trim((string) $b['innerHTML']) !== ''));
        $indexes = array_values(array_unique(array_map('intval', $indexes)));
        if ($indexes === [] || count($indexes) > self::SECTION_BLOCKS_MAX) {
            return new \WP_Error('taipb_mcp_input', 'Choose between 1 and ' . self::SECTION_BLOCKS_MAX . ' top-level blocks by position (starting at 0).', ['status' => 400]);
        }
        sort($indexes);
        $parts = [];
        foreach ($indexes as $i) {
            if (!isset($top[$i])) {
                return new \WP_Error('taipb_mcp_input', 'The page has no top-level block at position ' . $i . '.', ['status' => 422]);
            }
            $parts[] = serialize_block($top[$i]);
        }
        return implode("\n\n", $parts);
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>|\WP_Error
     */
    private static function prepareNew(string $kind, string $rawTitle, string $sync, string $markup, array $in, string $from): array|\WP_Error
    {
        $uid = get_current_user_id();
        if (McpPrepared::full($uid)) {
            return new \WP_Error('taipb_mcp_too_many', 'You have ' . McpPrepared::MAX_PENDING . ' prepared changes waiting. Applying one frees its place; the rest expire after ' . (int) (McpPrepared::TTL / 60) . ' minutes.', ['status' => 429]);
        }
        $title = self::title($rawTitle);
        $cats = self::categories((array) ($in['categories'] ?? []));
        $notes = self::notes((string) ($in['usage_notes'] ?? ''));
        foreach ([$title, $cats, $notes] as $part) {
            if (is_wp_error($part)) {
                return $part;
            }
        }
        $checked = self::checkMarkup($markup, 0);
        if (is_wp_error($checked)) {
            return $checked;
        }
        $fields = ['title' => $title, 'markup' => $checked['markup'], 'categories' => $cats, 'notes' => $notes, 'sync' => $sync];
        return self::store($kind, $uid, 0, '', '', $fields, $checked['warnings'], null, $from);
    }

    /**
     * @param array<string,mixed> $fields
     * @param list<string> $warnings
     * @return array<string,mixed>
     */
    private static function finish(string $kind, int $uid, \WP_Post $post, array $fields, array $warnings): array
    {
        $fields['sync'] = self::syncOf($post);
        $impact = self::impact($post);
        return self::store($kind, $uid, $post->ID, self::fingerprint($post), $impact['shared'] ? (string) $impact['digest'] : '', $fields, $warnings, $post, '', $impact);
    }

    /**
     * @param array<string,mixed> $fields
     * @param list<string> $warnings
     * @param array<string,mixed>|null $impact
     * @return array<string,mixed>
     */
    private static function store(string $kind, int $uid, int $patternId, string $fingerprint, string $impactDigest, array $fields, array $warnings, ?\WP_Post $post, string $from, ?array $impact = null): array
    {
        $id = strtolower(wp_generate_uuid4());
        $digest = hash('sha256', (string) wp_json_encode([$kind, $patternId, $fingerprint, $impactDigest, $fields]));
        $diff = McpDrafts::diff($post ? (string) $post->post_content : '', (string) $fields['markup']);
        $summary = self::summary($kind, $fields, $post, $impact, $diff, $from);
        McpPrepared::put($uid, $id, ['family' => 'pattern', 'kind' => $kind, 'pattern_id' => $patternId, 'fingerprint' => $fingerprint, 'impact_digest' => $impactDigest, 'digest' => $digest,
            'title' => $fields['title'], 'markup' => $fields['markup'], 'categories' => $fields['categories'], 'notes' => $fields['notes'], 'sync' => $fields['sync'], 'revision' => (int) ($fields['revision'] ?? 0), 'at' => time(),
            'operation' => $kind, 'summary' => $summary, 'diff' => $diff['changes'], 'diff_truncated' => $diff['truncated'], 'warnings' => $warnings, 'impact' => $impact !== null ? $impact['view'] : null]);
        McpAccess::audit('pattern_prepared', $patternId, $uid, $kind . ' digest ' . substr($digest, 0, 12));
        $out = [
            'note' => McpRestController::DATA_NOTE, 'prepared_id' => $id, 'token' => wp_create_nonce(self::action($id, $digest)), 'digest' => $digest, 'expires_at' => time() + McpPrepared::TTL,
            'operation' => $kind, 'pattern_id' => $patternId, 'sync' => $fields['sync'], 'title' => $fields['title'], 'categories' => $fields['categories'],
            'summary' => $summary, 'diff' => $diff['changes'], 'diff_truncated' => $diff['truncated'],
            'warnings' => $warnings, 'shared_change' => $impact !== null && $impact['shared'],
            'will_be_available' => $kind === 'available' || ($post !== null && $post->post_status === 'publish' && $kind !== 'create' && $kind !== 'duplicate'),
            'next' => 'Show the summary to the person you work for and, when they agree, call apply_pattern with prepared_id and token' . ($impactDigest !== '' ? ' and impact_digest' : '') . '.',
        ];
        if ($impact !== null) {
            $out['impact'] = $impact['view'];
            if ($impactDigest !== '') {
                $out['impact_digest'] = $impactDigest;
            }
        }
        return $out;
    }

    /**
     * Where a shared pattern is used, as far as the plugin can tell. Never exhaustive.
     *
     * @return array{shared:bool,digest:string,view:array<string,mixed>}
     */
    private static function impact(\WP_Post $post): array
    {
        if (self::syncOf($post) !== 'synced') {
            return ['shared' => false, 'digest' => '', 'view' => ['shared' => false, 'note' => 'This pattern is unsynced: pages that already inserted it keep their own copy. Only the saved pattern changes.']];
        }
        $u = PatternLibrary::usage($post->ID);
        $ids = array_map(static fn(array $row): int => (int) $row['id'], (array) $u['listed']);
        $digest = hash('sha256', (string) wp_json_encode([(int) $u['count'], (bool) $u['complete'], (bool) $u['other_uses_hidden'], $ids]));
        return ['shared' => true, 'digest' => $digest, 'view' => [
            'shared' => true, 'known_uses' => (int) $u['count'], 'listed' => $u['listed'], 'complete' => (bool) $u['complete'], 'other_uses_hidden' => (bool) $u['other_uses_hidden'],
            'scanned' => $u['scanned'], 'not_scanned' => $u['not_scanned'],
            'note' => 'This is a SHARED pattern: every place that uses it shows the new version once saved. The count is a lower bound, never a full count: the list of what was not scanned says why.',
        ]];
    }

    /**
     * @param array<string,mixed> $f
     * @param array<string,mixed>|null $impact
     * @param array{counts:array<string,int>} $diff
     */
    private static function summary(string $kind, array $f, ?\WP_Post $post, ?array $impact, array $diff, string $from): string
    {
        $c = $diff['counts'];
        $kindText = $f['sync'] === 'synced' ? 'SYNCED (shared)' : 'UNSYNCED (copied into each page)';
        if ($kind === 'create' || $kind === 'duplicate') {
            return ($kind === 'duplicate' ? 'Duplicates ' . $from . ' into' : 'Creates') . ' a new ' . $kindText . ' saved pattern "' . $f['title'] . '" with ' . $c['added'] . ' top-level block' . ($c['added'] === 1 ? '' : 's')
                . ($kind === 'create' && $from !== '' ? ' taken from ' . $from : '') . '. It starts as a DRAFT: it is not offered in the inserter and nothing uses it until it is made available.';
        }
        $name = $post ? '"' . $post->post_title . '"' : 'the pattern';
        if ($kind === 'available') {
            $uses = $impact !== null && $impact['shared'] ? (int) $impact['view']['known_uses'] : 0;
            return 'Makes the ' . $kindText . ' saved pattern ' . $name . ' available: it will appear in the inserter for everyone who can edit pages' . ($f['sync'] === 'synced' ? ', and the ' . $uses . ' known place' . ($uses === 1 ? '' : 's') . ' that already reference it (at least; some places cannot be scanned) will start showing it' : '') . '.';
        }
        $parts = [];
        foreach (['added' => 'adds', 'changed' => 'changes', 'removed' => 'removes'] as $k => $verb) {
            if ($c[$k] > 0) {
                $parts[] = $verb . ' ' . $c[$k] . ' block' . ($c[$k] === 1 ? '' : 's');
            }
        }
        $text = ($kind === 'restore' ? 'Puts the ' : 'Changes the ') . $kindText . ' saved pattern ' . $name . ' itself' . ($kind === 'restore' ? ' back to an earlier revision' : '') . ': ' . ($parts === [] ? 'no block changes' : implode(', ', $parts)) . '.';
        if ($post && (string) $post->post_title !== (string) $f['title']) {
            $text .= ' The title changes to "' . $f['title'] . '".';
        }
        if ($impact !== null && $impact['shared']) {
            $uses = (int) $impact['view']['known_uses'];
            $text .= ' This is a SHARED change: ' . $uses . ' known place' . ($uses === 1 ? '' : 's') . ' use' . ($uses === 1 ? 's' : '') . ' it' . (empty($impact['view']['complete']) ? ' (at least; the scan was cut short)' : ' (at least; some places cannot be scanned)') . '.';
        } else {
            $text .= ' Pages that already inserted it keep their own copy.';
        }
        return $text . ' The previous title and blocks are kept as a revision you can restore (categories and usage notes are not kept in revisions).';
    }

    // ------------------------------------------------------------------ write

    /**
     * @param array<string,mixed> $rec
     * @return array{post_id:int,revision:int}|\WP_Error
     */
    private static function write(int $uid, string $id, array $rec): array|\WP_Error
    {
        global $wpdb;
        $kind = (string) $rec['kind'];
        $table = ConversationStore::draftTable();
        $key = hash('sha256', $uid . ':pattern:' . $id);
        $connection = $wpdb->dbh;
        if (!$connection instanceof \mysqli) {
            return new \WP_Error('taipb_mcp_failed', 'The change could not be made on this database connection.', ['status' => 502]);
        }
        $quarantine = ObjectCacheQuarantine::needed();
        if ($quarantine && !ObjectCacheQuarantine::probe()) {
            return new \WP_Error('taipb_mcp_failed', 'The change could not be made with this object cache.', ['status' => 502]);
        }
        foreach ([$wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $table] as $name) {
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $name), ARRAY_A);
            if (($status['Engine'] ?? '') !== 'InnoDB') {
                return new \WP_Error('taipb_mcp_failed', 'Pattern writes need InnoDB tables.', ['status' => 502]);
            }
        }
        $retries = $wpdb->reconnect_retries;
        $postId = (int) $rec['pattern_id'];
        $started = false;
        try {
            $wpdb->reconnect_retries = 0;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a transaction with row locks cannot use cached results.
            if (false === $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || false === $wpdb->query('START TRANSACTION')) {
                throw new \RuntimeException('Could not start the transaction.');
            }
            $started = true;
            if ($quarantine) {
                ObjectCacheQuarantine::enter();
            }
            $claimed = $wpdb->query($wpdb->prepare('INSERT INTO %i (request_key, digest, created_at) VALUES (%s, %s, %d) ON DUPLICATE KEY UPDATE request_key = request_key', $table, $key, (string) $rec['digest'], time()));
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE request_key = %s FOR UPDATE', $table, $key), ARRAY_A);
            if (false === $claimed || !$row || !hash_equals((string) $row['digest'], (string) $rec['digest'])) {
                throw new \RuntimeException('Request key unavailable or already used for another change.');
            }
            if ((int) $row['post_id'] > 0) { // another call finished it first
                $wpdb->query('COMMIT');
                $started = false;
                ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::COMMITTED);
                return ['post_id' => (int) $row['post_id'], 'revision' => (int) str_replace('rev:', '', (string) $row['receipt'])];
            }
            if ($claimed !== 1) {
                throw new \RuntimeException('Incomplete earlier request requires inspection.');
            }
            $revision = 0;
            if ($kind !== 'available') {
                // The same checks as at prepare, again under the transaction: what a block refers to, or the registry, may have changed since.
                $again = self::checkMarkup((string) $rec['markup'], $postId);
                if (is_wp_error($again) || $again['markup'] !== (string) $rec['markup']) {
                    throw new \RuntimeException('Markup changed. Prepare it again.');
                }
            }
            if ($kind === 'create' || $kind === 'duplicate') {
                $postId = self::insert($rec);
            } else {
                // Lock the pattern, then re-read it from the database: the fingerprint must still match under the lock.
                $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $postId)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name
                clean_post_cache($postId);
                $post = get_post($postId);
                if (!$post || $post->post_type !== 'wp_block' || !hash_equals(self::fingerprint($post), (string) $rec['fingerprint'])) {
                    throw new \RuntimeException('Pattern changed. Prepare it again.');
                }
                // The rows behind categories and notes, locked like the post, and the impact measured again under the lock.
                $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $postId)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name
                $wpdb->get_var($wpdb->prepare("SELECT object_id FROM {$wpdb->term_relationships} WHERE object_id = %d FOR UPDATE", $postId)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name
                if ((string) $rec['impact_digest'] !== '' && !hash_equals((string) $rec['impact_digest'], (string) self::impact($post)['digest'])) {
                    throw new \RuntimeException('Impact changed. Prepare it again.');
                }
                if ($kind === 'available') {
                    $saved = wp_update_post(['ID' => $postId, 'post_status' => 'publish'], true);
                    if (is_wp_error($saved) || !$saved) {
                        throw new \RuntimeException('WordPress refused the pattern.');
                    }
                } else {
                    // WordPress's own revisions keep only the NEW content, so keep the state being replaced first.
                    $snapshot = _wp_put_post_revision($post);
                    if (!is_int($snapshot) || $snapshot <= 0) {
                        throw new \RuntimeException('Could not keep a revision of the current pattern.');
                    }
                    $revision = $snapshot;
                    $saved = wp_update_post(wp_slash(['ID' => $postId, 'post_title' => (string) $rec['title'], 'post_content' => (string) $rec['markup']]), true);
                    if (is_wp_error($saved) || (int) $saved !== $postId) {
                        throw new \RuntimeException('WordPress refused the pattern.');
                    }
                    self::applyTermsAndMeta($postId, (array) $rec['categories'], (string) $rec['notes']);
                    // The kept revision must still exist (WordPress may prune) and hold exactly what was replaced (a content filter may have altered it).
                    $kept = get_post($revision);
                    if (!$kept || $kept->post_type !== 'revision' || (int) $kept->post_parent !== $postId || (string) $kept->post_content !== (string) $post->post_content || (string) $kept->post_title !== (string) $post->post_title) {
                        throw new \RuntimeException('Could not keep a revision of the current pattern.');
                    }
                }
            }
            clean_post_cache($postId);
            $after = get_post($postId);
            $expectStatus = $kind === 'available' ? 'publish' : ($kind === 'create' || $kind === 'duplicate' ? 'draft' : $after->post_status ?? '');
            if (!$after || $after->post_type !== 'wp_block' || $after->post_status !== $expectStatus
                || ($kind !== 'available' && ((string) $after->post_content !== (string) $rec['markup'] || (string) $after->post_title !== (string) $rec['title']))) {
                throw new \RuntimeException('The stored pattern did not match the approved change.');
            }
            if ($kind !== 'available' && ((string) get_post_meta($postId, self::NOTES_META, true) !== (string) $rec['notes'] || self::currentCategories($postId) !== (array) $rec['categories'])) {
                throw new \RuntimeException('The stored categories or notes did not match the approved change.');
            }
            if ($connection !== $wpdb->dbh || 1 !== $wpdb->update($table, ['post_id' => $postId, 'receipt' => $revision > 0 ? 'rev:' . $revision : ''], ['request_key' => $key])) {
                throw new \RuntimeException('Lost the transaction before recording the result.');
            }
            if (false === $wpdb->query('COMMIT')) {
                $started = false;
                throw new \RuntimeException('Commit uncertain.');
            }
            $started = false;
            ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::COMMITTED);
            return ['post_id' => $postId, 'revision' => $revision];
        } catch (\Throwable $e) {
            if ($started) {
                $rolled = $wpdb->query('ROLLBACK');
                if ($rolled !== false) {
                    ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
                }
            }
            if ($postId > 0) {
                clean_post_cache($postId);
            }
            $text = $e->getMessage();
            $done = self::outcome($uid, $id);
            if ($done['post_id'] > 0) { // it did commit after all
                return ['post_id' => (int) $done['post_id'], 'revision' => (int) $done['revision']];
            }
            if (str_starts_with($text, 'Impact changed')) {
                return new \WP_Error('taipb_mcp_impact_changed', 'Where this shared pattern is used changed while this was being applied. Prepare it again.', ['status' => 409]);
            }
            if (str_starts_with($text, 'Markup changed')) {
                return new \WP_Error('taipb_mcp_stale', 'The blocks this pattern refers to changed since it was prepared. Prepare it again.', ['status' => 409]);
            }
            if (str_starts_with($text, 'Pattern changed')) {
                return new \WP_Error('taipb_mcp_stale', 'The pattern changed while this was being applied. Prepare it again.', ['status' => 409]);
            }
            if (str_starts_with($text, 'Request key unavailable')) {
                return new \WP_Error('taipb_request_reused', 'That prepared id was used for something else. Prepare the change again.', ['status' => 409]);
            }
            if (str_starts_with($text, 'Commit uncertain') || str_starts_with($text, 'Incomplete earlier request')) {
                return new \WP_Error('taipb_apply_uncertain', 'The result is uncertain. Call apply again with the same prepared_id.', ['status' => 409, 'prepared_id' => $id]);
            }
            error_log('AI Page Builder: MCP pattern write failed (' . $kind . ').'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational, no data.
            return new \WP_Error('taipb_mcp_failed', 'The pattern could not be saved.', ['status' => 502]);
        } finally {
            $wpdb->reconnect_retries = $retries;
            if ($quarantine) {
                ObjectCacheQuarantine::leave($postId > 0 ? $postId : null);
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    /** @param array<string,mixed> $rec */
    private static function insert(array $rec): int
    {
        $postId = wp_insert_post(wp_slash(['post_type' => 'wp_block', 'post_status' => 'draft', 'post_title' => (string) $rec['title'], 'post_content' => (string) $rec['markup'], 'post_author' => get_current_user_id()]), true);
        if (is_wp_error($postId) || !$postId) {
            throw new \RuntimeException('WordPress refused the pattern.');
        }
        if ($rec['sync'] === 'unsynced') {
            update_post_meta($postId, self::SYNC_META, 'unsynced');
        }
        self::applyTermsAndMeta((int) $postId, (array) $rec['categories'], (string) $rec['notes']);
        return (int) $postId;
    }

    /** @param list<string> $categories */
    private static function applyTermsAndMeta(int $postId, array $categories, string $notes): void
    {
        $set = wp_set_object_terms($postId, $categories, self::TAXONOMY);
        if (is_wp_error($set)) {
            throw new \RuntimeException('WordPress refused the categories.');
        }
        if ($notes === '') {
            delete_post_meta($postId, self::NOTES_META);
        } else {
            update_post_meta($postId, self::NOTES_META, wp_slash($notes));
        }
    }

    /** @return array{exists:bool,post_id:int,digest:string,revision:int,kind:string} */
    private static function outcome(int $uid, string $id): array
    {
        global $wpdb;
        $key = hash('sha256', $uid . ':pattern:' . $id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row is the only authority on whether the change was committed.
        $row = $wpdb->get_row($wpdb->prepare('SELECT post_id, receipt, digest FROM %i WHERE request_key = %s', ConversationStore::draftTable(), $key), ARRAY_A);
        if (!is_array($row)) {
            return ['exists' => false, 'post_id' => 0, 'digest' => '', 'revision' => 0, 'kind' => ''];
        }
        return ['exists' => true, 'post_id' => (int) $row['post_id'], 'digest' => (string) $row['digest'], 'revision' => (int) str_replace('rev:', '', (string) $row['receipt']), 'kind' => ''];
    }

    /** @return array<string,mixed> */
    private static function result(int $postId, string $kind, int $revision, bool $replayed): array
    {
        $post = get_post($postId);
        $out = [
            'pattern_id' => $postId, 'operation' => $kind, 'status' => $post ? (string) $post->post_status : '', 'sync' => $post ? self::syncOf($post) : '', 'replayed' => $replayed,
            'available' => $post !== null && $post->post_status === 'publish', 'fingerprint' => $post ? self::fingerprint($post) : '',
            'edit_url' => (string) get_edit_post_link($postId, 'raw'),
        ];
        if ($revision > 0) {
            $out['restore_revision_id'] = $revision;
            $out['restore_note'] = 'The version before this change is kept as revision ' . $revision . '. To undo, prepare a restore with this revision id. WordPress keeps a limited number of revisions per pattern.';
        }
        if ($kind === 'create' || $kind === 'duplicate') {
            $out['note'] = 'A draft pattern was saved. It is not offered in the inserter and nothing uses it until it is made available.';
        }
        return $out;
    }
}
