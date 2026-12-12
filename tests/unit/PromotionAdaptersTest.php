<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;
use TimberlandAIPageBuilder\PromotionGraph;
use TimberlandAIPageBuilder\PromotionMedia;
final class PromotionAdaptersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();Monkey\setUp();
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('taxonomy_exists')->justReturn(true);
        Functions\when('get_taxonomy')->justReturn((object)['cap'=>(object)['manage_terms'=>'manage_categories']]);
        Functions\when('sanitize_text_field')->alias(static fn($value)=>strip_tags($value));
        Functions\when('sanitize_title')->alias(static fn($value)=>strtolower(str_replace(' ','-',$value)));
        Functions\when('wp_getimagesize')->alias(static fn($file)=>getimagesize($file));
        Functions\when('wp_check_filetype_and_ext')->justReturn(['ext'=>'png','type'=>'image/png']);
    }
    protected function tearDown(): void {Monkey\tearDown();parent::tearDown();}
    private function graph(): array {return [['ref'=>'child','kind'=>'term','taxonomy'=>'category','name'=>'Child','slug'=>'child','parent_ref'=>'parent'],['ref'=>'parent','kind'=>'term','taxonomy'=>'category','name'=>'Parent','slug'=>'parent']];}
    private function grants(): array {return ['graph_create'=>['child'=>['kind'=>'term','taxonomy'=>'category'],'parent'=>['kind'=>'term','taxonomy'=>'category']]];}
    public function test_out_of_order_acyclic_graph_is_valid_but_cycle_is_refused(): void
    {
        PromotionGraph::validate($this->graph(),$this->grants());$this->addToAssertionCount(1);$cycle=$this->graph();$cycle[1]['parent_ref']='child';$this->expectExceptionMessage('Cyclic graph parents');PromotionGraph::validate($cycle,$this->grants());
    }
    public function test_graph_creation_cannot_supply_its_own_grant(): void
    {
        $this->expectExceptionMessage('exceeds the provisioned grant');PromotionGraph::validate($this->graph(),['graph_create'=>[]]);
    }
    public function test_graph_rejects_unknown_fields_and_typed_reference_confusion(): void
    {
        $nodes=$this->graph();$nodes[0]['parent_ref']=['parent'];$this->expectExceptionMessage('Invalid graph reference');PromotionGraph::validate($nodes,$this->grants());
    }
    private function media(): array
    {
        $path=dirname(__DIR__).'/Fixture/media/fixture.png';$media=['ref'=>'photo','sha256'=>hash_file('sha256',$path),'mime'=>'image/png'];return [[$media],['import_sources'=>['photo'=>['path'=>$path,'sha256'=>$media['sha256'],'mime'=>'image/png']]]];
    }
    public function test_media_bytes_are_compared_to_the_grant_with_a_valid_positive_control(): void
    {
        [$imports,$policy]=$this->media();PromotionMedia::validate($imports,$policy);$this->addToAssertionCount(1);$imports[0]['sha256']=str_repeat('0',64);$this->expectExceptionMessage('Unprovisioned or changed media source');PromotionMedia::validate($imports,$policy);
    }
    public function test_package_cannot_choose_a_media_source_path(): void
    {
        [$imports,$policy]=$this->media();$imports[0]['path']='/ungranted';$this->expectExceptionMessage('Invalid or duplicate import');PromotionMedia::validate($imports,$policy);
    }
    public function test_declared_mime_cannot_hide_the_actual_file_type(): void
    {
        [$imports,$policy]=$this->media();$imports[0]['mime']=$policy['import_sources']['photo']['mime']='image/jpeg';$this->expectExceptionMessage('Actual media type');PromotionMedia::validate($imports,$policy);
    }
}
