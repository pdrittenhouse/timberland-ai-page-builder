<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The only way MCP writes: a DRAFT page, through the same reviewed DraftService the conversations use.
 *
 * Two steps. prepare() validates the markup and keeps the exact proposal (title, markup, target and the page fingerprint it was prepared
 * against) for a short time, and answers with a plain-language summary, a structured diff, a digest and a review token. apply() only accepts
 * the id and token back, re-checks the page is unchanged, rebuilds the proposal from what was stored (never from new input) and hands it to
 * DraftService with the prepared id as its request key, so a repeat creates nothing twice. Nothing here publishes, deletes or touches a
 * published page, and nothing calls a model.
 */
final class McpDrafts
{
    public const TTL = 1800;
    public const MAX_PENDING = 10;
    public const MAX_TITLE = 200;
    public const MAX_MARKUP = 120000;
    public const HOURLY_LIMIT = 30;
    private const DIFF_MAX = 200;

    /** Fixed plugin messages that may be shown as they are. */
    private const SHOWN = ['Only ordinary editable page drafts are supported.', 'Close the active editor and retry after its lock expires.', 'Cannot create pages.', 'Draft or site context changed. Review a fresh proposal.'];

    /**
     * @param array{title:string,markup:string,page_id:int,fingerprint:string} $in
     * @return array<string,mixed>|\WP_Error
     */
    public static function prepare(array $in): array|\WP_Error
    {
        $uid = get_current_user_id();
        $target = (int) $in['page_id'];
        $title = trim((string) $in['title']);
        $markup = (string) $in['markup'];
        if (!ConversationStore::ready()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The draft writer is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE || trim($markup) === '' || mb_strlen($markup) > self::MAX_MARKUP) {
            return new \WP_Error('taipb_mcp_input', 'Send a title (up to ' . self::MAX_TITLE . ' characters) and block markup.', ['status' => 400]);
        }
        $before = '';
        $beforeTitle = '';
        if ($target > 0) {
            $page = get_post($target);
            $revision = $page && McpRevisions::isCandidate($target);
            if (!$page || !($page->post_type === 'page' || ($revision && McpRevisions::supportsType($page->post_type))) || !current_user_can('edit_post', $target)) {
                return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
            }
            if ($revision && ($no = McpRevisions::mayEdit($target))) {
                return $no;
            }
            if ($page->post_status !== 'draft') {
                return new \WP_Error('taipb_mcp_not_draft', 'This version only changes pages that are drafts. To change a published page, make a new draft instead.', ['status' => 422]);
            }
            if (!hash_equals(McpRestController::fingerprint($page), (string) $in['fingerprint'])) {
                return new \WP_Error('taipb_mcp_stale', 'The page changed since you read it. Read it again and prepare the change from the new version.', ['status' => 409, 'current_fingerprint' => McpRestController::fingerprint($page)]);
            }
            $before = (string) $page->post_content;
            $beforeTitle = (string) $page->post_title;
        }
        try {
            $context = DraftProposal::context($target, $target > 0 && McpRevisions::isCandidate($target));
            $proposal = DraftProposal::inspect($context, $title, $markup, []);
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('taipb_mcp_input', 'The title is not usable. Use plain text.', ['status' => 422]);
        } catch (\RuntimeException $e) {
            return self::refusal($e);
        }
        $validation = (array) $proposal->inspection['validation'];
        if (empty($validation['valid'])) {
            return new \WP_Error('taipb_mcp_invalid', 'The markup did not pass validation, so nothing was prepared.', ['status' => 422,
                'errors' => array_slice(array_map('strval', (array) ($validation['errors'] ?? [])), 0, 25)]);
        }
        $pending = self::pending($uid);
        if (count($pending) >= self::MAX_PENDING) {
            return new \WP_Error('taipb_mcp_too_many', 'You have ' . self::MAX_PENDING . ' prepared changes waiting. Applying one frees its place; the rest expire after ' . (int) (self::TTL / 60) . ' minutes.', ['status' => 429]);
        }
        $id = strtolower(wp_generate_uuid4());
        $now = time();
        $diff = self::diff($before, $proposal->markup);
        $summary = self::summary($target > 0, $beforeTitle, $proposal->title, $diff);
        $blocks = array_values(array_unique(array_map('strval', (array) $proposal->inspection['blocks'])));
        $warnings = array_slice(array_map('strval', (array) ($validation['warnings'] ?? [])), 0, 25);
        // What a reviewer is shown later is kept with the prepared change, so it is exactly what the client was shown.
        set_transient(self::key($uid, $id), ['title' => $proposal->title, 'markup' => $proposal->markup, 'target' => $target, 'context' => $context, 'digest' => $proposal->digest(),
            'fingerprint' => $target > 0 ? (string) $in['fingerprint'] : '', 'at' => $now, 'operation' => $target > 0 ? 'update-draft' : 'create-draft', 'summary' => $summary,
            'diff' => $diff['changes'], 'diff_truncated' => $diff['truncated'], 'blocks' => $blocks, 'warnings' => $warnings], self::TTL);
        $pending[$id] = $now + self::TTL;
        set_transient(self::indexKey($uid), $pending, self::TTL);
        McpAccess::audit('draft_prepared', $target, $uid, 'digest ' . substr($proposal->digest(), 0, 12) . ($target > 0 ? ' update' : ' create'));

        return [
            'note' => McpRestController::DATA_NOTE, 'prepared_id' => $id, 'token' => $proposal->reviewToken($id), 'digest' => $proposal->digest(), 'expires_at' => $now + self::TTL,
            'operation' => $target > 0 ? 'update-draft' : 'create-draft', 'page_id' => $target, 'title' => $proposal->title,
            'summary' => $summary, 'diff' => $diff['changes'], 'diff_truncated' => $diff['truncated'],
            'blocks' => $blocks,
            'warnings' => $warnings,
            'will_publish' => false,
            'next' => 'Show the summary to the person you work for and, when they agree, call apply_draft with prepared_id and token. Applying makes or updates a DRAFT only.',
        ];
    }

