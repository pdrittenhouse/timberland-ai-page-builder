<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Trusted server caller only. No route, tools, publishing or isolated ProjectEditing bypass.
 * The caller must keep the reviewed proposal and obtain confirmation outside the model.
 */
final class DraftService
{
    /** Pages need edit_pages. A revision draft of a post (flagged by the MCP path that checked it) needs that type's own edit capability. */
    private static function mayWrite(DraftProposal $proposal): bool
    {
        $context = $proposal->inspection['context'] ?? [];
        $target = (int) ($context['target'] ?? 0);
        if (!empty($context['revision']) && $target > 0 && get_post($target)) {
            return current_user_can(McpRevisions::editCap((string) get_post_type($target)));
        }
        return current_user_can('edit_pages');
    }

    /** @return array{post_id:int,receipt:string,replayed:bool} */
    public static function apply(DraftProposal $proposal, string $confirmation, string $requestId): array
    {
        global $wpdb;
        if (!ConversationRuntime::draftsAllowed() || !ConversationStore::ready()
            || !self::mayWrite($proposal) || !MarkupGenerator::user_can_generate() || $proposal->site !== get_current_blog_id()
            || $proposal->user !== get_current_user_id() || !$proposal->inspection['validation']['valid']
            || !wp_is_uuid($requestId, 4) || !$proposal->confirmed($requestId, $confirmation)) {
            throw new \RuntimeException('Unavailable, unauthorized or unconfirmed draft.');
        }

        // wpdb can reconnect and repeat a failed write in autocommit, outside the locked claim.
        $retries = $wpdb->reconnect_retries;
        try {
            $wpdb->reconnect_retries = 0;
            return self::persist($proposal, $requestId);
        } finally {
            $wpdb->reconnect_retries = $retries;
        }
    }

    /**
     * What the request key of the current user's `$requestId` has recorded: no row (nothing was made and nothing is in flight), a row
     * with no post (in flight or interrupted) or a committed draft. Read-only, for callers that must decide whether a claim can be released.
     *
     * @return array{exists:bool,post_id:int,receipt:string,digest:string}
     */
    public static function outcome(string $requestId): array
    {
        global $wpdb;
        $key = hash('sha256', get_current_user_id() . ':' . strtolower($requestId));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row is the only authority on whether a draft was committed.
        $row = $wpdb->get_row($wpdb->prepare('SELECT post_id, receipt, digest FROM %i WHERE request_key = %s', ConversationStore::draftTable(), $key), ARRAY_A);
        if (!is_array($row)) {
            return ['exists' => false, 'post_id' => 0, 'receipt' => '', 'digest' => ''];
        }
        return ['exists' => true, 'post_id' => (int) $row['post_id'], 'receipt' => (string) $row['receipt'], 'digest' => (string) $row['digest']];
    }

