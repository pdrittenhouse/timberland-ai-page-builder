<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;
use TimberlandAIPageBuilder\PromotionReferences;
final class PromotionReferencesTest extends TestCase
{
    protected function setUp(): void {parent::setUp();Monkey\setUp();}
    protected function tearDown(): void {Monkey\tearDown();parent::tearDown();}
    private function invoke(string $name,array $arguments): mixed {return (new \ReflectionMethod(PromotionReferences::class,$name))->invoke(null,...$arguments);}
    private function columns(): array
    {
        $types=['id'=>'bigint unsigned','user_id'=>'bigint unsigned','prompt'=>'text','generated_markup'=>'longtext','post_id'=>'bigint unsigned','post_type'=>'varchar(50)','model'=>'varchar(100)','input_tokens'=>'int unsigned','output_tokens'=>'int unsigned','validation_result'=>'text','created_at'=>'datetime'];$out=[];foreach($types as $name=>$type)$out[]=['Field'=>$name,'Type'=>$type];return $out;
    }
    public function test_actual_history_shape_is_explicitly_supported(): void {$this->invoke('historySchema',[$this->columns()]);$this->addToAssertionCount(1);}
    public function test_display_width_does_not_change_integer_semantics(): void {$columns=$this->columns();$columns[0]['Type']='bigint(20) unsigned';$this->invoke('historySchema',[$columns]);$this->addToAssertionCount(1);}
    public function test_added_reference_column_is_not_silently_ignored(): void {$columns=$this->columns();$columns[]=['Field'=>'foreign_post','Type'=>'bigint unsigned'];$this->expectExceptionMessage('Unsupported plugin history reference schema');$this->invoke('historySchema',[$columns]);}
    public function test_changed_column_type_is_not_silently_accepted(): void {$columns=$this->columns();$columns[4]['Type']='longtext';$this->expectExceptionMessage('Unsupported plugin history reference schema');$this->invoke('historySchema',[$columns]);}
    public function test_history_native_post_id_blocks_deletion(): void {$row=['post_id'=>42,'generated_markup'=>''];$hits=$this->invoke('historyReferences',[[$row],[],[42],[],[]]);$this->assertCount(1,$hits);}
    public function test_history_generated_block_media_is_a_reference(): void {Functions\when('parse_blocks')->justReturn([['blockName'=>'core/image','attrs'=>['id'=>77],'innerBlocks'=>[]]]);$hits=$this->invoke('historyReferences',[[['post_id'=>11,'generated_markup'=>'native image block']], [77],[42],[],[]]);$this->assertCount(1,$hits);}
    public function test_history_acf_media_uses_the_native_field_type_map(): void {Functions\when('parse_blocks')->justReturn([['blockName'=>'acf/image','attrs'=>['data'=>['image'=>77]],'innerBlocks'=>[]]]);$hits=$this->invoke('historyReferences',[[['post_id'=>11,'generated_markup'=>'ACF image block']],[77],[42],[],['blocks'=>['acf/image'=>['field_type_map'=>['image'=>'image']]]]]);$this->assertCount(1,$hits);}
    public function test_unrelated_history_is_not_a_reference(): void {Functions\when('parse_blocks')->justReturn([]);$hits=$this->invoke('historyReferences',[[['post_id'=>11,'generated_markup'=>'unrelated history']], [77],[42],[],[]]);$this->assertSame([],$hits);}

    private function has(mixed $value,array $ids): bool {return $this->invoke('contains',[$value,$ids]);}
    public function test_composite_members_other_than_id_are_references(): void
    {
        self::assertTrue($this->has(['id'=>5,'image'=>77],[77]),'array composite');
        self::assertTrue($this->has('{"id":5,"image":77}',[77]),'JSON composite');
        self::assertTrue($this->has('{"a":{"b":[{"c":77}]}}',[77]),'nested JSON');
        self::assertTrue($this->has(serialize(['id'=>5,'image'=>77]),[77]),'serialized composite');
        self::assertTrue($this->has(serialize(['x'=>json_encode(['y'=>[1,77]])]),[77]),'serialized containing JSON');
        self::assertTrue($this->has('4,77,9',[77]),'CSV');
        self::assertTrue($this->has(' 4 , 77 ',[77]),'CSV with spaces');
        self::assertTrue($this->has('77',[77]));self::assertTrue($this->has(77,[77]));self::assertTrue($this->has(77.0,[77]));
    }
    public function test_ids_are_whole_integers_never_substrings(): void
    {
        foreach([177,770,'177','770','1,77x',['id'=>5,'image'=>177],'{"image":177}','a:1:{s:1:"k";i:177;}','4,177,9','prefix 77 suffix','77px',null,true,false,'',[],'[note]','{not json}']as $decoy)self::assertFalse($this->has($decoy,[77]),json_encode($decoy));
    }
    public function test_serialized_objects_are_never_instantiated_and_bounds_fail_closed(): void
    {
        self::assertFalse($this->has('O:8:"stdClass":1:{s:1:"a";i:1;}',[77]));
        self::assertTrue($this->has('O:8:"stdClass":1:{s:1:"a";i:77;}',[77]),'object members are still traversed');
        $deep=str_repeat('[',40).'1'.str_repeat(']',40);self::assertTrue($this->has($deep,[77]),'over the depth bound refuses recovery');
        self::assertTrue($this->has(str_repeat('a',1048577),[77]),'over the size bound refuses recovery');
        self::assertTrue($this->has(array_fill(0,20001,0),[77]),'over the node bound refuses recovery');
        self::assertTrue($this->has('a:1:{s:1:"k";i:7',[77]),'corrupt serialized text cannot be proven unrelated');
        $o=new \stdClass();$o->x=77;self::assertTrue($this->has($o,[77]));
    }
}
