<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * A review step for changes made over MCP (Phase 6a). With review required, a client's apply does not write: it files a request holding the prepared
 * change exactly as the client was shown it. A person who could make that change themselves approves or declines it on a signed-in WordPress screen.
 * Only an approval runs the write, through the same DraftService / PatternWriter paths and checks as a direct apply, as the person who asked.
 * No MCP tool approves anything: this class is called by the admin screen, never by a connection.
 */
final class McpReview
{
    public const OPTION = 'taipb_mcp_review';
    public const DAYS_OPTION = 'taipb_mcp_review_days';
    public const DEFAULT_DAYS = 30;
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 90;
    public const MAX_OPEN = 20;
    public const MAX_RECORD = 600000;
    public const NOTE_MAX = 500;
    public const KEEP_DAYS = 180;
    /** What listing needs: never the stored change (up to hundreds of KB a row). A fixed list, not input. */
    private const LIST_COLUMNS = 'id, requester_id, kind, op, target_id, prepared_id, status, impact_digest, detail, result, note, decided_by, decided_at, created_at, expires_at';
    /** Failures a later approval attempt may fix: the request stays open as 'uncertain' (it cannot be withdrawn or expire while the outcome is unknown). */
    private const RETRY = ['taipb_apply_uncertain', 'taipb_rate_limited', 'taipb_mcp_locked', 'taipb_mcp_content_filtered'];
    /** Nothing was written, so the request goes back to waiting; every other retryable failure may have written, so it becomes 'uncertain'. */
    private const NOTHING_WRITTEN = ['taipb_rate_limited', 'taipb_mcp_locked', 'taipb_mcp_content_filtered'];

    // ------------------------------------------------------------------ settings

    public static function configured(): bool
    {
        if (defined('TAIPB_MCP_REVIEW')) {
            return true === constant('TAIPB_MCP_REVIEW');
        }
        return '1' === get_option(self::OPTION, '0');
    }

    public static function controlledByConstant(): bool
    {
        return defined('TAIPB_MCP_REVIEW');
    }

    /** MCP itself must be on; the review switch never turns MCP on. */
    public static function required(): bool
    {
        return McpRuntime::enabled() && self::configured();
    }

    public static function setRequired(bool $on, int $actor): bool
    {
        if (self::controlledByConstant()) {
            return false;
        }
        if ($on === self::configured()) {
            return true;
        }
        update_option(self::OPTION, $on ? '1' : '0', false);
        McpAccess::audit($on ? 'review_on' : 'review_off', 0, $actor, '');
        return true;
    }

    public static function days(): int
    {
        $days = defined('TAIPB_MCP_REVIEW_DAYS') ? (int) constant('TAIPB_MCP_REVIEW_DAYS') : (int) get_option(self::DAYS_OPTION, self::DEFAULT_DAYS);
        return max(self::MIN_DAYS, min(self::MAX_DAYS, $days > 0 ? $days : self::DEFAULT_DAYS));
    }

    public static function setDays(int $days, int $actor): bool
    {
        if (defined('TAIPB_MCP_REVIEW_DAYS') || $days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            return false;
        }
        if ($days !== self::days()) {
            update_option(self::DAYS_OPTION, (string) $days, false);
            McpAccess::audit('review_days', 0, $actor, $days . ' day(s)');
        }
        return true;
    }

    // ------------------------------------------------------------------ the requester's side

