<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{ScopedContent,MarkupAssembler};
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;

/**
 * R2: a scoped `update` must not turn a human's alignment back into the assembler's inert defaults,
 * while an explicitly requested supported alignment (including left/top) must still apply.
 */
final class ScopedAlignmentTest extends TestCase
{
    use WordPressStubs;
    private const ID='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected function setUp():void {$this->stubWordPress();$this->stubGenerationPipeline();}
    protected function tearDown():void {$this->unstubWordPress();}

    private function manifest():array{return ['blocks'=>['acf/card'=>['field_key_map'=>['title'=>'field_title'],'field_type_map'=>['title'=>'text'],'supports'=>['alignText','alignContent'],'is_container'=>false]]];}
    private function old(string $text='center',string $content='bottom'):array{return ['blockName'=>'acf/card','attrs'=>['name'=>'acf/card','data'=>['title'=>'Old','_title'=>'field_title'],'mode'=>'edit','alignText'=>$text,'alignContent'=>$content,'className'=>'human','anchor'=>'keep-me','metadata'=>['taipbId'=>self::ID,'name'=>'Human name']],'innerBlocks'=>[],'innerHTML'=>'','innerContent'=>[]];}
    /** Mirrors ProjectEditing: an `update` is assembled WITHOUT alignment defaults. */
    private function update(array $old,array $node):array{
        $markup=(new MarkupAssembler($this->manifest()))->assemble(['blocks'=>[$node+['block'=>'acf/card']]],false);
        $replacement=ScopedContent::generated($markup);
        return ScopedContent::edit([$old],['op'=>'update','target_id'=>self::ID,'expected_tree_sha256'=>ScopedContent::hash($old)],$replacement)[0];
    }

    public function test_data_only_update_keeps_center_and_bottom_and_every_other_human_setting():void
    {
        $old=$this->old();
        $out=$this->update($old,['data'=>['title'=>'New title']]);
        self::assertSame('center',$out['attrs']['alignText']);
        self::assertSame('bottom',$out['attrs']['alignContent']);
        self::assertSame('New title',$out['attrs']['data']['title']);
        self::assertSame('edit',$out['attrs']['mode']);
        self::assertSame('human',$out['attrs']['className']);
        self::assertSame('keep-me',$out['attrs']['anchor']);
        self::assertSame('Human name',$out['attrs']['metadata']['name']);
        self::assertSame(self::ID,$out['attrs']['metadata']['taipbId'],'durable identity must survive');
    }

    public function test_each_alignment_changes_independently_of_the_other():void
    {
        $out=$this->update($this->old(),['data'=>['title'=>'T'],'attributes'=>['alignText'=>'right']]);
        self::assertSame('right',$out['attrs']['alignText']);
        self::assertSame('bottom',$out['attrs']['alignContent'],'untouched axis stays');
        $out=$this->update($this->old(),['data'=>['title'=>'T'],'attributes'=>['alignContent'=>'center']]);
        self::assertSame('center',$out['attrs']['alignText'],'untouched axis stays');
        self::assertSame('center',$out['attrs']['alignContent']);
    }

    public function test_explicit_left_and_top_apply_and_are_not_mistaken_for_defaults():void
    {
        $out=$this->update($this->old(),['data'=>['title'=>'T'],'attributes'=>['alignText'=>'left','alignContent'=>'top']]);
        self::assertSame('left',$out['attrs']['alignText']);
        self::assertSame('top',$out['attrs']['alignContent']);
        self::assertSame(self::ID,$out['attrs']['metadata']['taipbId']);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function invalid():array{return [
        'unknown text value'=>[['alignText'=>'justify']],
        'content value on the text axis'=>[['alignText'=>'bottom']],
        'text value on the content axis'=>[['alignContent'=>'left']],
        'non-string'=>[['alignText'=>['center']]],
        'case variant'=>[['alignContent'=>'Top']],
        'markup injection'=>[['alignText'=>'left"><script>']],
    ];}
    /** @dataProvider invalid */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function test_invalid_alignment_is_refused_before_any_markup_exists(array $attributes):void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported explicit editor alignment value.');
        (new MarkupAssembler($this->manifest()))->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T'],'attributes'=>$attributes]]],false);
    }

    public function test_alignment_on_a_block_without_that_support_is_still_refused_by_editor_attributes():void
    {
        $manifest=$this->manifest();$manifest['blocks']['acf/card']['supports']=[];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported explicit editor alignment.');
        (new MarkupAssembler($manifest))->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T'],'attributes'=>['alignText'=>'center']]]],false);
    }

    public function test_new_blocks_still_start_from_the_inert_defaults_and_explicit_values_win():void
    {
        $assembler=new MarkupAssembler($this->manifest());
        $defaults=$assembler->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T']]]]);
        self::assertStringContainsString('"alignText":"left","alignContent":"top"',$defaults);
        $explicit=$assembler->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T'],'attributes'=>['alignText'=>'center']]]]);
        self::assertStringContainsString('"alignText":"center"',$explicit);
        self::assertStringNotContainsString('"alignText":"left"',$explicit);
        $update=$assembler->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T']]]],false);
        self::assertStringNotContainsString('alignText',$update);
        self::assertStringNotContainsString('alignContent',$update);
    }

    public function test_the_assembler_default_is_not_leaked_between_calls():void
    {
        $assembler=new MarkupAssembler($this->manifest());
        $assembler->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T']]]],false);
        self::assertStringContainsString('alignText',$assembler->assemble(['blocks'=>[['block'=>'acf/card','data'=>['title'=>'T']]]]));
    }

    public function test_production_update_path_assembles_without_defaults(): void
    {
        // ProjectEditing's content path needs a full disposable site; the native-editing execution proves it end to end.
        // This guard only pins the wiring so the update path cannot silently go back to default emission.
        $src=(string)file_get_contents(dirname(__DIR__,2).'/includes/ProjectEditing.php');
        self::assertMatchesRegularExpression("/->assemble\\(\\\$tree,\\(\\\$content\\['op'\\]\\?\\?''\\)!=='update'\\)/",$src);
    }
}
