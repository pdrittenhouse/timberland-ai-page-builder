<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Generation-receipt rows with transient semantics (TTL, read, one-time delete) that live in the database whenever the conversation schema is installed.
 *
 * WordPress keeps transients only in the object cache when a persistent cache is active, which makes them neither transactional nor guaranteed to survive
 * eviction. Rows in a plugin table commit or roll back with a draft write and are never evicted. Receipts created before the table existed are still
 * transients: reads fall back to them (from the shared cache while a draft transaction is isolated from it) and deleting one consumes it.
 */
final class ReceiptStore
{
    public static function set(string $receipt, array $row, int $ttl): bool
    {
        if (!self::available()) {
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
        if (ObjectCacheQuarantine::active()) {
            [$found, $value] = ObjectCacheQuarantine::peekOriginal('taipb_generation_' . $receipt, 'transient');
            return $found ? $value : false;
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
        if (!$removed && ObjectCacheQuarantine::active()) {
            // Consumed in the isolated cache, which records the deletion and applies it to the shared cache after commit.
            [$found] = ObjectCacheQuarantine::peekOriginal('taipb_generation_' . $receipt, 'transient');
            delete_transient('taipb_generation_' . $receipt);
            return $found;
        }
        return delete_transient('taipb_generation_' . $receipt) || $removed;
    }

    private static function available(): bool
    {
        return ConversationStore::ready();
    }
}