    /**
     * File what the client prepared, instead of applying it. Safe to repeat: the same prepared id gives the same request.
     *
     * @return array<string,mixed>|\WP_Error the request as the requester sees it
     */
    public static function submit(string $kind, string $preparedId, string $token, string $impactDigest = ''): array|\WP_Error
    {
        global $wpdb;
        $allowed = McpGate::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        if (!self::required()) {
            return new \WP_Error('taipb_mcp_review_off', 'Review is not required on this site.', ['status' => 409]);
        }
        if ($kind === 'pattern' && !McpRuntime::patternWritesEnabled()) {
            return new \WP_Error('taipb_mcp_pattern_writes_off', 'Pattern writes over MCP are switched off on this site.', ['status' => 403]);
        }
        if (!in_array($kind, ['draft', 'pattern'], true) || !ConversationStore::ready() || !McpRuntime::tablesExist()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The review queue is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        $uid = get_current_user_id();
        $preparedId = strtolower($preparedId);
        if (!wp_is_uuid($preparedId, 4)) {
            return new \WP_Error('taipb_mcp_input', 'prepared_id is not valid.', ['status' => 400]);
        }
        self::expireDue();
        $existing = self::row($uid, $preparedId);
        if ($existing !== null) {
            return $existing['kind'] === $kind ? self::view($existing, $uid) : new \WP_Error('taipb_mcp_prepared_missing', 'That prepared change is not a ' . $kind . ' change.', ['status' => 404]);
        }
        $record = McpPrepared::get($uid, $preparedId);
        $isPattern = is_array($record) && ($record['family'] ?? '') === 'pattern';
        if ($record === null || $isPattern !== ($kind === 'pattern') || !isset($record['summary'], $record['operation'])) { // a change prepared before review existed has nothing to show a reviewer
            return new \WP_Error('taipb_mcp_prepared_missing', 'That prepared change has expired or does not exist. Prepare it again.', ['status' => 404]);
        }
        $valid = $kind === 'pattern' ? PatternWriter::tokenValid($token, $preparedId, (string) $record['digest']) : McpDrafts::tokenValid($record, $preparedId, $token);
        if (!$valid) {
            return new \WP_Error('taipb_mcp_token', 'The review token does not match this prepared change.', ['status' => 403]);
        }
        $ack = (string) ($record['impact_digest'] ?? '');
        if ($kind === 'pattern' && $ack !== '' && !hash_equals($ack, $impactDigest)) {
            return new \WP_Error('taipb_mcp_impact_ack', 'This changes a shared pattern. Send the impact_digest from prepare to confirm you have read where it is used.', ['status' => 400]);
        }
        $open = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE requester_id = %d AND status IN ('pending','approving','uncertain')", McpRuntime::reviewTable(), $uid));
        if ($open >= self::MAX_OPEN) {
            return new \WP_Error('taipb_mcp_too_many', 'You have ' . self::MAX_OPEN . ' requests waiting for review. Wait for a decision or withdraw some.', ['status' => 429]);
        }
        $serialized = serialize($record);
        if (strlen($serialized) > self::MAX_RECORD) {
            return new \WP_Error('taipb_mcp_too_large', 'That change is too large to put in the review queue.', ['status' => 413]);
        }
        $detail = ['title' => (string) ($record['title'] ?? ''), 'summary' => (string) ($record['summary'] ?? ''), 'diff' => (array) ($record['diff'] ?? []), 'diff_truncated' => (bool) ($record['diff_truncated'] ?? false),
            'warnings' => (array) ($record['warnings'] ?? []), 'blocks' => (array) ($record['blocks'] ?? []), 'impact' => $record['impact'] ?? null];
        $now = time();
        $id = strtolower(wp_generate_uuid4());
        $target = $kind === 'pattern' ? (int) $record['pattern_id'] : (int) $record['target'];
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (id, requester_id, kind, op, target_id, prepared_id, status, impact_digest, detail, record, result, created_at, expires_at) VALUES (%s, %d, %s, %s, %d, %s, 'pending', %s, %s, %s, '', %d, %d)",
            McpRuntime::reviewTable(), $id, $uid, $kind, (string) ($record['operation'] ?? ($kind === 'pattern' ? (string) $record['kind'] : 'draft')), $target, $preparedId, $ack, (string) wp_json_encode($detail), $serialized, $now, $now + self::days() * DAY_IN_SECONDS
        ));
        if (!$inserted) {
            $raced = self::row($uid, $preparedId);
            return $raced !== null ? self::view($raced, $uid) : new \WP_Error('taipb_mcp_failed', 'The request could not be filed.', ['status' => 500]);
        }
        McpPrepared::forget($uid, $preparedId); // the queue holds it now; the short-lived copy would only expire
        McpAccess::audit('review_requested', $target, $uid, $kind . ' request ' . substr($id, 0, 8));
        return self::view(self::byId($id) ?? [], $uid);
    }

    /** The requester takes a request back. */
    public static function withdraw(string $id, int $uid): array|\WP_Error
    {
        $row = self::byId($id);
        if ($row === null || (int) $row['requester_id'] !== $uid) {
            return self::missing();
        }
        if (!self::move($id, 'pending', 'withdrawn', ['record' => '', 'result' => ''])) {
            return self::notOpen(self::byId($id) ?? $row);
        }
        if ($row['kind'] === 'revision') {
            McpRevisions::release((int) $row['impact_digest'], 'The request was withdrawn.');
        }
        McpAccess::audit('review_withdrawn', (int) $row['target_id'], $uid, 'request ' . substr($id, 0, 8));
        return self::view(self::byId($id) ?? $row, $uid);
    }

    // ------------------------------------------------------------------ reading

    /** @return array<string,mixed>|\WP_Error */
    public static function get(string $id, int $viewer): array|\WP_Error
    {
        self::expireDue();
        $row = self::byId($id);
        return $row !== null && self::mayView($viewer, $row) ? self::view($row, $viewer) : self::missing();
    }

    /**
     * The viewer's own requests, and other people's if the viewer holds the edit-others right and could make the change.
     *
     * @return list<array<string,mixed>>
     */
    public static function listFor(int $viewer, int $limit = 50, bool $expire = true, bool $openOnly = false): array
    {
        global $wpdb;
        if ($expire) {
            self::expireDue();
        }
        // Open requests first (never crowded out by newer closed ones), then the most recent closed ones.
        // Without the expiry sweep (the menu path writes nothing), requests past their time are left out rather than counted.
        $live = $expire ? '' : $wpdb->prepare(" AND (status <> 'pending' OR expires_at >= %d)", time());
        $cols = self::LIST_COLUMNS;
        $open = (array) $wpdb->get_results($wpdb->prepare("SELECT {$cols} FROM %i WHERE status IN ('pending','approving','uncertain'){$live} ORDER BY created_at DESC LIMIT 500", McpRuntime::reviewTable()), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column list and a prepared clause
        $own = (array) $wpdb->get_results($wpdb->prepare("SELECT {$cols} FROM %i WHERE requester_id = %d AND status IN ('pending','approving','uncertain'){$live} ORDER BY created_at DESC LIMIT 100", McpRuntime::reviewTable(), $viewer), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column list and a prepared clause
        $closed = $openOnly ? [] : (array) $wpdb->get_results($wpdb->prepare("SELECT {$cols} FROM %i WHERE status NOT IN ('pending','approving','uncertain') ORDER BY created_at DESC LIMIT 200", McpRuntime::reviewTable()), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column list
        $rows = array_values(array_column(array_merge($own, $open, $closed), null, 'id'));
        $out = [];
        foreach ($rows as $row) {
            if (self::mayView($viewer, $row)) {
                $out[] = self::view($row, $viewer);
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** One cheap query: is anything open at all? (Lets the menu badge skip the per-row checks on most page loads.) */
    public static function hasOpen(): bool
    {
        global $wpdb;
        return McpRuntime::tablesExist() && (int) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE status IN ('pending','uncertain') AND (status <> 'pending' OR expires_at >= %d) LIMIT 1", McpRuntime::reviewTable(), time())) === 1;
    }

    /** Open requests the viewer could approve (for a badge). */
    public static function pendingFor(int $viewer): int
    {
        return count(array_filter(self::listFor($viewer, 200, false, true), static fn(array $r): bool => $r['can_decide'] === true)); // no writes: this runs for the menu on page loads
    }

    /**
     * May this person approve this request? Only if they could make the change themselves under WordPress's own rules, now.
     *
     * @param array<string,mixed> $row
     */
    public static function canDecide(int $viewer, array $row): bool
    {
        $user = $viewer > 0 ? get_userdata($viewer) : false;
        if (!$user) {
            return false;
        }
        if (!McpRevisions::mayUseSurface($viewer)) { // the review screen needs this, so a reviewer without it could never act on the request
            return false;
        }
        if ($row['kind'] !== 'revision' && !user_can($user, 'edit_pages')) { // page drafts and saved patterns stay with people who edit pages; the wider surface is for post revisions only
            return false;
        }
        // WordPress's own split: everyone may decide their own request; deciding someone else's needs the "edit others" right (editors, administrators).
        if ((int) $row['requester_id'] !== $viewer) {
            $kindType = in_array($row['kind'], ['revision', 'publish', 'template'], true) ? (string) get_post_type((int) $row['target_id']) : ($row['kind'] === 'draft' ? 'page' : 'wp_block');
            $type = get_post_type_object($kindType !== '' ? $kindType : 'page');
            if (!$type || !user_can($user, (string) $type->cap->edit_others_posts)) {
                return false;
            }
        }
        $target = (int) $row['target_id'];
        if ($row['kind'] === 'revision') { // making a LIVE page change: only someone who could publish that page themselves, own request or not
            $page = get_post($target);
            $type = $page ? get_post_type_object($page->post_type) : null;
            return $page && McpRevisions::supportsType($page->post_type) && $type && user_can($user, 'edit_post', $target) && user_can($user, (string) $type->cap->publish_posts);
        }
        if ($row['kind'] === 'publish') { // making a draft live: only someone who could publish that page themselves
            $page = get_post($target);
            $type = $page ? get_post_type_object($page->post_type) : null;
            return $page && McpPublish::supportsType($page->post_type) && $type && user_can($user, 'edit_post', $target) && user_can($user, (string) $type->cap->publish_posts);
        }
        if ($row['kind'] === 'template') { // changing how an existing page is laid out: only someone who could edit that page themselves
            $page = get_post($target);
            return $page && $page->post_type === 'page' && user_can($user, 'edit_post', $target);
        }
        if ($row['kind'] === 'draft') {
            $create = (string) get_post_type_object('page')->cap->create_posts;
            if ($target > 0) { // an update is decided by the target, whatever the stored operation says
                $page = get_post($target);
                return (bool) $page && $page->post_type === 'page' && user_can($user, 'edit_post', $target);
            }
            return user_can($user, $create);
        }
        $create = (string) get_post_type_object('wp_block')->cap->create_posts;
        if (in_array($row['op'], ['create', 'duplicate'], true)) {
            return user_can($user, $create);
        }
        $post = get_post($target);
        if (!$post || $post->post_type !== 'wp_block' || !user_can($user, 'edit_post', $target)) {
            return false;
        }
        return $row['op'] !== 'available' || user_can($user, $create);
    }

    // ------------------------------------------------------------------ the reviewer's side

    /**
     * Approve or decline. Approving runs the write, as the requester, through the usual apply paths.
     *
     * @return array<string,mixed>|\WP_Error the request after the decision
     */
    public static function decide(string $id, bool $approve, string $note, int $reviewer): array|\WP_Error
    {
        self::expireDue();
        $row = self::byId($id);
        if ($row === null || !self::mayView($reviewer, $row) || !self::canDecide($reviewer, $row)) {
            return self::missing(); // a request the person could not decide looks the same as one that does not exist
        }
        $note = mb_substr(trim(wp_strip_all_tags($note)), 0, self::NOTE_MAX);
        if (!$approve) {
            if (!self::move($id, 'pending', 'declined', ['record' => '', 'result' => '', 'note' => $note, 'decided_by' => $reviewer, 'decided_at' => time()])) {
                return self::notOpen(self::byId($id) ?? $row);
            }
            if ($row['kind'] === 'revision') {
                McpRevisions::release((int) $row['impact_digest'], $note !== '' ? $note : 'Declined without a note.');
            }
            McpAccess::audit('review_declined', (int) $row['target_id'], $reviewer, 'request ' . substr($id, 0, 8));
            return self::view(self::byId($id) ?? $row, $reviewer);
        }
        $claim = ['decided_by' => $reviewer, 'decided_at' => time()];
        if (!self::move($id, 'pending', 'approving', $claim) && !self::move($id, 'uncertain', 'approving', $claim)) { // only one approval can claim it
            return self::notOpen(self::byId($id) ?? $row);
        }
        try {
            $outcome = $row['kind'] === 'revision' ? McpRevisions::publish($row, $reviewer, $note) : ($row['kind'] === 'publish' ? McpPublish::publish($row, $reviewer) : ($row['kind'] === 'template' ? McpTemplate::apply($row, $reviewer) : self::execute($row)));
        } catch (\Throwable $e) {
            if ($row['kind'] === 'revision') {
                McpRevisions::releaseIfInReview((int) $row['impact_digest'], 'The approval failed unexpectedly; sent back.'); // only a copy still waiting for review; never one that was approved or is being applied
            }
            $outcome = new \WP_Error('taipb_mcp_failed', 'The change could not be applied, and the outcome is unknown. Check the page or pattern before asking again.', ['status' => 500]);
        }
        $failed = is_wp_error($outcome);
        $code = $failed ? $outcome->get_error_code() : '';
        $retry = $failed && in_array($code, self::RETRY, true);
        $fields = ['result' => (string) wp_json_encode($failed ? ['error' => $code, 'message' => $outcome->get_error_message()] : $outcome)];
        if (!$retry) {
            $fields += ['record' => '', 'note' => $note, 'decided_by' => $reviewer, 'decided_at' => time()];
        }
        $final = $retry ? (in_array($code, self::NOTHING_WRITTEN, true) ? 'pending' : 'uncertain') : ($failed ? 'failed' : 'approved');
        if (!self::move($id, 'approving', $final, $fields) && (!in_array($final, ['approved', 'failed'], true) || !self::move($id, 'failed', $final, $fields))) {
            McpAccess::audit('review_outcome_lost', (int) $row['target_id'], $reviewer, 'request ' . substr($id, 0, 8));
        }
        McpAccess::audit($failed ? 'review_failed' : 'review_approved', (int) $row['target_id'], $reviewer, 'request ' . substr($id, 0, 8) . ($failed ? ' ' . $code : ''));
        return self::view(self::byId($id) ?? $row, $reviewer);
    }

    /** @param array<string,mixed> $row @return array<string,mixed>|\WP_Error */
    private static function execute(array $row): array|\WP_Error
    {
        $requester = (int) $row['requester_id'];
        $record = @unserialize((string) $row['record'], ['allowed_classes' => false]);
        if (!is_array($record) || !get_userdata($requester)) {
            return new \WP_Error('taipb_mcp_review_gone', 'The prepared change or the person who asked is no longer available.', ['status' => 410]);
        }
        $preparedId = (string) $row['prepared_id'];
        $previous = get_current_user_id();
        wp_set_current_user($requester);
        try {
            return McpGate::whileReviewing($requester, static function () use ($row, $record, $requester, $preparedId): array|\WP_Error {
                $gate = McpGate::authorize();
                if (is_wp_error($gate)) {
                    return $gate;
                }
                if ($row['kind'] === 'pattern') {
                    if (!McpRuntime::patternWritesEnabled()) {
                        return new \WP_Error('taipb_mcp_pattern_writes_off', 'Pattern writes over MCP are switched off on this site.', ['status' => 403]);
                    }
                    McpPrepared::put($requester, $preparedId, $record);
                    return PatternWriter::apply($preparedId, PatternWriter::tokenFor($preparedId, (string) $record['digest']), (string) $row['impact_digest']);
                }
                $token = McpDrafts::tokenFor($record, $preparedId);
                if (is_wp_error($token)) {
                    return $token;
                }
                McpPrepared::put($requester, $preparedId, $record);
                return McpDrafts::apply($preparedId, $token);
            });
        } finally {
            wp_set_current_user($previous);
            McpPrepared::forget($requester, $preparedId);
        }
    }

    // ------------------------------------------------------------------ housekeeping

    /** Marks open requests past their time as expired and drops the stored change. Never applies anything. */
    public static function expireDue(): void
    {
        global $wpdb;
        if (!McpRuntime::tablesExist()) {
            return;
        }
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'expired', record = '', result = '' WHERE status = 'pending' AND expires_at < %d", McpRuntime::reviewTable(), time()));
        // Closed requests are kept for a while for the history, then removed (the audit log keeps ids only).
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE status NOT IN ('pending','approving','uncertain') AND created_at < %d LIMIT 500", McpRuntime::reviewTable(), time() - self::KEEP_DAYS * DAY_IN_SECONDS));
        // An approval that never finished (the request died mid-way) is closed as unknown rather than left claimed for ever; the person should look at the target before asking again.
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'failed', record = '', result = %s WHERE status = 'approving' AND decided_at < %d", McpRuntime::reviewTable(),
            (string) wp_json_encode(['error' => 'taipb_review_interrupted', 'message' => 'The approval did not finish, so the outcome is unknown. Check the page or pattern before asking again.']), time() - 600));
    }

    // ------------------------------------------------------------------ internals

    /** @return array<string,mixed>|null */
    private static function byId(string $id): ?array
    {
        global $wpdb;
        $id = strtolower($id);
        if (!wp_is_uuid($id, 4)) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %s', McpRuntime::reviewTable(), $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private static function row(int $uid, string $preparedId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE requester_id = %d AND prepared_id = %s', McpRuntime::reviewTable(), $uid, $preparedId), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * Change status only if it still has the expected one (one winner when two people act at once).
     *
     * @param array<string,scalar> $more
     */
    private static function move(string $id, string $from, string $to, array $more): bool
    {
        global $wpdb;
        $sets = ['status = %s'];
        $args = [$to];
        foreach ($more as $column => $value) {
            if (!in_array($column, ['record', 'result', 'note', 'decided_by', 'decided_at'], true)) {
                continue;
            }
            $sets[] = $column . (is_int($value) ? ' = %d' : ' = %s');
            $args[] = $value;
        }
        $sql = 'UPDATE %i SET ' . implode(', ', $sets) . ' WHERE id = %s AND status = %s';
        return 1 === (int) $wpdb->query($wpdb->prepare($sql, McpRuntime::reviewTable(), ...[...$args, $id, $from])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- column names are fixed above, values are placeholders
    }

    /** @param array<string,mixed> $row */
    private static function mayView(int $viewer, array $row): bool
    {
        return $viewer > 0 && ((int) $row['requester_id'] === $viewer || self::canDecide($viewer, $row));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function view(array $row, int $viewer): array
    {
        $detail = json_decode((string) ($row['detail'] ?? ''), true);
        $detail = is_array($detail) ? $detail : [];
        $result = json_decode((string) ($row['result'] ?? ''), true);
        $requester = get_userdata((int) ($row['requester_id'] ?? 0));
        return [
            'note' => McpRestController::DATA_NOTE,
            'request_id' => (string) ($row['id'] ?? ''), 'status' => (string) ($row['status'] ?? ''), 'kind' => (string) ($row['kind'] ?? ''), 'operation' => (string) ($row['op'] ?? ''),
            'target_id' => (int) ($row['target_id'] ?? 0), 'requester_id' => (int) ($row['requester_id'] ?? 0), 'requester' => $requester ? (string) $requester->display_name : '',
            'title' => (string) ($detail['title'] ?? ''), 'summary' => (string) ($detail['summary'] ?? ''), 'diff' => (array) ($detail['diff'] ?? []), 'diff_truncated' => (bool) ($detail['diff_truncated'] ?? false),
            'warnings' => (array) ($detail['warnings'] ?? []), 'impact' => $detail['impact'] ?? null,
            'created_at' => (int) ($row['created_at'] ?? 0), 'expires_at' => (int) ($row['expires_at'] ?? 0), 'decided_by' => (int) ($row['decided_by'] ?? 0), 'decided_at' => (int) ($row['decided_at'] ?? 0),
            'reviewer_note' => (string) ($row['note'] ?? ''), 'result' => is_array($result) ? $result : null,
            'can_decide' => in_array($row['status'] ?? '', ['pending', 'uncertain'], true) && $row !== [] && self::canDecide($viewer, $row),
        ] + (($row['kind'] ?? '') === 'revision' ? ['preview_url' => in_array($row['status'] ?? '', ['pending', 'uncertain'], true) ? self::previewOf($row) : '', 'live_url' => in_array($row['status'] ?? '', ['pending', 'uncertain'], true) && get_post_status((int) ($row['target_id'] ?? 0)) === 'publish' ? (string) get_permalink((int) $row['target_id']) : ''] : (($row['kind'] ?? '') === 'template' ? ['final_url' => (string) ($detail['url'] ?? ''), 'template' => (string) ($detail['template'] ?? ''), 'template_name' => (string) ($detail['template_name'] ?? ''), 'template_before' => (string) ($detail['template_before'] ?? ''), 'template_before_name' => (string) ($detail['template_before_name'] ?? ''), 'page_status' => (string) ($detail['page_status'] ?? '')] : (($row['kind'] ?? '') === 'publish' ? ['preview_url' => in_array($row['status'] ?? '', ['pending', 'uncertain'], true) ? (string) get_preview_post_link((int) ($row['target_id'] ?? 0)) : '', 'final_url' => (string) ($detail['url'] ?? '')] + (isset($detail['publish_at']) ? ['publish_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $detail['publish_at']), 'publish_at_text' => McpPublish::describeWhen((int) $detail['publish_at']), 'schedule_passed' => McpPublish::tooCloseToApprove((int) $detail['publish_at'])] : []) : [])));
    }

    /** @param array<string,mixed> $row */
    private static function previewOf(array $row): string
    {
        return McpRevisions::previewFor((int) ($row['impact_digest'] ?? 0)); // for this kind impact_digest holds the revision draft's id
    }

    // ------------------------------------------------------------------ requests to make a revision draft live

    /**
     * The open request (waiting, being approved, or uncertain) for one revision draft, if any.
     *
     * @return array<string,mixed>|null
     */
    public static function openRevisionRequest(int $candidateId): ?array
    {
        global $wpdb;
        if ($candidateId < 1 || !McpRuntime::tablesExist()) {
            return null;
        }
        // For this kind the otherwise unused impact_digest column holds the revision draft's id, so a request can be found even after it is closed.
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, status FROM %i WHERE kind = 'revision' AND impact_digest = %s AND status IN ('pending','approving','uncertain') ORDER BY created_at DESC LIMIT 1", McpRuntime::reviewTable(), (string) $candidateId), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null The latest request of any state for this revision draft (kind revision only). */
    public static function lastRevisionRequest(int $candidateId): ?array
    {
        global $wpdb;
        if ($candidateId < 1 || !McpRuntime::tablesExist()) {
            return null;
        }
        // The latest is the one with the highest Extended ledger id (kept in detail when it was filed); created_at alone can tie within a second.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, status, detail, created_at FROM %i WHERE kind = 'revision' AND impact_digest = %s ORDER BY created_at DESC LIMIT 20", McpRuntime::reviewTable(), (string) $candidateId), ARRAY_A);
        $best = null;
        $bestKey = [-1, -1];
        foreach ((array) $rows as $row) {
            $mine = json_decode((string) $row['detail'], true);
            $key = [(int) $row['created_at'], is_array($mine) ? (int) ($mine['submitted_ledger_id'] ?? 0) : 0];
            if ($key > $bestKey) {
                $best = $row;
                $bestKey = $key;
            }
        }
        return $best;
    }

    /**
     * The open request to publish this draft, with the fingerprint it was filed with.
     *
     * @return array<string,mixed>|null
     */
    public static function openPublishRequest(int $postId): ?array
    {
        return self::openRequest('publish', $postId);
    }

    /**
     * The open request of one kind (publish or template) for a page, with the fingerprint it was filed with.
     *
     * @return array<string,mixed>|null
     */
    public static function openRequest(string $kind, int $postId): ?array
    {
        global $wpdb;
        if (!in_array($kind, ['publish', 'template'], true)) {
            return null;
        }
        if ($postId < 1 || !McpRuntime::tablesExist()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, status, requester_id, record FROM %i WHERE kind = %s AND target_id = %d AND status IN ('pending','approving','uncertain') ORDER BY created_at DESC LIMIT 1", McpRuntime::reviewTable(), $kind, $postId), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        $rec = @unserialize((string) $row['record'], ['allowed_classes' => false]);
        $row['fingerprint'] = is_array($rec) ? (string) ($rec['fingerprint'] ?? '') : '';
        return $row;
    }

    /**
     * File a request to publish a draft. Review is required for this kind whatever the general review switch says.
     *
     * @param array<string,mixed> $detail
     * @return array<string,mixed>|\WP_Error
     */
    public static function filePublish(int $uid, int $postId, string $fingerprint, array $detail, ?int $publishAt = null): array|\WP_Error
    {
        global $wpdb;
        if (!ConversationStore::ready() || !McpRuntime::tablesExist()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The review queue is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        $now = time();
        $id = strtolower(wp_generate_uuid4());
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (id, requester_id, kind, op, target_id, prepared_id, status, impact_digest, detail, record, result, created_at, expires_at) VALUES (%s, %d, 'publish', 'publish', %d, %s, 'pending', '', %s, %s, '', %d, %d)",
            McpRuntime::reviewTable(), $id, $uid, $postId, strtolower(wp_generate_uuid4()), (string) wp_json_encode($detail), serialize(['post' => $postId, 'fingerprint' => $fingerprint, 'requested_by' => $uid] + ($publishAt !== null ? ['publish_at' => $publishAt] : [])), $now, $now + self::days() * DAY_IN_SECONDS
        ));
        if (!$inserted) {
            return new \WP_Error('taipb_mcp_failed', 'The request could not be filed.', ['status' => 500]);
        }
        McpAccess::audit('review_requested', $postId, $uid, ($publishAt !== null ? 'schedule request ' : 'publish request ') . substr($id, 0, 8) . ($publishAt !== null ? ' for ' . gmdate('c', $publishAt) : ''));
        return self::view(self::byId($id) ?? [], $uid);
    }

    /**
     * File a request to change a page's template. Review is required for this kind whatever the general review switch says.
     *
     * @param array<string,mixed> $detail
     * @return array<string,mixed>|\WP_Error
     */
    public static function fileTemplate(int $uid, int $postId, string $fingerprint, array $detail, string $template): array|\WP_Error
    {
        global $wpdb;
        if (!ConversationStore::ready() || !McpRuntime::tablesExist()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The review queue is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        $now = time();
        $id = strtolower(wp_generate_uuid4());
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (id, requester_id, kind, op, target_id, prepared_id, status, impact_digest, detail, record, result, created_at, expires_at) VALUES (%s, %d, 'template', 'template', %d, %s, 'pending', '', %s, %s, '', %d, %d)",
            McpRuntime::reviewTable(), $id, $uid, $postId, strtolower(wp_generate_uuid4()), (string) wp_json_encode($detail), serialize(['post' => $postId, 'fingerprint' => $fingerprint, 'requested_by' => $uid, 'template' => $template]), $now, $now + self::days() * DAY_IN_SECONDS
        ));
        if (!$inserted) {
            return new \WP_Error('taipb_mcp_failed', 'The request could not be filed.', ['status' => 500]);
        }
        McpAccess::audit('review_requested', $postId, $uid, 'template request ' . substr($id, 0, 8));
        return self::view(self::byId($id) ?? [], $uid);
    }

    /** Is this request claimed for approval by exactly this person, right now? Read fresh from the table. */
    public static function claimedBy(string $id, int $reviewer): bool
    {
        $row = self::byId($id);
        return $row !== null && $row['status'] === 'approving' && (int) $row['decided_by'] === $reviewer && $reviewer > 0;
    }

    /** Could a request be filed now? Checked BEFORE anything is submitted to Extended, so a refusal leaves nothing to undo. */
    public static function mayFileRevision(int $uid): ?\WP_Error
    {
        global $wpdb;
        if (!ConversationStore::ready() || !McpRuntime::tablesExist()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The review queue is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        self::expireDue();
        $open = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE requester_id = %d AND status IN ('pending','approving','uncertain')", McpRuntime::reviewTable(), $uid));
        return $open >= self::MAX_OPEN ? new \WP_Error('taipb_mcp_too_many', 'You have ' . self::MAX_OPEN . ' requests waiting for review. Wait for a decision or withdraw some.', ['status' => 429]) : null;
    }

    /**
     * File a request to make a revision draft live. Review is required for this kind whatever the general review switch says.
     *
     * @param array<string,mixed> $detail
     * @return array<string,mixed>|\WP_Error
     */
    public static function fileRevision(int $uid, int $original, int $candidate, string $fingerprint, array $detail, int $submittedLedgerId = 0): array|\WP_Error
    {
        global $wpdb;
        if (!ConversationStore::ready() || !McpRuntime::tablesExist()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The review queue is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        self::expireDue();
        $open = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE requester_id = %d AND status IN ('pending','approving','uncertain')", McpRuntime::reviewTable(), $uid));
        if ($open >= self::MAX_OPEN) {
            return new \WP_Error('taipb_mcp_too_many', 'You have ' . self::MAX_OPEN . ' requests waiting for review. Wait for a decision or withdraw some.', ['status' => 429]);
        }
        $now = time();
        $id = strtolower(wp_generate_uuid4());
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (id, requester_id, kind, op, target_id, prepared_id, status, impact_digest, detail, record, result, created_at, expires_at) VALUES (%s, %d, 'revision', 'publish', %d, %s, 'pending', %s, %s, %s, %s, %d, %d)",
            McpRuntime::reviewTable(), $id, $uid, $original, strtolower(wp_generate_uuid4()), (string) $candidate, (string) wp_json_encode($detail + ['submitted_ledger_id' => $submittedLedgerId]),
            serialize(['candidate' => $candidate, 'original' => $original, 'fingerprint' => $fingerprint, 'requested_by' => $uid]), '', $now, $now + self::days() * DAY_IN_SECONDS
        ));
        if (!$inserted) {
            return new \WP_Error('taipb_mcp_failed', 'The request could not be filed.', ['status' => 500]);
        }
        McpAccess::audit('review_requested', $original, $uid, 'revision request ' . substr($id, 0, 8));
        return self::view(self::byId($id) ?? [], $uid);
    }

    private static function missing(): \WP_Error
    {
        return new \WP_Error('taipb_mcp_review_missing', 'No such review request that you can see.', ['status' => 404]);
    }

    /** @param array<string,mixed> $row */
    private static function notOpen(array $row): \WP_Error
    {
        return new \WP_Error('taipb_mcp_review_closed', 'That request is not waiting for a decision (it is ' . (string) ($row['status'] ?? 'closed') . ').', ['status' => 409, 'request_status' => (string) ($row['status'] ?? '')]);
    }
}
