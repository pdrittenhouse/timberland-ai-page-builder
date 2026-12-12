<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\CatalogueIntegrity;
use TimberlandAIPageBuilder\DeveloperResultGate as Gate;
use TimberlandAIPageBuilder\HandoffExport;

final class DeveloperResultGateTest extends TestCase
{
    private const KEY = 'unit-test-mac-key';
    private function base(): array { return ['allowed_in_context' => true, 'inserter' => true, 'generation_supported' => true, 'keywords' => [], 'description' => '', 'parent' => [], 'ancestor' => [], 'allowed_blocks' => []]; }
    /** @return array{0:array,1:array} sealed catalogue and the snapshot it verifies against */
    private function fresh(bool $withNew = true): array
    {
        $blocks = ['acf/hero' => ['id' => 'block:acf/hero', 'name' => 'acf/hero', 'title' => 'Hero'] + $this->base()];
        if ($withNew) {
            $blocks['acf/globe'] = ['id' => 'block:acf/globe', 'name' => 'acf/globe', 'title' => 'Holographic globe visualiser', 'keywords' => ['globe', 'holographic']] + $this->base();
        }
        $snapshot = ['version' => '1.0.0', 'project' => ['job_id' => 'j', 'child' => 'c', 'parent' => 'p'], 'editor' => ['blocks' => $blocks], 'developer' => ['patterns' => []]];
        $state = $snapshot; unset($state['project']['job_id']);
        $catalogue = CatalogueIntegrity::seal(['version' => '1.0.0', 'project' => $snapshot['project'], 'editor' => $snapshot['editor'], 'developer' => $snapshot['developer'], 'source_evidence' => [], 'runtime_snapshot_sha256' => CatalogueIntegrity::digest($state)]);
        return [$catalogue, $snapshot];
    }
    private function analysis(): array
    {
        $entries = ['block:acf/hero' => ['id' => 'block:acf/hero', 'name' => 'acf/hero', 'title' => 'Hero', 'description' => '', 'keywords' => [], 'parent' => [], 'surface' => 'editor']];
        return HandoffExport::prepare(['scope' => 'page', 'selected_patterns' => ['block:acf/hero'], 'sections' => [['index' => 0, 'intent' => 'Hero'], ['index' => 1, 'intent' => 'Holographic globe visualiser']]], $entries, ['catalogue_source' => 'x', 'fingerprint' => str_repeat('1', 64)]);
    }
    private function record(array $analysis, string $fingerprint, array $overrides = []): array
    {
        $checks = array_map(fn($k) => ['kind' => $k, 'status' => 'passed', 'evidence_sha256' => hash('sha256', $k)], ['render', 'accessibility', 'visual', 'performance']);
        return Gate::sign_build_record($overrides + ['record_id' => 'build-1', 'status' => 'passed', 'catalogue_fingerprint' => $fingerprint, 'analysis_sha256' => $analysis['analysis_sha256'], 'registered' => ['block:acf/globe'], 'checks' => $checks], self::KEY);
    }
    private function manifest(array $analysis, string $fingerprint, array $over = []): array
    {
        return $over + ['version' => Gate::VERSION, 'analysis_sha256' => $analysis['analysis_sha256'], 'previous_catalogue_fingerprint' => $analysis['catalogue_fingerprint'], 'fresh_catalogue_fingerprint' => $fingerprint,
            'build_record_id' => 'build-1', 'registered' => ['block:acf/globe'],
            'checks' => array_map(fn($k) => ['kind' => $k, 'status' => 'passed', 'evidence_sha256' => hash('sha256', $k)], ['render', 'accessibility', 'visual', 'performance'])];
    }
    private function decide(?array $manifest = null, ?array $analysis = null, $catalogue = 'fresh', $record = 'good', string $key = self::KEY): array
    {
        $analysis ??= $this->analysis();
        [$fresh, $snapshot] = $this->fresh();
        $manifest ??= $this->manifest($analysis, $fresh['fingerprint']);
        $catalogue = $catalogue === 'fresh' ? [$fresh, $snapshot] : $catalogue;
        $lookup = $record === 'good' ? fn($id) => $this->record($analysis, $fresh['fingerprint']) : $record;
        return Gate::evaluate($manifest, $analysis, $catalogue[0] ?? null, $catalogue[1] ?? null, $lookup, $key);
    }
    private function refusedFor(array $decision, string $needle): void
    {
        self::assertFalse($decision['permitted'], 'must refuse');
        self::assertStringContainsString($needle, implode(' | ', $decision['reasons']));
    }

