<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Our side of Timberland Extended's governance contract (version 1), registered on `timberland_extended/governance/service`.
 *
 * Extended asks this service immediately before it writes a revision draft over a live page. It is inert without Extended: nothing calls it.
 *
 *  - covers(): true only for a revision draft that MCP touched, while the switch is on. Revision drafts people make by hand keep Extended's
 *    own review. (Which other revisions to cover later is a one-place change here.)
 *  - policy_version(): a fixed string. Extended folds it into every approval, so it must not follow a setting an administrator can toggle.
 *  - approval_valid(): true only inside {@see self::granting()}, which the review step opens for exactly one request (one original, one
 *    revision draft, one fingerprint) while the person who approved it is the signed-in user. Nothing a client sends can reach it.
 */
final class McpRevisionGovernance
{
    public const POLICY = 'taipb-mcp-revision-1';

    /** @var array{original_id:int,candidate_id:int,candidate_fingerprint:string,user:int}|null */
    private static ?array $grant = null;

    public static function register(): void
    {
        add_filter('timberland_extended/governance/service', static fn($existing = null) => $existing ?? new self());
        add_action('init', [McpRevisions::class, 'syncDeclarationOnInit'], 100); // also covers a switch set by a wp-config constant, or MCP turned off
        add_action('delete_post', static function ($postId): void {
            McpRevisions::forget((int) $postId);
        });
    }

    /**
     * Run a callback while one exact approval is on record. Used only by the review step, after it checked the person and the fingerprint.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function granting(int $originalId, int $candidateId, string $fingerprint, int $userId, callable $fn)
    {
        $before = self::$grant;
        self::$grant = ['original_id' => $originalId, 'candidate_id' => $candidateId, 'candidate_fingerprint' => $fingerprint, 'user' => $userId];
        try {
            return $fn();
        } finally {
            self::$grant = $before;
        }
    }

    public function contract_version(): int
    {
        return 1;
    }

    /** @param array<string,mixed> $target */
    public function covers(array $target): bool
    {
        $candidate = (int) ($target['candidate_id'] ?? 0);
        return McpRevisions::enabled() && McpRevisions::touchedBy($candidate) > 0;
    }

    public function policy_version(): string
    {
        return self::POLICY;
    }

    /** @param array<string,mixed> $query */
    public function approval_valid(array $query): bool
    {
        $g = self::$grant;
        return $g !== null
            && $g['user'] === get_current_user_id() && $g['user'] > 0
            && $g['original_id'] === (int) ($query['original_id'] ?? -1)
            && $g['candidate_id'] === (int) ($query['candidate_id'] ?? -1)
            && $g['candidate_fingerprint'] !== '' && hash_equals($g['candidate_fingerprint'], (string) ($query['candidate_fingerprint'] ?? ''))
            && (string) ($query['policy_version'] ?? '') === self::POLICY;
    }
}
