<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\ScopedContent;
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;

/**
 * A same-type replace is checked at EVERY depth: nested containers under a declared or saved lock keep their child structure, while content, attributes and nested unlocks stay editable.
 * Block types: example/locked declares templateLock "all", example/insert-only declares "insert", example/plain declares nothing.
 */
final class ScopedNestedLockTest extends TestCase
{
    use WordPressStubs;
    protected function setUp():void {$this->stubWordPress();$this->stubGenerationPipeline();ScopedContent::useDeclaredLockResolver(static fn(string $n)=>['example/locked'=>'all','example/insert-only'=>'insert'][$n]??null);}
    protected function tearDown():void {ScopedContent::useDeclaredLockResolver(null);$this->unstubWordPress();}
    private function id(string $c):string{return str_repeat($c,32);}
    private function leaf(string $c,string $name='core/paragraph',array $attrs=[],string $html='<p>x</p>'):array{return ['blockName'=>$name,'attrs'=>$attrs+['metadata'=>['taipbId'=>$this->id($c)]],'innerBlocks'=>[],'innerHTML'=>$html,'innerContent'=>[$html]];}
    private function box(string $c,string $name,array $children,array $attrs=[]):array{$content=['<div>'];foreach($children as $_)$content[]=null;$content[]='</div>';return ['blockName'=>$name,'attrs'=>$attrs+['metadata'=>['taipbId'=>$this->id($c)]],'innerBlocks'=>$children,'innerHTML'=>'<div></div>','innerContent'=>$content];}
    private function replace(array $target,array $with):array{return ScopedContent::edit([$target],['op'=>'replace','target_id'=>$target['attrs']['metadata']['taipbId'],'expected_tree_sha256'=>ScopedContent::hash($target)],[$with]);}
    private function refused(array $target,array $with,string $needle=''):void
    {
        try{$this->replace($target,$with);}catch(\RuntimeException $e){self::assertSame(ScopedContent::LOCK_REFUSED,$e->getCode(),$e->getMessage());self::assertStringStartsWith('Human block lock: ',$e->getMessage());if($needle!=='')self::assertStringContainsString($needle,$e->getMessage());return;}
        self::fail('The nested structural change was accepted.');
    }