    public function test_complete_fresh_trusted_result_is_permitted_and_grants_nothing_else(): void
    {
        $d = $this->decide();
        self::assertSame([], $d['reasons']);
        self::assertTrue($d['permitted']);
        self::assertSame('none', $d['authorization']);
        self::assertTrue(array_reduce($d['rematch'], fn($ok, $r) => $ok && $r['ok'], true));
    }
    public function test_missing_fresh_catalogue_refuses(): void { $this->refusedFor($this->decide(null, null, [null, null]), 'No fresh catalogue'); }
    public function test_stale_catalogue_refuses_when_development_was_requested(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $this->refusedFor($this->decide($this->manifest($a, $a['catalogue_fingerprint']), $a), 'not the current one');
        $m = $this->manifest($a, $fresh['fingerprint'], ['previous_catalogue_fingerprint' => str_repeat('9', 64)]);
        $this->refusedFor($this->decide($m, $a), 'different catalogue');
    }
    public function test_unchanged_catalogue_refuses_because_nothing_was_registered(): void
    {
        $a = $this->analysis(); [$fresh, $snap] = $this->fresh();
        $a2 = $a; $a2['catalogue_fingerprint'] = $fresh['fingerprint']; $a2['analysis_sha256'] = HandoffExport::hash($a2);
        $m = $this->manifest($a2, $fresh['fingerprint'], ['previous_catalogue_fingerprint' => $fresh['fingerprint']]);
        $this->refusedFor(Gate::evaluate($m, $a2, $fresh, $snap, fn() => $this->record($a2, $fresh['fingerprint']), self::KEY), 'unchanged');
    }
    public function test_claimed_but_unregistered_artifact_refuses(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $this->refusedFor($this->decide($this->manifest($a, $fresh['fingerprint'], ['registered' => ['block:acf/globe', 'block:acf/invented']]), $a), 'block:acf/invented is claimed but not registered');
    }
    public function test_no_trusted_record_store_or_key_fails_closed(): void
    {
        $this->refusedFor($this->decide(null, null, 'fresh', null), 'No trusted build record store');
        $this->refusedFor($this->decide(null, null, 'fresh', 'good', ''), 'No trusted build record store');
        $this->refusedFor($this->decide(null, null, 'fresh', fn($id) => null), 'No trusted build record exists');
    }
    public function test_forged_build_record_is_not_authentic(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $forged = $this->record($a, $fresh['fingerprint']); $forged['registered'][] = 'block:acf/invented';
        $this->refusedFor($this->decide(null, $a, 'fresh', fn() => $forged), 'not authentic');
        $wrongKey = Gate::sign_build_record($this->record($a, $fresh['fingerprint']), 'attacker-key');
        $this->refusedFor($this->decide(null, $a, 'fresh', fn() => $wrongKey), 'not authentic');
    }
    public function test_record_for_other_catalogue_or_failed_build_refuses(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $this->refusedFor($this->decide(null, $a, 'fresh', fn() => $this->record($a, str_repeat('7', 64))), 'different catalogue or handoff');
        $this->refusedFor($this->decide(null, $a, 'fresh', fn() => $this->record($a, $fresh['fingerprint'], ['status' => 'failed'])), 'did not pass');
    }
    public function test_uploader_cannot_self_certify_render_or_check_results(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $m = $this->manifest($a, $fresh['fingerprint']);
        $m['checks'][0]['evidence_sha256'] = hash('sha256', 'forged');
        $this->refusedFor($this->decide($m, $a), 'render check evidence does not match');
        $m = $this->manifest($a, $fresh['fingerprint']);
        $m['checks'] = array_values(array_filter($m['checks'], fn($c) => $c['kind'] !== 'visual'));
        $this->refusedFor($this->decide($m, $a), 'visual check result is missing');
        $m = $this->manifest($a, $fresh['fingerprint']);
        $m['checks'][1]['status'] = 'failed';
        $this->refusedFor($this->decide($m, $a), 'accessibility check did not pass');
    }
    public function test_manifest_cannot_carry_code_or_exceed_bounds(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $this->refusedFor($this->decide($this->manifest($a, $fresh['fingerprint'], ['install_php' => '<?php system("id");']), $a), 'outside the manifest format');
        $this->refusedFor($this->decide($this->manifest($a, $fresh['fingerprint'], ['summary' => str_repeat('A', 70000)]), $a), 'larger than a bounded manifest');
    }
    public function test_altered_analysis_refuses(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $m = $this->manifest($a, $fresh['fingerprint']);
        $tampered = $a; $tampered['gaps'] = [];
        $this->refusedFor($this->decide($m, $tampered), 'does not bind the handoff analysis');
    }
    public function test_rematch_fails_when_gap_section_is_not_served_by_a_registered_artifact(): void
    {
        $a = $this->analysis(); [$fresh] = $this->fresh();
        $m = $this->manifest($a, $fresh['fingerprint'], ['registered' => ['block:acf/hero']]);
        $record = fn() => $this->record($a, $fresh['fingerprint'], ['registered' => ['block:acf/hero']]);
        $this->refusedFor($this->decide($m, $a, 'fresh', $record), 'Rematch failed for section 2');
    }
    public function test_require_permitted_throws_with_the_reasons(): void
    {
        $a = $this->analysis();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Content application refused');
        Gate::require_permitted([], $a, null, null, null, '');
    }
}
