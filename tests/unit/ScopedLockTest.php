<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\ScopedContent;
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;

/** R4: structural scoped edits honour human block locks and refuse before mutating anything. */
final class ScopedLockTest extends TestCase
{
    use WordPressStubs;
    protected function setUp():void {$this->stubWordPress();$this->stubGenerationPipeline();}
    protected function tearDown():void {$this->unstubWordPress();}
    private function id(string $c):string{return str_repeat($c,32);}
    private function para(string $c,string $html,array $extra=[]):array{return ['blockName'=>'core/paragraph','attrs'=>['metadata'=>['taipbId'=>$this->id($c)]]+$extra,'innerBlocks'=>[],'innerHTML'=>$html,'innerContent'=>[$html]];}
    private function group(string $c,array $attrs,array $children):array{
        $content=['<div>'];foreach($children as $_){$content[]=null;}$content[]='</div>';
        return ['blockName'=>'core/group','attrs'=>$attrs+['metadata'=>['taipbId'=>$this->id($c)]],'innerBlocks'=>$children,'innerHTML'=>'<div></div>','innerContent'=>$content];
    }
    private function op(string $op,array $target):array{return ['op'=>$op,'target_id'=>$target['attrs']['metadata']['taipbId'],'expected_tree_sha256'=>ScopedContent::hash($target)];}
    private function refused(callable $run,string $needle):void
    {
        try{$run();}catch(\RuntimeException $e){
            self::assertSame(ScopedContent::LOCK_REFUSED,$e->getCode(),'a lock refusal carries the stable code: '.$e->getMessage());
            self::assertStringStartsWith('Human block lock: ',$e->getMessage());
            self::assertStringContainsString($needle,$e->getMessage());return;
        }
        self::fail('The locked edit was accepted.');
    }
    private function new():array{return [$this->para('9','<p>New</p>')];}

    // The three cases Opus reported -------------------------------------------------------------
    public function test_replace_of_a_remove_locked_block_is_refused_and_content_is_unchanged():void
    {
        $locked=$this->para('a','<p>Locked</p>',['lock'=>['remove'=>true,'move'=>true]]);$page=[$locked];$before=serialize($page);
        $this->refused(fn()=>ScopedContent::edit($page,$this->op('replace',$locked),$this->new()),'locked against removal');
        self::assertSame($before,serialize($page));
    }
    public function test_insert_next_to_a_child_of_an_all_locked_container_is_refused():void
    {
        $child=$this->para('c','<p>Child</p>');$parent=$this->group('d',['templateLock'=>'all'],[$child]);$page=[$parent];$before=serialize($page);
        foreach(['insert-after','insert-before'] as $op)$this->refused(fn()=>ScopedContent::edit($page,$this->op($op,$child),$this->new()),'template lock');
        self::assertSame($before,serialize($page));
    }
    public function test_append_into_a_locked_container_is_refused():void
    {
        foreach(['all','insert','contentOnly'] as $lock){
            $parent=$this->group('d',['templateLock'=>$lock],[$this->para('c','<p>Child</p>')]);$page=[$parent];$before=serialize($page);
            $this->refused(fn()=>ScopedContent::edit($page,$this->op('append',$parent),$this->new()),'template lock');
            self::assertSame($before,serialize($page),$lock);
        }
    }

