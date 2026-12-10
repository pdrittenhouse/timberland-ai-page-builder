<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{DesignSpecification,DevelopmentHandoff,FigmaReading,FigmaReview};
use Timberland\Framework\{FigmaStructure,FigmaClient,FigmaUrl};
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;
use Brain\Monkey\Functions;
final class DesignDevelopmentTest extends TestCase
{
    use WordPressStubs;
    private array $cache=[];
    protected function setUp():void {
        $this->stubWordPress();
        Functions\when('get_transient')->alias(fn($k)=>$this->cache[$k]??false);
        Functions\when('set_transient')->alias(function($k,$v){$this->cache[$k]=$v;return true;});
        Functions\when('delete_transient')->alias(function($k){$had=isset($this->cache[$k]);unset($this->cache[$k]);return $had;});
        Functions\when('wp_parse_url')->alias(static fn($u,$c=-1)=>parse_url($u,$c));
        Functions\when('wp_parse_str')->alias(static function($s,&$r){parse_str($s,$r);});
    }
    protected function tearDown():void {$this->unstubWordPress();}
    private function payload():array {return ['version'=>'revision-7','lastModified'=>'2026-12-03T00:00:00Z','nodes'=>['1:2'=>['document'=>['id'=>'1:2','name'=>'Notice','type'=>'FRAME','absoluteBoundingBox'=>['width'=>320.5,'height'=>80,'x'=>0,'y'=>0],'visible'=>false,'opacity'=>0,'cornerRadius'=>2.5,'layoutMode'=>'HORIZONTAL','paddingLeft'=>0,'fills'=>[['type'=>'IMAGE','imageRef'=>'asset-1','scaleMode'=>'CROP','imageTransform'=>[[1,0,-0.25],[0,1,0]]]],'children'=>[['id'=>'1:3','type'=>'TEXT','characters'=>'A notice','style'=>['fontFamily'=>'Verified fixture family','fontSize'=>14.5]]]]]]];}
    private function reading():array {$p=$this->payload();return ['payload'=>$p,'sha256'=>hash('sha256',json_encode($p,JSON_UNESCAPED_SLASHES)),'file'=>'fixtureFile','node'=>'1:2','fetched_at'=>1,'cached'=>false];}
    private function request():array {return ['scope'=>'component','source'=>'figma','regions'=>[['id'=>'notice','node'=>'1:2']],'inferences'=>[['id'=>'toggle','region_id'=>'notice','description'=>'Toggle details on activation.','reason'=>'Interaction requested by the fixture operator; not visible in the static frame.']]];}
    public function test_selected_component_keeps_root_fractional_zero_false_text_crop_and_revision():void {
        $s=DesignSpecification::normalize($this->request(),[],$this->reading(),true);$f=$s['regions'][0]['facts'];
        self::assertSame(320.5,$f['absoluteBoundingBox']['width']);self::assertSame(0,$f['opacity']);self::assertFalse($f['visible']);self::assertSame(2.5,$f['cornerRadius']);
        self::assertSame(-0.25,$f['fills'][0]['imageTransform'][0][2]);self::assertSame('A notice',$f['children'][0]['characters']);self::assertSame(14.5,$f['children'][0]['style']['fontSize']);
        self::assertSame('revision-7',$s['source']['revision']);self::assertSame('fixtureFile',$s['source']['file']);self::assertSame('project-reader',$s['source']['evidence']);self::assertSame([],$s['accepted_deviations']);
        self::assertArrayNotHasKey('fontSize',$f);self::assertSame('measured-figma',$s['regions'][0]['facts_evidence']);
    }
    public function test_screenshots_remain_inferred_and_all_scopes_share_the_specification():void {
        foreach(['site','page','section','component','targeted-edit']as $scope){
            $s=DesignSpecification::normalize(['scope'=>$scope,'source'=>'screenshot','regions'=>[['id'=>'notice','reference_id'=>'screen','observations'=>['possibleFont'=>'Unconfirmed','radius'=>0]]]], [['id'=>'screen','width'=>320,'height'=>80,'sha256'=>str_repeat('a',64),'mime'=>'image/png','evidence'=>'measured-file']]);
            self::assertSame($scope,$s['scope']);self::assertSame('inferred-from-pixels',$s['regions'][0]['facts_evidence']);self::assertNull($s['source']['revision']);self::assertNull($s['source']['file']);self::assertNull($s['source']['payload_sha256']);
        }
    }
    public function test_review_and_design_share_one_fetched_resource_but_not_projection_identity():void {
        $p=$this->payload();$client=new class($p)extends FigmaClient{public int $calls=0;public function __construct(private array $p){parent::__construct('fixture');}public function fetch_node(FigmaUrl $r){$this->calls++;return $this->p;}};
        $ref=FigmaUrl::parse('https://www.figma.com/design/fixtureFile/Test?node-id=1-2');
        $review=FigmaReview::inspect($ref,0,$client);$resource=FigmaReading::read($ref,$client);$design=DesignSpecification::normalize($this->request(),[],$resource,true);
        self::assertSame(1,$client->calls);self::assertTrue($resource['cached']);self::assertSame($review['reading']['payload_sha256'],$design['source']['payload_sha256']);self::assertNotSame($review['reading']['projection'],$design['source']['projection']);
        FigmaReading::read($ref,$client,true);self::assertSame(2,$client->calls);FigmaReview::forget($ref);FigmaReading::read($ref,$client);self::assertSame(3,$client->calls);
    }
    /** @dataProvider badInputs */
    public function test_bad_design_inputs_fail_explicitly(string $case):void {
        $r=$this->request();$reading=$this->reading();$refs=[];
        if($case==='fake-approval')$r['approved']=true;
        if($case==='fake-measurement')$r['regions'][0]['observations']=['font'=>'Guess'];
        if($case==='unknown-node')$r['regions'][0]['node']='9:9';
        if($case==='duplicate-region')$r['regions'][]=$r['regions'][0];
        if($case==='bad-relation')$r['responsive']=[['id'=>'mobile','region_id'=>'notice','related_region_id'=>'missing','description'=>'Mobile','reason'=>'Provided']];
        if($case==='wrong-hash')$reading['sha256']=str_repeat('0',64);
        if($case==='pixels-figma'){$r['source']='screenshot';$r['regions'][0]=['id'=>'notice','reference_id'=>'screen','observations'=>[]];}
        if($case==='oversize')$r['padding']=str_repeat('x',262145);
        $this->expectException(\RuntimeException::class);DesignSpecification::normalize($r,$refs,$reading);
    }
    public static function badInputs():array{return array_map(static fn($c)=>[$c],['fake-approval','fake-measurement','unknown-node','duplicate-region','bad-relation','wrong-hash','pixels-figma','oversize']);}
    private function handoffInputs(bool $projectReader=false):array {
        $spec=DesignSpecification::normalize($this->request(),[],$this->reading(),$projectReader);$hash=str_repeat('a',64);
        $catalogue=['version'=>'1.0.0','fingerprint'=>str_repeat('b',64),'project'=>['job_id'=>'fixture','parent'=>'parent','child'=>'child'],'developer'=>['patterns'=>[['id'=>'twig:@atoms/badge/_badge.tpl.twig','name'=>'badge','guidance'=>['text'=>'Existing badge']]],'consumers'=>[]],'editor'=>['blocks'=>[],'registered_patterns'=>[],'synced_patterns'=>[]]];
        $matching=['catalogue_sha256'=>$hash,'scope'=>'component','regions'=>[['id'=>'notice','surface'=>'developer','intent'=>'Notice','strategy'=>'create-new','rationale'=>'New approved interaction','considered'=>[['id'=>'twig:@atoms/badge/_badge.tpl.twig','reason'=>'Reuse the badge primitive']],'selected'=>[],'assets'=>[],'interactions'=>['Toggle details'],'development_tier'=>'child','gap'=>'Details toggle and field configuration.','acceptance_checks'=>array_map(static fn($k)=>['kind'=>$k,'description'=>'Verify '.$k],['render','visual','accessibility','performance','functional','contract'])]]];
        $work=['items'=>[['region_id'=>'notice','kind'=>'pattern','name'=>'design-notice','tier'=>'child','level'=>'02-molecules','composes'=>['twig:@atoms/badge/_badge.tpl.twig'],'requirements'=>['Keyboard-accessible details toggle.']]]];
        $review=['design_sha256'=>$hash,'catalogue_sha256'=>$hash,'matching_sha256'=>$hash,'work_sha256'=>$hash,'reviewed_region_ids'=>['notice'],'accepted_deviation_ids'=>[]];
        $catalogue=\TimberlandAIPageBuilder\CatalogueIntegrity::seal($catalogue);
        return [$spec,$hash,$catalogue,$hash,$matching,$hash,$work,$review,$hash];
    }
    public function test_handoff_binds_all_documents_and_cannot_authorize_or_certify_its_work():void {
        $h=DevelopmentHandoff::create(...$this->handoffInputs());self::assertSame('none',$h['authorization']);self::assertSame('new:pattern',$h['items'][0]['generator']['script']);self::assertSame('not-run',$h['items'][0]['verification']);self::assertContains('production-build-in-owning-tier',$h['items'][0]['required_gates']);self::assertContains('storybook-story',$h['items'][0]['required_artifacts']);
    }
    /** @dataProvider badWork */
    public function test_handoff_refuses_stale_review_scope_escalation_and_uncovered_gaps(string $case):void {
        $v=$this->handoffInputs();
        if($case==='stale')$v[7]['design_sha256']=str_repeat('c',64);
        if($case==='authority')$v[6]['approved']=true;
        if($case==='tier')$v[6]['items'][0]['tier']='framework';
        if($case==='path')$v[6]['items'][0]['name']='../../escape';
        if($case==='missing-work')$v[6]['items']=[];
        if($case==='fake-pattern')$v[6]['items'][0]['composes']=['twig:invented'];
        if($case==='no-review')$v[7]['reviewed_region_ids']=[];
        $this->expectException(\RuntimeException::class);DevelopmentHandoff::create(...$v);
    }
    public static function badWork():array{return array_map(static fn($c)=>[$c],['stale','authority','tier','path','missing-work','fake-pattern','no-review']);}
    public function test_persisted_pixels_cannot_be_promoted_to_measured_facts():void {
        $s=DesignSpecification::normalize(['scope'=>'component','source'=>'screenshot','regions'=>[['id'=>'notice','reference_id'=>'screen','observations'=>[]]]],[['id'=>'screen','width'=>1,'height'=>1,'sha256'=>str_repeat('a',64),'mime'=>'image/png','evidence'=>'measured-file']]);
        $s['regions'][0]['facts_evidence']='measured-figma';$this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Invalid persisted region facts/provenance.');DesignSpecification::validate($s);
    }
    public function test_missing_design_region_cannot_disappear_from_the_handoff():void {
        $v=$this->handoffInputs();$extra=$v[0]['regions'][0];$extra['id']='mobile';$v[0]['regions'][]=$extra;
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Matching decisions name an unknown design region.');DevelopmentHandoff::create(...$v);
    }
    public function test_one_artifact_can_cover_explicit_reviewed_responsive_regions():void {
        $v=$this->handoffInputs();$extra=$v[0]['regions'][0];$extra['id']='mobile';$v[0]['regions'][]=$extra;
        $decision=$v[4]['regions'][0];$decision['id']='mobile';$v[4]['regions'][]=$decision;$v[7]['reviewed_region_ids'][]='mobile';$v[6]['items'][0]['additional_region_ids']=['mobile'];
        $v[0]['annotations']['responsive']=[['id'=>'mobile-link','region_id'=>'mobile','related_region_id'=>'notice','description'=>'Same component at mobile width','reason'=>'Explicit fixture relationship']];
        self::assertCount(1,DevelopmentHandoff::create(...$v)['items']);
    }
    public function test_reference_identity_and_root_boundaries_fail_safely():void {
        $root=sys_get_temp_dir().'/phase4-refs-'.bin2hex(random_bytes(5));mkdir($root);copy(__DIR__.'/../Fixture/media/fixture.png',$root.'/reference.png');
        try {
            $hash=hash_file('sha256',$root.'/reference.png');$refs=DesignSpecification::references([['id'=>'ref','path'=>'reference.png','sha256'=>$hash]],$root);self::assertSame(64,$refs[0]['width']);
            foreach([['path'=>'../outside','sha256'=>$hash],['path'=>'reference.png','sha256'=>str_repeat('0',64)]]as $bad){
                try{DesignSpecification::references([['id'=>'bad']+$bad],$root);self::fail('Unsafe reference accepted');}catch(\RuntimeException $e){self::assertNotSame('',$e->getMessage());}
            }
        }finally{unlink($root.'/reference.png');rmdir($root);}
    }

