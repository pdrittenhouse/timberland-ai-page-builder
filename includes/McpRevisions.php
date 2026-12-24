<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Changes to PUBLISHED pages over MCP, through Timberland Extended's revision drafts. Never a direct write to a live page.
 *
 * What this class does: decide whether the feature is usable, open or resume a revision draft (a linked draft copy of a published page) for
 * the signed-in person, mark it as one MCP has touched, and describe it read-only. Edits to that copy go through the ordinary draft tools.
 * It never calls Extended's approve or apply: making a change live is a person's decision on the MCP Access screen (a later step).
 *
 * Everything here is off unless an administrator switched "Edit published pages over MCP" on, MCP itself is on, and Extended is active with
 * revision drafts turned on. Without Extended this class answers "not available" and nothing else on the site changes.
 */
final class McpRevisions
{
    public const OPTION = 'taipb_mcp_revision_writes';
    /** The durable record Timberland Extended reads (without this plugin loading) to know a governance policy is on. */
    public const DECLARATION = 'timberland_governance_declaration';
    public const DECLARATION_BY = 'timberland-ai-page-builder';
    private const TOUCHED = 'taipb_mcp_rev_';
    private const SERVICE = '\\TimberlandExtended\\Revisions\\Service';
    private const CANDIDATES = '\\TimberlandExtended\\Revisions\\Candidates';
    private const SETTINGS = '\\TimberlandExtended\\Revisions\\Settings';
    private const SHOWN_VALUE = 4000;
    private const SHOWN_ROWS = 40;

    // ------------------------------------------------------------------ the switch

    /** Off by default; on only by an administrator (or the TAIPB_MCP_REVISION_WRITES constant, which decides alone). */
    public static function configured(): bool
    {
        if (defined('TAIPB_MCP_REVISION_WRITES')) {
            return true === constant('TAIPB_MCP_REVISION_WRITES');
        }
        return '1' === get_option(self::OPTION, '0');
    }

    public static function controlledByConstant(): bool
    {
        return defined('TAIPB_MCP_REVISION_WRITES');
    }

    /** An administrator's choice (callers check manage_options). False when a constant decides. */
    public static function set(bool $on, int $actor): bool
    {
        if (self::controlledByConstant()) {
            return false;
        }
        if ($on === self::configured()) {
            return true;
        }
        update_option(self::OPTION, $on ? '1' : '0', false);
        McpAccess::audit($on ? 'revision_writes_on' : 'revision_writes_off', 0, $actor, '');
        self::syncDeclaration();
        return true;
    }

    /**
     * Keep Extended's durable "a governance policy is on" record in step with the switch, so Extended decides from the recorded policy and
     * not from whether this plugin happens to be loaded. Written only when it changes; never touches another plugin's declaration.
     * Deactivating this plugin leaves the record as it was (a policy that was on stays unverifiable until it is turned off or an administrator
     * uses Extended's break-glass override); uninstalling removes it.
     */
    public static function syncDeclarationOnInit(): void
    {
        // A request missing a dependency (ACF, the framework, an old WordPress: a theme preview, wp --skip-plugins, an update in progress)
        // reads as "MCP off" without anyone having turned a policy off. It must not rewrite the durable record. Explicit changes still sync.
        if (ConversationRuntime::missing() !== []) {
            return;
        }
        self::syncDeclaration();
    }

    public static function syncDeclaration(): void
    {
        $want = self::enabled();
        $have = get_option(self::DECLARATION, null);
        if (is_array($have) && ($have['by'] ?? '') !== self::DECLARATION_BY) {
            return;
        }
        if ($have !== null && !is_array($have) && !$want) {
            return; // a record that is not ours to read stays as it is: Extended treats an unreadable record as a policy that is on (fails closed)
        }
        $haveEnabled = is_array($have) && true === ($have['enabled'] ?? false);
        if ($have === null && !$want) {
            return;
        }
        if (is_array($have) && $haveEnabled === $want && (string) ($have['policy'] ?? '') === McpRevisionGovernance::POLICY) {
            return;
        }
        update_option(self::DECLARATION, ['contract' => 1, 'enabled' => $want, 'by' => self::DECLARATION_BY, 'policy' => McpRevisionGovernance::POLICY, 'at' => time()], false);
    }

    /** The switch, with MCP itself on. The switch never turns MCP on. */
    public static function enabled(): bool
    {
        return McpRuntime::enabled() && self::configured();
    }

