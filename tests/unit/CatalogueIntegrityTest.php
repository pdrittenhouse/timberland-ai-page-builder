<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\CatalogueIntegrity;
final class CatalogueIntegrityTest extends TestCase
{
    private function snapshot():array{return ['version'=>'1.0.0','project'=>['job_id'=>'one','child'=>'child','parent'=>'parent'],'editor'=>['blocks'=>['acf/real'=>['name'=>'acf/real']]],'developer'=>['patterns'=>[]]];}
    private function catalogue():array{$snapshot=$this->snapshot();unset($snapshot['project']['job_id']);return CatalogueIntegrity::seal(['version'=>'1.0.0','project'=>['job_id'=>'one','child'=>'child','parent'=>'parent'],'editor'=>$snapshot['editor'],'developer'=>$snapshot['developer'],'source_evidence'=>[],'runtime_snapshot_sha256'=>CatalogueIntegrity::digest($snapshot)]);}
    public function test_fingerprint_is_recomputed_not_trusted():void{$c=$this->catalogue();CatalogueIntegrity::verify($c);$c['editor']['blocks']['acf/invented']=['name'=>'acf/invented'];$this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Catalogue integrity failed');CatalogueIntegrity::verify($c);}
    public function test_identical_state_in_another_job_is_fresh():void{$s=$this->snapshot();$s['project']['job_id']='different';CatalogueIntegrity::verify($this->catalogue(),null,$s);self::assertTrue(true);}
    public function test_rehashing_an_invented_block_does_not_make_it_match_the_current_registry():void{$c=$this->catalogue();$c['editor']['blocks']['acf/invented']=['name'=>'acf/invented'];$c=CatalogueIntegrity::seal($c);$this->expectException(\RuntimeException::class);$this->expectExceptionMessage('actual registry snapshot');CatalogueIntegrity::verify($c,null,$this->snapshot());}
}
