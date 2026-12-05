<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\HandoffExport;

final class HandoffExportTest extends TestCase
{
    private function entries(): array
    {
        $base = ['description' => '', 'keywords' => [], 'parent' => [], 'surface' => 'editor'];
        return ['block:acf/pricing-table' => ['id' => 'block:acf/pricing-table', 'name' => 'acf/pricing-table', 'title' => 'Pricing Table', 'keywords' => ['pricing', 'plans']] + $base,
            'block:acf/pricing-card' => ['id' => 'block:acf/pricing-card', 'name' => 'acf/pricing-card', 'title' => 'Pricing Card', 'keywords' => ['pricing'], 'parent' => ['acf/pricing-table']] + $base,
            'block:acf/hero' => ['id' => 'block:acf/hero', 'name' => 'acf/hero', 'title' => 'Hero'] + $base];
    }
    private function identity(): array { return ['catalogue_source' => 'generation-manifest', 'fingerprint' => str_repeat('a', 64)]; }
    private function input(array $sections, array $selected = ['block:acf/pricing-table']): array
    {
        return ['scope' => 'section', 'target_text' => 'pricing', 'selected_patterns' => $selected, 'sections' => $sections];
    }

    public function test_selected_and_rejected_candidates_carry_reasons_and_gaps_come_from_matching(): void
    {
        $a = HandoffExport::prepare($this->input([['index' => 0, 'intent' => 'Pricing plans', 'content' => ['heading' => 'Plans']], ['index' => 1, 'intent' => 'Holographic globe visualiser']]), $this->entries(), $this->identity());
        self::assertSame('block:acf/pricing-table', $a['selected'][0]['id']);
        self::assertSame('block:acf/pricing-card', $a['rejected'][0]['id']);
        self::assertNotSame('', $a['rejected'][0]['reason']);
        self::assertCount(1, $a['gaps']);
        self::assertSame('matching', $a['gaps'][0]['derived_by']);
        self::assertSame(1, $a['gaps'][0]['section_index']);
        self::assertFalse($a['gaps'][0]['absence_established']);
        self::assertSame(64, strlen($a['analysis_sha256']));
        self::assertSame($a['analysis_sha256'], HandoffExport::hash($a));
    }

    public function test_scope_changes_content_fingerprint_and_exported_regions(): void
    {
        $two = [['index' => 0, 'intent' => 'Pricing plans'], ['index' => 1, 'intent' => 'Hero banner']];
        $all = HandoffExport::prepare($this->input($two), $this->entries(), $this->identity());
        $one = HandoffExport::prepare($this->input([$two[1]], []), $this->entries(), $this->identity());
        self::assertCount(2, $all['regions']);
        self::assertCount(1, $one['regions']);
        self::assertNotSame($all['content_fingerprint'], $one['content_fingerprint']);
    }

    public function test_structured_work_acceptance_assets_and_dependencies(): void
    {
        $a = HandoffExport::prepare($this->input([['index' => 0, 'intent' => 'Pricing tabs carousel', 'content' => ['hero_image' => '', 'logo' => 55, 'nested' => ['photo_url' => 'https://x.test/a.png']]]], ['block:acf/pricing-card']), $this->entries(), $this->identity());
        $kinds = array_unique(array_column($a['work'], 'kind'));
        self::assertContains('configuration', $kinds);
        self::assertContains('content', $kinds);
        self::assertContains('functional', array_column($a['acceptance_criteria'], 'kind'));
        $paths = array_column(array_filter($a['unresolved'], fn($u) => $u['kind'] === 'asset'), 'path');
        self::assertEqualsCanonicalizing(['hero_image', 'nested.photo_url'], $paths, 'int attachment id 55 is resolved; empty/url values are not');
        self::assertContains('dependency', array_column($a['unresolved'], 'kind'));
    }

    public function test_unknown_selected_id_is_a_derived_gap_and_bad_input_is_refused(): void
    {
        $a = HandoffExport::prepare($this->input([['index' => 0, 'intent' => 'Hero']], ['block:acf/vanished']), $this->entries(), $this->identity());
        self::assertSame('selected-not-registered', $a['gaps'][0]['kind']);
        $this->expectException(\InvalidArgumentException::class);
        HandoffExport::prepare(['scope' => 'everything', 'sections' => []], $this->entries(), $this->identity());
    }

    public function test_synthetic_canaries_are_redacted_from_every_string(): void
    {
        $akia = 'AKIA' . 'IOSFODNN7EXAMPLE';
        $ghp = 'ghp_' . str_repeat('a1B2', 6);
        $canaries = ['"api_key": "json-canary-1"', 'client_secret=canary-2', 'private_key: canary-3', 'token=canary-4', $akia, $ghp];
        $a = HandoffExport::prepare($this->input([['index' => 0, 'intent' => 'Hero ' . implode(' ', $canaries)]]), $this->entries(), $this->identity());
        $dump = json_encode($a);
        foreach (['json-canary-1', 'canary-2', 'canary-3', 'canary-4', $akia, $ghp] as $secret) {
            self::assertStringNotContainsString($secret, $dump, $secret);
        }
    }

    public function test_preparation_has_no_write_or_model_calls(): void
    {
        $source = file_get_contents(__DIR__ . '/../../includes/HandoffExport.php');
        foreach (['update_option', 'wp_insert_post', 'wp_update_post', 'file_put_contents', 'ClaudeClient', 'OpenAIClient', 'LLMClient', 'wp_remote_'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source);
        }
    }
}
