<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * SERVER-OWNED workflow state for the development handoff.
 *
 * When /handoff/prepare derives development gaps from an authoritative sealed catalogue, the SERVER records a pending handoff
 * (analysis, hash, target, scope, content fingerprint, catalogue identity) in a durable store scoped to the blog and the
 * authenticated user. From then on, applying generated content to that target requires an approved developer result, and
 * that requirement derives from this record and not from anything the request says: omitting or nulling developer_result,
 * handoff_analysis or any other client marker cannot bypass it. The only ways out are
 *   - a developer result the gate permits for the exact operation (target, current content, block tree, scope), or
 *   - an explicit, nonce-protected, capability-checked cancel (recorded as an abandonment, never silent).
 *
 * Enforced in: /assemble, /generate (before the model call), GenerationReceipt::offer (every plugin generation path enrolls
 * through it), and ProjectEditing::prepare/apply (scoped native content application, also used by promotion).
 *
 * Out of scope, by design: a human who edits the page directly in WordPress is not a plugin path and is not stopped.
 * Same-UID host processes are trusted; this is workflow integrity, not OS isolation.
 */
final class HandoffWorkflow
{
    public const VERSION = 'taipb-handoff-pending/1';
    private static ?self $instance = null;
    /** @var array<string,bool> markup hashes authorised for the duration of a plugin-internal application callable */
    private array $authorised = [];

    public function __construct(private HandoffRuntime $runtime)
    {
    }

    public static function current(): self
    {
        return self::$instance ??= new self(new HandoffRuntime());
    }

    /** Test/harness seam only. */
    public static function use(?self $workflow): void
    {
        self::$instance = $workflow;
    }

    public static function tree_sha256(array $tree): string
    {
        return CatalogueIntegrity::digest(['tree' => $tree]);
    }

    public static function markup_sha256(string $markup): string
    {
        return hash('sha256', $markup);
    }

    private static function key(int $postId): string
    {
        return 'p' . max(0, $postId);
    }

    public function pending(int $postId): ?array
    {
        $state = $this->runtime->pending_state($this->runtime->user_id());
        $row = $state[self::key($postId)] ?? null;
        return is_array($row) && ($row['blog_id'] ?? null) === $this->runtime->blog_id() && ($row['user_id'] ?? null) === $this->runtime->user_id() ? $row : null;
    }

    /**
     * Whether $userId (NOT the current user) has a pending handoff for $postId on this site, read through the runtime seam without touching the current WordPress
     * user. 'present' and 'unknown' both mean "keep whatever depends on it": only 'absent' lets a caller conclude that the owner has nothing pending, and 'absent' is
     * returned ONLY when it is provable: the owner no longer exists, the owner has no stored workflow option at all, or the (well-formed) option has no record for this page.
     * A record that is present but malformed, a malformed whole option, a record naming another site or user, and any read failure are all 'unknown'.
     */
    public function owner_state(int $userId, int $postId): string
    {
        try {
            if ($userId <= 0) {
                return 'unknown';
            }
            if (!$this->runtime->user_exists($userId)) {
                return 'absent';
            }
            $state = $this->runtime->pending_state_strict($userId); // throws on a present-but-malformed option: caught below as 'unknown'
            if (null === $state) {
                return 'absent'; // nothing stored for this user: provably no pending handoff
            }
            $key = self::key($postId);
            if (!array_key_exists($key, $state)) {
                return 'absent'; // a readable option with no record for this page
            }
            $row = $state[$key];
            if (!is_array($row)) {
                return 'unknown'; // the record is PRESENT but malformed: not proof that nothing is pending
            }
            return ($row['blog_id'] ?? null) === $this->runtime->blog_id() && ($row['user_id'] ?? null) === $userId ? 'present' : 'unknown';
        } catch (\Throwable $e) {
            return 'unknown';
        }
    }

