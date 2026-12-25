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
 * It files a request for a person to make a revision draft live (requestPublish). Only a signed-in person's Approve on the MCP Access screen
 * runs Extended's approve and apply (publish), as that person. There is no MCP route that approves or applies.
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
            return ['ok' => false, 'reason' => 'Timberland Extended is not active on this site, so revision drafts of published pages cannot be opened here.'];
        }
        foreach ([[self::SERVICE, 'create_or_resume'], [self::SERVICE, 'get'], [self::SERVICE, 'lock_unsupported'], [self::SETTINGS, 'enabled'], [self::CANDIDATES, 'is_candidate'], [self::CANDIDATES, 'original_id'], [self::CANDIDATES, 'state']] as $method) {
            if (!method_exists($method[0], $method[1])) {
                return ['ok' => false, 'reason' => 'The installed Timberland Extended is too old for editing published pages over MCP. Update it, and revision drafts of published pages stay unavailable until then.'];
            }
        }
        if (true !== call_user_func([self::SETTINGS, 'enabled'])) {
            return ['ok' => false, 'reason' => 'Revision drafts are turned off in Timberland Extended (Timberland Extended > Revision Drafts), so revision drafts of published pages cannot be opened here.'];
        }
        $lock = call_user_func([self::SERVICE, 'lock_unsupported']);
        if (is_wp_error($lock)) {
            return ['ok' => false, 'reason' => $lock->get_error_message()];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Post types a revision draft may cover: Extended's own list (page and post by default), limited to the ones this plugin supports.
     * Without Extended only pages are named, and nothing here is reachable anyway.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        if (!class_exists(self::CANDIDATES) || !is_callable([self::CANDIDATES, 'post_types'])) {
            return ['page'];
        }
        $theirs = (array) call_user_func([self::CANDIDATES, 'post_types']);
        $ours = array_values(array_intersect(['page', 'post'], array_map('strval', $theirs)));
        return $ours === [] ? ['page'] : $ours;
    }

    public static function supportsType(string $type): bool
    {
        return in_array($type, self::types(), true);
    }

    /** The "may edit posts of this type" capability, from WordPress's own type object (edit_pages for pages, edit_posts for posts). */
    public static function editCap(string $type): string
    {
        $object = get_post_type_object($type);
        return $object ? (string) $object->cap->edit_posts : 'do_not_allow';
    }

    /** Are posts (not only pages) open for revision drafts right now? Widens who counts as able to use the MCP screen to people who can edit published posts. */
    public static function postsOpen(): bool
    {
        return self::usable() && self::supportsType('post');
    }

    /** May this person use the MCP surface at all? Pages as before; posts only while they are open, for people who can edit published posts. */
    public static function mayUseSurface(int $userId): bool
    {
        $user = $userId > 0 ? get_userdata($userId) : false;
        return $user && (user_can($user, 'edit_pages') || (self::postsOpen() && user_can($user, 'edit_published_posts')));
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
        if (!$post || !self::supportsType($post->post_type) || $original < 1 || !current_user_can('edit_post', $candidateId) || !current_user_can('edit_post', $original)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
        }
        $state = (string) call_user_func([self::CANDIDATES, 'state'], $candidateId);
        if (!self::editableState($state, $candidateId)) {
            return new \WP_Error('taipb_mcp_revision_state', 'This revision draft is "' . $state . '"' . ($state === 'in_review' ? ' and a person is reviewing it' : '') . ', so it cannot be edited now. Only a draft, or one a reviewer sent back for changes, can be.', ['status' => 409]);
        }
        return null;
    }

    /**
     * A draft or a sent-back copy can be edited. A copy still "in review" can be too, but ONLY when that is the leftover of our own request that
     * expired (the one case where nobody was signed in to send it back): see ownInReview(). Never one a person submitted in Extended.
     */
    private static function editableState(string $state, int $candidateId): bool
    {
        if (in_array($state, ['draft', 'changes_requested'], true)) {
            return true;
        }
        return $state === 'in_review' && self::ownInReview($candidateId);
    }

    /**
     * Is this copy "in review" only because of our own request that expired? True when there is no open request, the latest request of ours for
     * it expired, and Extended's latest "submitted" entry is the very one we made then (its ledger id was kept on the request). A later
     * submission by a person is a different entry, so it is theirs and not ours to touch.
     */
    private static function ownInReview(int $candidateId): bool
    {
        if (McpReview::openRevisionRequest($candidateId) !== null) {
            return false;
        }
        $last = McpReview::lastRevisionRequest($candidateId);
        if ($last === null || $last['status'] !== 'expired') {
            return false;
        }
        $mine = json_decode((string) $last['detail'], true);
        $submittedId = is_array($mine) ? (int) ($mine['submitted_ledger_id'] ?? 0) : 0;
        $got = call_user_func([self::SERVICE, 'get'], $candidateId);
        if ($submittedId < 1 || is_wp_error($got)) {
            return false;
        }
        $latest = 0;
        foreach ((array) ($got['ledger'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['event'] ?? '') === 'submitted') {
                $latest = max($latest, (int) ($entry['id'] ?? 0));
            }
        }
        return $latest === $submittedId;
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
        if (!$page || !self::supportsType($page->post_type) || !current_user_can('edit_post', $pageId)) {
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
            'editable' => self::editableState($state, $candidateId), 'review_request' => self::requestSummary($candidateId), 'live_page_changed_since' => (bool) ($got['stale'] ?? false),
            'needs_recovery' => (bool) ($got['needs_recovery'] ?? false),
            'page_fingerprint' => $candidate ? McpRestController::fingerprint($candidate) : '', 'changes' => $rows, 'changes_truncated' => count((array) ($got['changes'] ?? [])) > self::SHOWN_ROWS,
            'live_url' => (string) ($got['original_url'] ?? ''),
            'history' => array_values(array_map(static fn(array $e): array => ['event' => (string) ($e['event'] ?? ''), 'at' => (string) ($e['at'] ?? ''), 'comment' => self::shown($e['comment'] ?? '')], array_filter(array_slice((array) ($got['ledger'] ?? []), -20), 'is_array'))),
            'next' => 'Edit this draft with read_page (page_id = revision_id) then prepare_draft and apply_draft (page_id = revision_id, fingerprint = page_fingerprint). The live page is not changed. When the person agrees the draft is ready, use request_publish_revision to ask for a review. You cannot make it live or approve it: a person who can publish this page does that on the site.',
        ];
    }


    // ------------------------------------------------------------------ asking for it to go live, and the reviewer's step

    /** @return array{request_id:string,status:string}|null The open request for this revision draft, if any, without anything else. */
    private static function requestSummary(int $candidateId): ?array
    {
        $row = McpReview::openRevisionRequest($candidateId);
        return $row === null ? null : ['request_id' => (string) $row['id'], 'status' => (string) $row['status']];
    }

    /**
     * File a request for a person to make this revision draft live. Submits it to Extended's review as the requester, records exactly what
     * was submitted (its fingerprint), and waits. Nothing on the live page changes here, and review is required whatever the general review switch says.
     *
     * @return array<string,mixed>|\WP_Error the request as the requester sees it
     */
    public static function requestPublish(int $candidateId): array|\WP_Error
    {
        $off = self::refusal();
        if ($off) {
            return $off;
        }
        $gate = McpGate::authorize();
        if (is_wp_error($gate)) {
            return $gate;
        }
        $uid = get_current_user_id();
        $original = self::isCandidate($candidateId) ? (int) call_user_func([self::CANDIDATES, 'original_id'], $candidateId) : 0;
        $page = $original > 0 ? get_post($original) : null;
        $copy = get_post($candidateId);
        if (!$page || !$copy || !self::supportsType($page->post_type) || $copy->post_type !== $page->post_type || !current_user_can('edit_post', $candidateId) || !current_user_can('edit_post', $original)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such revision draft that you can edit.', ['status' => 404]);
        }
        $already = McpReview::openRevisionRequest($candidateId);
        if ($already !== null) { // asking twice gives the same request back
            return McpReview::get((string) $already['id'], $uid);
        }
        if ($page->post_status !== 'publish') {
            return new \WP_Error('taipb_mcp_not_published', 'The live page is not published any more, so there is nothing to replace.', ['status' => 409]);
        }
        $room = McpReview::mayFileRevision($uid);
        if ($room !== null) {
            return $room;
        }
        if (self::touchedBy($candidateId) < 1) {
            return new \WP_Error('taipb_mcp_not_touched', 'Edit this revision draft with prepare_draft and apply_draft first. A copy that nothing was written to over MCP is not put up for review from here.', ['status' => 422]);
        }
        $state = (string) call_user_func([self::CANDIDATES, 'state'], $candidateId);
        if ($state === 'in_review' && self::ownInReview($candidateId)) { // the leftover of our own expired request: send it back, then submit what it is now
            $back = call_user_func([self::SERVICE, 'request_changes'], $candidateId, 'Returned so it can be requested again.');
            if (is_wp_error($back)) {
                return self::passOn($back);
            }
        } elseif (!in_array($state, ['draft', 'changes_requested'], true)) {
            return new \WP_Error('taipb_mcp_revision_state', 'This revision draft is "' . $state . '"' . ($state === 'in_review' || $state === 'approved' ? ', which is a review step a person took in Timberland Extended' : '') . ', so it cannot be put up for review from here.', ['status' => 409]);
        }
        $before = call_user_func([self::SERVICE, 'compare'], $candidateId); // an early, cheap refusal so nothing moves when there is nothing to ask for
        if (is_array($before) && $state !== 'in_review') {
            if (!empty($before['original_changed'])) {
                return new \WP_Error('taipb_mcp_live_changed', 'The live page changed after this revision draft was opened. Ask a person to rebase it or start over in Timberland Extended, then edit and request again.', ['status' => 409]);
            }
            if ([] === array_filter((array) ($before['changes'] ?? []), static fn($r): bool => is_array($r) && !empty($r['candidate_changed']))) {
                return new \WP_Error('taipb_mcp_no_changes', 'This revision draft does not differ from the live page, so there is nothing to publish.', ['status' => 422]);
            }
        }
        $submitted = call_user_func([self::SERVICE, 'submit'], $candidateId);
        if (is_wp_error($submitted)) {
            return self::passOn($submitted);
        }
        // Everything the reviewer is shown, and the fingerprint they approve, come from ONE read taken after the submit, so they cannot differ.
        $after = call_user_func([self::SERVICE, 'compare'], $candidateId);
        if (is_wp_error($after) || !is_array($after) || (string) ($after['fingerprint'] ?? '') === '') {
            self::release($candidateId, 'Could not be read after it was submitted; sent back.');
            return is_wp_error($after) ? self::passOn($after) : new \WP_Error('taipb_mcp_failed', 'The revision draft could not be read after it was submitted.', ['status' => 502]);
        }
        $fingerprint = (string) $after['fingerprint'];
        $changes = array_values(array_filter((array) ($after['changes'] ?? []), static fn($r): bool => is_array($r) && !empty($r['candidate_changed'])));
        if (!empty($after['original_changed'])) {
            self::release($candidateId, 'The live page changed; sent back.');
            return new \WP_Error('taipb_mcp_live_changed', 'The live page changed after this revision draft was opened. Ask a person to rebase it or start over in Timberland Extended, then edit and request again.', ['status' => 409]);
        }
        if ($changes === []) {
            self::release($candidateId, 'Nothing differs from the live page; sent back.');
            return new \WP_Error('taipb_mcp_no_changes', 'This revision draft does not differ from the live page, so there is nothing to publish.', ['status' => 422]);
        }
        $diff = [];
        foreach (array_slice($changes, 0, self::SHOWN_ROWS) as $row) {
            $diff[] = ['op' => !empty($row['conflict']) ? 'conflict' : 'change', 'block' => (string) ($row['label'] ?? $row['id'] ?? ''), 'before' => self::shown($row['original'] ?? null), 'after' => self::shown($row['candidate'] ?? null)];
        }
        $warnings = [];
        foreach ((array) ($after['not_covered']['seo'] ?? []) as $note) {
            $warnings[] = is_scalar($note) ? (string) $note : (string) wp_json_encode($note);
        }
        $title = trim((string) $page->post_title) !== '' ? (string) $page->post_title : 'Untitled page';
        $detail = ['title' => $title, 'summary' => 'Make the revision draft of "' . $title . '" the live page (' . count($changes) . ' field' . (count($changes) === 1 ? '' : 's') . ' changed). Until it is approved, the live page is not changed.',
            'diff' => $diff, 'diff_truncated' => count($changes) > self::SHOWN_ROWS, 'warnings' => array_slice($warnings, 0, 10), 'blocks' => [], 'impact' => null];
        $got = call_user_func([self::SERVICE, 'get'], $candidateId);
        $ledgerId = 0;
        $byUs = false;
        foreach ((array) (is_array($got) ? ($got['ledger'] ?? []) : []) as $entry) {
            if (is_array($entry) && ($entry['event'] ?? '') === 'submitted' && (int) ($entry['id'] ?? 0) > $ledgerId) {
                $ledgerId = (int) $entry['id'];
                $byUs = (int) ($entry['actor'] ?? 0) === $uid; // the latest submission must be ours; if a person's slipped in, we record none and fail safe
            }
        }
        $ledgerId = !empty($byUs) ? $ledgerId : 0;
        $filed = McpReview::fileRevision($uid, $original, $candidateId, $fingerprint, $detail, $ledgerId);
        if (is_wp_error($filed)) {
            self::release($candidateId, 'The request could not be filed; sent back.');
        }
        return $filed;
    }

    /**
     * The reviewer's Approve. Runs as the signed-in reviewer, not the requester: confirms it is still exactly what was requested, then asks
     * Extended to approve that fingerprint and apply it, with our governance service answering "approved" for exactly this reviewer,
     * revision draft and fingerprint and nothing else. Extended's own checks (the live page unchanged, its locks, its recovery) still run.
     *
     * @param array<string,mixed> $row the review row, already claimed (status approving, decided_by = reviewer)
     * @return array<string,mixed>|\WP_Error
     */
    public static function publish(array $row, int $reviewer, string $note)
    {
        $off = self::refusal();
        if ($off) {
            return $off;
        }
        if (!function_exists('wp_check_post_lock') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/post.php'; // Extended's apply checks the editing lock with this; it is not loaded outside wp-admin
        }
        $record = @unserialize((string) $row['record'], ['allowed_classes' => false]);
        $candidateId = is_array($record) ? (int) ($record['candidate'] ?? 0) : 0;
        $original = is_array($record) ? (int) ($record['original'] ?? 0) : 0;
        $fingerprint = is_array($record) ? (string) ($record['fingerprint'] ?? '') : '';
        if ($candidateId < 1 || $original < 1 || $fingerprint === '' || get_current_user_id() !== $reviewer || !McpReview::claimedBy((string) $row['id'], $reviewer)) {
            return new \WP_Error('taipb_mcp_review_gone', 'The request is no longer available.', ['status' => 410]);
        }
        $page = get_post($original);
        $type = $page ? get_post_type_object($page->post_type) : null;
        if (!$page || !self::supportsType($page->post_type) || !$type || !self::isCandidate($candidateId) || (int) call_user_func([self::CANDIDATES, 'original_id'], $candidateId) !== $original) {
            return new \WP_Error('taipb_mcp_page_missing', 'The page or its revision draft no longer exists.', ['status' => 410]);
        }
        if ($page->post_status !== 'publish' || !user_can($reviewer, 'edit_post', $original) || !user_can($reviewer, 'edit_post', $candidateId) || !user_can($reviewer, (string) $type->cap->publish_posts)) {
            return new \WP_Error('taipb_mcp_forbidden', 'You cannot publish this page, or it is no longer published.', ['status' => 403]);
        }
        $now = call_user_func([self::SERVICE, 'compare'], $candidateId);
        if (is_wp_error($now)) {
            return self::passOn($now);
        }
        if (!hash_equals($fingerprint, (string) ($now['fingerprint'] ?? ''))) {
            self::release($candidateId, 'Changed after it was requested; it must be requested again.');
            return new \WP_Error('taipb_mcp_revision_changed', 'The revision draft changed after it was requested, so nothing was published. It has been sent back; ask for the request to be filed again so the new version is reviewed.', ['status' => 409]);
        }
        if (McpPublish::saveWouldFilter(get_post($candidateId) ?: $page, $reviewer)) { // same guard as the other approval paths: a reviewer without unfiltered_html could have the live page's HTML stripped by the copy
            return new \WP_Error('taipb_mcp_content_filtered', 'Publishing this revision as you would change its text or HTML (you do not have the unfiltered_html right), so nothing was published. The request stays waiting for a person who has that right.', ['status' => 403]);
        }
        $approved = call_user_func([self::SERVICE, 'approve'], $candidateId, $note, $fingerprint);
        if (is_wp_error($approved)) {
            self::release($candidateId, 'Not approved (' . $approved->get_error_code() . '); sent back.'); // never left stuck "in review" with no open request
            return self::passOn($approved);
        }
        $applied = McpRevisionGovernance::granting($original, $candidateId, $fingerprint, $reviewer, static fn() => call_user_func([self::SERVICE, 'apply'], $candidateId));
        if (is_wp_error($applied)) {
            $state = (string) call_user_func([self::CANDIDATES, 'state'], $candidateId);
            if (in_array($state, ['in_review', 'approved'], true)) {
                self::release($candidateId, 'Publishing did not complete (' . $applied->get_error_code() . '); sent back.'); // nothing was applied: make it editable again. An interrupted apply is left for Extended's Recover.
            }
            return self::passOn($applied);
        }
        return ['published' => true, 'page_id' => $original, 'revision_id' => $candidateId, 'live_url' => (string) get_permalink($original),
            'state' => (string) call_user_func([self::CANDIDATES, 'state'], $candidateId),
            'message' => 'The revision draft is now the live page. Timberland Extended keeps the evidence and can recover the previous version.'];
    }

    /** Put a revision draft back where it can be edited, with a reason. Best effort: a person without the right to review leaves it as it is. */
    public static function release(int $candidateId, string $reason): void
    {
        if (!self::isCandidate($candidateId) || !class_exists(self::SERVICE) || !is_callable([self::SERVICE, 'request_changes'])) {
            return;
        }
        $state = (string) call_user_func([self::CANDIDATES, 'state'], $candidateId);
        if (in_array($state, ['in_review', 'approved'], true)) {
            call_user_func([self::SERVICE, 'request_changes'], $candidateId, $reason);
        }
    }

    /** Send a copy back only if it is still waiting for review (an unexpected failure before anything was approved). */
    public static function releaseIfInReview(int $candidateId, string $reason): void
    {
        if (self::isCandidate($candidateId) && class_exists(self::SERVICE) && is_callable([self::SERVICE, 'request_changes']) && (string) call_user_func([self::CANDIDATES, 'state'], $candidateId) === 'in_review') {
            call_user_func([self::SERVICE, 'request_changes'], $candidateId, $reason);
        }
    }

    /** A signed preview address for a request's revision draft, for a person who may open it. Empty otherwise. */
    public static function previewFor(int $candidateId): string
    {
        return self::isCandidate($candidateId) && class_exists(self::SERVICE) ? (string) call_user_func([self::SERVICE, 'preview_url'], $candidateId) : '';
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