    private static function commit(HandoffRuntime $runtime): bool
    {
        $done = $runtime->release_write_lock(true, true) === HandoffRuntime::TX_COMMITTED;
        if ($done) {
            ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::COMMITTED);
        }
        return $done;
    }

    private static function persist(DraftProposal $proposal, string $requestId): array
    {
        global $wpdb;
        if ($wpdb->reconnect_retries !== 0) {
            throw new \RuntimeException('Cannot disable automatic reconnection.');
        }
        $digest = $proposal->digest();
        $key = hash('sha256', $proposal->user . ':' . strtolower($requestId));
        $table = ConversationStore::draftTable();
        $runtime = HandoffWorkflow::current()->runtime();
        $id = $proposal->target;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transactional reads and locks cannot use cached results.
        $connection = $wpdb->dbh;
        if (!$connection instanceof \mysqli) {
            throw new \RuntimeException('Requires a dedicated transaction and local object cache.');
        }
        // A persistent object cache is allowed only when swapping the global cache provably isolates this transaction from it.
        $quarantine = ObjectCacheQuarantine::needed();
        if ($quarantine && !ObjectCacheQuarantine::probe()) {
            throw new \RuntimeException('Requires a dedicated transaction and local object cache.');
        }
        foreach ([$wpdb->posts, $wpdb->postmeta, $wpdb->options, $table, ConversationStore::receiptTable()] as $name) {
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $name), ARRAY_A);
            if (($status['Engine'] ?? '') !== 'InnoDB') {
                throw new \RuntimeException('Draft persistence requires InnoDB.');
            }
        }
        // SET TRANSACTION (without SESSION) is rejected inside an existing transaction.
        // REPEATABLE READ protects missing edit-lock rows via next-key locks. Lock before snapshot reads.
        if (false === $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
            || false === $wpdb->query('START TRANSACTION')) {
            throw new \RuntimeException('Could not start draft transaction.');
        }
        GuardedSave::enter_outer_transaction();
        try {
            if ($quarantine) {
                ObjectCacheQuarantine::enter();
            }
            if (false === $wpdb->query('SAVEPOINT taipb_draft')) {
                throw new \RuntimeException('Draft savepoints unavailable.');
            }
            // The unique request row serializes concurrent retries, including new page creation.
            $claimed = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (request_key, digest, created_at) VALUES (%s, %s, %d)
                 ON DUPLICATE KEY UPDATE request_key = request_key',
                $table, $key, $digest, time()
            ));
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE request_key = %s FOR UPDATE', $table, $key
            ), ARRAY_A);
            if (false === $claimed || !$row || !hash_equals($digest, $row['digest'])) {
                throw new \RuntimeException('Request key unavailable or already used for another proposal.');
            }
            if ((int) $row['post_id'] > 0) {
                $id = (int) $row['post_id'];
                if (!current_user_can('edit_post', $id)) {
                    throw new \RuntimeException('The original result is no longer accessible.');
                }
                if (!self::commit($runtime)) {
                    throw new \RuntimeException('Could not verify retry.');
                }
                return ['post_id' => $id, 'receipt' => $row['receipt'], 'replayed' => true];
            }
            if ($claimed !== 1) {
                throw new \RuntimeException('Incomplete earlier request requires inspection.');
            }
            if ($id) {
                $runtime->lock_post_for_write($id, true);
                if (false === $wpdb->query($wpdb->prepare(
                    'SELECT meta_id FROM %i WHERE post_id = %d FOR UPDATE', $wpdb->postmeta, $id
                ))) {
                    throw new \RuntimeException('Could not lock draft metadata.');
                }
                clean_post_cache($id);
            }
            $fresh = DraftProposal::inspect($proposal->inspection['context'], $proposal->title, $proposal->markup, $proposal->references);
            if (!hash_equals($digest, $fresh->digest())) {
                throw new \RuntimeException('Proposal changed. Review again.');
            }

            $receipt = GenerationReceipt::offer($id ?: null, $proposal->markup, 'direct')['id'];
            if ($connection !== $wpdb->dbh || false === $wpdb->query('RELEASE SAVEPOINT taipb_draft')
                || false === $wpdb->query('SAVEPOINT taipb_write')) {
                throw new \RuntimeException('Lost transaction during enrollment. Inspect the request before retrying.');
            }
            $data = wp_slash(['post_title' => $proposal->title, 'post_content' => $proposal->markup]);
            $saved = $id ? wp_update_post(['ID' => $id] + $data, true)
                : wp_insert_post(['post_type' => 'page', 'post_status' => 'draft'] + $data, true);
            if (is_wp_error($saved) || !$saved || ($id && $saved !== $id)) {
                throw new \RuntimeException('WordPress refused the page draft.');
            }
            $id = (int) $saved;
            clean_post_cache($id);
            $page = get_post($id);
            if (!$page || !in_array($page->post_type, $id && !empty($proposal->inspection['context']['revision']) ? McpRevisions::types() : ['page'], true) || $page->post_status !== 'draft'
                || $page->post_content !== $proposal->markup || $page->post_title !== $proposal->title
                || !GenerationReceipt::apply($id, $receipt) || !get_post_meta($id, CheckQueue::GENERATED_META, true)
                || (get_post_meta($id, GenerationReceipt::STATE, true)['receipt'] ?? '') !== $receipt) {
                throw new \RuntimeException('Stored draft or verification enrollment did not match the approved change.');
            }
            if ($connection !== $wpdb->dbh || false === $wpdb->query('RELEASE SAVEPOINT taipb_write')
                || 1 !== $wpdb->update($table, ['post_id' => $id, 'receipt' => $receipt], ['request_key' => $key])
                || !self::commit($runtime)) {
                throw new \RuntimeException('Draft commit uncertain. Reconcile with the same request key.');
            }
            return ['post_id' => $id, 'receipt' => $receipt, 'replayed' => false];
        } catch (\Throwable $error) {
            $rolledBack = $runtime->release_write_lock(false, true);
            if ($rolledBack === HandoffRuntime::TX_ROLLED_BACK) {
                ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
            }
            GuardedSave::outer_transaction_failed();
            GenerationReceipt::reset();
            if ($id) {
                clean_post_cache($id);
            }
            if ($rolledBack === HandoffRuntime::TX_ROLLBACK_FAILED) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the original error is chained for diagnostics only; refusal text is returned as JSON, never echoed as HTML.
                throw new \RuntimeException('Draft rollback uncertain. Reconcile with the same request key before retrying.', 0, $error);
            }
            throw $error;
        } finally {
            try {
                GuardedSave::leave_outer_transaction();
            } finally {
                if ($quarantine) {
                    ObjectCacheQuarantine::leave($id ?: null);
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }
}