    // Other operations cannot be used to get around the same lock ------------------------------
    public function test_replace_of_a_child_inside_a_locked_container_is_refused():void
    {
        $child=$this->para('c','<p>Child</p>');$page=[$this->group('d',['templateLock'=>'insert'],[$child])];
        $this->refused(fn()=>ScopedContent::edit($page,$this->op('replace',$child),$this->new()),'template lock');
    }
    public function test_the_template_lock_is_inherited_by_nested_containers():void
    {
        $child=$this->para('c','<p>Child</p>');$inner=$this->group('e',[],[$child]);$page=[$this->group('d',['templateLock'=>'all'],[$inner])];
        $this->refused(fn()=>ScopedContent::edit($page,$this->op('insert-after',$child),$this->new()),'template lock');
        $this->refused(fn()=>ScopedContent::edit($page,$this->op('append',$inner),$this->new()),'template lock');
    }
    public function test_an_inner_container_may_explicitly_unlock_itself():void
    {
        $child=$this->para('c','<p>Child</p>');$inner=$this->group('e',['templateLock'=>false],[$child]);$page=[$this->group('d',['templateLock'=>'all'],[$inner])];
        $out=ScopedContent::edit($page,$this->op('append',$inner),$this->new());
        self::assertCount(2,$out[0]['innerBlocks'][0]['innerBlocks']);
    }
    public function test_replacing_a_containing_subtree_cannot_drop_a_remove_locked_descendant():void
    {
        $locked=$this->para('a','<p>Locked</p>',['lock'=>['remove'=>true]]);$outer=$this->group('d',[],[$this->group('e',[],[$locked])]);$page=[$outer];$before=serialize($page);
        $this->refused(fn()=>ScopedContent::edit($page,$this->op('replace',$outer),$this->new()),'locked against removal');
        self::assertSame($before,serialize($page));
    }
    public function test_replacing_the_whole_page_cannot_drop_a_remove_locked_block():void
    {
        $locked=$this->para('a','<p>Locked</p>',['lock'=>['remove'=>true]]);
        $this->refused(fn()=>ScopedContent::edit([$this->para('b','<p>x</p>'),$this->group('d',[],[$locked])],['op'=>'replace-page'],$this->new()),'locked against removal');
    }
    public function test_a_replacement_cannot_carry_a_lock_removal_past_the_refusal():void
    {
        // A replacement can never carry the old lock away or smuggle a lock-removal: replace is refused, not rewritten.
        $locked=$this->para('a','<p>Locked</p>',['lock'=>['remove'=>true]]);
        $this->refused(fn()=>ScopedContent::edit([$locked],$this->op('replace',$locked),[$this->para('9','<p>x</p>',['lock'=>['remove'=>false]])]),'locked against removal');
    }
    public function test_editMarkup_refuses_before_producing_any_markup():void
    {
        $markup='<!-- wp:group {"templateLock":"all","metadata":{"taipbId":"'.$this->id('d').'"}} --><div class="wp-block-group"></div><!-- /wp:group -->';
        $this->refused(fn()=>ScopedContent::editMarkup($markup,['op'=>'append','target_id'=>$this->id('d'),'expected_tree_sha256'=>ScopedContent::hash(parse_blocks($markup)[0])],$this->new()),'template lock');
    }

    // Positive controls ------------------------------------------------------------------------
    public function test_unlocked_replace_insert_and_append_still_work():void
    {
        $child=$this->para('c','<p>Child</p>');$parent=$this->group('d',[],[$child]);$page=[$parent];
        $out=ScopedContent::edit($page,$this->op('replace',$child),$this->new());self::assertSame('<p>New</p>',$out[0]['innerBlocks'][0]['innerHTML']);
        self::assertCount(2,ScopedContent::edit($page,$this->op('insert-after',$child),$this->new())[0]['innerBlocks']);
        self::assertCount(2,ScopedContent::edit($page,$this->op('insert-before',$child),$this->new())[0]['innerBlocks']);
        self::assertCount(2,ScopedContent::edit($page,$this->op('append',$parent),$this->new())[0]['innerBlocks']);
    }
    public function test_lock_remove_false_and_move_only_locks_do_not_block_replace():void
    {
        foreach([['remove'=>false],['move'=>true]] as $lock){
            $b=$this->para('a','<p>Old</p>',['lock'=>$lock]);
            self::assertSame('<p>New</p>',ScopedContent::edit([$b],$this->op('replace',$b),$this->new())[0]['innerHTML'],json_encode($lock));
        }
    }
    public function test_a_move_only_template_lock_does_not_forbid_inserting():void
    {
        $child=$this->para('c','<p>Child</p>');$parent=$this->group('d',['templateLock'=>false],[$child]);
        self::assertCount(2,ScopedContent::edit([$parent],$this->op('append',$parent),$this->new())[0]['innerBlocks']);
    }
    public function test_data_only_updates_remain_allowed_under_every_lock():void
    {
        $locked=$this->para('a','<p>Locked</p>',['lock'=>['remove'=>true,'move'=>true]]);
        $child=$this->para('c','<p>Child</p>');$parent=$this->group('d',['templateLock'=>'all'],[$child]);
        $update=$this->para('9','<p>Edited</p>');
        $out=ScopedContent::edit([$locked],$this->op('update',$locked),[$update]);
        self::assertSame('<p>Edited</p>',$out[0]['innerHTML']);self::assertSame(['remove'=>true,'move'=>true],$out[0]['attrs']['lock']);
        $out=ScopedContent::edit([$parent],$this->op('update',$child),[$update]);
        self::assertSame('<p>Edited</p>',$out[0]['innerBlocks'][0]['innerHTML']);self::assertSame('all',$out[0]['attrs']['templateLock']);
    }
    public function test_a_locked_blocks_neighbours_outside_the_lock_remain_editable():void
    {
        $locked=$this->para('a','<p>Locked</p>',['lock'=>['remove'=>true]]);$free=$this->para('b','<p>Free</p>');
        $out=ScopedContent::edit([$locked,$free],$this->op('replace',$free),$this->new());
        self::assertSame($locked,$out[0]);self::assertSame('<p>New</p>',$out[1]['innerHTML']);
    }
}