    /**
     * The review token for a stored prepared change, for the person it was prepared for (the current user). Used when a reviewer's approval is applied.
     *
     * @param array<string,mixed> $stored
     */
    public static function tokenFor(array $stored, string $id): string|\WP_Error
    {
        $proposal = self::proposalFor($stored);
        return is_wp_error($proposal) ? $proposal : $proposal->reviewToken($id);
    }

    /** @param array<string,mixed> $stored */
    public static function tokenValid(array $stored, string $id, string $token): bool
    {
        $proposal = self::proposalFor($stored);
        return !is_wp_error($proposal) && $proposal->confirmed($id, $token);
    }

    /** @param array<string,mixed> $stored */
    private static function proposalFor(array $stored): DraftProposal|\WP_Error
    {
        try {
            $proposal = DraftProposal::inspect((array) ($stored['context'] ?? []), (string) ($stored['title'] ?? ''), (string) ($stored['markup'] ?? ''), []);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return self::refusal($e);
        }
        return hash_equals($proposal->digest(), (string) ($stored['digest'] ?? '')) ? $proposal : new \WP_Error('taipb_mcp_stale', 'The page or site changed since this change was prepared. Prepare it again.', ['status' => 409]);
    }

    /** @return array<string,mixed>|\WP_Error */
    public static function apply(string $id, string $token): array|\WP_Error
    {
        $uid = get_current_user_id();
        $id = strtolower($id);
        if (!wp_is_uuid($id, 4)) {
            return new \WP_Error('taipb_mcp_input', 'prepared_id is not valid.', ['status' => 400]);
        }
        if (!ConversationStore::ready()) {
            return new \WP_Error('taipb_mcp_unavailable', 'The draft writer is not installed on this site. Ask an administrator to turn MCP off and on again.', ['status' => 503]);
        }
        $stored = get_transient(self::key($uid, $id));
        if (is_array($stored) && ($stored['family'] ?? '') === 'pattern') {
            $stored = null; // a prepared pattern change is applied with apply_pattern, never as a page draft
        }
        $done = DraftService::outcome($id);
        if (!is_array($stored)) {
            // Expired or never made, but a draft already recorded under this key is still reported (a retry after an unsure answer).
            if ($done['post_id'] > 0 && current_user_can('edit_post', $done['post_id'])) {
                return self::result($done['post_id'], $done['receipt'], true);
            }
            return new \WP_Error('taipb_mcp_prepared_missing', 'That prepared change has expired or does not exist. Prepare it again.', ['status' => 404]);
        }
        if ($done['exists'] && !hash_equals($done['digest'], (string) $stored['digest'])) {
            return new \WP_Error('taipb_request_reused', 'That prepared id was used for something else. Prepare the change again.', ['status' => 409]);
        }
        if ($done['post_id'] > 0) {
            return current_user_can('edit_post', $done['post_id']) ? self::result($done['post_id'], $done['receipt'], true)
                : new \WP_Error('taipb_mcp_forbidden', 'The earlier result is no longer accessible to you.', ['status' => 403]);
        }
        $target = (int) $stored['target'];
        if ($target > 0) {
            $page = get_post($target);
            if (!$page || !($page->post_type === 'page' || (McpRevisions::isCandidate($target) && McpRevisions::supportsType($page->post_type))) || !current_user_can('edit_post', $target) || !hash_equals(McpRestController::fingerprint($page), (string) $stored['fingerprint'])) {
                return new \WP_Error('taipb_mcp_stale', 'The page changed since this change was prepared. Read it again and prepare a new one.', ['status' => 409]);
            }
            // A revision draft: the switch and Extended may have changed since it was prepared. A stored revision flag on something that is no longer one is refused too.
            $revision = McpRevisions::isCandidate($target);
            if ($revision || !empty($stored['context']['revision'])) {
                if (!$revision) {
                    return new \WP_Error('taipb_mcp_stale', 'The page changed since this change was prepared. Read it again and prepare a new one.', ['status' => 409]);
                }
                if ($no = McpRevisions::mayEdit($target)) {
                    return $no;
                }
            }
        }
        try {
            $proposal = DraftProposal::inspect((array) $stored['context'], (string) $stored['title'], (string) $stored['markup'], []);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return self::refusal($e);
        }
        if (!hash_equals($proposal->digest(), (string) $stored['digest'])) {
            return new \WP_Error('taipb_mcp_stale', 'The page or site changed since this change was prepared. Prepare it again.', ['status' => 409]);
        }
        if (!$proposal->confirmed($id, $token)) {
            return new \WP_Error('taipb_mcp_token', 'The review token does not match this prepared change.', ['status' => 403]);
        }
        if (self::overLimit($uid)) {
            return new \WP_Error('taipb_rate_limited', 'Too many drafts made in the last hour. Please wait.', ['status' => 429]);
        }
        // The writer checks the feature gate, not MCP approval; check approval again immediately before the write.
        $still = McpGate::authorize();
        if (is_wp_error($still)) {
            return $still;
        }
        $newMark = false;
        if ($target > 0 && McpRevisions::isCandidate($target)) {
            $newMark = McpRevisions::touchedBy($target) === 0;
            McpRevisions::touch($target, $uid); // every check has passed; marked before the write so a crash after it cannot leave an MCP-edited draft unmarked
        }
        try {
            $result = DraftService::apply($proposal, $token, $id);
        } catch (\Throwable $e) {
            $text = $e->getMessage();
            // A refusal made under the write lock, before anything was written, must not leave a mark that this call added.
            if ($newMark && (in_array($text, self::SHOWN, true) || str_starts_with($text, 'Request key unavailable') || str_starts_with($text, 'Proposal changed') || str_starts_with($text, 'Development is pending'))) {
                McpRevisions::forget($target);
            }
            $outcome = DraftService::outcome($id);
            if ($outcome['exists'] && hash_equals($outcome['digest'], $proposal->digest()) && $outcome['post_id'] > 0) {
                return self::result($outcome['post_id'], $outcome['receipt'], true);
            }
            if (str_starts_with($text, 'Incomplete earlier request')) {
                return new \WP_Error('taipb_apply_stuck', 'An earlier attempt with this id did not finish and cannot be resumed. Prepare the change again and ask an administrator if it repeats.', ['status' => 409]);
            }
            if (in_array($text, self::SHOWN, true) || ($e instanceof \RuntimeException && str_starts_with($text, 'Development is pending'))) {
                return new \WP_Error('taipb_mcp_refused', $text, ['status' => 409]);
            }
            if (str_starts_with($text, 'Request key unavailable')) {
                return new \WP_Error('taipb_request_reused', 'That prepared id was used for something else. Prepare the change again.', ['status' => 409]);
            }
            foreach (['Draft commit uncertain', 'Draft rollback uncertain', 'Lost transaction', 'Could not verify retry'] as $prefix) {
                if (str_starts_with($text, $prefix)) {
                    return new \WP_Error('taipb_apply_uncertain', 'The result is uncertain. Call apply again with the same prepared_id.', ['status' => 409, 'prepared_id' => $id]);
                }
            }
            if (str_starts_with($text, 'Proposal changed')) {
                return new \WP_Error('taipb_mcp_stale', 'The page changed while this was being applied. Prepare it again.', ['status' => 409]);
            }
            return new \WP_Error('taipb_mcp_failed', 'The draft could not be made.', ['status' => 502]);
        }
        // Applied: free its place in the waiting list and drop the stored copy. A repeat is answered from the draft table, by id, for this person only.
        delete_transient(self::key($uid, $id));
        $waiting = self::pending($uid);
        unset($waiting[$id]);
        set_transient(self::indexKey($uid), $waiting, self::TTL);
        if ((int) $result['post_id'] > 0 && !McpRevisions::isCandidate((int) $result['post_id'])) {
            McpPublish::mark((int) $result['post_id'], $uid); // a plain draft MCP wrote: the only kind request_publish_draft accepts
        }
        if (!$result['replayed']) {
            self::countWrite($uid);
            McpAccess::audit('draft_created', (int) $result['post_id'], $uid, 'digest ' . substr($proposal->digest(), 0, 12) . ($target > 0 ? ' update' : ' create'));
        }
        return self::result((int) $result['post_id'], (string) $result['receipt'], (bool) $result['replayed']);
    }

