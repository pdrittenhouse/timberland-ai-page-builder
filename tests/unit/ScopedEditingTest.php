<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{ScopedContent,ConfigurationValue};
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;

final class ScopedEditingTest extends TestCase
{
    use WordPressStubs;
    protected function setUp():void {$this->stubWordPress();}
    protected function tearDown():void {$this->unstubWordPress();}
    private function node(string $id,string $html):array{return ['blockName'=>'core/paragraph','attrs'=>['metadata'=>['taipbId'=>$id,'name'=>'Preserved name']],'innerBlocks'=>[],'innerHTML'=>$html,'innerContent'=>[$html]];}
    private function tree():array{return [$this->node(str_repeat('a',32),'<p>First \\u00e9</p>'),['blockName'=>'core/group','attrs'=>['className'=>'manual-wrapper'],'innerHTML'=>'<div></div>','innerContent'=>['<div>',null,'\n',null,'</div>'],'innerBlocks'=>[$this->node(str_repeat('b',32),'<p>Selected</p>'),$this->node(str_repeat('c',32),'<p>Keep me</p>')]]];}
    public function test_nested_edit_preserves_sibling_trees_wrapper_strings_and_identity():void {
        $before=$this->tree();$op=['op'=>'update','target_id'=>str_repeat('b',32),'expected_tree_sha256'=>ScopedContent::hash($before[1]['innerBlocks'][0])];$out=ScopedContent::edit($before,$op,[$this->node(str_repeat('d',32),'<p>Changed</p>')]);
        self::assertSame($before[0],$out[0]);self::assertSame($before[1]['innerBlocks'][1],$out[1]['innerBlocks'][1]);self::assertSame($before[1]['attrs'],$out[1]['attrs']);self::assertSame($before[1]['innerContent'],$out[1]['innerContent']);self::assertSame(str_repeat('b',32),$out[1]['innerBlocks'][0]['attrs']['metadata']['taipbId']);
    }
    /** @dataProvider insertModes */
    public function test_nested_insert_and_multi_replacement_keep_parent_slots_consistent(string $op,int $count):void {
        $b=$this->tree();$out=ScopedContent::edit($b,['op'=>$op,'target_id'=>str_repeat('b',32),'expected_tree_sha256'=>ScopedContent::hash($b[1]['innerBlocks'][0])],[$this->node(str_repeat('d',32),'<p>New1</p>'),$this->node(str_repeat('e',32),'<p>New2</p>')]);
        self::assertCount($count,$out[1]['innerBlocks']);self::assertCount($count,array_keys($out[1]['innerContent'],null,true));self::assertSame($b[0],$out[0]);self::assertSame('<div>',$out[1]['innerContent'][0]);self::assertSame('</div>',end($out[1]['innerContent']));
        $kept=array_values(array_filter($out[1]['innerBlocks'],static fn($n)=>($n['attrs']['metadata']['taipbId']??'')===str_repeat('c',32)));self::assertSame([$b[1]['innerBlocks'][1]],$kept);
    }
    public static function insertModes():array{return [['insert-before',4],['insert-after',4],['replace',3]];}
    public function test_explicit_legacy_adoption_touches_only_selected_identity():void {
        $b=$this->tree();unset($b[1]['innerBlocks'][0]['attrs']['metadata']['taipbId']);$out=ScopedContent::edit($b,['op'=>'identify','path'=>[1,0],'expected_tree_sha256'=>ScopedContent::hash($b[1]['innerBlocks'][0])]);self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/',$out[1]['innerBlocks'][0]['attrs']['metadata']['taipbId']);unset($out[1]['innerBlocks'][0]['attrs']['metadata']['taipbId']);self::assertSame($b,$out);
    }
    /** @dataProvider invalidTargets */
    public function test_target_guards_fail_closed(string $case):void {
        $b=$this->tree();$op=['op'=>'update','target_id'=>str_repeat('b',32),'expected_tree_sha256'=>ScopedContent::hash($b[1]['innerBlocks'][0])];
        if($case==='unknown')$op['target_id']=str_repeat('f',32);
        if($case==='stale')$op['expected_tree_sha256']=str_repeat('0',64);
        if($case==='duplicate')$b[0]['attrs']['metadata']['taipbId']=str_repeat('b',32);
        if($case==='self-authority')$op['approved']=true;
        if($case==='type'){$b[1]['innerBlocks'][0]['blockName']='acf/card';$op['expected_tree_sha256']=ScopedContent::hash($b[1]['innerBlocks'][0]);}
        $this->expectException(\RuntimeException::class);ScopedContent::edit($b,$op,[$this->node(str_repeat('d',32),'<p>New</p>')]);
    }
    public static function invalidTargets():array{return array_map(static fn($c)=>[$c],['unknown','stale','duplicate','self-authority','type']);}
    public function test_append_rejects_ambiguous_static_wrapper_insertion():void {
        $b=[$this->node(str_repeat('a',32),'<div>Unknown insertion point</div>')];$this->expectException(\RuntimeException::class);ScopedContent::edit($b,['op'=>'append','target_id'=>str_repeat('a',32),'expected_tree_sha256'=>ScopedContent::hash($b[0])],[$this->node(str_repeat('b',32),'<p>New</p>')]);
    }
    /** @dataProvider typedValues */
    public function test_registered_types_preserve_empty_false_and_zero(mixed $value,array $schema,bool $valid):void {
        if(!$valid)$this->expectException(\RuntimeException::class);ConfigurationValue::validate($value,$schema);if($valid)self::assertTrue(true);
    }
    public static function typedValues():array{return [[false,['type'=>'boolean'],true],[0,['type'=>'integer'],true],['',['type'=>'string'],true],['0',['type'=>'integer'],false],[0,['type'=>'boolean'],false],[false,['type'=>'string'],false],['x',['type'=>'string','enum'=>['a','b']],false],[13,ConfigurationValue::acfSchema(['type'=>'number','min'=>0,'max'=>12]),false],['',ConfigurationValue::acfSchema(['type'=>'number','min'=>0,'max'=>12]),true]];}
    public function test_conditional_dependencies_and_unknown_operators_do_not_guess():void {
        $rule=[[['field'=>'mode','operator'=>'==','value'=>'custom']]];self::assertTrue(ConfigurationValue::visible($rule,['mode'=>'custom']));self::assertFalse(ConfigurationValue::visible($rule,['mode'=>'plain']));$this->expectException(\RuntimeException::class);ConfigurationValue::visible($rule,[]);
    }
    public function test_unknown_conditional_operator_is_refused():void {$this->expectException(\RuntimeException::class);ConfigurationValue::visible([[['field'=>'mode','operator'=>'execute','value'=>'x']]],['mode'=>'x']);}

