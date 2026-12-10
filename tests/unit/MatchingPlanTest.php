<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\MatchingPlan;
final class MatchingPlanTest extends TestCase
{
    private function catalogue(): array
    {
        $base=['allowed_in_context'=>true,'inserter'=>true,'generation_supported'=>true,'keywords'=>[],'description'=>'','parent'=>[],'ancestor'=>[],'allowed_blocks'=>[]];
        return \TimberlandAIPageBuilder\CatalogueIntegrity::seal(['version'=>'1.0.0','fingerprint'=>str_repeat('b',64),'project'=>['job_id'=>'fixture'],
            'developer'=>['patterns'=>[['id'=>'twig:@atoms/card/_card.tpl.twig','name'=>'card','guidance'=>['text'=>'Reusable card primitive.']]]],
            'editor'=>['blocks'=>[
                'acf/section'=>['id'=>'block:acf/section','name'=>'acf/section','title'=>'Section','allowed_blocks'=>['acf/image']]+$base,
                'acf/image'=>['id'=>'block:acf/image','name'=>'acf/image','title'=>'Image','parent'=>['acf/section']]+$base,
                'acf/disabled'=>['id'=>'block:acf/disabled','name'=>'acf/disabled','title'=>'Disabled','allowed_in_context'=>false]+$base],
                'registered_patterns'=>[['id'=>'registered-pattern:missing','title'=>'Missing dependency','blocks_used'=>['missing/block']]],'synced_patterns'=>[]]]);
    }
    private function region(): array
    {
        return ['id'=>'region-1','surface'=>'editor','intent'=>'Image in section','strategy'=>'configure','rationale'=>'Available image fields express the region.',
            'considered'=>[['id'=>'block:acf/image','reason'=>'Provides the intended image.']],'selected'=>['block:acf/image'],'assets'=>['Confirmed image'],'interactions'=>[],
            'acceptance_checks'=>array_map(static fn($kind)=>['kind'=>$kind,'description'=>'Verify the exact region: '.$kind],['render','visual','accessibility','performance','contract','functional'])];
    }
    private function request(array $region):array{return ['catalogue_sha256'=>str_repeat('a',64),'scope'=>'component','regions'=>[$region]];}
    public function test_reuse_and_development_plans_are_advisory_and_catalogue_bound():void
    {
        $region=$this->region();$plan=MatchingPlan::create($this->catalogue(),str_repeat('a',64),$this->request($region));
        self::assertFalse($plan['requires_development']);self::assertSame('none',$plan['authorization']);self::assertSame('not-run',$plan['regions'][0]['verification']);
        $region['strategy']='create-new';$region['selected']=[];$region['development_tier']='child';$region['gap']='No comparison interaction.';
        $plan=MatchingPlan::create($this->catalogue(),str_repeat('a',64),$this->request($region));self::assertTrue($plan['requires_development']);
    }
    public function test_keyword_misses_never_establish_absence_and_browse_remains_possible():void
    {
        $matches=MatchingPlan::candidates($this->catalogue(),'unfindable hologram');self::assertSame([],$matches['matches']);self::assertFalse($matches['absence_established']);
        self::assertCount(1,MatchingPlan::candidates($this->catalogue(),'','editor',0,1)['matches']);
        self::assertNotEmpty(MatchingPlan::candidates($this->catalogue(),'image')['matches']);
    }
    public function test_existing_nesting_service_checks_the_explicit_composition():void
    {
        $r=$this->region();$r['strategy']='compose';$r['selected'][]='block:acf/section';$r['considered'][]=['id'=>'block:acf/section','reason'=>'Required container'];
        $r['block_tree']=[['block'=>'acf/section','children'=>[['block'=>'acf/image']]]];
        $p=MatchingPlan::create($this->catalogue(),str_repeat('a',64),$this->request($r));self::assertSame('passed-structure-only',$p['regions'][0]['nesting_validation']);
        $r['block_tree']=[['block'=>'acf/image']];$this->expectException(\RuntimeException::class);MatchingPlan::create($this->catalogue(),str_repeat('a',64),$this->request($r));
    }
    private function withHidden(): array
    {
        $c=$this->catalogue();$base=['allowed_in_context'=>true,'inserter'=>true,'generation_supported'=>true,'keywords'=>[],'description'=>'','parent'=>[],'ancestor'=>[],'allowed_blocks'=>[]];
        $c['editor']['blocks']['acf/hidden']=['id'=>'block:acf/hidden','name'=>'acf/hidden','title'=>'Hidden image helper','inserter'=>false]+$base;
        $c['editor']['registered_patterns'][]=['id'=>'registered-pattern:hidden','title'=>'Hidden pattern','blocks_used'=>['acf/image'],'inserter'=>false];
        $c['editor']['user_patterns']=[['id'=>'user-pattern:7','title'=>'Unsynced user pattern','blocks_used'=>['acf/image'],'sync_status'=>'unsynced']];
        return \TimberlandAIPageBuilder\CatalogueIntegrity::seal($c);
    }
    public function test_inserter_false_entries_are_never_offered_or_selectable_but_unsynced_user_patterns_are():void
    {
        $c=$this->withHidden();$ids=array_column(MatchingPlan::candidates($c,'','editor',0,24)['matches'],'id');
        self::assertNotContains('block:acf/hidden',$ids);self::assertNotContains('registered-pattern:hidden',$ids);
        self::assertContains('block:acf/image',$ids,'visible entries remain offered');self::assertContains('user-pattern:7',$ids,'unsynced user patterns remain offered');
        self::assertNotContains('block:acf/hidden',array_column(MatchingPlan::candidates($c,'hidden image helper')['matches'],'id'),'a direct keyword hit does not bypass the inserter flag');
        foreach(['block:acf/hidden','registered-pattern:hidden']as $hidden){
            $r=$this->region();$r['considered'][]=['id'=>$hidden,'reason'=>'Review'];$r['selected']=[$hidden];
            try{MatchingPlan::create($c,str_repeat('a',64),$this->request($r));self::fail($hidden.' was selectable');}catch(\RuntimeException $e){self::assertStringContainsString('unavailable in this editor context',$e->getMessage());}
        }
    }
    public function test_a_duplicate_catalogue_identity_is_refused():void
    {
        $c=$this->catalogue();$c['developer']['patterns'][]=['id'=>'block:acf/image','name'=>'shadow','guidance'=>['text'=>'x']];$c=\TimberlandAIPageBuilder\CatalogueIntegrity::seal($c);
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Duplicate catalogue identity');MatchingPlan::entries($c);
    }
    /** @dataProvider invalidCases */
    public function test_invalid_decisions_fail_closed(string $case):void
    {
        $r=$this->region();$q=$this->request($r);
        if($case==='stale')$q['catalogue_sha256']=str_repeat('f',64);
        if($case==='authority')$q['allowed_tiers']=['framework'];
        if($case==='self-verified')$r['verification']='passed';
        if($case==='unreviewed')$r['selected']=['block:acf/section'];
        if($case==='twig-editor'){$r['considered'][]=['id'=>'twig:@atoms/card/_card.tpl.twig','reason'=>'Looks close'];$r['selected']=['twig:@atoms/card/_card.tpl.twig'];}
        if($case==='tier'){$r['strategy']='extend';$r['gap']='Needed variant';$r['development_tier']='framework';}
        if($case==='gap'){$r['strategy']='create-new';$r['development_tier']='child';}
        if($case==='check-control')$r['acceptance_checks'][0]['required']=false;
        if($case==='checks')$r['acceptance_checks']=[['kind'=>'render','description'=>'Only rendering']];
        if($case==='disabled'){$r['considered'][]=['id'=>'block:acf/disabled','reason'=>'Review'];$r['selected']=['block:acf/disabled'];}
        if($case==='missing-pattern'){$r['considered'][]=['id'=>'registered-pattern:missing','reason'=>'Review'];$r['selected']=['registered-pattern:missing'];}
        if($case==='compose-without-tree'){$r['strategy']='compose';$r['selected'][]='block:acf/section';$r['considered'][]=['id'=>'block:acf/section','reason'=>'Container'];}
        $messages=['check-control'=>'Acceptance checks need a recognised kind and concrete description.','stale'=>'Stale or unbound catalogue document.','authority'=>'The plan record cannot supply authority or extra control fields.','self-verified'=>'Unknown region or self-supplied verification/control fields.','unreviewed'=>'Selected candidates must have been reviewed.','twig-editor'=>'A Twig primitive cannot be placed directly in the editor.','tier'=>'Development needs an allowed tier and precise reviewed gap.','gap'=>'Development needs an allowed tier and precise reviewed gap.','checks'=>'Required render, visual, accessibility, performance, interaction or development checks are missing.','disabled'=>'A selected block is unavailable in this editor context.','missing-pattern'=>'Pattern contains unavailable blocks.','compose-without-tree'=>'Editor block composition needs an explicit placement tree.'];
        $q['regions']=[$r];$this->expectException(\RuntimeException::class);$this->expectExceptionMessage($messages[$case]);MatchingPlan::create($this->catalogue(),str_repeat('a',64),$q);
    }
    public static function invalidCases():array{return array_map(static fn($v)=>[$v],['stale','authority','self-verified','unreviewed','twig-editor','tier','gap','checks','disabled','missing-pattern','compose-without-tree','check-control']);}
}
