<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder\Verification;

/** Read-only collector, provisioned outside the worker with an immutable, broker-owned profile. */
final class ProjectMeasurement
{
    private const MAX_FILES = 50000;
    /** 1 GiB. The reviewed parent and child trees are measured COMPLETE, including tracked visual-test baselines (~290 MB); excluding test directories would let executable files hide there. Still a hard bound. */
    private const MAX_BYTES = 1073741824;
    private const MAX_ROWS = 100000;
    private array $profile;
    private array $roots = [];
    private int $files = 0;
    private int $bytes = 0;

    public function __construct(array $profile)
    {
        if (($profile['version'] ?? null) !== 1 || !is_string($profile['job_id'] ?? null)
            || !preg_match('/^[a-z][a-z0-9._:-]{0,127}$/D', $profile['job_id']) || empty($profile['roots'])) {
            throw new \RuntimeException('Invalid collector profile.');
        }
        $this->profile = $profile;
        foreach ($profile['roots'] as $name => $path) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_-]*$/D', $name) || !is_string($path)
                || is_link($path) || !is_dir($path) || ($real = realpath($path)) === false) {
                throw new \RuntimeException('Collector roots must be physical directories.');
            }
            $this->roots[$name] = $real;
        }
        foreach (['source', 'build', 'media', 'reference'] as $category) {
            if (empty($profile[$category]) || !is_array($profile[$category])) {
                throw new \RuntimeException('Missing measured resource category.');
            }
        }
    }

    public function capture(\mysqli $db, string $secret): array
    {
        $measurement = $this->measureFiles();
        $measurement['inputs']['source'] = hash('sha256', $measurement['inputs']['source'] . self::encode($this->profile['runtime'] ?? []));
        $measurement['inputs']['configuration'] = $this->database($db, $secret);
        return $measurement;
    }

    public function measureFiles(): array
    {
        $this->files = 0;
        $this->bytes = 0;
        $inputs = [];
        $counts = [];
        foreach (['source', 'build', 'media', 'reference'] as $category) {
            $before = $this->files;
            $records = [];
            foreach ($this->profile[$category] as $entry) {
                if (!is_array($entry) || !isset($this->roots[$entry['root'] ?? '']) || !is_string($entry['path'] ?? null)) {
                    throw new \RuntimeException('Invalid measured resource.');
                }
                $relative = $entry['path'];
                if (str_starts_with($relative, '/') || str_contains($relative, '\\')
                    || preg_match('#(^|/)\.\.(/|$)#', $relative)) {
                    throw new \RuntimeException('Resource path escapes its root.');
                }
                $path = $this->roots[$entry['root']] . ('' === $relative ? '' : '/' . $relative);
                $logical = $entry['root'] . ('' === $relative ? '' : '/' . $relative);
                if (!file_exists($path) && !is_link($path)) {
                    if (($entry['optional'] ?? false) !== true) {
                        throw new \RuntimeException('Required resource is missing.');
                    }
                    $records[$logical] = ['state' => 'absent'];
                    continue;
                }
                $this->walk($path, $logical, $records, 0, $category);
            }
            ksort($records);
            $inputs[$category] = hash('sha256', self::encode($records));
            $counts[$category] = $this->files - $before;
        }
        return ['inputs' => $inputs, 'files' => $counts, 'bytes_hashed' => $this->bytes,
            'algorithm' => 'project-measurement-1'];
    }

    private function walk(string $path, string $logical, array &$records, int $depth, string $category): void
    {
        if ($depth > 64) {
            throw new \RuntimeException('Resource depth limit exceeded.');
        }
        $parts = explode('/', $logical);
        // These are installed development caches, never deployed runtime resources. The
        // isolated HTTP transport refuses requests for them; vendor runtime code IS measured.
        if (array_intersect($parts, ['.git', 'node_modules', 'test-results', 'playwright-report'])
            || basename($path) === '.DS_Store') {
            return;
        }
        if ($category === 'source' && ($logical === 'wordpress/wp-content/uploads' || str_starts_with($logical, 'wordpress/wp-content/uploads/'))) {
            return; // Measured in media/build, including generated responsive/cache resources.
        }
        if (is_link($path)) {
            $target = realpath($path);
            if ($target === false) {
                throw new \RuntimeException('Dangling measured symlink.');
            }
            $alias = array_search($target, $this->roots, true);
            // A directory link may only point to another independently traversed source root.
            if ($alias === false || !is_dir($target)) {
                throw new \RuntimeException('Unclosed measured symlink.');
            }
            $covered = false;
            foreach ($this->profile['source'] as $entry) {
                if (($entry['root'] ?? '') === $alias && ($entry['path'] ?? null) === '') { $covered = true; }
            }
            if (!$covered) {
                throw new \RuntimeException('Symlink target has no complete source measurement.');
            }
            $records[$logical] = ['state' => 'root-link', 'target' => $alias];
            return;
        }
        if (is_dir($path)) {
            $records[$logical] = ['state' => 'directory', 'mode' => fileperms($path) & 0777];
            $names = scandir($path);
            if (!is_array($names)) { throw new \RuntimeException('Unreadable resource directory.'); }
            foreach ($names as $name) {
                if ($name !== '.' && $name !== '..') { $this->walk($path . '/' . $name, $logical . '/' . $name, $records, $depth + 1, $category); }
            }
            return;
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Non-regular or unreadable measured resource.');
        }
        clearstatcache(true, $path);
        $before = stat($path);
        $hash = hash_file('sha256', $path);
        clearstatcache(true, $path);
        $after = stat($path);
        if ($before === false || $after === false || $hash === false
            || array_intersect_key($before, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime'])) !== array_intersect_key($after, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']))) {
            throw new \RuntimeException('Resource changed during measurement.');
        }
        ++$this->files;
        $this->bytes += $after['size'];
        if ($this->files > self::MAX_FILES || $this->bytes > self::MAX_BYTES) {
            throw new \RuntimeException('Measured project exceeds collector bounds.');
        }
        $records[$logical] = ['state' => 'file', 'sha256' => $hash, 'size' => $after['size'], 'mtime' => $after['mtime'], 'mode' => $after['mode'] & 0777];
    }

    private function database(\mysqli $db, string $secret): string
    {
        $prefix = $this->profile['database']['prefix'] ?? '';
        $name = $this->profile['database']['name'] ?? '';
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $prefix) || !preg_match('/^[a-z][a-z0-9_]*_test$/D', $name)) {
            throw new \RuntimeException('Invalid disposable database identity.');
        }
        if ($db->query('SELECT DATABASE()')->fetch_row()[0] !== $name) {
            throw new \RuntimeException('Wrong collector database.');
        }
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        try {
            $identity = $db->query("SELECT option_value FROM `" . $prefix . "options` WHERE option_name = 'taipb_disposable_job'")->fetch_row();
            if (!is_array($identity) || $identity[0] !== $this->profile['job_id']) {
                throw new \RuntimeException('Disposable database marker mismatch.');
            }
            // These payloads choose filtered versus unfiltered CSS on the NEXT request.
            // Their TTL refresh is bookkeeping, but active record content is render state.
            $selection_timeouts = [];
            $timeout_prefix = '_transient_timeout_timberland_config_classes_';
            $timeouts = $db->query("SELECT option_name, option_value FROM `" . $prefix . "options` WHERE LEFT(option_name, " . strlen($timeout_prefix) . ") = '" . $timeout_prefix . "' LIMIT 100001")->fetch_all(MYSQLI_ASSOC);
            if (count($timeouts) > self::MAX_ROWS) { throw new \RuntimeException('Selection-cache row bound exceeded.'); }
            foreach ($timeouts as $timeout) { $selection_timeouts[$timeout['option_name']] = (int) $timeout['option_value']; }
            $now = time();
            $tables = array_column($db->query('SHOW TABLES')->fetch_all(MYSQLI_NUM), 0);
            sort($tables);
            if (count($tables) > 128) { throw new \RuntimeException('Too many job tables.'); }
            $hash = hash_init('sha256', HASH_HMAC, $secret);
            $rows = 0;
            foreach ($tables as $table) {
                if (!is_string($table) || !preg_match('/^[a-zA-Z0-9_]+$/D', $table) || !str_starts_with($table, $prefix)) {
                    throw new \RuntimeException('Unexpected table outside the job prefix.');
                }
                $schema = $db->query('SHOW CREATE TABLE `' . $table . '`')->fetch_row()[1];
                $schema = preg_replace('/ AUTO_INCREMENT=\d+/', '', $schema);
                hash_update($hash, self::encode([$table, $schema]));
                $digests = [];
                $query = $db->query('SELECT * FROM `' . $table . '`', MYSQLI_USE_RESULT);
                try {
                while (($row = $query->fetch_assoc()) !== null) {
                    if (++$rows > self::MAX_ROWS) { throw new \RuntimeException('Database row bound exceeded.'); }
                    if ($table === $prefix . 'options') {
                        $option = $row['option_name'];
                        if (str_starts_with($option, '_transient_timberland_config_classes_')) {
                            $timeout = $selection_timeouts['_transient_timeout_' . substr($option, strlen('_transient_'))] ?? null;
                            if (null !== $timeout && $timeout < $now) { continue; }
                        } elseif (str_starts_with($option, '_transient_') || str_starts_with($option, '_site_transient_') || $option === 'cron') {
                            continue;
                        } elseif (1 === preg_match('/^(?:taipb_promotion_nonce|taipb_design_receipt)_[a-f0-9]{64}$/D', $option)) {
                            // Consumed promotion nonces and config-only design-reference receipts are destination-owned audit records (exact names only), not project content.
                            continue;
                        }
                    }
                    if ($table === $prefix . 'postmeta' && in_array($row['meta_key'],
                        ['_taipb_check_report', '_taipb_verification_run', '_edit_lock', '_edit_last'], true)) { continue; }
                    ksort($row);
                    $digests[] = hash_hmac('sha256', serialize($row), $secret);
                }
                } finally { $query->free(); }
                sort($digests); // Stable against SELECT order and repeated identical rows.
                hash_update($hash, self::encode($digests));
            }
            return hash_final($hash);
        } finally {
            $db->rollback();
        }
    }

    public static function encode(array $value): string
    {
        // Standalone collector deliberately does not bootstrap WordPress.
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is absent in the collector process.

    }
}
