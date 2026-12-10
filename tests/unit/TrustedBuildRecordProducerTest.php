<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{CatalogueIntegrity,DeveloperResultGate as Gate,HandoffExport,HandoffWorkflow,MatchingPlan,TrustedBuildRecordProducer as Producer,TrustedRecordStore};
use TimberlandAIPageBuilder\Tests\Fixture\HandoffWorld;

/**
 * B3: the trusted producer reads ACTUAL build outputs and check artifacts from disk. Every negative control corrupts the artifact (not the
 * record), and the failure must be the intended one. The full path ends in the real gate with the real record store.
 */
final class TrustedBuildRecordProducerTest extends TestCase
{
    private HandoffWorld $world;
    private array $before;
    private array $after;
    private array $analysis;
    private array $tree = ['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'Globe']]]];
    private const GLOBE = 'twig:@atoms/globe/_globe.tpl.twig';

    protected function setUp(): void
    {
        $this->world = HandoffWorld::create();
        $this->before = $this->world->snapshot();
        $this->after = $this->world->develop($this->before, 'globe');
        $catalogueBefore = $this->world->catalogue($this->before);
        $this->analysis = HandoffExport::prepare_from_catalogue(['scope' => 'section', 'target_text' => 'globe', 'sections' => [['index' => 0, 'intent' => 'Holographic globe visualiser']], 'selected_patterns' => []],
            $catalogueBefore, ['post_id' => 42, 'post_type' => 'page', 'page_content_sha256' => str_repeat('c', 64)]);
    }
    protected function tearDown(): void { $this->world->remove(); }

    private function inputs(array $candidates = [self::GLOBE]): array
    {
        return $this->world->artifacts($this->analysis, $this->tree, $this->world->catalogue($this->after), $this->after, $candidates);
    }
    private function refused(array $in, string $needle): void
    {
        try { Producer::produce($in); self::fail('the producer wrote a record it should have refused'); }
        catch (\RuntimeException $e) { self::assertStringContainsString($needle, $e->getMessage()); }
    }
    private function manifest(array $record): array
    {
        return ['version' => Gate::VERSION, 'analysis_sha256' => $this->analysis['analysis_sha256'], 'previous_catalogue_fingerprint' => $this->analysis['catalogue_fingerprint'],
            'fresh_catalogue_fingerprint' => $record['catalogue_fingerprint'], 'build_record_id' => $record['record_id'], 'registered' => $record['registered'], 'checks' => $record['checks']];
    }
    private function decide(array $manifest, array $record, ?array $operation = null, string $key = 'synthetic-trusted-key-synthetic-trusted-key'): array
    {
        $fresh = $this->world->catalogue($this->after);
        return Gate::evaluate($manifest, $this->analysis, $fresh, $this->after, fn() => $record, $key, $operation ?? ['post_id' => 42, 'tree_sha256' => HandoffWorkflow::tree_sha256($this->tree), 'page_content_sha256' => str_repeat('c', 64)], $this->world->roots);
    }

    public function test_full_path_artifacts_to_record_to_fresh_catalogue_to_gate_permit(): void
    {
        $in = $this->inputs();
        $record = Producer::produce($in);
        self::assertSame('passed', $record['status']);
        self::assertSame([self::GLOBE], $record['registered']);
        self::assertSame(HandoffWorkflow::tree_sha256($this->tree), $record['tree_sha256']);
        self::assertSame($this->analysis['content_fingerprint'], $record['scope_sha256']);
        // The manifest repeats the producer's digests; it cannot certify its own checks.
        $decision = $this->decide($this->manifest($record), $record);
        self::assertSame([], $decision['reasons']);
        self::assertTrue($decision['permitted']);
        self::assertSame('none', $decision['authorization']);
        // Stored through the real store and read back by the gate's lookup.
        $store = $this->world->dir . '/records.json';
        TrustedRecordStore::write_file($store, $record['record_id'], $record);
        self::assertSame($record, TrustedRecordStore::file_lookup($store)('build-1'));
        self::assertSame(0600, fileperms($store) & 0777);
    }

    public function test_the_manifest_cannot_certify_its_own_checks(): void
    {
        $record = Producer::produce($this->inputs());
        $manifest = $this->manifest($record);
        $manifest['checks'][0]['evidence_sha256'] = hash('sha256', 'made up by the developer');
        $d = $this->decide($manifest, $record);
        self::assertFalse($d['permitted']);
        self::assertStringContainsString('check evidence does not match the trusted record', implode(' | ', $d['reasons']));
    }

    public function test_a_record_signed_with_another_key_or_edited_is_not_authentic(): void
    {
        $record = Producer::produce($this->inputs());
        $d = $this->decide($this->manifest($record), $record, null, 'attacker-key-attacker-key-attacker-key');
        self::assertStringContainsString('not authentic', implode(' | ', $d['reasons']));
        $edited = $record; $edited['tree_sha256'] = str_repeat('1', 64);
        $d = $this->decide($this->manifest($record), $edited);
        self::assertStringContainsString('not authentic', implode(' | ', $d['reasons']));
    }

    public function test_missing_key_or_a_short_key_fails_closed(): void
    {
        $in = $this->inputs();
        file_put_contents($in['key_file'], 'short');
        $this->refused($in, 'trusted key file');
        $in['key_file'] = $this->world->dir . '/absent.key';
        $this->refused($in, 'trusted key file');
    }

    public function test_failed_build_or_missing_output_or_changed_output_is_refused(): void
    {
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['exit_code'] = 1; return $b; });
        $this->refused($in, 'build did not succeed');
        $in = $this->inputs(); unlink($this->world->dir . '/art/dist/app.js');
        $this->refused($in, 'does not exist inside its artifact root');
        $in = $this->inputs(); file_put_contents($this->world->dir . '/art/dist/app.css', 'tampered after the build');
        $this->refused($in, 'hash does not match the actual artifact');
        $in = $this->inputs(); file_put_contents($in['build_log'], 'a different log');
        $this->refused($in, 'build log does not match');
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['outputs'] = []; return $b; });
        $this->refused($in, 'lists no output artifacts');
    }

    public function test_build_for_another_handoff_or_catalogue_is_refused(): void
    {
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['subject']['analysis_sha256'] = str_repeat('9', 64); return $b; });
        $this->refused($in, 'not run for this handoff');
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['subject']['fresh_catalogue_fingerprint'] = str_repeat('9', 64); return $b; });
        $this->refused($in, 'not run for this handoff');
    }

    public function test_failed_check_writes_a_failed_record_the_gate_refuses(): void
    {
        $in = $this->inputs(); $this->world->rewrite($in['checks'][2], function ($c) { $c['status'] = 'failed'; return $c; });
        $record = Producer::produce($in);
        self::assertSame('failed', $record['status']);
        $d = $this->decide($this->manifest($record), $record);
        self::assertStringContainsString('The trusted build did not pass', implode(' | ', $d['reasons']));
    }

    public function test_missing_check_or_tampered_evidence_or_checks_run_on_another_tree_are_refused(): void
    {
        $in = $this->inputs(); array_pop($in['checks']);
        $this->refused($in, 'Required check results are missing: performance');
        $in = $this->inputs(); file_put_contents($this->world->dir . '/evidence/render.txt', 'edited evidence');
        $this->refused($in, 'evidence is missing or does not match');
        $in = $this->inputs(); $this->world->rewrite($in['checks'][0], function ($c) { $c['subject']['tree_sha256'] = HandoffWorkflow::tree_sha256(['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'Other']]]]); return $c; });
        $this->refused($in, 'render check was not run against this build, block tree');
        $in = $this->inputs(); $this->world->rewrite($in['checks'][1], function ($c) { $c['subject']['target_post_id'] = 43; return $c; });
        $this->refused($in, 'accessibility check was not run against');
    }

    public function test_hash_mismatch_between_tree_file_and_checks_is_refused(): void
    {
        $in = $this->inputs();
        $this->world->rewrite($in['tree'], function ($t) { $t['blocks'][0]['data']['card_title'] = 'Swapped after the checks ran'; return $t; });
        $this->refused($in, 'check was not run against this build, block tree');
    }

    public function test_different_candidate_is_refused(): void
    {
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['candidates'][0]['id'] = 'twig:@atoms/invented/_invented.tpl.twig'; return $b; });
        $this->refused($in, 'not registered in the fresh catalogue');
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['candidates'][0]['source_sha256'] = str_repeat('4', 64); return $b; });
        $this->refused($in, 'with the source the build recorded');
        $in = $this->inputs(); $this->world->rewrite($in['build_result'], function ($b) { $b['candidates'] = []; return $b; });
        $this->refused($in, 'must list the candidate artifacts');
        // checks that ran for a different candidate set
        $in = $this->inputs(); $this->world->rewrite($in['checks'][0], function ($c) { $c['subject']['candidates'] = ['block:acf/real']; return $c; });
        $this->refused($in, 'render check was not run against this build');
    }

    public function test_stale_or_forged_fresh_catalogue_is_refused(): void
    {
        // Unchanged since the handoff: nothing was registered.
        $in = $this->world->artifacts($this->analysis, $this->tree, $this->world->catalogue($this->before), $this->before, ['twig:@atoms/button/_button.tpl.twig']);
        $this->refused($in, 'unchanged since the handoff');
        // A resealed forgery of the fresh catalogue.
        $in = $this->inputs();
        $this->world->rewrite($in['catalogue'], function ($c) { $c['developer']['patterns'][0]['name'] = 'forged'; return CatalogueIntegrity::seal($c); });
        $this->refused($in, 'differs from the actual resolver snapshot');
        // The catalogue no longer matches the snapshot it claims.
        $in = $this->inputs(); $this->world->rewrite($in['snapshot'], function ($s) { $s['project']['child'] = 'inactive-theme'; return $s; });
        $this->refused($in, 'registry snapshot changed');
        // A different project.
        $other = $this->world->snapshot(); $other['project']['child'] = 'other-theme'; $other = $this->world->develop($other, 'globe2');
        $in = $this->world->artifacts($this->analysis, $this->tree, $this->world->catalogue($other), $other, ['twig:@atoms/globe2/_globe2.tpl.twig']);
        $this->refused($in, 'different project');
    }

    public function test_a_stale_or_replayed_record_for_another_handoff_or_tree_fails_the_gate(): void
    {
        $record = Producer::produce($this->inputs());
        // Another analysis (e.g. prepared again after more content changed) cannot reuse the record.
        $other = HandoffExport::prepare_from_catalogue(['scope' => 'section', 'target_text' => 'globe', 'sections' => [['index' => 0, 'intent' => 'Holographic globe visualiser'], ['index' => 1, 'intent' => 'Footer']], 'selected_patterns' => []],
            $this->world->catalogue($this->before), ['post_id' => 42, 'post_type' => 'page', 'page_content_sha256' => str_repeat('c', 64)]);
        $fresh = $this->world->catalogue($this->after);
        $d = Gate::evaluate(['analysis_sha256' => $other['analysis_sha256']] + $this->manifest($record), $other, $fresh, $this->after, fn() => $record, 'synthetic-trusted-key-synthetic-trusted-key',
            ['post_id' => 42, 'tree_sha256' => HandoffWorkflow::tree_sha256($this->tree), 'page_content_sha256' => str_repeat('c', 64)], $this->world->roots);
        self::assertStringContainsString('different catalogue or handoff', implode(' | ', $d['reasons']));
        self::assertStringContainsString('different scope or region', implode(' | ', $d['reasons']));
        // Same handoff, different tree.
        $d = $this->decide($this->manifest($record), $record, ['post_id' => 42, 'tree_sha256' => HandoffWorkflow::tree_sha256(['blocks' => [['block' => 'acf/card']]]), 'page_content_sha256' => str_repeat('c', 64)]);
        self::assertStringContainsString('different block tree', implode(' | ', $d['reasons']));
        // Same handoff and tree, different page.
        $d = $this->decide($this->manifest($record), $record, ['post_id' => 43, 'tree_sha256' => HandoffWorkflow::tree_sha256($this->tree), 'page_content_sha256' => str_repeat('c', 64)]);
        self::assertStringContainsString('different target', implode(' | ', $d['reasons']));
        // Page content moved on.
        $d = $this->decide($this->manifest($record), $record, ['post_id' => 42, 'tree_sha256' => HandoffWorkflow::tree_sha256($this->tree), 'page_content_sha256' => str_repeat('d', 64)]);
        self::assertStringContainsString('stale analysis', implode(' | ', $d['reasons']));
    }

    public function test_cli_is_an_operator_tool_it_writes_the_store_and_refuses_without_acknowledgement_or_with_a_loose_key(): void
    {
        $in = $this->inputs();
        $store = $this->world->dir . '/cli-records.json';
        $args = ['--record-id', 'build-1', '--key-file', $in['key_file'], '--analysis', $in['analysis'], '--tree', $in['tree'], '--build-result', $in['build_result'], '--artifact-root', $in['artifact_root'],
            '--build-log', $in['build_log'], '--evidence-root', $in['evidence_root'], '--catalogue', $in['catalogue'], '--snapshot', $in['snapshot'], '--roots', $in['roots'], '--store-file', $store];
        foreach ($in['checks'] as $check) { $args[] = '--check'; $args[] = $check; }
        $run = function (array $extra) use ($args): array {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/handoff/produce-build-record.php');
            foreach (array_merge($extra, $args) as $a) { $cmd .= ' ' . escapeshellarg($a); }
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
            return ['exit' => proc_close($p), 'out' => $out, 'err' => $err];
        };
        $refused = $run([]);
        self::assertSame(1, $refused['exit']); self::assertStringContainsString('synthetic-only', $refused['err']); self::assertFileDoesNotExist($store);
        chmod($in['key_file'], 0644);
        $loose = $run(['--synthetic-only']);
        self::assertSame(1, $loose['exit']); self::assertStringContainsString('private (mode 0600)', $loose['err']); self::assertFileDoesNotExist($store);
        chmod($in['key_file'], 0600);
        $ok = $run(['--synthetic-only']);
        self::assertSame(0, $ok['exit'], $ok['err']);
        $summary = json_decode($ok['out'], true);
        self::assertSame('passed', $summary['status']);
        self::assertStringNotContainsString('synthetic-trusted-key', $ok['out'] . $ok['err'], 'the key is never printed');
        self::assertArrayNotHasKey('mac', $summary);
        $stored = TrustedRecordStore::file_lookup($store)('build-1');
        self::assertSame($summary['checks'], $stored['checks']);
        // The record the CLI wrote is authentic for the gate.
        $d = $this->decide($this->manifest($stored), $stored);
        self::assertTrue($d['permitted'], implode(' | ', $d['reasons']));
        // A failed check: exit 3, auditable failed record, gate refuses.
        $this->world->rewrite($in['checks'][0], function ($c) { $c['status'] = 'failed'; return $c; });
        $failed = $run(['--synthetic-only']);
        self::assertSame(3, $failed['exit']);
        self::assertSame('failed', TrustedRecordStore::file_lookup($store)('build-1')['status']);
        // A corrupted artifact: exit 1, and the previous record is not silently replaced by a pass.
        file_put_contents($this->world->dir . '/art/dist/app.css', 'tampered');
        $broken = $run(['--synthetic-only']);
        self::assertSame(1, $broken['exit']); self::assertStringContainsString('does not match the actual artifact', $broken['err']);
        self::assertSame('failed', TrustedRecordStore::file_lookup($store)('build-1')['status']);
    }

    public function test_the_producer_is_not_reachable_from_rest_or_php_web_code(): void
    {
        $rest = file_get_contents(dirname(__DIR__, 2) . '/includes/RestController.php');
        foreach (['TrustedBuildRecordProducer', 'sign_build_record', 'TrustedRecordStore::write', 'update_option'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $rest, 'no REST handler may sign or write trusted records');
        }
        $cli = file_get_contents(dirname(__DIR__, 2) . '/tools/handoff/produce-build-record.php');
        self::assertStringContainsString("PHP_SAPI !== 'cli'", $cli);
        // Only the CLI and tests call the signing helper.
        $callers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/includes')) as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && str_contains(file_get_contents($f->getPathname()), 'sign_build_record(')) { $callers[] = $f->getFilename(); }
        }
        sort($callers);
        self::assertSame(['DeveloperResultGate.php', 'TrustedBuildRecordProducer.php'], $callers);
    }
}
