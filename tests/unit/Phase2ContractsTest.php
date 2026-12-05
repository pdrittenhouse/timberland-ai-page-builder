<?php
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{DesignContext, FieldContext, StructureContract, FidelityReport};
use Brain\Monkey;
use Brain\Monkey\Functions;

final class Phase2ContractsTest extends TestCase
{
    public function test_design_values_are_lossless_including_false_zero_crop_and_group_styles(): void
    {
        $plan = ['sections' => [['styles' => ['opacity' => 0], 'typography' => ['family' => 'Fixture Sans'],
            'structure' => [['styles' => ['gap' => 12.5], 'images' => [['id' => 8, 'crop' => ['x' => 0]]]]],
            'responsive' => ['from' => 'desktop', 'to' => 'mobile'], 'behaviour' => ['autoplay' => false]]]];
        $prompt = DesignContext::prompt($plan);
        self::assertStringContainsString('"opacity":0', $prompt);
        $json = substr($prompt, strpos($prompt, '{'));
        self::assertSame($plan, json_decode($json, true, 16, JSON_THROW_ON_ERROR));
    }

    public function test_oversized_design_is_refused_rather_than_truncated(): void
    {
        $this->expectException(\RuntimeException::class);
        DesignContext::prompt(['sections' => [str_repeat('x', 32769)]]);
    }

    public function test_selectors_and_explicit_style_fields_have_bounded_contracts(): void
    {
        Monkey\setUp();
        try {
            Functions\when('acf_get_field')->alias(static fn($key) => 'field_padding' === $key ? ['default_value' => 0, 'conditional_logic' => [[['field' => 'field_type', 'operator' => '==', 'value' => 'jumbotron']]]] : [
                'choices' => ['jumbotron' => 'Jumbotron', 'background' => 'Background'],
                'default_value' => 'jumbotron', 'conditional_logic' => [],
            ]);
            $block = ['field_key_map' => ['hero_type' => 'field_type', 'padding' => 'field_padding'],
                'field_type_map' => ['hero_type' => 'select', 'padding' => 'number']];
            $schema = ['properties' => ['hero_type' => ['type' => 'string', 'enum' => ['jumbotron', 'background'], 'x-tl-acf-key' => 'field_secret']]];
            $default = FieldContext::select($block, [], $schema);
            self::assertSame(['hero_type'], array_column($default['fields'], 'name'));
            self::assertSame(['jumbotron', 'background'], $default['fields'][0]['choices']);
            self::assertSame('jumbotron', $default['fields'][0]['default']);
            self::assertSame([], $default['fields'][0]['conditions']);
            self::assertSame(['type' => 'string', 'enum' => ['jumbotron', 'background']], $default['fields'][0]['storage']);
            $style = FieldContext::select($block, ['categories' => ['style']]);
            self::assertSame(['padding'], array_column($style['fields'], 'name'));
            self::assertSame(0, $style['fields'][0]['default']);
            self::assertSame('hero_type', $style['fields'][0]['conditions'][0][0]['field']);
            $many = ['field_key_map' => [], 'field_type_map' => []];
            for ($i = 0; $i < 80; ++$i) { $many['field_key_map']['text_' . $i] = 'field_' . $i; $many['field_type_map']['text_' . $i] = 'text'; }
            $first = FieldContext::select($many);
            self::assertCount(24, $first['fields']);
            self::assertSame(24, $first['next_offset']);
            self::assertSame('text_24', FieldContext::select($many, ['offset' => 24])['fields'][0]['name']);
        } finally { Monkey\tearDown(); }
    }

    public function test_typed_images_ignore_selectors_and_preserve_duplicate_expected_id_counts(): void
    {
        $plan = ['sections' => [['structure' => [['images' => 2, 'image_ids' => [42, 42]]]]]];
        $manifest = ['blocks' => ['acf/image' => ['field_type_map' => ['image_type' => 'select', 'image_position' => 'text', 'asset' => 'image']]]];
        $r = FidelityReport::compare($plan, ['blocks' => [['block' => 'acf/image', 'data' => ['image_type' => 'file', 'image_position' => 42, 'asset' => 42]]]], $manifest);
        self::assertSame(1, $r['images']['produced']);
        self::assertSame([42], $r['images']['missing_ids']);
        self::assertFalse($r['images']['rendered_resources_verified']);
    }

    public function test_depth_bound_also_covers_unprefixed_core_block_comments(): void
    {
        $this->expectException(\RuntimeException::class);
        StructureContract::markup_blocks(str_repeat('<!-- wp:paragraph -->', 25) . str_repeat('<!-- /wp:paragraph -->', 25));
    }

    /** @dataProvider invalidTrees */
    public function test_invalid_tree_never_reaches_assembler(array $tree, ?array $served): void
    {
        $this->expectException(\RuntimeException::class);
        Monkey\setUp();
        Functions\when('esc_html')->alias(static fn($text) => htmlspecialchars($text, ENT_QUOTES));
        try { StructureContract::assert_tree($tree, ['blocks' => ['acf/image' => ['field_key_map' => ['asset' => 'field_asset']]]], $served); } finally { Monkey\tearDown(); }
    }

    public static function invalidTrees(): array
    {
        return [
            'missing-output' => [['blocks' => []], null],
            'core-downgrade' => [['blocks' => [['block' => 'core/paragraph']]], null],
            'unknown-field' => [['blocks' => [['block' => 'acf/image', 'data' => ['invented' => 'x']]]], null],
            'withheld-block' => [['blocks' => [['block' => 'acf/image']]], []],
            'malformed-children' => [['blocks' => [['block' => 'acf/image', 'children' => 'x']]], null],
        ];
    }
}