    /**
     * Is Extended's revision service here and switched on? Says why not, in words a person can act on.
     *
     * @return array{ok:bool,reason:string}
     */
    public static function extendedReady(): array
    {
        if (!class_exists(self::SERVICE) || !class_exists(self::SETTINGS) || !class_exists(self::CANDIDATES)) {
            return ['ok' => false, 'reason' => 'Timberland Extended is not active on this site, so published pages are read-only here.'];
        }
        foreach ([[self::SERVICE, 'create_or_resume'], [self::SERVICE, 'get'], [self::SERVICE, 'lock_unsupported'], [self::SETTINGS, 'enabled'], [self::CANDIDATES, 'is_candidate'], [self::CANDIDATES, 'original_id'], [self::CANDIDATES, 'state']] as $method) {
            if (!method_exists($method[0], $method[1])) {
                return ['ok' => false, 'reason' => 'The installed Timberland Extended is too old for editing published pages over MCP. Update it, and published pages stay read-only until then.'];
            }
        }
        if (true !== call_user_func([self::SETTINGS, 'enabled'])) {
            return ['ok' => false, 'reason' => 'Revision drafts are turned off in Timberland Extended (Timberland Extended > Revision Drafts), so published pages are read-only here.'];
        }
        $lock = call_user_func([self::SERVICE, 'lock_unsupported']);
        if (is_wp_error($lock)) {
            return ['ok' => false, 'reason' => $lock->get_error_message()];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /** Usable right now: the switch (with MCP on) and Extended's revision drafts. */
    public static function usable(): bool
    {
        return self::enabled() && self::extendedReady()['ok'];
    }

    /** @return \WP_Error|null Why the tools cannot be used, or null. */
    public static function refusal(): ?\WP_Error
    {
        if (!self::enabled()) {
            return new \WP_Error('taipb_mcp_revisions_off', 'Editing published pages over MCP is switched off on this site.', ['status' => 403]);
        }
        $ready = self::extendedReady();
        return $ready['ok'] ? null : new \WP_Error('taipb_mcp_revisions_unavailable', $ready['reason'], ['status' => 409]);
    }

    // ------------------------------------------------------------------ which revision drafts MCP touched

    /** One small row per revision draft (not one shared list), so two requests at once cannot lose each other's mark. */
    public static function touch(int $candidateId, int $userId): void
    {
        if ($candidateId > 0 && $userId > 0 && self::touchedBy($candidateId) === 0) { // the first person; later edits do not change it
            update_option(self::TOUCHED . $candidateId, $userId, false);
        }
    }

    /** The person MCP first worked for on this revision draft; 0 when MCP never wrote to it. */
    public static function touchedBy(int $candidateId): int
    {
        return $candidateId > 0 ? (int) get_option(self::TOUCHED . $candidateId, 0) : 0;
    }

    public static function forget(int $candidateId): void
    {
        delete_option(self::TOUCHED . $candidateId);
    }

    public static function isCandidate(int $postId): bool
    {
        return class_exists(self::CANDIDATES) && $postId > 0 && true === call_user_func([self::CANDIDATES, 'is_candidate'], $postId);
    }

    /**
     * May the signed-in person change this revision draft's content over MCP right now? Null means yes.
     * Extended's own rules (the original must still be published and eligible, the draft must be editable) still run when it writes.
     */
    public static function mayEdit(int $candidateId): ?\WP_Error
    {
        $off = self::refusal();
        if ($off) {
            return $off;
        }
        $post = get_post($candidateId);
        $original = self::isCandidate($candidateId) ? (int) call_user_func([self::CANDIDATES, 'original_id'], $candidateId) : 0;
        if (!$post || $post->post_type !== 'page' || $original < 1 || !current_user_can('edit_post', $candidateId) || !current_user_can('edit_post', $original)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
        }
        $state = (string) call_user_func([self::CANDIDATES, 'state'], $candidateId);
        if (!in_array($state, ['draft', 'changes_requested'], true)) {
            return new \WP_Error('taipb_mcp_revision_state', 'This revision draft is "' . $state . '", so it cannot be edited now. Only a draft, or one a reviewer sent back for changes, can be.', ['status' => 409]);
        }
        return null;
    }

    // ------------------------------------------------------------------ open and read

    /**
     * Open or resume the signed-in person's revision draft of a published page. Creates only the linked draft copy; the live page is untouched.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepare(int $pageId): array|\WP_Error
    {
        $off = self::refusal();
        if ($off) {
            return $off;
        }
        $page = get_post($pageId);
        if (!$page || $page->post_type !== 'page' || !current_user_can('edit_post', $pageId)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
        }
        if (self::isCandidate($pageId)) {
            return new \WP_Error('taipb_mcp_is_revision', 'This is already a revision draft. Edit it with prepare_draft and apply_draft (page_id = this id), or read it with read_revision.', ['status' => 422]);
        }
        if ($page->post_status !== 'publish') {
            return new \WP_Error('taipb_mcp_not_published', 'Only a published page needs a revision draft. For a draft, use prepare_draft; for other statuses, nothing is offered.', ['status' => 422]);
        }
        $made = call_user_func([self::SERVICE, 'create_or_resume'], $pageId, ['request_id' => '']);
        if (is_wp_error($made)) {
            return self::passOn($made);
        }
        $candidate = (int) ($made['candidate'] ?? 0);
        if ($candidate < 1) {
            return new \WP_Error('taipb_mcp_failed', 'The revision draft could not be opened.', ['status' => 502]);
        }
        if (!empty($made['created'])) {
            self::touch($candidate, get_current_user_id()); // only a copy this flow made; resuming someone else's is not marked until MCP writes to it
        }
        McpAccess::audit('revision_prepared', $candidate, get_current_user_id(), 'original ' . $pageId . (!empty($made['created']) ? ' created' : ' resumed'));
        $view = self::read($candidate);
        return is_wp_error($view) ? $view : ['created' => !empty($made['created'])] + $view;
    }

    /**
     * What a revision draft is, how it differs from the live page, and what happens next. Read only; text taken from the site is data.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function read(int $candidateId): array|\WP_Error
    {
        $off = self::refusal();
        if ($off) {
            return $off;
        }
        $original = self::isCandidate($candidateId) ? (int) call_user_func([self::CANDIDATES, 'original_id'], $candidateId) : 0;
        if ($original < 1 || !current_user_can('edit_post', $candidateId) || !current_user_can('edit_post', $original)) { // both: losing the live page ends the view
            return new \WP_Error('taipb_mcp_page_missing', 'No such revision draft that you can edit.', ['status' => 404]);
        }
        $got = call_user_func([self::SERVICE, 'get'], $candidateId);
        if (is_wp_error($got)) {
            return self::passOn($got);
        }
        $rows = [];
        foreach (array_slice((array) ($got['changes'] ?? []), 0, self::SHOWN_ROWS) as $row) {
            $rows[] = [
                'field' => (string) ($row['label'] ?? $row['id'] ?? ''), 'changed_in_draft' => (bool) ($row['candidate_changed'] ?? false),
                'changed_on_live_page_since' => (bool) ($row['original_changed'] ?? false), 'conflict' => (bool) ($row['conflict'] ?? false),
                'live' => self::shown($row['original'] ?? null), 'draft' => self::shown($row['candidate'] ?? null),
            ];
        }
        $candidate = get_post($candidateId);
        $state = (string) ($got['state'] ?? '');
        return [
            'note' => McpRestController::DATA_NOTE, 'revision_id' => $candidateId, 'page_id' => (int) ($got['original'] ?? 0),
            'title' => (string) ($got['original_title'] ?? ''), 'state' => $state, 'label' => (string) ($got['label'] ?? ''),
            'editable' => in_array($state, ['draft', 'changes_requested'], true), 'live_page_changed_since' => (bool) ($got['stale'] ?? false),
            'needs_recovery' => (bool) ($got['needs_recovery'] ?? false),
            'page_fingerprint' => $candidate ? McpRestController::fingerprint($candidate) : '', 'changes' => $rows, 'changes_truncated' => count((array) ($got['changes'] ?? [])) > self::SHOWN_ROWS,
            'preview_url' => (string) ($got['preview_url'] ?? ''), 'live_url' => (string) ($got['original_url'] ?? ''),
            'history' => array_values(array_map(static fn(array $e): array => ['event' => (string) ($e['event'] ?? ''), 'at' => (string) ($e['at'] ?? ''), 'comment' => self::shown($e['comment'] ?? '')], array_filter(array_slice((array) ($got['ledger'] ?? []), -20), 'is_array'))),
            'next' => 'Edit this draft with read_page (page_id = revision_id) then prepare_draft and apply_draft (page_id = revision_id, fingerprint = page_fingerprint). The live page is not changed. Making it live is a person\'s decision on the site; you cannot do it.',
        ];
    }

    /** A value from the site as bounded text. Field values can be arrays or objects (serialized meta), so anything that is not text is encoded. @param mixed $value */
    private static function shown($value): string
    {
        if (is_array($value) && array_key_exists('present', $value) && empty($value['present'])) {
            return '(not set)';
        }
        $inner = is_array($value) && array_key_exists('value', $value) ? $value['value'] : $value;
        $text = is_scalar($inner) || $inner === null ? (string) $inner : (string) wp_json_encode($inner);
        return mb_strlen($text) > self::SHOWN_VALUE ? mb_substr($text, 0, self::SHOWN_VALUE) . ' [cut]' : $text;
    }

    /** Extended's own refusals keep their code, so a client can tell them apart; the wording is Extended's. */
    private static function passOn(\WP_Error $error): \WP_Error
    {
        $data = $error->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 409;
        return new \WP_Error((string) $error->get_error_code(), $error->get_error_message(), ['status' => $status]);
    }
}
