<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The save boundary for plugin-generated content that closes a development handoff.
 *
 * A generated page is applied by the editor through an ordinary WordPress save. Nothing in that request names the receipt, and nothing a client
 * sends can switch this guard off: it recognises a plugin application from the SERVER-owned receipt (the offered canonical blocks, the target, the
 * user, the live handoff binding) and from nothing else. Human edits that do not carry the offered blocks are not touched.
 *
 * For a recognised application it acts BEFORE the write, on core's own seams:
 *   1. wp_insert_post_empty_content (the last abort point before wp_insert_post_data and the UPDATE): locks the stored row (InnoDB FOR UPDATE inside
 *      a transaction), reads the content that is stored right now UNDER THAT LOCK and requires it to equal the content the handoff was approved and
 *      offered for. A mismatch aborts the write (core returns an error; REST answers 409), so the intervening human content is never overwritten.
 *      The row lock is held until the save has finished, so no other writer can change the row between this check and the write.
 *   2. wp_insert_post_data: records the content core is about to write.
 *   3. wp_after_insert_post at priority 1 (before GenerationReceipt::on_save): ENDS THE TRANSACTION FIRST. COMMIT's result is checked, a failed COMMIT is rolled back
 *      explicitly, and the stored row is then READ AGAIN. Only a COMMIT that succeeded AND a read-back equal to the content core wrote is EVIDENCE of the guarded
 *      save (receipt, target, the locked pre-write content hash, the persisted content hash). Only that evidence lets GenerationReceipt::apply() complete a handoff.
 *      A failed COMMIT, a failed ROLLBACK or a read-back that is neither the baseline nor the written content records a FAILURE instead: the REST response becomes an
 *      error (never a 200), caches are reconciled, no receipt is consumed and no handoff completes. Whether the page was saved is then either known to be "no"
 *      (read-back equals the baseline) or reported as UNCERTAIN; a retry never replays blindly (a page that is not the approved baseline refuses as stale).
 *   4. When ProjectEditing owns the enclosing transaction the guard JOINS it: it never commits or rolls back. Evidence is then staged from the in-transaction
 *      read-back and only becomes durable if the owner commits; the owner calls outer_transaction_failed() when it rolls back.
 *   5. shutdown: a guarded save that never reached wp_after_insert_post (the write failed) is rolled back.
 *
 * OBSOLETE OFFERS. A receipt whose handoff is no longer the live one (replaced by a newer prepare, cancelled, or never approved because the receipt predates the handoff) has no authority, and
 * neither has a receipt that EXPIRED while a handoff is still pending (it stays recognised from a durable offer record). A save that newly introduces such an offer's blocks is refused before the write;
 * it cannot enroll anything or complete anything. A live receipt in the same save does not authorise different obsolete content: it covers only the blocks it was approved for, so live B + obsolete A is
 * refused, while identical old/new markup is governed by the live authorization. Saves that do not introduce an offered block (manual edits) and saves that merely keep blocks already stored are never touched.
 *
 * NESTED SAVES. A save made while a guarded save is open is judged on its own content and target and inherits nothing: obsolete offers are refused, ordinary saves pass (tracked as shadows so the outer
 * operation's intended content and evidence are never confused with theirs) and a nested generated application is refused. No second transaction is ever opened.
 *
 * A refused save consumes nothing: the receipt stays usable, the handoff stays pending, and the same save succeeds once the stored content is again
 * the approved baseline (or after a new prepare/assemble).
 */
final class GuardedSave
{
    public const REFUSAL_CODE = 'taipb_stale_generated_save';
    public const FAILURE_CODE = 'taipb_guarded_save_failed';

    /** @var array<string,mixed>|null the guarded save in progress */
    private static ?array $active = null;
    /** @var array<string,array<string,mixed>> receipt id => evidence of a guarded, persisted save (in-request only; never client-influenced) */
    private static array $evidence = [];
    /** @var array{code:string,message:string}|null */
    private static ?array $refusal = null;
    /** @var array{code:string,outcome:string,message:string}|null a guarded save whose transaction did not end in a verified commit */
    private static ?array $failure = null;
    private static int $outer = 0;

    public static function register_hooks(): void
    {
        add_filter('wp_insert_post_empty_content', [self::class, 'before_write'], 10, 2);
        add_filter('wp_insert_post_data', [self::class, 'record_final_content'], PHP_INT_MAX, 2);
        add_action('wp_after_insert_post', [self::class, 'record_evidence'], 1, 2);
        add_action('wp_after_insert_post', [self::class, 'finish'], 99, 1);
        add_action('shutdown', [self::class, 'abandon'], 0);
        add_filter('rest_request_after_callbacks', [self::class, 'map_refusal'], 10, 1);
    }

    /** ProjectEditing holds table locks in its own transaction for the whole operation; a guarded write inside it joins that transaction. */
    public static function enter_outer_transaction(): void
    {
        ++self::$outer;
    }

    public static function leave_outer_transaction(): void
    {
        self::$outer = max(0, self::$outer - 1);
    }

    /** Test/harness seam. */
    public static function reset(): void
    {
        self::$active = null;
        self::$evidence = [];
        self::$refusal = null;
        self::$failure = null;
        self::$outer = 0;
        GenerationReceipt::reset();
    }

    /**
     * @param mixed $maybe_empty core's own verdict; truthy aborts the write
     * @param mixed $postarr     the sanitised (slashed) post array about to be written
     * @return mixed true to abort the write, otherwise $maybe_empty unchanged
     *
     * Every write is judged on its OWN content and target. A save made while another guarded save is in progress (a nested save) never inherits that save's authority: it is
     * classified like any other, obsolete offers it would introduce are refused, an ordinary save passes and is tracked as a shadow of the outer operation (so its hooks are
     * never mistaken for the outer save's), and a nested generated APPLICATION is refused outright - the guard never opens a second transaction inside the first and never ends
     * a transaction it does not own.
     */
    public static function before_write($maybe_empty, $postarr)
    {
        if ($maybe_empty || !is_array($postarr)) {
            return $maybe_empty; // core already refuses
        }
        $id = (int) ($postarr['ID'] ?? 0);
        if ($id <= 0) {
            return $maybe_empty; // an insert (a new post, a revision): no stored page to protect
        }
        $nested = null !== self::$active;
        if (!isset($postarr['post_content'])) {
            if ($nested) {
                self::$active['shadows'][] = ['post_id' => $id, 'postarr_sha256' => null, 'data_sha256' => null]; // a nested write that names no content: tracked, never the guarded one
            }
            return $maybe_empty;
        }
        $content = wp_unslash((string) $postarr['post_content']);
        $found = self::classify($id, $content);
        $applications = $found['live'];
        // Content the save would newly introduce from an OBSOLETE offer is never authorised by a live receipt that merely appears in the same save: only a live receipt whose approved
        // blocks actually cover it can stand in for it.
        $problem = self::obsolete_problem($id, $found['obsolete'], $applications);
        if (null !== $problem) {
            return self::refuse($problem);
        }
        if ([] === $applications) {
            if ($nested) {
                self::$active['shadows'][] = ['post_id' => $id, 'postarr_sha256' => hash('sha256', $content), 'data_sha256' => null];
            }
            return $maybe_empty; // an ordinary (human) save: not this guard's business
        }
        if ($nested) {
            return self::refuse('a generated application cannot be saved from inside another guarded save; the offered content was not applied and no handoff was touched. Save it on its own.');
        }
        $workflow = HandoffWorkflow::current();
        // Cheap-to-refuse first, with no lock held: the approval (dependencies, trusted record, evidence, tree) and the content as currently readable. A refusal here leaves
        // the receipt unconsumed, so the same save can be retried once the dependency is restored or the page is back at the approved content.
        foreach ($applications as $application) {
            $problem = $workflow->approval_problem($id, $application['binding']);
            if (null !== $problem) {
                return self::refuse($problem);
            }
        }
        do_action('taipb_guarded_save_before_lock', $id);
        $runtime = $workflow->runtime();
        try {
            $lock = $runtime->lock_post_for_write($id, self::$outer > 0);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stored as a REST error message, never echoed as HTML.
            self::$refusal = ['code' => self::REFUSAL_CODE, 'message' => 'The generated content was not saved: the page could not be locked for a guarded save, so a concurrent change could not be ruled out. ' . $e->getMessage()];
            return true;
        }
        $lockedSha = hash('sha256', $lock['content']);
        foreach ($applications as $receipt => $application) {
            $why = $workflow->write_precondition($id, $application['binding'], $lockedSha);
            if (null !== $why) {
                $runtime->release_write_lock(false, $lock['owns_transaction']);
                return self::refuse($why);
            }
        }
        self::$active = ['post_id' => $id, 'owns' => $lock['owns_transaction'], 'source_sha256' => $lockedSha, 'checked_sha256' => hash('sha256', $content),
            'receipts' => array_map(static fn(array $a): string => (string) $a['binding']['handoff_id'], $applications), 'intended_sha256' => null, 'shadows' => [], 'shadow_finish' => 0];
        // Test seam: runs with the row locked, after the check and before the write.
        do_action('taipb_guarded_save_after_check', $id);
        return $maybe_empty;
    }

    private static function refuse(string $why): bool
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stored as a REST error message, never echoed as HTML.
        self::$refusal = ['code' => self::REFUSAL_CODE, 'message' => 'The generated content was NOT saved and the page was left exactly as it is: ' . $why];
        return true;
    }

    /**
     * @param mixed $data    the post data core is about to write
     * @param mixed $postarr the sanitised post array of THIS write (what before_write() saw)
     */
    public static function record_final_content($data, $postarr = null)
    {
        if (null === self::$active || !is_array($data) || !isset($data['post_content'])) {
            return $data;
        }
        $final = hash('sha256', wp_unslash((string) $data['post_content']));
        if (is_array($postarr)) {
            $id = (int) ($postarr['ID'] ?? 0);
            $arrSha = isset($postarr['post_content']) ? hash('sha256', wp_unslash((string) $postarr['post_content'])) : null;
            foreach (self::$active['shadows'] as $i => $shadow) {
                if (null === $shadow['data_sha256'] && $shadow['post_id'] === $id && $shadow['postarr_sha256'] === $arrSha) {
                    self::$active['shadows'][$i]['data_sha256'] = $final; // a nested ordinary save: not the guarded one
                    return $data;
                }
            }
            if ($id !== self::$active['post_id'] || null === $arrSha || $arrSha !== self::$active['checked_sha256'] || null !== self::$active['intended_sha256']) {
                return $data; // some other write that is not tracked: it never speaks for the guarded save
            }
        }
        self::$active['intended_sha256'] = $final;
        self::$active['content_changed_after_check'] = $final !== self::$active['checked_sha256'];
        return $data;
    }

    /**
     * Runs before GenerationReceipt::on_save (priority 10). Concludes the guarded save: ends the transaction (when this guard owns it) and only then, from what the
     * database holds AFTER the commit, records the evidence a handoff completion needs.
     */
    public static function record_evidence(int $postId, $post = null): void
    {
        $active = self::$active;
        if (null === $active || $postId !== $active['post_id'] || !empty($active['concluded'])) {
            return;
        }
        if (self::close_shadow($postId, $post)) {
            return; // the end of a nested ordinary save of this page, not of the guarded one
        }
        $runtime = HandoffWorkflow::current()->runtime();
        $intended = is_string($active['intended_sha256'] ?? null) ? $active['intended_sha256'] : null;
        if (!$active['owns']) {
            // JOINED: the enclosing transaction (ProjectEditing) decides durability. Evidence is staged from the in-transaction read-back and is only ever consumed inside
            // that transaction; the owner calls outer_transaction_failed() if it rolls back.
            self::$active['concluded'] = true;
            if (null !== $intended && empty($active['content_changed_after_check'])) {
                $stored = $runtime->stored_post_content($postId);
                if (null !== $stored && hash_equals($intended, hash('sha256', $stored))) {
                    self::stage($active, $postId);
                }
            }
            return;
        }
        try {
            $outcome = $runtime->release_write_lock(true, true);
        } catch (\Throwable $e) {
            // Keep the guarded state: shutdown (abandon) can still attempt the rollback. Nothing is evidence.
            self::fail($runtime, $postId, 'uncertain', 'the transaction could not be ended (' . $e->getMessage() . ')');
            return;
        }
        self::$active = null;
        $stored = null;
        try {
            $stored = $runtime->stored_post_content($postId); // AFTER the transaction ended: what the database holds now, not this connection's uncommitted view
        } catch (\Throwable) {
            $stored = null;
        }
        $storedSha = null === $stored ? null : hash('sha256', $stored);
        $source = (string) $active['source_sha256'];
        if (HandoffRuntime::TX_COMMITTED === $outcome && null !== $intended && $storedSha === $intended) {
            if (empty($active['content_changed_after_check'])) {
                self::stage($active, $postId);
            }
            return; // a normalised save (content changed after the check) is committed and verified, but is not evidence of the approved application
        }
        if (HandoffRuntime::TX_COMMITTED === $outcome && null === $intended) {
            return; // nothing was recorded about the write; nothing is claimed
        }
        $detail = HandoffRuntime::TX_COMMIT_FAILED === $outcome ? 'COMMIT failed and the transaction was rolled back'
            : (HandoffRuntime::TX_ROLLBACK_FAILED === $outcome ? 'COMMIT failed and the ROLLBACK also failed' : 'the commit reported success but the database does not hold the content that was written');
        if (HandoffRuntime::TX_COMMIT_FAILED === $outcome && null !== $storedSha && $storedSha === $source && $source !== $intended) {
            self::fail($runtime, $postId, 'not-saved', $detail . '; the page still holds the approved content it had before this save');
            return;
        }
        if (HandoffRuntime::TX_COMMITTED === $outcome && null !== $storedSha && $storedSha === $source && $source !== $intended) {
            self::fail($runtime, $postId, 'not-saved', $detail . '; the page still holds the approved content it had before this save');
            return;
        }
        self::fail($runtime, $postId, 'uncertain', $detail);
    }

    /** @param array<string,mixed> $active */
    private static function stage(array $active, int $postId): void
    {
        $runtime = HandoffWorkflow::current()->runtime();
        foreach ($active['receipts'] as $receipt => $handoffId) {
            self::$evidence[$receipt] = ['receipt' => $receipt, 'post_id' => $postId, 'user_id' => $runtime->user_id(), 'blog_id' => $runtime->blog_id(),
                'handoff_id' => $handoffId, 'source_sha256' => (string) $active['source_sha256'], 'content_sha256' => (string) $active['intended_sha256']];
        }
    }

    private static function fail(HandoffRuntime $runtime, int $postId, string $outcome, string $detail): void
    {
        self::$evidence = []; // nothing from this request is evidence any more
        try {
            $runtime->reconcile_caches($postId);
        } catch (\Throwable) {
            // reconciliation is best effort; the failure itself is what is reported
        }
        $message = 'not-saved' === $outcome
            ? 'The generated content was NOT saved and the page is unchanged: ' . $detail . '. The handoff is still pending and the receipt is still usable; retry the save.'
            : 'The outcome of this save is UNCERTAIN: ' . $detail . '. Reload the page and check what it holds. The handoff stays pending, nothing was marked complete and the generated content will not be replayed automatically; if the page does not hold the generated content, prepare the handoff again.';
        self::$failure = ['code' => self::FAILURE_CODE, 'outcome' => $outcome, 'message' => $message];
    }

    /**
     * wp_after_insert_post for $postId arrived while a guarded save of the same page is open: does it belong to a nested ordinary save (the innermost one that reached its
     * write and whose stored content matches)? A nested save that never reached its write is discarded.
     *
     * @param mixed $post
     */
    private static function close_shadow(int $postId, $post): bool
    {
        $stored = is_object($post) && isset($post->post_content) ? hash('sha256', (string) $post->post_content) : null;
        for ($i = count(self::$active['shadows']) - 1; $i >= 0; --$i) {
            $shadow = self::$active['shadows'][$i];
            if ($shadow['post_id'] !== $postId) {
                continue;
            }
            if (null === $shadow['data_sha256']) {
                array_splice(self::$active['shadows'], $i, 1); // never reached its write
                continue;
            }
            if (null !== $stored && $stored !== $shadow['data_sha256']) {
                continue;
            }
            array_splice(self::$active['shadows'], $i, 1);
            ++self::$active['shadow_finish'];
            return true;
        }
        return false;
    }

    /** Joined (owner-committed) saves are closed here; an owned save was already concluded in record_evidence(). */
    public static function finish(int $postId): void
    {
        if (null === self::$active || $postId !== self::$active['post_id'] || self::$active['owns']) {
            return;
        }
        if (self::$active['shadow_finish'] > 0) {
            --self::$active['shadow_finish']; // the end of a nested save, already accounted for
            return;
        }
        self::$active = null;
    }

    /** The enclosing transaction (ProjectEditing) rolled back or failed to commit: nothing staged inside it survives, and the caches are re-read from the database. */
    public static function outer_transaction_failed(): void
    {
        $postId = (int) (self::$active['post_id'] ?? 0);
        self::$active = null;
        self::$evidence = [];
        try {
            HandoffWorkflow::current()->runtime()->reconcile_caches($postId);
        } catch (\Throwable) {
            // best effort; the owner reports the failure
        }
    }

    /** A guarded save that never reached wp_after_insert_post (the write failed), or whose transaction could not be ended: nothing it did is kept. */
    public static function abandon(): void
    {
        if (null === self::$active) {
            return;
        }
        $active = self::$active;
        $runtime = HandoffWorkflow::current()->runtime();
        try {
            $outcome = $runtime->release_write_lock(false, (bool) $active['owns']);
        } catch (\Throwable) {
            $outcome = HandoffRuntime::TX_ROLLBACK_FAILED;
        }
        self::$active = null;
        if (HandoffRuntime::TX_ROLLBACK_FAILED === $outcome) {
            self::fail($runtime, (int) $active['post_id'], 'uncertain', 'the guarded save could not be rolled back');
        }
    }

    /** Evidence is single-use: a second look finds nothing. */
    public static function take_evidence(string $receipt, int $postId): ?array
    {
        $evidence = self::$evidence[$receipt] ?? null;
        unset(self::$evidence[$receipt]);
        return is_array($evidence) && $evidence['post_id'] === $postId ? $evidence : null;
    }

    /** @param mixed $response */
    public static function map_refusal($response)
    {
        if (null !== self::$failure) {
            $failure = self::$failure;
            self::$failure = null;
            // Whatever core answered, a guarded save whose transaction did not verifiably commit is never reported as saved.
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stored as a REST error message, never echoed as HTML.
            return new \WP_Error($failure['code'], $failure['message'], ['status' => 500, 'outcome' => $failure['outcome']]);
        }
        if (null === self::$refusal) {
            return $response;
        }
        $refusal = self::$refusal;
        self::$refusal = null;
        if ($response instanceof \WP_Error && 'empty_content' === $response->get_error_code()) {
            return new \WP_Error($refusal['code'], $refusal['message'], ['status' => 409]);
        }
        return $response;
    }

    public static function last_refusal(): ?array
    {
        return self::$refusal;
    }

    /** For callers that are not REST (wp_update_post cannot change its own return value): the outcome of the last guarded save that did not verifiably commit. */
    public static function last_failure(): ?array
    {
        return self::$failure;
    }

    /**
     * This user's outstanding offers for $postId that the content $content would introduce, split by authority.
     *  - live:     the handoff the receipt names is still the pending, approved one for this site, user and target, and the receipt has not expired.
     *  - obsolete: anything else: replaced, cancelled, never approved (the receipt carries no handoff but one is pending now), or EXPIRED while a handoff is pending. An
     *              expired offer is recognised from the durable offer record; it authorises nothing.
     *
     * @return array{live:array<string,array{binding:array<string,mixed>,blocks:array<int,array<string,mixed>>}>,obsolete:array<string,array<string,mixed>>}
     */
    private static function classify(int $postId, string $content): array
    {
        $live = [];
        $obsolete = [];
        $workflow = HandoffWorkflow::current();
        $pending = null;
        foreach (GenerationReceipt::outstanding($postId) as $receipt => $row) {
            if (!GenerationReceipt::offered_in($content, $row)) {
                continue;
            }
            $pending ??= $workflow->pending($postId) ?? false;
            if (!empty($row['expired'])) {
                if (false !== $pending) {
                    $obsolete[$receipt] = $row;
                }
                continue;
            }
            $binding = $row['handoff'] ?? null;
            if (is_array($binding)) {
                if ($workflow->is_live($postId, $binding)) {
                    $live[$receipt] = ['binding' => $binding, 'blocks' => (array) $row['blocks']];
                } else {
                    $obsolete[$receipt] = $row;
                }
                continue;
            }
            if (false !== $pending) {
                $obsolete[$receipt] = $row;
            }
        }
        return ['live' => $live, 'obsolete' => $obsolete];
    }

    /**
     * Why a save that introduces OBSOLETE offered blocks must be refused; null when it may proceed. An obsolete offer is acceptable only when
     *  - the stored page already holds it (the save keeps it: an ordinary edit, not a new application), or
     *  - a LIVE receipt of this same save was approved for blocks that include it (identical old/new markup: the current authorisation governs).
     * A live receipt never covers DIFFERENT obsolete content merely by appearing in the same save, and the order or nesting of the blocks does not matter.
     *
     * @param array<string,array<string,mixed>>                                      $obsolete
     * @param array<string,array{binding:array<string,mixed>,blocks:array<int,mixed>}> $live
     */
    private static function obsolete_problem(int $postId, array $obsolete, array $live): ?string
    {
        if ([] === $obsolete) {
            return null;
        }
        $stored = HandoffWorkflow::current()->runtime()->stored_post_content($postId);
        foreach ($obsolete as $row) {
            if (null !== $stored && GenerationReceipt::offered_in($stored, $row)) {
                continue;
            }
            foreach ($live as $application) {
                if (GenerationReceipt::covered_by(['blocks' => $application['blocks']], $row)) {
                    continue 2;
                }
            }
            return !empty($row['expired'])
                ? 'this generated content was offered earlier and its receipt has expired while development is still pending for this page, so it has no approval to be applied now. Prepare, approve and assemble the content again; edits you make by hand are not affected.'
                : 'this generated content was offered under a development handoff that is no longer the pending one (it was replaced or cancelled, or this content was offered before the pending handoff existed), so it has no approval to be applied now. Prepare, approve and assemble the content again; edits you make by hand are not affected.';
        }
        return null;
    }
}
