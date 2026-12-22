<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Generation-receipt rows with transient semantics (TTL, read, one-time delete) that can live in the database.
 *
 * WordPress keeps transients only in the object cache when a persistent cache is active, which makes them neither transactional nor guaranteed to survive
 * eviction. Inside a draft write the row is therefore stored in a plugin table so it commits or rolls back with the page. Reads check the table first and
 * fall back to the transient, so receipts created by one-shot flows keep working unchanged.
 */
final class ReceiptStore
{
    private static bool $durable = false;

    /** True while a draft transaction is open: new rows go to the database table. */
    public static function durable(bool $on): void
    {
        self::$durable = $on;
    }

    public static function set(string $receipt, array $row, int $ttl): bool
    {
        if (!self::$durable || !self::available()) {
            return set_transient('taipb_generation_' . $receipt, $row, $ttl);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row must join the open transaction; a cache cannot.
        $done = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (receipt_id, payload, expires_at) VALUES (%s, %s, %d)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires_at = VALUES(expires_at)',
            ConversationStore::receiptTable(), $receipt, serialize($row), time() + $ttl
        ));
        return false !== $done;
    }

    /** @return array<string,mixed>|false false when absent or expired, like get_transient() */
    public static function get(string $receipt)
    {
        if (self::available()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see this connection's uncommitted row and never a cached answer.
            $payload = $wpdb->get_var($wpdb->prepare(
                'SELECT payload FROM %i WHERE receipt_id = %s AND expires_at > %d',
                ConversationStore::receiptTable(), $receipt, time()
            ));
            if (is_string($payload)) {
                $row = unserialize($payload, ['allowed_classes' => false]);
                return is_array($row) ? $row : false;
            }
        }
        return get_transient('taipb_generation_' . $receipt);
    }

    /** True when a live row existed and was removed here, so a replayed acknowledgement cannot consume it twice. */
    public static function delete(string $receipt): bool
    {
        $removed = false;
        if (self::available()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time consumption must be decided by the database row.
            $removed = 1 === $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE receipt_id = %s AND expires_at > %d',
                ConversationStore::receiptTable(), $receipt, time()
            ));
        }
        return delete_transient('taipb_generation_' . $receipt) || $removed;
    }

    private static function available(): bool
    {
        return ConversationStore::ready();
    }
}