    public function test_outer_declared_and_nested_declared_nested_gains_a_child_is_refused():void
    {
        $outer=$this->box('a','example/locked',[$this->box('b','example/locked',[$this->leaf('c')])]);
        $new=$this->box('d','example/locked',[$this->box('e','example/locked',[$this->leaf('1'),$this->leaf('2')])]);
        $this->refused($outer,$new,'example/locked');
    }
    public function test_outer_declared_and_nested_declared_nested_loses_a_child_is_refused():void
    {
        $outer=$this->box('a','example/locked',[$this->box('b','example/locked',[$this->leaf('c'),$this->leaf('3')])]);
        $new=$this->box('d','example/locked',[$this->box('e','example/locked',[$this->leaf('1')])]);
        $this->refused($outer,$new);
    }
    public function test_a_replacement_cannot_loosen_a_nested_declared_lock_through_its_own_attributes():void
    {
        $outer=$this->box('a','example/locked',[$this->box('b','example/locked',[$this->leaf('c')])]);
        $new=$this->box('d','example/locked',[$this->box('e','example/locked',[$this->leaf('1'),$this->leaf('2')],['templateLock'=>false])]);
        $this->refused($outer,$new);
    }
    public function test_nested_saved_lock_all_refuses_adding_and_reordering_children():void
    {
        $a=$this->leaf('1','example/a');$b=$this->leaf('2','example/b');
        $outer=$this->box('a','example/locked',[$this->box('b','example/plain',[$a,$b],['templateLock'=>'all'])]);
        $added=$this->box('d','example/locked',[$this->box('e','example/plain',[$this->leaf('3','example/a'),$this->leaf('4','example/b'),$this->leaf('5','example/a')])]);
        $reordered=$this->box('f','example/locked',[$this->box('g','example/plain',[$this->leaf('6','example/b'),$this->leaf('7','example/a')])]);
        $this->refused($outer,$added,'saved on the block');
        $this->refused($outer,$reordered,'reordered');
    }
    public function test_nested_saved_insert_lock_allows_moving_but_not_adding_or_removing():void
    {
        $outer=$this->box('a','example/locked',[$this->box('b','example/plain',[$this->leaf('1','example/a'),$this->leaf('2','example/b')],['templateLock'=>'insert'])]);
        $moved=$this->box('d','example/locked',[$this->box('e','example/plain',[$this->leaf('3','example/b'),$this->leaf('4','example/a')])]);
        $out=$this->replace($outer,$moved);self::assertSame('example/b',$out[0]['innerBlocks'][0]['innerBlocks'][0]['blockName']);
        $removed=$this->box('f','example/locked',[$this->box('g','example/plain',[$this->leaf('5','example/a')])]);
        $this->refused($outer,$removed,'added, removed');
    }
    public function test_declared_insert_type_allows_moving_declared_all_type_does_not():void
    {
        $ins=$this->box('a','example/insert-only',[$this->leaf('1','example/a'),$this->leaf('2','example/b')]);
        $out=$this->replace($ins,$this->box('d','example/insert-only',[$this->leaf('3','example/b'),$this->leaf('4','example/a')]));self::assertSame('example/b',$out[0]['innerBlocks'][0]['blockName']);
        $this->refused($ins,$this->box('e','example/insert-only',[$this->leaf('3','example/a'),$this->leaf('4','example/b'),$this->leaf('5','example/b')]));
        $all=$this->box('b','example/locked',[$this->leaf('1','example/a'),$this->leaf('2','example/b')]);
        $this->refused($all,$this->box('f','example/locked',[$this->leaf('3','example/b'),$this->leaf('4','example/a')]),'reordered');
    }
    public function test_content_attribute_alignment_and_human_attribute_updates_stay_allowed_at_depth():void
    {
        $outer=$this->box('a','example/locked',[$this->box('b','example/locked',[$this->leaf('c','core/paragraph',['align'=>'left'])])],['className'=>'human','lock'=>['move'=>true]]);
        $inner=$this->box('e','example/locked',[$this->leaf('1','core/paragraph',['align'=>'center','style'=>['color'=>['text'=>'#111']]],'<p>new words</p>')],['anchor'=>'kept']);
        $new=$this->box('d','example/locked',[$inner],['className'=>'human rebuilt','lock'=>['move'=>true]]);
        $out=$this->replace($outer,$new);
        self::assertSame('human rebuilt',$out[0]['attrs']['className']);
        self::assertSame('<p>new words</p>',$out[0]['innerBlocks'][0]['innerBlocks'][0]['innerHTML']);
        self::assertSame('center',$out[0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['align']);
        self::assertSame(['move'=>true],$out[0]['attrs']['lock']);
    }
    public function test_a_genuinely_unlocked_nested_container_may_change_structure():void
    {
        // a nested container that sets templateLock false is unlocked (not inherited), and its own children are free
        $outer=$this->box('a','example/locked',[$this->box('b','example/plain',[$this->leaf('c')],['templateLock'=>false])]);
        $new=$this->box('d','example/locked',[$this->box('e','example/plain',[$this->leaf('1'),$this->leaf('2'),$this->leaf('3','core/heading')],['templateLock'=>false])]);
        $out=$this->replace($outer,$new);self::assertCount(3,$out[0]['innerBlocks'][0]['innerBlocks']);
    }
    public function test_an_unlocked_tree_without_any_lock_is_unchanged_behaviour():void
    {
        $outer=$this->box('a','example/plain',[$this->box('b','example/plain',[$this->leaf('c')])]);
        $new=$this->box('d','example/plain',[$this->box('e','example/plain',[$this->leaf('1'),$this->leaf('2')]),$this->leaf('3')]);
        $out=$this->replace($outer,$new);self::assertCount(2,$out[0]['innerBlocks']);
    }
    public function test_the_replaced_blocks_own_saved_lock_is_not_a_new_restriction():void
    {
        $outer=$this->box('a','example/plain',[$this->leaf('c')],['templateLock'=>'all']);
        $new=$this->box('d','example/plain',[$this->leaf('1'),$this->leaf('2')],['templateLock'=>'all']);
        $out=$this->replace($outer,$new);self::assertCount(2,$out[0]['innerBlocks']);
    }
    public function test_a_nested_declared_container_inside_an_undeclared_container_is_protected():void
    {
        $outer=$this->box('a','example/plain',[$this->box('b','example/locked',[$this->leaf('c')])]);
        $new=$this->box('d','example/plain',[$this->box('e','example/locked',[$this->leaf('1'),$this->leaf('2')])]);
        $this->refused($outer,$new);
    }
    public function test_a_nested_remove_lock_still_refuses_the_replace_with_the_existing_reason():void
    {
        $outer=$this->box('a','example/locked',[$this->leaf('c','core/paragraph',['lock'=>['remove'=>true]])]);
        $new=$this->box('d','example/locked',[$this->leaf('1')]);
        $this->refused($outer,$new,'locked against removal');
    }
    public function test_a_refused_replace_changes_nothing():void
    {
        $outer=$this->box('a','example/locked',[$this->box('b','example/locked',[$this->leaf('c')])]);$page=[$outer];$before=serialize($page);
        try{ScopedContent::edit($page,['op'=>'replace','target_id'=>$this->id('a'),'expected_tree_sha256'=>ScopedContent::hash($outer)],[$this->box('d','example/locked',[$this->box('e','example/locked',[$this->leaf('1'),$this->leaf('2')])])]);self::fail('accepted');}
        catch(\RuntimeException $e){self::assertSame(ScopedContent::LOCK_REFUSED,$e->getCode());}
        self::assertSame($before,serialize($page));
    }
}
