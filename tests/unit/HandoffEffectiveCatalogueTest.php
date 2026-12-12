<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{CatalogueIntegrity,HandoffCatalogue,HandoffExport,ProjectCatalogueBuilder};
use TimberlandAIPageBuilder\Tests\Fixture\HandoffWorld;

/**
 * B1: the handoff is derived from the ACTUAL project/registry snapshot, built and verified as a sealed effective catalogue,
 * not from the generation manifest.
 */
final class HandoffEffectiveCatalogueTest extends TestCase
{
    private HandoffWorld $world;
    protected function setUp(): void { $this->world = HandoffWorld::create(); }
    protected function tearDown(): void { $this->world->remove(); }
    private function fixture(): string { return dirname(__DIR__) . '/fixtures/catalogue'; }

    public function test_server_built_catalogue_equals_the_framework_built_one_where_the_verifier_looks(): void
    {
        $snapshot = $this->world->snapshot();
        $built = $this->world->catalogue($snapshot);
        $real = json_decode(file_get_contents($this->fixture() . '/catalogue.json'), true);
        CatalogueIntegrity::verify($built, $this->world->roots, $snapshot);
        self::assertSame(CatalogueIntegrity::digest($real['developer']), CatalogueIntegrity::digest($built['developer']), 'developer section identical to the framework builder');
        self::assertSame(CatalogueIntegrity::digest($real['editor']), CatalogueIntegrity::digest($built['editor']));
        self::assertSame($real['runtime_snapshot_sha256'], $built['runtime_snapshot_sha256']);
        self::assertSame(CatalogueIntegrity::digest($real['source_evidence']), CatalogueIntegrity::digest($built['source_evidence']));
        self::assertContains('Twig docblock parameters and unresolved_inheritance are not derived by the server-side builder (empty); use the framework builder when they matter.', $built['limitations']);
    }

    public function test_developer_components_absent_from_the_generation_manifest_appear_with_editor_and_developer_candidates(): void
    {
        $snapshot = $this->world->develop($this->world->snapshot(), 'globe');
        $catalogue = $this->world->catalogue($snapshot);
        CatalogueIntegrity::verify($catalogue, $this->world->roots, $snapshot);
        // The generation manifest knows no developer components at all.
        $fromManifest = HandoffExport::entries_from_manifest(['blocks' => ['acf/real' => ['title' => 'Real']]]);
        self::assertSame([], array_filter($fromManifest, fn($e) => $e['surface'] === 'developer'));
        $a = HandoffExport::prepare_from_catalogue(['scope' => 'section', 'target_text' => 'globe', 'sections' => [['index' => 0, 'intent' => 'Holographic globe visualiser'], ['index' => 1, 'intent' => 'Real button']], 'selected_patterns' => []],
            $catalogue, ['post_id' => 42, 'post_type' => 'page', 'page_content_sha256' => str_repeat('a', 64)]);
        self::assertSame('sealed-effective-catalogue', $a['catalogue_source']);
        self::assertSame($catalogue['fingerprint'], $a['catalogue_fingerprint']);
        self::assertSame('twig:@atoms/globe/_globe.tpl.twig', $a['candidates'][0]['developer'][0]['id']);
        self::assertSame('twig:@atoms/button/_button.tpl.twig', $a['candidates'][1]['developer'][0]['id']);
        self::assertSame('block:acf/real', $a['candidates'][1]['editor'][0]['id'], 'editor AND developer candidates are both derived from the catalogue');
        self::assertSame('Button guidance.', $a['guidance']['twig:@atoms/button/_button.tpl.twig']);
        self::assertTrue($a['requires_development']);
        self::assertSame(['matching'], array_unique(array_column($a['gaps'], 'derived_by')), 'model-reported gaps never enter the authoritative matching');
        self::assertSame(42, $a['bindings']['target']['post_id']);
        self::assertSame($catalogue['runtime_snapshot_sha256'], $a['bindings']['runtime_snapshot_sha256']);
        self::assertSame('child-theme', $a['bindings']['project']['child']);
        self::assertArrayNotHasKey('job_id', $a['bindings']['project']);
        self::assertSame($a['analysis_sha256'], HandoffExport::hash($a));
    }

    public function test_unavailable_editor_blocks_are_excluded_with_a_reason_not_offered(): void
    {
        $snapshot = $this->world->snapshot();
        $snapshot['editor']['blocks']['acf/hidden'] = ['id' => 'block:acf/hidden', 'name' => 'acf/hidden', 'title' => 'Hidden hero', 'allowed_in_context' => false, 'inserter' => true, 'generation_supported' => true];
        $catalogue = $this->world->catalogue($snapshot);
        $a = HandoffExport::prepare_from_catalogue(['scope' => 'section', 'target_text' => 'hero', 'sections' => [['index' => 0, 'intent' => 'Hidden hero banner']], 'selected_patterns' => ['block:acf/hidden']], $catalogue, ['post_id' => 0, 'post_type' => '', 'page_content_sha256' => null]);
        self::assertSame('block:acf/hidden', $a['exclusions'][0]['id']);
        self::assertSame('Not allowed in this editor context.', $a['exclusions'][0]['reason']);
        self::assertSame([], $a['selected']);
        self::assertSame('selected-unavailable', $a['gaps'][0]['kind']);
        self::assertSame([], $a['candidates'], 'an unavailable block is never offered as a candidate');
    }

    public function test_a_catalogue_that_no_longer_matches_the_snapshot_is_stale_and_refused(): void
    {
        $snapshot = $this->world->snapshot();
        $catalogue = $this->world->catalogue($snapshot);
        $newer = $this->world->develop($snapshot, 'globe');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('registry snapshot changed');
        HandoffCatalogue::verify_supplied($catalogue, $newer, $this->world->roots);
    }

    public function test_a_source_file_changed_since_capture_refuses_to_build(): void
    {
        $snapshot = $this->world->snapshot();
        file_put_contents($this->world->roots['framework'] . '/src/design-system/patterns/01-atoms/button/_button.tpl.twig', 'edited after capture');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Source changed; recapture and rebuild');
        $this->world->catalogue($snapshot);
    }

    public function test_effective_runs_the_capture_builds_and_verifies(): void
    {
        $snapshot = $this->world->develop($this->world->snapshot(), 'globe');
        $out = HandoffCatalogue::effective(5, fn(int $post): array => ['snapshot' => $snapshot, 'roots' => $this->world->roots]);
        self::assertSame($snapshot, $out['snapshot']);
        self::assertSame($this->world->roots, $out['roots']);
        self::assertCount(3, $out['catalogue']['developer']['patterns']);
    }

    /** @dataProvider forgeries */
    public function test_forged_and_resealed_catalogues_are_refused_by_the_same_verifier_the_entrypoints_use(callable $forge, string $reason): void
    {
        $real = json_decode(file_get_contents($this->fixture() . '/catalogue.json'), true);
        $sealed = CatalogueIntegrity::seal($forge($real));
        $snapshot = json_decode(file_get_contents($this->fixture() . '/snapshot.json'), true);
        $roots = ['wordpress' => $this->fixture() . '/wordpress', 'framework' => $this->fixture() . '/framework'];
        try {
            HandoffCatalogue::verify_supplied($sealed, $snapshot, $roots);
            self::fail('a resealed forgery was accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }
    public static function forgeries(): array { return CatalogueForgeryEntrypointTest::forgeries(); }
}