    public function test_shared_generation_context_preserves_the_spec_without_relabelling_inference():void {
        $spec=DesignSpecification::normalize($this->request(),[],$this->reading());
        $prompt=\TimberlandAIPageBuilder\DesignContext::prompt(['sections'=>[],'design_specification'=>$spec]);
        self::assertStringContainsString('FACTS AND INFERENCES',$prompt);self::assertStringNotContainsString('CONFIRMED DESIGN DATA',$prompt);self::assertStringContainsString('"opacity":0',$prompt);self::assertStringContainsString('not visible in the static frame',$prompt);
    }

    public function test_template_handoff_contains_complete_scoped_generator_answers():void {
        $v=$this->handoffInputs();$v[2]['developer']['consumers']=[['id'=>'template:pages/page.twig']];$v[2]=\TimberlandAIPageBuilder\CatalogueIntegrity::seal($v[2]);
        $v[6]['items'][0]=['region_id'=>'notice','kind'=>'template','name'=>'notice-page','tier'=>'child','composes'=>['twig:@atoms/badge/_badge.tpl.twig'],'requirements'=>['Render through the real page controller.'],'consumer_id'=>'template:pages/page.twig','template_options'=>['mode'=>'page','pageType'=>'page-slug','pageSlug'=>'notice-page','pageScss'=>false]];
        $handoff=DevelopmentHandoff::create(...$v);self::assertContains('--pageSlug=notice-page',$handoff['items'][0]['generator']['argv']);self::assertNotContains('--name=notice-page',$handoff['items'][0]['generator']['argv']);
        $v[6]['items'][0]['template_options']['location']='framework';$this->expectException(\RuntimeException::class);DevelopmentHandoff::create(...$v);
    }
    public function test_work_document_binding_cannot_be_reused_for_changed_work():void {
        $v=$this->handoffInputs();$v[8]=str_repeat('c',64);$this->expectException(\RuntimeException::class);$this->expectExceptionMessage('External review does not bind the exact input documents.');DevelopmentHandoff::create(...$v);
    }

