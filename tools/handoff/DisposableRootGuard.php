<?php
/**
 * Pre-bootstrap guard for the trusted producer's --wp-load mode. Standalone: it must run BEFORE any caller-supplied PHP is included,
 * so it uses nothing from WordPress, the autoloader or the plugin.
 *
 * Identity comes from the PROVISIONER, not the caller. The provisioning step (tools/handoff/provision-disposable-root.php) writes
 * `taipb-provisioning.json` into the disposable WordPress root, bound by HMAC to a separately provisioned key to: the job id, the path
 * the producer will see the root at, the exact bytes of wp-load.php and wp-config.php, and the fixture database identity. The producer
 * refuses (before `require`) unless the receipt authenticates, the root and job it was told to expect match, both files are
 * byte-identical to what was provisioned, and wp-config.php (read as text, never executed) names the fixture database and the job.
 * A /tmp location or a --synthetic-only flag proves nothing here.
 */
declare(strict_types=1);

final class DisposableRootGuard
{
    public const RECEIPT = 'taipb-provisioning.json';
    public const VERSION = 'taipb-disposable-root/1';
    public const DB_HOST = 'db';
    public const DB_NAME = 'phase2_test';
    public const JOB_PATTERN = '/^p2-[A-Za-z0-9-]{8,80}$/D';

    public static function digest(array $receipt): string
    {
        unset($receipt['mac']);
        ksort($receipt);
        return json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function key(string $keyFile): string
    {
        $real = realpath($keyFile);
        $key = $real && is_file($real) && filesize($real) <= 4096 ? trim((string) file_get_contents($real)) : '';
        if (strlen($key) < 32) {
            throw new RuntimeException('The provisioning key is missing or too short.');
        }
        return $key;
    }

    /** Where WordPress finds wp-config.php for a root: the root itself, else its parent. */
    public static function config_path(string $root): ?string
    {
        foreach ([$root . '/wp-config.php', dirname($root) . '/wp-config.php'] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** Provisioner side: writes the receipt. $seenAs is the path the producer will see the root at (e.g. /web inside the container). */
    public static function provision(string $root, string $seenAs, string $job, string $keyFile): array
    {
        $root = (string) realpath($root);
        $config = self::config_path($root);
        if ($root === '' || !is_file($root . '/wp-load.php') || $config === null) {
            throw new RuntimeException('The root has no wp-load.php/wp-config.php to provision.');
        }
        $receipt = ['version' => self::VERSION, 'job' => $job, 'root' => $seenAs, 'db_host' => self::DB_HOST, 'db_name' => self::DB_NAME,
            'wp_load_sha256' => hash_file('sha256', $root . '/wp-load.php'), 'wp_config_sha256' => hash_file('sha256', $config)];
        self::check_config($config, $job);
        $receipt['mac'] = hash_hmac('sha256', self::digest($receipt), self::key($keyFile));
        if (file_put_contents($root . '/' . self::RECEIPT, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            throw new RuntimeException('Cannot write the provisioning receipt.');
        }
        return $receipt;
    }

    /** wp-config.php read as TEXT. Every identity constant must be defined exactly as the fixture defines it. */
    public static function check_config(string $configFile, string $job): void
    {
        $text = (string) file_get_contents($configFile);
        $defined = static function (string $name) use ($text): array {
            preg_match_all('/define\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]\s*,\s*(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\'|(true|false))\s*\)/', $text, $m, PREG_SET_ORDER);
            return array_map(static fn($row) => ($row[3] ?? '') !== '' ? $row[3] : (($row[1] ?? '') !== '' ? $row[1] : ($row[2] ?? '')), $m);
        };
        $expect = ['DB_HOST' => self::DB_HOST, 'DB_NAME' => self::DB_NAME, 'TAIPB_ISOLATED_VERIFICATION' => 'true', 'TAIPB_DISPOSABLE_JOB' => $job];
        foreach ($expect as $name => $value) {
            if ($defined($name) !== [$value]) {
                throw new RuntimeException("Refused: wp-config.php does not define $name as the disposable fixture requires.");
            }
        }
        if (!preg_match('/\$table_prefix\s*=\s*[\'"]p2_[\'"]\s*;/', $text)) {
            throw new RuntimeException('Refused: wp-config.php does not use the fixture table prefix.');
        }
    }

    /** Producer side. Throws BEFORE the caller-supplied loader is included. Returns the verified job id. */
    public static function require_provisioned(string $wpLoad, string $expectedRoot, string $expectedJob, string $keyFile): string
    {
        $load = realpath($wpLoad);
        if ($load === false || basename($load) !== 'wp-load.php') {
            throw new RuntimeException('Refused: --wp-load must name an existing wp-load.php.');
        }
        if (!preg_match(self::JOB_PATTERN, $expectedJob)) {
            throw new RuntimeException('Refused: --job-id is not a disposable job identity.');
        }
        $root = dirname($load);
        $file = $root . '/' . self::RECEIPT;
        $receipt = is_file($file) && !is_link($file) && filesize($file) <= 8192 ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($receipt) || ($receipt['version'] ?? null) !== self::VERSION || !is_string($receipt['mac'] ?? null)) {
            throw new RuntimeException('Refused: the WordPress root was not provisioned as a disposable environment (no provisioning receipt).');
        }
        if (!hash_equals(hash_hmac('sha256', self::digest($receipt), self::key($keyFile)), $receipt['mac'])) {
            throw new RuntimeException('Refused: the provisioning receipt is not authentic.');
        }
        if (($receipt['root'] ?? null) !== $expectedRoot || $root !== $expectedRoot) {
            throw new RuntimeException('Refused: the provisioning receipt belongs to a different root.');
        }
        if (($receipt['job'] ?? null) !== $expectedJob) {
            throw new RuntimeException('Refused: the provisioning receipt belongs to a different job.');
        }
        if (($receipt['db_host'] ?? null) !== self::DB_HOST || ($receipt['db_name'] ?? null) !== self::DB_NAME) {
            throw new RuntimeException('Refused: the receipt does not name the disposable fixture database.');
        }
        $config = self::config_path($root);
        if ($config === null || !hash_equals((string) $receipt['wp_load_sha256'], (string) hash_file('sha256', $load)) || !hash_equals((string) $receipt['wp_config_sha256'], (string) hash_file('sha256', $config))) {
            throw new RuntimeException('Refused: wp-load.php or wp-config.php differs from what was provisioned.');
        }
        self::check_config($config, $expectedJob);
        return $expectedJob;
    }

    /** After the loader ran, before any option write: the LOADED site must be the fixture, not merely what the files said. */
    public static function require_loaded_identity(string $job): void
    {
        $ok = defined('DB_HOST') && constant('DB_HOST') === self::DB_HOST && defined('DB_NAME') && constant('DB_NAME') === self::DB_NAME
            && defined('TAIPB_ISOLATED_VERIFICATION') && true === constant('TAIPB_ISOLATED_VERIFICATION')
            && defined('TAIPB_DISPOSABLE_JOB') && constant('TAIPB_DISPOSABLE_JOB') === $job
            && function_exists('get_option') && get_option('taipb_disposable_job') === $job;
        if (!$ok) {
            throw new RuntimeException('Refused: the loaded WordPress is not the identified disposable fixture; nothing was written.');
        }
    }
}
