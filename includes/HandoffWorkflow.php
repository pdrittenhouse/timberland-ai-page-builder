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
            return ['permitted' => true, 'reasons' => [], 'state' => 'approved'];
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
        $live = $this->runtime->effective($postId);
        $decision = DeveloperResultGate::evaluate($developerResult, $row['analysis'], $live['catalogue'] ?? null, $live['snapshot'] ?? null, $this->runtime->record_lookup(), $this->runtime->mac_key(),
            ['post_id' => $postId, 'tree_sha256' => $operation['tree_sha256'], 'page_content_sha256' => $current], $live['roots'] ?? null);
        if (!$decision['permitted']) {
            return $this->refuse($decision['reasons'], 'refused');
        }
        if (!$commit) {
            return ['permitted' => true, 'reasons' => [], 'state' => 'would-approve'];
        }
        $row['approval'] = ['tree_sha256' => $operation['tree_sha256'], 'markup_sha256' => $operation['markup_sha256'], 'build_record_id' => (string) $developerResult['build_record_id'],
            'catalogue_fingerprint' => (string) $decision['catalogue_fingerprint'], 'approved_at' => $this->runtime->now()];
        $this->save($postId, $row);
        return ['permitted' => true, 'reasons' => [], 'state' => 'approved'];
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
     * hash was approved for it, or a plugin-internal application (ProjectEditing) has authorised exactly this markup.
     */
    public function assert_offer(?int $postId, string $markup): void
    {
        $id = (int) $postId;
        $row = $this->covering($id);
        if ($row === null) {
            return;
        }
        $sha = self::markup_sha256($markup);
        $approved = is_array($row['approval'] ?? null) && hash_equals((string) $row['approval']['markup_sha256'], $sha);
        if (!$approved && !isset($this->authorised[$sha])) {
            throw new \RuntimeException('Development is pending for this page; this generated content has no approved developer result and cannot be enrolled.');
        }
        // The approved content is the resolution of the pending work: enrolled once, the handoff is complete.
        if ($approved && (int) $row['post_id'] === $id && $this->runtime->post_content_sha256($id) === ($row['page_content_sha256'] ?? null)) {
            $this->save($id, null);
        }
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