    public function test_sixteen_level_figma_projection_reaches_generation_context_without_truncation():void {
        $payload=$this->payload();$node=['id'=>'deep-text','type'=>'TEXT','characters'=>'Deep preserved leaf'];
        for($i=15;$i>=1;$i--)$node=['id'=>'nested-'.$i,'type'=>'FRAME','children'=>[$node]];
        $payload['nodes']['1:2']['document']['children']=[$node];$reading=$this->reading();$reading['payload']=$payload;$reading['sha256']=hash('sha256',\TimberlandAIPageBuilder\Verification\ProjectMeasurement::encode($payload));
        $spec=DesignSpecification::normalize($this->request(),[],$reading);DesignSpecification::validate($spec);
        $prompt=\TimberlandAIPageBuilder\DesignContext::prompt(['sections'=>[],'design_specification'=>$spec]);
        self::assertStringContainsString('Deep preserved leaf',$prompt);self::assertStringContainsString('asset-1',$prompt);self::assertStringContainsString('supplied-figma-unverified',$prompt);self::assertStringNotContainsString('measured-figma',$prompt);
    }

    private function templateWork(string $name,array $options):array {
        $v=$this->handoffInputs();$v[2]['developer']['consumers']=[['id'=>'template:pages/page.twig']];$v[2]=\TimberlandAIPageBuilder\CatalogueIntegrity::seal($v[2]);
        $v[6]['items'][0]=['region_id'=>'notice','kind'=>'template','name'=>$name,'tier'=>'child','composes'=>['twig:@atoms/badge/_badge.tpl.twig'],'requirements'=>['Keep the real page context.'],'consumer_id'=>'template:pages/page.twig','template_options'=>$options+['mode'=>'page','pageScss'=>false]];
        return $v;
    }
    public function test_page_template_name_is_bound_to_the_actual_generated_slug_without_page_slug():void {
        // The generator lowercases BEFORE kebab-casing: NoticePage is written as page-template-noticepage.php.
        $v=$this->templateWork('noticepage',['pageType'=>'page-template','pageTemplateName'=>'NoticePage']);
        $handoff=DevelopmentHandoff::create(...$v);self::assertContains('--pageTemplateName=NoticePage',$handoff['items'][0]['generator']['argv']);
        $v[6]['items'][0]['template_options']['pageTemplateName']='Totally Different Layout';$this->expectException(\RuntimeException::class);$this->expectExceptionMessage('differs from the work artifact name');DevelopmentHandoff::create(...$v);
    }
    public function test_the_old_camel_case_split_name_is_refused_because_the_generator_would_not_write_it():void {
        $v=$this->templateWork('notice-page',['pageType'=>'page-template','pageTemplateName'=>'NoticePage']);
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Page template display name differs from the work artifact name');DevelopmentHandoff::create(...$v);
    }
    /** @dataProvider generatorNamingCases */
    public function test_handoff_accepts_exactly_the_name_the_generator_writes(string $pageType,string $key,string $input,string $name):void {
        $v=$this->templateWork($name,['pageType'=>$pageType,$key=>$input]);
        self::assertSame($name,DevelopmentHandoff::create(...$v)['items'][0]['name']);
        $wrong=$this->templateWork($name.'-x',['pageType'=>$pageType,$key=>$input]);
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessageMatches('/differs from the work artifact name/');DevelopmentHandoff::create(...$wrong);
    }
    public static function generatorNamingCases():array {
        return [
            'NoticePage'=>['page-template','pageTemplateName','NoticePage','noticepage'],
            'Some2ndThing'=>['page-template','pageTemplateName','Some2ndThing','some-2-ndthing'],
            'spaces ordinal'=>['page-template','pageTemplateName','Some 2nd Thing','some-2nd-thing'],
            'hyphen'=>['page-template','pageTemplateName','landing-page','landing-page'],
            'underscore'=>['page-template','pageTemplateName','landing_page','landing-page'],
            'apostrophe'=>['page-template','pageTemplateName',"User's Landing",'users-landing'],
            'page2 slug'=>['page-slug','pageSlug','page2','page-2'],
            'h1-hero slug'=>['page-slug','pageSlug','h1-hero','h-1-hero'],
            'camel slug'=>['page-slug','pageSlug','AboutUs','about-us'],
        ];
    }
    public function test_raw_page_slug_that_the_generator_would_rewrite_is_refused_as_the_work_name():void {
        $v=$this->templateWork('page2',['pageType'=>'page-slug','pageSlug'=>'page2']);
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Template generator target differs from the work artifact name');DevelopmentHandoff::create(...$v);
    }
    public function test_cpt_slug_uses_the_generator_filter_and_validation():void {
        $v=$this->templateWork('event-type',['mode'=>'cpt','cptSlug'=>'Event Type']);self::assertSame('event-type',DevelopmentHandoff::create(...$v)['items'][0]['name']);
        $bad=$this->templateWork('event-type',['mode'=>'cpt','cptSlug'=>'Event_Type']);$this->expectException(\RuntimeException::class);DevelopmentHandoff::create(...$bad);
    }
    public function test_template_slug_normalisers_match_the_recorded_generator_contract():void {
        // Fixture is produced by RUNNING templategen (generator_files) and the generator's own normalisers (normaliser).
        $c=json_decode(file_get_contents(dirname(__DIR__).'/fixtures/template-slug-contract.json'),true,16,JSON_THROW_ON_ERROR);
        self::assertGreaterThan(30,count($c['generator_files']));
        foreach($c['generator_files']as $f){
            $expected=match($f['kind']){'template'=>'page-template-'.DevelopmentHandoff::templateSlug($f['input']).'.php','pageSlug'=>'page-'.DevelopmentHandoff::pageSlug($f['input']).'.php','cpt'=>'single-'.DevelopmentHandoff::cptSlug($f['input']).'.php'};
            self::assertSame($f['php'],$expected,$f['kind'].' '.$f['input']);
        }
        foreach($c['normaliser']as $n){
            if(preg_match('/[^\x20-\x7e]/',$n['input']))continue;
            self::assertSame($n['template'],DevelopmentHandoff::templateSlug($n['input']),json_encode($n['input']));
            self::assertSame($n['pageSlug'],DevelopmentHandoff::pageSlug($n['input']),json_encode($n['input']));
            self::assertSame(preg_match('/^[a-z0-9-]+$/D',$n['cpt'])?$n['cpt']:'',DevelopmentHandoff::cptSlug($n['input']),json_encode($n['input']));
        }
    }
    public function test_child_work_refuses_a_runtime_without_an_active_child():void {
        $v=$this->handoffInputs();$v[2]['project']['child']=$v[2]['project']['parent'];$v[2]=\TimberlandAIPageBuilder\CatalogueIntegrity::seal($v[2]);$this->expectException(\RuntimeException::class);$this->expectExceptionMessage('child theme');DevelopmentHandoff::create(...$v);
    }
    public function test_supplied_design_provenance_remains_visible_in_the_development_handoff():void {
        $handoff=DevelopmentHandoff::create(...$this->handoffInputs());self::assertStringContainsString('supplied-figma-unverified',json_encode($handoff['design_evidence']));
    }