    /**
     * The pending record that covers an operation on $postId. An operation with NO target (post id 0) is covered by any pending record
     * of this user: an untargeted receipt can otherwise be enrolled against any page, which would make omitting post_id a bypass.
     */
    private function covering(int $postId): ?array
    {
        $row = $this->pending($postId);
        if ($row !== null || $postId > 0) {
            return $row;
        }
        foreach ($this->runtime->pending_state($this->runtime->user_id()) as $candidate) {
            if (is_array($candidate) && ($candidate['blog_id'] ?? null) === $this->runtime->blog_id() && ($candidate['user_id'] ?? null) === $this->runtime->user_id()) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Called by /handoff/prepare with the AUTHORITATIVE analysis it just derived. Creates the pending record when development is
     * required. A later prepare that finds no gaps can never clear an existing pending record (that would be a bypass);
     * one that finds gaps replaces it, dropping any approval.
     *
     * @return array{pending:bool,id?:string,cancel_nonce?:string,kept?:bool}
     */
    public function record_prepared(array $analysis, int $postId): array
    {
        $authoritative = ($analysis['catalogue_source'] ?? '') === 'sealed-effective-catalogue' && is_array($analysis['bindings'] ?? null);
        $existing = $this->pending($postId);
        if ($authoritative && ($analysis['requires_development'] ?? false) === true) {
            $row = ['version' => self::VERSION, 'id' => bin2hex(random_bytes(16)), 'user_id' => $this->runtime->user_id(), 'blog_id' => $this->runtime->blog_id(), 'post_id' => $postId,
                'scope' => (string) $analysis['scope'], 'analysis' => $analysis, 'analysis_sha256' => (string) $analysis['analysis_sha256'], 'content_fingerprint' => (string) $analysis['content_fingerprint'],
                'catalogue_fingerprint' => (string) $analysis['catalogue_fingerprint'], 'page_content_sha256' => $analysis['bindings']['target']['page_content_sha256'] ?? null,
                'created_at' => $this->runtime->now(), 'approval' => null];
            $this->save($postId, $row);
            return $this->summary($row);
        }
        return $existing ? $this->summary($existing) + ['kept' => true] : ['pending' => false];
    }

    private function summary(array $row): array
    {
        return ['pending' => true, 'id' => $row['id'], 'analysis_sha256' => $row['analysis_sha256'], 'post_id' => $row['post_id'], 'scope' => $row['scope'], 'approved' => $row['approval'] !== null,
            'cancel_nonce' => $this->runtime->nonce_create('taipb_handoff_cancel_' . $row['id']),
            'message' => 'Development is pending for this page. Content cannot be applied until a verified developer result is accepted, or this handoff is cancelled explicitly.'];
    }

    private function save(int $postId, ?array $row): void
    {
        $userId = $this->runtime->user_id();
        $state = $this->runtime->pending_state($userId);
        if ($row === null) {
            unset($state[self::key($postId)]);
        } else {
            $state[self::key($postId)] = $row;
        }
        $this->runtime->save_pending_state($userId, $state);
    }

    /**
     * Decide whether content may be applied to $postId now.
     *
     * @param array $operation ['tree_sha256'=>?string,'markup_sha256'=>?string]
     * @param mixed $developerResult untrusted manifest (anything but an array counts as ABSENT, never as an exemption)
     * @param mixed $clientAnalysis  untrusted; if present it must equal the server's record, it is never used as the authority
     * @param bool  $commit          record the approval (assemble) or only report the decision (the read-only /handoff/developer-result)
     * @return array{permitted:bool,reasons:list<string>,state:string}
     */
    public function check(int $postId, array $operation, mixed $developerResult = null, mixed $clientAnalysis = null, bool $commit = true): array
    {
        $row = $this->covering($postId);
        if ($row === null) {
            return ['permitted' => true, 'reasons' => [], 'state' => 'none'];
        }
        if ((int) $row['post_id'] !== $postId) {
            return $this->refuse(['Development is pending for another page and this operation names no target; name the target page or cancel that handoff explicitly.'], 'untargeted');
        }
        $current = $this->runtime->post_content_sha256($postId);
        if ($current !== ($row['page_content_sha256'] ?? null)) {
            return $this->refuse(['The page content changed since the handoff was prepared (stale); prepare the handoff again or cancel it.'], 'stale');
        }
        $approval = $row['approval'] ?? null;
        if (is_array($approval) && is_string($operation['tree_sha256'] ?? null) && hash_equals((string) $approval['tree_sha256'], $operation['tree_sha256'])
            && (!isset($operation['markup_sha256']) || hash_equals((string) $approval['markup_sha256'], (string) $operation['markup_sha256']))) {
            // A cached approval is only a pointer to bindings. Everything it rested on is validated again NOW.
            $again = $this->validate($postId, $row, $approval, $current);
            return $again['permitted'] ? ['permitted' => true, 'reasons' => [], 'state' => 'approved'] : $this->refuse($again['reasons'], 'revoked');
        }
        if (!is_array($developerResult)) {
            return $this->refuse(['Development is pending for this page. Submit the verified developer result for this exact content, or cancel the handoff explicitly.'], 'pending');
        }
        if (is_array($clientAnalysis) && HandoffExport::hash($clientAnalysis) !== $row['analysis_sha256']) {
            return $this->refuse(['The supplied handoff analysis is not the one the server recorded (substituted or altered).'], 'substituted');
        }
        if (!is_string($operation['tree_sha256'] ?? null) || !is_string($operation['markup_sha256'] ?? null)) {
            return $this->refuse(['The operation does not identify the block tree being applied.'], 'pending');
        }
        $candidate = ['tree_sha256' => $operation['tree_sha256'], 'markup_sha256' => $operation['markup_sha256'], 'developer_result' => $developerResult,
            'build_record_id' => is_string($developerResult['build_record_id'] ?? null) ? $developerResult['build_record_id'] : ''];
        $decision = $this->validate($postId, $row, $candidate, $current);
        if (!$decision['permitted']) {
            return $this->refuse($decision['reasons'], 'refused');
        }
        if (!$commit) {
            return ['permitted' => true, 'reasons' => [], 'state' => 'would-approve'];
        }
        $row['approval'] = $candidate + ['catalogue_fingerprint' => (string) $decision['catalogue_fingerprint'], 'approved_at' => $this->runtime->now()];
        $this->save($postId, $row);
        return ['permitted' => true, 'reasons' => [], 'state' => 'approved'];
    }

    /**
     * THE validation path. Used identically for a first submission, for every use of a cached approval, for the enrollment backstop,
     * for scoped edits and for completion. Recaptures the live catalogue/code identity, re-authenticates the trusted record, re-checks
     * evidence, target and content identity and the approved operation (tree), all through DeveloperResultGate. A matching fingerprint
     * or a stored flag is never enough.
     *
     * @param array $approval ['tree_sha256'=>string,'developer_result'=>array] the bindings needed to revalidate
     * @return array{permitted:bool,reasons:list<string>,catalogue_fingerprint?:string}
     */
    private function validate(int $postId, array $row, array $approval, ?string $contentSha): array
    {
        $manifest = $approval['developer_result'] ?? null;
        if (!is_array($manifest) || !is_string($approval['tree_sha256'] ?? null)) {
            return ['permitted' => false, 'reasons' => ['The approval carries no developer result binding to revalidate.']];
        }
        if ($contentSha === null || $contentSha !== ($row['page_content_sha256'] ?? null)) {
            return ['permitted' => false, 'reasons' => ['The page content changed since the handoff was prepared (stale); prepare the handoff again or cancel it.']];
        }
        $live = $this->runtime->effective($postId);
        $decision = DeveloperResultGate::evaluate($manifest, $row['analysis'], $live['catalogue'] ?? null, $live['snapshot'] ?? null, $this->runtime->record_lookup(), $this->runtime->mac_key(),
            ['post_id' => $postId, 'tree_sha256' => $approval['tree_sha256'], 'page_content_sha256' => $contentSha], $live['roots'] ?? null);
        if (!$decision['permitted']) {
            return ['permitted' => false, 'reasons' => $decision['reasons']];
        }
        if (isset($approval['catalogue_fingerprint']) && !hash_equals((string) $approval['catalogue_fingerprint'], (string) $decision['catalogue_fingerprint'])) {
            return ['permitted' => false, 'reasons' => ['The catalogue or code identity changed since this result was approved.']];
        }
        if (isset($approval['build_record_id']) && (string) $approval['build_record_id'] !== (string) ($manifest['build_record_id'] ?? '')) {
            return ['permitted' => false, 'reasons' => ['The approval is bound to a different build record.']];
        }
        return ['permitted' => true, 'reasons' => [], 'catalogue_fingerprint' => (string) $decision['catalogue_fingerprint']];
    }

    private function refuse(array $reasons, string $state): array
    {
        return ['permitted' => false, 'reasons' => array_values($reasons), 'state' => $state];
    }

    /** Throws when a pending handoff covers this target and the operation was not approved. For callers that never carry a tree (direct generation). */
    public function assert_no_pending(?int $postId, string $what): void
    {
        $id = (int) $postId;
        if ($this->covering($id) !== null) {
            throw new \RuntimeException('Development is pending for this page, so ' . $what . ' is refused. Submit a verified developer result for the assembled content or cancel the handoff explicitly.');
        }
    }

    /**
     * Backstop on the single enrollment choke point (GenerationReceipt::offer): markup may be enrolled for a pending target only if its
     * hash was approved for it, or a plugin-internal application (ProjectEditing) has authorised exactly this markup, AND the approval
     * still validates now. Offering NEVER completes the handoff: that happens only in complete(), after the content is verified saved.
     *
     * @return array<string,mixed>|null the binding the receipt must carry to be able to complete the handoff; null when nothing is pending
     */
    public function assert_offer(?int $postId, string $markup): ?array
    {
        $id = (int) $postId;
        $row = $this->covering($id);
        if ($row === null) {
            return null;
        }
        $sha = self::markup_sha256($markup);
        $approval = $row['approval'] ?? null;
        $approved = is_array($approval) && hash_equals((string) $approval['markup_sha256'], $sha);
        if (!is_array($approval) || (!$approved && !isset($this->authorised[$sha]))) {
            throw new \RuntimeException('Development is pending for this page; this generated content has no approved developer result and cannot be enrolled.');
        }
        if ((int) $row['post_id'] !== $id) {
            throw new \RuntimeException('Development is pending for another page and this generated content names no target.');
        }
        $decision = $this->validate($id, $row, $approval, $this->runtime->post_content_sha256($id));
        if (!$decision['permitted']) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- server-generated refusal reasons returned as JSON error text, never echoed as HTML.
            throw new \RuntimeException('Development is pending for this page and its approval no longer holds: ' . implode(' ', $decision['reasons']));
        }
        return ['handoff_id' => $row['id'], 'post_id' => $id, 'blog_id' => $this->runtime->blog_id(), 'user_id' => $this->runtime->user_id(), 'analysis_sha256' => $row['analysis_sha256'],
            'tree_sha256' => (string) $approval['tree_sha256'], 'markup_sha256' => $sha, 'build_record_id' => (string) $approval['build_record_id'],
            'catalogue_fingerprint' => (string) $approval['catalogue_fingerprint'], 'source_content_sha256' => (string) $row['page_content_sha256']];
    }

    public function runtime(): HandoffRuntime
    {
        return $this->runtime;
    }

    /** Is the handoff this receipt binding names still the pending, approved one for this site, user and target? */
    public function is_live(int $postId, array $binding): bool
    {
        $row = $this->pending($postId);
        $approval = is_array($row) ? ($row['approval'] ?? null) : null;
        return null !== $row && is_array($approval) && ($binding['handoff_id'] ?? null) === $row['id'] && (int) ($binding['post_id'] ?? -1) === $postId
            && ($binding['blog_id'] ?? null) === $this->runtime->blog_id() && ($binding['user_id'] ?? null) === $this->runtime->user_id();
    }

    /**
     * Before any lock is taken: does the approval this receipt rests on still hold NOW (dependencies, trusted record, evidence, target, tree)?
     * The same DeveloperResultGate path every other use goes through, evaluated against the content as currently readable. Null when it holds.
     */
    public function approval_problem(int $postId, array $binding): ?string
    {
        $row = $this->pending($postId);
        $approval = is_array($row) ? ($row['approval'] ?? null) : null;
        if (null === $row || !is_array($approval) || !$this->is_live($postId, $binding)) {
            return 'the development handoff this generated content belongs to is no longer pending.';
        }
        $decision = $this->validate($postId, $row, $approval, $this->runtime->post_content_sha256($postId));
        return $decision['permitted'] ? null : implode(' ', $decision['reasons']);
    }

    /**
     * The check that must hold at the write boundary, evaluated by GuardedSave against the content stored RIGHT NOW under the row lock:
     * that content must still be the content this handoff was approved and offered for. Cheap and content-only by design (it runs with a row lock held);
     * the dependency revalidation happens at completion, against this same locked content.
     *
     * @return string|null null when the write may proceed, otherwise the reason it must not
     */
    public function write_precondition(int $postId, array $binding, string $lockedContentSha256): ?string
    {
        $row = $this->pending($postId);
        if (!$this->is_live($postId, $binding) || null === $row) {
            return 'the development handoff this generated content belongs to is no longer pending.';
        }
        if (!hash_equals((string) ($binding['source_content_sha256'] ?? ''), $lockedContentSha256) || !hash_equals((string) ($row['page_content_sha256'] ?? ''), $lockedContentSha256)) {
            return 'the page was changed after this content was approved and offered (a stale save). Reload the page, keep or discard the other edit, then prepare the handoff again; the receipt stays valid if the page returns to the approved content.';
        }
        return null;
    }

    /**
     * The ONLY completion. Called by the receipt acknowledgement after it verified, against the stored page, that the intended blocks were
     * persisted for the intended target. Binds site, user, target, handoff identity, approved operation and canonical content; revalidates
     * the approval against the content it was offered for. Never throws: a refusal leaves the handoff pending.
     *
     * @param array<string,mixed> $binding  what assert_offer returned when the receipt was enrolled
     * @param array<string,mixed> $evidence GuardedSave's record of the guarded save: the content stored under the row lock immediately BEFORE the write and the content persisted by it
     */
    public function complete(int $postId, array $binding, string $offeredBlocksSha256, string $savedBlocksSha256, array $evidence): bool
    {
        $row = $this->pending($postId);
        $approval = is_array($row) ? ($row['approval'] ?? null) : null;
        if ($row === null || !is_array($approval)) {
            return false; // already completed, cancelled, replaced by a newer prepare, or never approved: a stale or replayed acknowledgement
        }
        $bound = ($binding['handoff_id'] ?? null) === $row['id'] && (int) ($binding['post_id'] ?? -1) === $postId && (int) $row['post_id'] === $postId
            && ($binding['blog_id'] ?? null) === $this->runtime->blog_id() && ($binding['user_id'] ?? null) === $this->runtime->user_id()
            && ($binding['analysis_sha256'] ?? null) === $row['analysis_sha256']
            && is_string($binding['tree_sha256'] ?? null) && hash_equals((string) $approval['tree_sha256'], $binding['tree_sha256'])
            && ($binding['build_record_id'] ?? null) === ($approval['build_record_id'] ?? null)
            && ($binding['catalogue_fingerprint'] ?? null) === ($approval['catalogue_fingerprint'] ?? null)
            && ($binding['source_content_sha256'] ?? null) === ($row['page_content_sha256'] ?? null)
            && $offeredBlocksSha256 !== '' && hash_equals($offeredBlocksSha256, $savedBlocksSha256)
            // The guarded save itself: same site, user, target and handoff, and the content that was stored immediately before the write (read under the row lock) is the approved baseline.
            && ($evidence['post_id'] ?? null) === $postId && ($evidence['user_id'] ?? null) === $this->runtime->user_id() && ($evidence['blog_id'] ?? null) === $this->runtime->blog_id()
            && ($evidence['handoff_id'] ?? null) === $row['id'] && is_string($evidence['source_sha256'] ?? null) && is_string($evidence['content_sha256'] ?? null)
            && hash_equals((string) $binding['source_content_sha256'], $evidence['source_sha256']) && hash_equals((string) $row['page_content_sha256'], $evidence['source_sha256']);
        if (!$bound) {
            return false;
        }
        // Revalidate against the content measured at the write boundary, not the historical value copied into the receipt.
        if (!$this->validate($postId, $row, $approval, $evidence['source_sha256'])['permitted']) {
            return false;
        }
        $this->save($postId, null);
        return true;
    }

    /** Scoped native application (ProjectEditing): the edit tree must have been approved for this target. */
    public function assert_tree_approved(int $postId, string $treeSha256): void
    {
        $row = $this->covering($postId);
        if ($row === null) {
            return;
        }
        $approval = $row['approval'] ?? null;
        if ((int) $row['post_id'] !== $postId) {
            throw new \RuntimeException('Development is pending for another page and this edit names no target.');
        }
        if (!is_array($approval) || !hash_equals((string) $approval['tree_sha256'], $treeSha256)) {
            throw new \RuntimeException('Development is pending for this page; this edit tree has no approved developer result. Approve it through /assemble first or cancel the handoff.');
        }
        if ($this->runtime->post_content_sha256($postId) !== ($row['page_content_sha256'] ?? null)) {
            throw new \RuntimeException('Development is pending for this page and its content changed since the handoff; prepare it again or cancel it.');
        }
        $decision = $this->validate($postId, $row, $approval, $this->runtime->post_content_sha256($postId));
        if (!$decision['permitted']) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- server-generated refusal reasons returned as JSON error text, never echoed as HTML.
            throw new \RuntimeException('Development is pending for this page and its approval no longer holds: ' . implode(' ', $decision['reasons']));
        }
    }

