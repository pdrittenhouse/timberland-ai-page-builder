<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\EditorAttributes;
final class EditorAttributesTest extends TestCase
{
    public function test_registered_row_omits_inert_scaffolding_but_section_retains_it(): void
    {
        $attrs = ['name'=>'acf/row','alignText'=>'left','alignContent'=>'top','anchor'=>'important'];
        self::assertSame(['name'=>'acf/row','anchor'=>'important'], EditorAttributes::normalize($attrs,['supports'=>['jsx','anchor']]));
        self::assertSame($attrs, EditorAttributes::normalize($attrs,['supports'=>['alignText','alignContent']]));
        self::assertSame($attrs, EditorAttributes::normalize($attrs,[]));
    }
    public function test_explicit_unsupported_alignment_refuses_instead_of_losing_intent(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported explicit editor alignment.');
        EditorAttributes::normalize(['alignText'=>'center'],['supports'=>['jsx']]);
    }
}