    /** What a browser/disk round trip does to a saved specification. */
    private function persisted(array $spec):array {return json_decode(json_encode($spec,JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION),true,64,JSON_THROW_ON_ERROR);}
    private function measuredSpec():array {return $this->persisted(DesignSpecification::normalize($this->request(),[],$this->reading(),true));}
    /** Both consumers of a saved spec: prompt generation and the development handoff. */
    private function assertBothRefuse(array $spec,string $message):void {
        foreach(['prompt'=>fn()=>\TimberlandAIPageBuilder\DesignContext::prompt($spec),'handoff'=>function()use($spec){$v=$this->handoffInputs();$v[0]=$spec;return DevelopmentHandoff::create(...$v);}]as $name=>$run) {
            try{$run();self::fail($name.' accepted a forged measured provenance claim.');}catch(\RuntimeException $e){self::assertStringContainsString($message,$e->getMessage(),$name);}
        }
    }
    public function test_saved_runtime_reader_spec_still_validates_prompts_and_hands_off_after_a_json_round_trip():void {
        $spec=$this->measuredSpec();self::assertSame('project-reader',$spec['source']['evidence']);self::assertArrayHasKey('reader_receipt',$spec);
        DesignSpecification::validate($spec);self::assertStringContainsString('measured-figma',\TimberlandAIPageBuilder\DesignContext::prompt($spec));
        $v=$this->handoffInputs(true);$v[0]=$this->persisted($v[0]);self::assertStringContainsString('measured-figma',json_encode(DevelopmentHandoff::create(...$v)['design_evidence']));
        // 80.0 and 80 are the same measured number once a client has re-serialized the JSON.
        $spec['regions'][0]['facts']['absoluteBoundingBox']['height']=(int)$spec['regions'][0]['facts']['absoluteBoundingBox']['height'];DesignSpecification::validate($spec);
    }
    public function test_hand_edited_supplied_spec_cannot_claim_measured_provenance():void {
        $spec=$this->persisted(DesignSpecification::normalize($this->request(),[],$this->reading()));self::assertSame('supplied-reading-unverified',$spec['source']['evidence']);DesignSpecification::validate($spec);
        $spec['source']['evidence']='project-reader';foreach($spec['regions']as &$r)$r['facts_evidence']='measured-figma';unset($r);
        $this->assertBothRefuse($spec,'no valid project-reader receipt');
    }
    public function test_measured_spec_with_edited_facts_missing_or_borrowed_receipt_is_refused():void {
        $good=$this->measuredSpec();DesignSpecification::validate($good);
        $facts=$good;$facts['regions'][0]['facts']['children'][0]['style']['fontSize']=99;$this->assertBothRefuse($facts,'no valid project-reader receipt');
        $none=$good;unset($none['reader_receipt']);$this->assertBothRefuse($none,'no valid project-reader receipt');
        $mac=$good;$mac['reader_receipt']['mac']=str_repeat('0',64);$this->assertBothRefuse($mac,'no valid project-reader receipt');
        $other=$this->reading();$other['payload']['nodes']['1:2']['document']['name']='Another';$other['sha256']=hash('sha256',json_encode($other['payload'],JSON_UNESCAPED_SLASHES));
        $borrowed=$this->persisted(DesignSpecification::normalize($this->request(),[],$other,true))['reader_receipt'];$swap=$good;$swap['reader_receipt']=$borrowed;$this->assertBothRefuse($swap,'no valid project-reader receipt');
    }
    public function test_unverified_or_pixel_spec_cannot_carry_a_reader_receipt():void {
        $supplied=$this->persisted(DesignSpecification::normalize($this->request(),[],$this->reading()));$supplied['reader_receipt']=$this->measuredSpec()['reader_receipt'];$this->assertBothRefuse($supplied,'Only a project-reader specification');
    }