    /** Runs $operation with $markup authorised for enrollment; used only after assert_tree_approved by plugin code. */
    public function with_markup_authorised(string $markup, callable $operation): mixed
    {
        $sha = self::markup_sha256($markup);
        $this->authorised[$sha] = true;
        try {
            return $operation();
        } finally {
            unset($this->authorised[$sha]);
        }
    }

    /** Explicit abandonment. Distinct from omission: needs the server-issued nonce, edit capability, and is logged. */
    public function cancel(int $postId, string $nonce, string $reason = ''): array
    {
        $row = $this->pending($postId);
        if ($row === null) {
            return ['cancelled' => false, 'reason' => 'No pending handoff exists for this page and user.'];
        }
        if (!$this->runtime->can_edit($postId)) {
            throw new \RuntimeException('You may not cancel a handoff for this page.');
        }
        if (!$this->runtime->nonce_valid($nonce, 'taipb_handoff_cancel_' . $row['id'])) {
            throw new \RuntimeException('The cancel confirmation is invalid or expired.');
        }
        $this->save($postId, null);
        $userId = $this->runtime->user_id();
        $log = $this->runtime->abandoned_log($userId);
        $log[] = ['id' => $row['id'], 'analysis_sha256' => $row['analysis_sha256'], 'post_id' => $postId, 'scope' => $row['scope'], 'was_approved' => $row['approval'] !== null,
            'reason' => mb_substr(HandoffExport::sanitize($reason), 0, 300), 'at' => $this->runtime->now()];
        $this->runtime->save_abandoned_log($userId, array_slice($log, -20));
        return ['cancelled' => true, 'id' => $row['id'], 'analysis_sha256' => $row['analysis_sha256'], 'note' => 'Recorded as an explicit abandonment of the development handoff. Nothing was saved or published.'];
    }
}
