<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Short-lived store for prepared MCP changes (page drafts and patterns share it): the exact proposal is kept server-side for a while, per person,
 * under an id the client holds. One waiting list and one hourly write counter per person, whatever kind of change it is.
 */
final class McpPrepared
{
    public const TTL = 1800;
    public const MAX_PENDING = 10;
    public const HOURLY_LIMIT = 30;

    public static function key(int $uid, string $id): string
    {
        return 'taipb_mcp_prep_' . $uid . '_' . $id;
    }

    private static function indexKey(int $uid): string
    {
        return 'taipb_mcp_prepx_' . $uid;
    }

    /** @return array<string,int> prepared id => expiry, expired ones dropped */
    public static function pending(int $uid): array
    {
        $index = get_transient(self::indexKey($uid));
        $now = time();
        return is_array($index) ? array_filter($index, static fn($t): bool => is_int($t) && $t > $now) : [];
    }

    public static function full(int $uid): bool
    {
        return count(self::pending($uid)) >= self::MAX_PENDING;
    }

    /** @param array<string,mixed> $record */
    public static function put(int $uid, string $id, array $record): void
    {
        set_transient(self::key($uid, $id), $record, self::TTL);
        $pending = self::pending($uid);
        $pending[$id] = time() + self::TTL;
        set_transient(self::indexKey($uid), $pending, self::TTL);
    }

    /** @return array<string,mixed>|null */
    public static function get(int $uid, string $id): ?array
    {
        $record = get_transient(self::key($uid, $id));
        return is_array($record) ? $record : null;
    }

    public static function forget(int $uid, string $id): void
    {
        delete_transient(self::key($uid, $id));
        $waiting = self::pending($uid);
        unset($waiting[$id]);
        set_transient(self::indexKey($uid), $waiting, self::TTL);
    }

    public static function overLimit(int $uid): bool
    {
        $limit = (int) apply_filters('taipb_mcp_draft_hourly_limit', self::HOURLY_LIMIT);
        return (int) get_transient('taipb_mcp_writes_' . $uid) >= $limit;
    }

    public static function countWrite(int $uid): void
    {
        $key = 'taipb_mcp_writes_' . $uid;
        set_transient($key, (int) get_transient($key) + 1, HOUR_IN_SECONDS); // a plain, conservative cap; the window restarts with each write
    }
}
