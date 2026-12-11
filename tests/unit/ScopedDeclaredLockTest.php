<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\ScopedContent;
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;

/** A block TYPE's declared InnerBlocks lock (block.json supports.timberlandInnerBlocks.templateLock) binds scoped edits like a saved lock, and saved markup cannot loosen it. */
final class ScopedDeclaredLockTest extends TestCase
{
    use WordPressStubs;
    protected function setUp():void {$this->stubWordPress();$this->stubGenerationPipeline();ScopedContent::useDeclaredLockResolver(static fn(string $n)=>['example/locked'=>'all','example/insert-only'=>'insert','example/open'=>false,'example/junk'=>'nonsense'][$n]??null);}
    protected function tearDown():void {ScopedContent::useDeclaredLockResolver(null);$this->unstubWordPress();}
    private function id(string $c):string{return str_repeat($c,32);}
    private function leaf(string $c,string $name='core/paragraph',array $attrs=[]):array{return ['blockName'=>$name,'attrs'=>$attrs+['metadata'=>['taipbId'=>$this->id($c)]],'innerBlocks'=>[],'innerHTML'=>'<p>x</p>','innerContent'=>['<p>x</p>']];}
    private function box(string $c,string $name,array $children,array $attrs=[]):array{$content=['<div>'];foreach($children as $_)$content[]=null;$content[]='</div>';return ['blockName'=>$name,'attrs'=>$attrs+['metadata'=>['taipbId'=>$this->id($c)]],'innerBlocks'=>$children,'innerHTML'=>'<div></div>','innerContent'=>$content];}
    private function op(string $op,array $t):array{return ['op'=>$op,'target_id'=>$t['attrs']['metadata']['taipbId'],'expected_tree_sha256'=>ScopedContent::hash($t)];}
    private function refused(callable $run):void
    {
        try{$run();}catch(\RuntimeException $e){self::assertSame(ScopedContent::LOCK_REFUSED,$e->getCode(),$e->getMessage());self::assertStringStartsWith('Human block lock: ',$e->getMessage());return;}
        self::fail('The declared-lock violation was accepted.');
    }

    public function test_only_forbidding_values_count_as_a_declaration():void
    {
        self::assertSame('all',ScopedContent::declaredLock('example/locked'));
        self::assertSame('insert',ScopedContent::declaredLock('example/insert-only'));
        foreach(['example/open','example/junk','example/unknown',null,''] as $n)self::assertNull(ScopedContent::declaredLock($n),var_export($n,true));
    }
    public function test_append_into_a_declared_locked_block_is_refused_and_leaves_the_page_unchanged():void
    {
        $child=$this->leaf('c');$box=$this->box('b','example/locked',[$child]);$page=[$box];$before=serialize($page);
        $this->refused(fn()=>ScopedContent::edit($page,$this->op('append',$box),[$this->leaf('9')]));
        self::assertSame($before,serialize($page));
    }
    public function test_insert_beside_or_replace_a_child_of_a_declared_locked_block_is_refused():void
    {
        $child=$this->leaf('c');$box=$this->box('b','example/locked',[$child]);$page=[$box];$before=serialize($page);
        foreach(['insert-after','insert-before','replace'] as $op)$this->refused(fn()=>ScopedContent::edit($page,$this->op($op,$child),[$this->leaf('9')]));
        self::assertSame($before,serialize($page));
    }
    public function test_insert_lock_declaration_also_binds(): void
    {
        $child=$this->leaf('c');$box=$this->box('b','example/insert-only',[$child]);
        $this->refused(fn()=>ScopedContent::edit([$box],$this->op('insert-after',$child),[$this->leaf('9')]));
    }
    public function test_a_saved_attribute_cannot_loosen_a_declared_lock():void
    {
        $child=$this->leaf('c');$box=$this->box('b','example/locked',[$child],['templateLock'=>false]);
        $this->refused(fn()=>ScopedContent::edit([$box],$this->op('append',$box),[$this->leaf('9')]));
    }
    public function test_replacing_the_declared_block_with_a_different_child_structure_is_refused():void
    {
        $a=$this->leaf('c','example/a');$b=$this->leaf('d','example/b');$box=$this->box('b','example/locked',[$a,$b]);
        $reordered=$this->box('f','example/locked',[$this->leaf('1','example/b'),$this->leaf('2','example/a')]);
        $extra=$this->box('g','example/locked',[$this->leaf('1','example/a'),$this->leaf('2','example/b'),$this->leaf('3','example/a')]);
        foreach([$reordered,$extra] as $r)$this->refused(fn()=>ScopedContent::edit([$box],$this->op('replace',$box),[$r]));
    }
    public function test_allowed_edits_still_work():void
    {
        $a=$this->leaf('c','example/a');$b=$this->leaf('d','example/b');$box=$this->box('b','example/locked',[$a,$b]);
        $same=$this->box('f','example/locked',[$this->leaf('1','example/a'),$this->leaf('2','example/b')],['className'=>'rebuilt']);
        $out=ScopedContent::edit([$box],$this->op('replace',$box),[$same]);self::assertSame('rebuilt',$out[0]['attrs']['className']);
        $upd=$this->leaf('c','example/a');$upd['innerHTML']='<p>new</p>';$upd['innerContent']=['<p>new</p>'];
        $out=ScopedContent::edit([$box],$this->op('update',$a)+[],[$upd]);self::assertSame('<p>new</p>',$out[0]['innerBlocks'][0]['innerHTML']);
        $outside=$this->leaf('e');$page=[$box,$outside];
        $out=ScopedContent::edit($page,$this->op('insert-after',$outside),[$this->leaf('8')]);self::assertCount(3,$out);
        $out=ScopedContent::edit($page,$this->op('insert-after',$box),[$this->leaf('7')]);self::assertCount(3,$out);
    }
    public function test_an_unknown_or_open_type_keeps_the_previous_behaviour():void
    {
        $box=$this->box('b','example/open',[$this->leaf('c')]);
        $out=ScopedContent::edit([$box],$this->op('append',$box),[$this->leaf('9')]);self::assertCount(2,$out[0]['innerBlocks']);
        $saved=$this->box('a','example/unknown',[$this->leaf('d')],['templateLock'=>'all']);
        $this->refused(fn()=>ScopedContent::edit([$saved],$this->op('append',$saved),[$this->leaf('9')]));
    }
}
