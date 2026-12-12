<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{HandoffExport,TrustedRecordStore};
use TimberlandAIPageBuilder\Tests\Fixture\HandoffWorld;

/**
 * C: the trusted producer's --wp-load mode must prove the root is a PROVISIONED disposable environment before the loader is included.
 * Real CLI processes run against SYNTHETIC roots built here (never a real wp-config.php). A marker file is the observable side effect of
 * "the loader executed": every refusal control asserts the marker does not exist.
 */
require_once dirname(__DIR__, 2) . '/tools/handoff/DisposableRootGuard.php';

final class ProducerBootstrapGuardTest extends TestCase
{
    private HandoffWorld $world;
    private array $analysis;
    private array $after;
    private const JOB = 'p2-synthetic-job-0001';
    private const KEY = 'synthetic-trusted-key-synthetic-trusted-key';
    private array $tree = ['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'Globe']]]];

    protected function setUp(): void
    {
        $this->world = HandoffWorld::create();
        $before = $this->world->snapshot();
        $this->after = $this->world->develop($before, 'globe');
        $this->analysis = HandoffExport::prepare_from_catalogue(['scope' => 'section', 'target_text' => 'globe', 'sections' => [['index' => 0, 'intent' => 'Holographic globe visualiser']], 'selected_patterns' => []],
            $this->world->catalogue($before), ['post_id' => 42, 'post_type' => 'page', 'page_content_sha256' => str_repeat('c', 64)]);
    }
    protected function tearDown(): void { $this->world->remove(); }

    private function php(array $argv): array
    {
        $cmd = escapeshellarg(PHP_BINARY);
        foreach ($argv as $a) { $cmd .= ' ' . escapeshellarg($a); }
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        return ['exit' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    /** A synthetic WordPress root. The loader leaves a marker, reads constants from a JSON file and keeps options in a JSON file. */
    private function root(string $name, string $db = 'phase2_test', string $job = self::JOB, bool $runtimeDb = true): string
    {
        $root = $this->world->dir . '/' . $name;
        mkdir($root, 0700);
        file_put_contents($root . '/wp-config.php', "<?php\ndefine('DB_NAME','$db'); define('DB_HOST','db'); define('TAIPB_ISOLATED_VERIFICATION',true); define('TAIPB_DISPOSABLE_JOB','$job');\n\$table_prefix='p2_';\n");
        file_put_contents($root . '/wp-load.php', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/../loader-ran-' . basename(__DIR__), 'ran', FILE_APPEND);
define('ABSPATH', __DIR__ . '/');
$c = json_decode(file_get_contents(__DIR__ . '/runtime-constants.json'), true);
foreach ($c as $k => $v) { define($k, $v); }
function get_option($n, $d = false) { $f = __DIR__ . '/options.json'; $a = is_file($f) ? json_decode(file_get_contents($f), true) : []; return $a[$n] ?? $d; }
function update_option($n, $v, $autoload = null) {
    if (is_file(__DIR__ . '/fail-writes')) { return false; }
    $f = __DIR__ . '/options.json'; $a = is_file($f) ? json_decode(file_get_contents($f), true) : []; $a[$n] = $v; file_put_contents($f, json_encode($a)); return true;
}
PHP);
        file_put_contents($root . '/runtime-constants.json', json_encode(['DB_NAME' => $runtimeDb ? 'phase2_test' : 'production_db', 'DB_HOST' => 'db', 'TAIPB_ISOLATED_VERIFICATION' => true, 'TAIPB_DISPOSABLE_JOB' => $job]));
        file_put_contents($root . '/options.json', json_encode(['taipb_disposable_job' => $job]));
        return realpath($root);
    }
    private function provision(string $root, string $job = self::JOB): array
    {
        $key = $this->world->dir . '/key/trusted.key';
        is_file($key) || ($this->world->write('key/trusted.key', self::KEY) && chmod($key, 0600));
        return $this->php([dirname(__DIR__, 2) . '/tools/handoff/provision-disposable-root.php', '--root', $root, '--seen-as', $root, '--job', $job, '--key-file', $key]);
    }
    private function produce(string $root, string $job = self::JOB, ?string $expectedRoot = null): array
    {
        $in = $this->world->artifacts($this->analysis, $this->tree, $this->world->catalogue($this->after), $this->after, ['twig:@atoms/globe/_globe.tpl.twig']);
        $argv = [dirname(__DIR__, 2) . '/tools/handoff/produce-build-record.php', '--synthetic-only', '--record-id', 'build-1', '--key-file', $in['key_file'], '--analysis', $in['analysis'], '--tree', $in['tree'],
            '--build-result', $in['build_result'], '--artifact-root', $in['artifact_root'], '--build-log', $in['build_log'], '--evidence-root', $in['evidence_root'], '--catalogue', $in['catalogue'],
            '--snapshot', $in['snapshot'], '--roots', $in['roots'], '--wp-load', $root . '/wp-load.php', '--expected-root', $expectedRoot ?? $root, '--job-id', $job];
        foreach ($in['checks'] as $check) { $argv[] = '--check'; $argv[] = $check; }
        return $this->php($argv);
    }
    private function marker(string $root): string { return $this->world->dir . '/loader-ran-' . basename($root); }
    private function options(string $root): array { return json_decode((string) file_get_contents($root . '/options.json'), true); }

    public function test_properly_provisioned_synthetic_wordpress_succeeds_and_persists_an_authentic_record(): void
    {
        $root = $this->root('wp-good');
        $prov = $this->provision($root);
        self::assertSame(0, $prov['exit'], $prov['err']);
        $run = $this->produce($root);
        self::assertSame(0, $run['exit'], $run['err']);
        self::assertFileExists($this->marker($root), 'the loader ran only after the guard accepted the root');
        $stored = $this->options($root)['taipb_trusted_build_records']['build-1'];
        self::assertSame('passed', $stored['status']);
        self::assertSame(hash_hmac('sha256', \TimberlandAIPageBuilder\CatalogueIntegrity::digest(array_diff_key($stored, ['mac' => 1])), self::KEY), $stored['mac']);
    }

    public function test_an_unprovisioned_fake_loader_is_refused_before_its_side_effect_runs(): void
    {
        $root = $this->root('wp-fake');       // looks right, carries a marker side effect, was never provisioned
        $run = $this->produce($root);
        self::assertSame(1, $run['exit']);
        self::assertStringContainsString('not provisioned', $run['err']);
        self::assertFileDoesNotExist($this->marker($root), 'the loader must not execute');
        self::assertArrayNotHasKey('taipb_trusted_build_records', $this->options($root));
        // a /tmp location and the --synthetic-only flag (both present) are not identity
        self::assertStringStartsWith(sys_get_temp_dir() === '/tmp' ? '/tmp' : '/', $root);
    }

    public function test_wrong_root_wrong_job_and_edited_files_refuse_without_executing_or_writing(): void
    {
        $good = $this->root('wp-a');
        self::assertSame(0, $this->provision($good)['exit']);
        // 1. wrong job asserted by the caller
        $r = $this->produce($good, 'p2-some-other-job-0002');
        self::assertSame(1, $r['exit']); self::assertStringContainsString('different job', $r['err']);
        // 2. caller names a different expected root
        $r = $this->produce($good, self::JOB, '/web');
        self::assertSame(1, $r['exit']); self::assertStringContainsString('different root', $r['err']);
        // 3. a valid receipt copied next to a different loader (hash mismatch) -- the fake carries its own marker
        $copy = $this->root('wp-b');
        copy($good . '/' . \DisposableRootGuard::RECEIPT, $copy . '/' . \DisposableRootGuard::RECEIPT);
        $r = $this->produce($copy);
        self::assertSame(1, $r['exit']); self::assertStringContainsString('different root', $r['err']);
        // 4. the receipt rewritten to name the copy's root: authentic MAC no longer holds
        $receipt = json_decode((string) file_get_contents($good . '/' . \DisposableRootGuard::RECEIPT), true);
        $receipt['root'] = $copy;
        file_put_contents($copy . '/' . \DisposableRootGuard::RECEIPT, json_encode($receipt));
        $r = $this->produce($copy);
        self::assertSame(1, $r['exit']); self::assertStringContainsString('not authentic', $r['err']);
        // 5. loader edited after provisioning
        file_put_contents($good . '/wp-load.php', "\n// edited", FILE_APPEND);
        $r = $this->produce($good);
        self::assertSame(1, $r['exit']); self::assertStringContainsString('differs from what was provisioned', $r['err']);
        foreach ([$good, $copy] as $root) {
            self::assertFileDoesNotExist($this->marker($root));
            self::assertArrayNotHasKey('taipb_trusted_build_records', $this->options($root));
        }
    }

    public function test_non_disposable_database_configurations_refuse_without_writes(): void
    {
        // The provisioner will not mark a config that names another database...
        $prod = $this->root('wp-prod', 'production_db');
        $p = $this->provision($prod);
        self::assertSame(1, $p['exit']); self::assertStringContainsString('DB_NAME', $p['err']);
        self::assertFileDoesNotExist($prod . '/' . \DisposableRootGuard::RECEIPT);
        // ...a config edited AFTER provisioning no longer matches the receipt...
        $edited = $this->root('wp-edited');
        self::assertSame(0, $this->provision($edited)['exit']);
        file_put_contents($edited . '/wp-config.php', str_replace('phase2_test', 'production_db', (string) file_get_contents($edited . '/wp-config.php')));
        $r = $this->produce($edited);
        self::assertSame(1, $r['exit']); self::assertStringContainsString('differs from what was provisioned', $r['err']);
        self::assertFileDoesNotExist($this->marker($edited));
        // ...and a provisioned root whose LOADED site is not the fixture is refused after load, before any option write.
        $runtime = $this->root('wp-runtime', 'phase2_test', self::JOB, false);
        self::assertSame(0, $this->provision($runtime)['exit']);
        $r = $this->produce($runtime);
        self::assertSame(1, $r['exit']); self::assertStringContainsString('not the identified disposable fixture', $r['err']);
        self::assertArrayNotHasKey('taipb_trusted_build_records', $this->options($runtime));
        // a non-disposable job identity is refused by the provisioner and by the producer
        $other = $this->root('wp-prodjob', 'phase2_test', 'production-site');
        $p = $this->provision($other, 'production-site');
        self::assertSame(1, $p['exit']);
        $r = $this->produce($other, 'production-site');
        self::assertSame(1, $r['exit']); self::assertStringContainsString('not a disposable job identity', $r['err']);
        self::assertFileDoesNotExist($this->marker($other));
    }

    public function test_option_persistence_failure_is_detected_even_when_the_loader_reports_nothing(): void
    {
        $root = $this->root('wp-failing');
        self::assertSame(0, $this->provision($root)['exit']);
        touch($root . '/fail-writes');
        $r = $this->produce($root);
        self::assertSame(1, $r['exit']);
        self::assertStringContainsString('not persisted', $r['err']);
        self::assertArrayNotHasKey('taipb_trusted_build_records', $this->options($root));
    }

    public function test_write_option_distinguishes_an_unchanged_value_from_a_failed_write(): void
    {
        Monkey\setUp();
        try {
            $db = [];
            Functions\when('get_option')->alias(function ($n, $d = false) use (&$db) { return $db[$n] ?? $d; });
            Functions\when('wp_cache_delete')->justReturn(true);
            // first write persists
            Functions\when('update_option')->alias(function ($n, $v) use (&$db) { $db[$n] = $v; return true; });
            TrustedRecordStore::write_option('r1', ['a' => 1]);
            // identical rewrite: update_option reports false (unchanged) but the record IS stored, so this is not an error
            Functions\when('update_option')->justReturn(false);
            TrustedRecordStore::write_option('r1', ['a' => 1]);
            // a different record with a failing write: update_option false and the row does not hold it
            try { TrustedRecordStore::write_option('r2', ['b' => 2]); self::fail('a failed write passed'); }
            catch (\RuntimeException $e) { self::assertStringContainsString('not persisted', $e->getMessage()); }
            // a write that claims success but stored something else
            Functions\when('update_option')->alias(function ($n, $v) use (&$db) { $db[$n] = []; return true; });
            try { TrustedRecordStore::write_option('r3', ['c' => 3]); self::fail('a lying write passed'); }
            catch (\RuntimeException $e) { self::assertStringContainsString('not persisted', $e->getMessage()); }
        } finally { Monkey\tearDown(); }
    }
}