    public function test_editor_attributes_are_explicit_and_serialized_with_real_assembler():void {
        $this->stubGenerationPipeline();$assembler=new \TimberlandAIPageBuilder\MarkupAssembler(['blocks'=>['acf/card'=>['is_container'=>false,'field_key_map'=>[],'field_type_map'=>[],'supports'=>[]]]]);
        $markup=$assembler->assemble(['blocks'=>[['block'=>'acf/card','attributes'=>['className'=>'p-3 scoped','anchor'=>'notice']]]]);$blocks=parse_blocks($markup);self::assertSame('p-3 scoped',$blocks[0]['attrs']['className']);self::assertSame('notice',$blocks[0]['attrs']['anchor']);
    }
    public function test_editor_attributes_cannot_smuggle_arbitrary_html():void {
        $this->stubGenerationPipeline();$assembler=new \TimberlandAIPageBuilder\MarkupAssembler(['blocks'=>['acf/card'=>['is_container'=>false,'field_key_map'=>[],'field_type_map'=>[],'supports'=>[]]]]);$this->expectException(\RuntimeException::class);$assembler->assemble(['blocks'=>[['block'=>'acf/card','attributes'=>['className'=>'bad" onclick="alert(1)']]]]);
    }
    public function test_real_site_editing_is_refused_before_any_database_access():void {
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Verification requires an explicitly identified disposable environment.');\TimberlandAIPageBuilder\ProjectEditing::context(['post_id'=>1,'resource_ids'=>[]]);
    }
    public function test_false_acf_condition_uses_its_native_zero_semantics():void {self::assertTrue(ConfigurationValue::visible([[['field'=>'toggle','operator'=>'==','value'=>'0']]],['toggle'=>false]));self::assertFalse(ConfigurationValue::visible([[['field'=>'toggle','operator'=>'!=','value'=>'0']]],['toggle'=>false]));}

    public function test_container_update_preserves_descendant_subtrees_and_wrappers():void {
        $b=$this->tree();$b[1]['attrs']['metadata']['taipbId']=str_repeat('d',32);$replacement=$b[1];$replacement['innerBlocks']=[];$replacement['innerContent']=[];$replacement['innerHTML']='';$replacement['attrs']['className']='approved-change';$out=ScopedContent::edit($b,['op'=>'update','target_id'=>str_repeat('d',32),'expected_tree_sha256'=>ScopedContent::hash($b[1])],[$replacement]);self::assertSame($b[1]['innerBlocks'],$out[1]['innerBlocks']);self::assertSame($b[1]['innerContent'],$out[1]['innerContent']);self::assertSame('approved-change',$out[1]['attrs']['className']);
    }