    /** @return array<string,mixed> */
    private static function result(int $postId, string $receipt, bool $replayed): array
    {
        $page = get_post($postId);
        return ['post_id' => $postId, 'status' => $page ? (string) $page->post_status : 'draft', 'replayed' => $replayed, 'receipt' => $receipt, 'published' => false,
            'edit_url' => (string) get_edit_post_link($postId, 'raw'), 'preview_url' => (string) get_preview_post_link($postId),
            'fingerprint' => $page ? McpRestController::fingerprint($page) : '',
            'note' => 'A draft was saved. Nothing is published. The links open for people signed in to WordPress with access to the page.'];
    }

    private static function refusal(\Throwable $e): \WP_Error
    {
        $text = $e->getMessage();
        if (in_array($text, self::SHOWN, true) || ($e instanceof \RuntimeException && str_starts_with($text, 'Development is pending'))) {
            return new \WP_Error('taipb_mcp_refused', $text, ['status' => 409]);
        }
        return new \WP_Error('taipb_mcp_refused', 'The page or site is not in a state that allows this change right now.', ['status' => 409]);
    }

    /**
     * Positional comparison of top-level blocks (longest common run first), derived from the validated markup only.
     *
     * @return array{changes:list<array<string,string>>,truncated:bool,counts:array<string,int>}
     */
    public static function diff(string $before, string $after): array
    {
        $old = self::signatures($before);
        $new = self::signatures($after);
        $n = count($old);
        $m = count($new);
        $counts = ['kept' => 0, 'changed' => 0, 'added' => 0, 'removed' => 0];
        $ops = [];
        if ($n * $m > 250000) { // too large for a precise alignment: say so plainly instead of guessing
            $ops[] = ['op' => 'replaced', 'block' => '', 'before' => $n . ' block(s)', 'after' => $m . ' block(s)'];
            $counts['changed'] = max($n, $m);
            return ['changes' => $ops, 'truncated' => false, 'counts' => $counts];
        }
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $old[$i]['sig'] === $new[$j]['sig'] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $i = $j = 0;
        /** @var list<array{sig:string,name:string,text:string}> $removed */
        $removed = [];
        /** @var list<array{sig:string,name:string,text:string}> $added */
        $added = [];
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $old[$i]['sig'] === $new[$j]['sig']) {
                self::flushRuns($removed, $added, $ops, $counts);
                $counts['kept']++;
                $i++;
                $j++;
            } elseif ($j < $m && ($i >= $n || $lcs[$i][$j + 1] >= $lcs[$i + 1][$j])) {
                $added[] = $new[$j++];
            } else {
                $removed[] = $old[$i++];
            }
        }
        self::flushRuns($removed, $added, $ops, $counts);
        $truncated = count($ops) > self::DIFF_MAX;
        return ['changes' => array_slice($ops, 0, self::DIFF_MAX), 'truncated' => $truncated, 'counts' => $counts];
    }

    /**
     * Pairs the blocks removed and added between two kept blocks as changes (same position), and reports the rest as removed or added.
     *
     * @param list<array{sig:string,name:string,text:string}> $removed
     * @param list<array{sig:string,name:string,text:string}> $added
     * @param list<array<string,string>> $ops
     * @param array<string,int> $counts
     */
    private static function flushRuns(array &$removed, array &$added, array &$ops, array &$counts): void
    {
        $pairs = min(count($removed), count($added));
        for ($k = 0; $k < $pairs; $k++) {
            $counts['changed']++;
            $op = ['op' => 'changed', 'block' => $added[$k]['name'], 'before' => $removed[$k]['text'], 'after' => $added[$k]['text']];
            if ($op['before'] === $op['after']) {
                $op['detail'] = $op['after'] === '' ? 'This block keeps its content in settings, which are not shown here; they changed.' : 'Settings or markup changed; the visible text shown here is the same.';
            }
            $ops[] = $op;
        }
        foreach (array_slice($removed, $pairs) as $r) {
            $counts['removed']++;
            $ops[] = ['op' => 'removed', 'block' => $r['name'], 'before' => $r['text'], 'after' => ''];
        }
        foreach (array_slice($added, $pairs) as $a) {
            $counts['added']++;
            $ops[] = ['op' => 'added', 'block' => $a['name'], 'before' => '', 'after' => $a['text']];
        }
        $removed = [];
        $added = [];
    }

    /** @return list<array{sig:string,name:string,text:string}> */
    private static function signatures(string $markup): array
    {
        $out = [];
        foreach (parse_blocks($markup) as $block) {
            if (empty($block['blockName']) && trim((string) $block['innerHTML']) === '') {
                continue;
            }
            $text = trim((string) preg_replace('/\s+/', ' ', self::blockText($block)));
            $out[] = ['sig' => md5(serialize_block($block)), 'name' => (string) ($block['blockName'] ?? 'freeform'), 'text' => mb_substr($text, 0, 120)];
        }
        return $out;
    }

    /** Visible text of a block and its children, from the stored markup (nothing is rendered or executed). */
    private static function blockText(array $block): string
    {
        $text = wp_strip_all_tags((string) ($block['innerHTML'] ?? ''));
        foreach ((array) ($block['innerBlocks'] ?? []) as $inner) {
            $text .= ' ' . self::blockText((array) $inner);
        }
        return $text;
    }

    /** @param array{counts:array<string,int>} $diff */
    private static function summary(bool $update, string $beforeTitle, string $title, array $diff): string
    {
        $c = $diff['counts'];
        $parts = [];
        foreach (['added' => 'adds', 'changed' => 'changes', 'removed' => 'removes'] as $k => $verb) {
            if ($c[$k] > 0) {
                $parts[] = $verb . ' ' . $c[$k] . ' block' . ($c[$k] === 1 ? '' : 's');
            }
        }
        if (!$update) {
            return 'Creates a new DRAFT page titled "' . $title . '" with ' . $c['added'] . ' top-level block' . ($c['added'] === 1 ? '' : 's') . '. It is not published.';
        }
        $text = 'Updates this DRAFT page: ' . ($parts === [] ? 'no block changes' : implode(', ', $parts)) . ($c['kept'] > 0 ? ', keeps ' . $c['kept'] . ' unchanged' : '') . '.';
        if ($beforeTitle !== $title) {
            $text .= ' The title changes from "' . $beforeTitle . '" to "' . $title . '".';
        }
        return $text . ' The page stays a draft.';
    }

    private static function key(int $uid, string $id): string
    {
        return McpPrepared::key($uid, $id);
    }

    private static function indexKey(int $uid): string
    {
        return 'taipb_mcp_prepx_' . $uid;
    }

    /** @return array<string,int> prepared id => expiry, expired ones dropped */
    private static function pending(int $uid): array
    {
        return McpPrepared::pending($uid);
    }

    private static function overLimit(int $uid): bool
    {
        return McpPrepared::overLimit($uid);
    }

    private static function countWrite(int $uid): void
    {
        McpPrepared::countWrite($uid);
    }
}
