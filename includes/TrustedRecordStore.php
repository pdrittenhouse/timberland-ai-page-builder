<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Where trusted build records live. Written ONLY by the trusted producer CLI (never from a REST handler); read by
 * DeveloperResultGate::option_lookup() (the WordPress option) or file_lookup() (offline/harness stores).
 */
final class TrustedRecordStore
{
    public const OPTION = 'taipb_trusted_build_records';
    private const MAX_RECORDS = 200;

    /** Offline store: one JSON file, exclusive lock, atomic replace. */
    public static function write_file(string $path, string $id, array $record): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException('The trusted record store directory is not writable.');
        }
        $lock = fopen($path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock the trusted record store.');
        }
        try {
            $all = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
            $all = is_array($all) ? $all : [];
            $all[$id] = $record;
            $all = array_slice($all, -self::MAX_RECORDS, null, true);
            $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, json_encode($all, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false || !chmod($tmp, 0600) || !rename($tmp, $path)) {
                throw new \RuntimeException('Cannot write the trusted record store.');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function file_lookup(string $path): callable
    {
        return static function (string $id) use ($path): ?array {
            $all = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            return is_array($all) && is_array($all[$id] ?? null) ? $all[$id] : null;
        };
    }

    /** The option as the database holds it right now. */
    private static function stored_option(): mixed
    {
        if (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb']) && method_exists($GLOBALS['wpdb'], 'get_var') && function_exists('maybe_unserialize')) {
            $db = $GLOBALS['wpdb'];
            $raw = $db->get_var($db->prepare("SELECT option_value FROM {$db->options} WHERE option_name = %s LIMIT 1", self::OPTION));
            return is_string($raw) ? maybe_unserialize($raw) : null;
        }
        function_exists('wp_cache_delete') && wp_cache_delete(self::OPTION, 'options');
        function_exists('wp_cache_delete') && wp_cache_delete('alloptions', 'options');
        return get_option(self::OPTION, null);
    }

    /** WordPress option store; callable only where WordPress is loaded (the producer's --wp-load mode). autoload=no. */
    public static function write_option(string $id, array $record): void
    {
        if (!function_exists('get_option') || !function_exists('update_option')) {
            throw new \RuntimeException('WordPress is not loaded; use the file store or --wp-load.');
        }
        $all = get_option(self::OPTION, []);
        $all = is_array($all) ? $all : [];
        $all[$id] = $record;
        $all = array_slice($all, -self::MAX_RECORDS, null, true);
        $written = update_option(self::OPTION, $all, false);
        // update_option() returns false BOTH when the write failed and when the stored value was already identical, so its return value
        // cannot say which. Read the row back from the database (not the object cache) and compare the record itself.
        $stored = self::stored_option();
        if (!is_array($stored) || ($stored[$id] ?? null) !== $record) {
            throw new \RuntimeException('The trusted build record was not persisted' . ($written ? ' (read-back differs)' : ' (update_option failed)') . '.');
        }
    }
}