    public function test_recovery_ignores_only_audit_time_not_manual_publication_date():void {
        if(!defined('ARRAY_A'))define('ARRAY_A','ARRAY_A');$post=['ID'=>42,'post_content'=>'same','post_date'=>'original','post_date_gmt'=>'original','post_modified'=>'old','post_modified_gmt'=>'old'];
        \Brain\Monkey\Functions\when('get_post')->alias(static function()use(&$post){return $post;});\Brain\Monkey\Functions\when('get_post_meta')->justReturn([]);\Brain\Monkey\Functions\when('get_bloginfo')->justReturn('fixture');
        $strict=\TimberlandAIPageBuilder\VerificationRun::post_fingerprint(42);$semantic=\TimberlandAIPageBuilder\VerificationRun::post_fingerprint(42,true);$post['post_modified']='new';$post['post_modified_gmt']='new';self::assertNotSame($strict,\TimberlandAIPageBuilder\VerificationRun::post_fingerprint(42));self::assertSame($semantic,\TimberlandAIPageBuilder\VerificationRun::post_fingerprint(42,true));$post['post_date']='manual date';self::assertNotSame($semantic,\TimberlandAIPageBuilder\VerificationRun::post_fingerprint(42,true));
    }
    public function test_checkbox_conditions_use_actual_selected_values():void {self::assertTrue(ConfigurationValue::visible([[['field'=>'choices','operator'=>'==','value'=>'b']]],['choices'=>['a','b']]));self::assertTrue(ConfigurationValue::visible([[['field'=>'choices','operator'=>'!=','value'=>'c']]],['choices'=>['a','b']]));}
    public function test_real_site_review_binding_is_refused_before_database_access():void {
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('Verification requires an explicitly identified disposable environment.');\TimberlandAIPageBuilder\ProjectEditing::binding(['post_id'=>1]);
    }
    public function test_regular_render_does_not_receive_review_markers():void {
        unset($_GET['taipb_run']);$html='<div>Actual unmarked output</div>';self::assertSame($html,\TimberlandAIPageBuilder\ProjectEditing::mark_target($html,['attrs'=>['metadata'=>['taipbId'=>str_repeat('a',32)]]]));
    }
    /** @dataProvider unsafeReviewSources */
    public function test_review_source_paths_refuse_protected_and_escaping_paths(string $path):void {$this->expectException(\RuntimeException::class);\TimberlandAIPageBuilder\ProjectSourceBindings::relative($path);}
    public static function unsafeReviewSources():array {return array_map(static fn($p)=>[$p],['/etc/passwd','../secret.php','.git/hooks/pre-commit','vendor/package/src.php','src/../../secret.php','src/auth.json','src/.env','C:\secret.php','src/wp-config.php']);}
    public function test_review_source_path_is_portable_and_relative():void {self::assertSame('src/templates/header.twig',\TimberlandAIPageBuilder\ProjectSourceBindings::relative('src/templates/header.twig'));}
    public function test_marker_proof_requires_authenticated_request_not_just_cookie_syntax():void {
        $get=$_GET;$cookies=$_COOKIE;try{$_GET=['taipb_run'=>str_repeat('a',32),'p'=>'42'];$_COOKIE['taipb_preview']=str_repeat('b',64);self::assertNull(\TimberlandAIPageBuilder\VerificationRun::marker_proof(str_repeat('c',32)));}finally{$_GET=$get;$_COOKIE=$cookies;}
    }
    public function test_update_retains_all_omitted_human_attributes_and_explicit_new_values():void {
        $old=$this->node(str_repeat('a',32),'<p>Before</p>');
        $old['attrs']+=['lock'=>['move'=>true,'remove'=>true],'anchor'=>'human-anchor','className'=>'human-class','mode'=>'preview'];
        $old['attrs']['metadata']+=['bindings'=>['content'=>['source'=>'core/post-meta','args'=>['key'=>'human']]]];
        $new=$this->node(str_repeat('b',32),'<p>After</p>');unset($new['attrs']['metadata']['name']);
        $out=ScopedContent::edit([$old],['op'=>'update','target_id'=>str_repeat('a',32),'expected_tree_sha256'=>ScopedContent::hash($old)],[$new]);
        self::assertSame($old['attrs'],$out[0]['attrs']);self::assertSame('<p>After</p>',$out[0]['innerHTML']);
        $new['attrs']['anchor']='explicit-change';$new['attrs']['metadata']['name']='Explicit new name';
        $out=ScopedContent::edit([$old],['op'=>'update','target_id'=>str_repeat('a',32),'expected_tree_sha256'=>ScopedContent::hash($old)],[$new]);
        self::assertSame('explicit-change',$out[0]['attrs']['anchor']);self::assertSame('Explicit new name',$out[0]['attrs']['metadata']['name']);self::assertSame($old['attrs']['metadata']['bindings'],$out[0]['attrs']['metadata']['bindings']);
    }

    public function test_acf_equality_and_inequality_match_input_semantics():void {
        $visible=static fn($a,$b,$op,$type='text')=>ConfigurationValue::visible([[['field'=>'x','operator'=>$op,'value'=>$b]]],['x'=>$a],['x'=>$type]);
        self::assertTrue($visible('1.0','1','=='));self::assertFalse($visible('1.0','1','!='));
        self::assertTrue($visible('Chosen','chosen','=='));self::assertTrue($visible(null,'x','!='));
        self::assertFalse($visible('1.0','1','==','select'));self::assertTrue($visible(['1.0'],'1','!=','select'));
        self::assertTrue($visible(['1.0'],'1','==','number'));self::assertFalse($visible(['1','1'],'1','==','number'));
    }

}