    private function freshValidator():void {$p=new \ReflectionProperty(DesignSpecification::class,'processKey');$p->setAccessible(true);$p->setValue(null,null);}
    public function test_cross_request_round_trip_takes_the_key_only_from_the_persisted_option():void {
        $store=[];
        Functions\when('get_option')->alias(function(string $n,$d=false)use(&$store){return $store[$n]??$d;});
        Functions\when('add_option')->alias(function(string $n,$v)use(&$store){if(!isset($store[$n]))$store[$n]=$v;return true;});
        $this->freshValidator();$saved=json_encode(DesignSpecification::normalize($this->request(),[],$this->reading(),true),JSON_UNESCAPED_SLASHES);
        self::assertArrayHasKey('taipb_design_reader_key',$store);
        // A later request: no in-process key survives, only the stored option.
        $this->freshValidator();$spec=json_decode($saved,true,64,JSON_THROW_ON_ERROR);DesignSpecification::validate($spec);
        self::assertStringContainsString('measured-figma',\TimberlandAIPageBuilder\DesignContext::prompt($spec));
        // A site whose option is lost rejects, rather than minting a new key that would accept it.
        $store=[];$this->freshValidator();$this->expectException(\RuntimeException::class);DesignSpecification::validate($spec);
    }
    public function test_offline_process_validates_only_with_the_operator_supplied_site_key():void {
        $store=[];
        Functions\when('get_option')->alias(function(string $n,$d=false)use(&$store){return $store[$n]??$d;});
        Functions\when('add_option')->alias(function(string $n,$v)use(&$store){if(!isset($store[$n]))$store[$n]=$v;return true;});
        $this->freshValidator();$spec=json_decode(json_encode(DesignSpecification::normalize($this->request(),[],$this->reading(),true)),true);$key=$store['taipb_design_reader_key'];
        $store=[];Functions\when('get_option')->justReturn(false);Functions\when('add_option')->justReturn(false);
        $this->freshValidator();try{DesignSpecification::validate($spec);self::fail('Offline process accepted a measured claim without the site key.');}catch(\RuntimeException $e){self::assertStringContainsString('site reader key',$e->getMessage());}
        $this->freshValidator();DesignSpecification::provideReaderKey(str_repeat('0',64));try{DesignSpecification::validate($spec);self::fail('Wrong key accepted.');}catch(\RuntimeException $e){self::assertStringContainsString('receipt',$e->getMessage());}
        DesignSpecification::provideReaderKey($key);DesignSpecification::validate($spec);
    }
}
