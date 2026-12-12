<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;
use TimberlandAIPageBuilder\ProjectEditing;
use TimberlandAIPageBuilder\PromotionPreservation;

/** @runTestsInSeparateProcesses
 *  @preserveGlobalState disabled */
final class ProjectEditingConfigReferencesTest extends TestCase
{
    private array $options=[];private array $writes=[];
    protected function setUp(): void
    {
        parent::setUp();Monkey\setUp();define('TAIPB_DISPOSABLE_JOB','job-1');$o=&$this->options;$w=&$this->writes;
        Functions\when('get_option')->alias(static function($k,$d=false)use(&$o){return array_key_exists($k,$o)?$o[$k]:$d;});
        Functions\when('add_option')->alias(static function($k,$v='',$dep='',$auto=true)use(&$o,&$w){if(array_key_exists($k,$o))return false;$o[$k]=$v;$w[]=['add_option',$k,$auto];return true;});
        Functions\when('update_option')->alias(static function($k,$v,$auto=null)use(&$o,&$w){$o[$k]=$v;$w[]=['update_option',$k];return true;});
        Functions\when('wp_cache_flush')->justReturn(true);Functions\when('get_current_user_id')->justReturn(7);Functions\when('get_current_blog_id')->justReturn(1);
        Functions\when('get_template')->justReturn('parent');Functions\when('get_stylesheet')->justReturn('child');
        // Any post or post-meta write by a config-only edit is a defect; these must never be reached.
        foreach(['wp_update_post','wp_insert_post','update_post_meta','add_post_meta','delete_post_meta','wp_save_post_revision']as $fn)Functions\when($fn)->alias(static function()use($fn){throw new \LogicException($fn.' called by a config-only reference record');});
    }
    protected function tearDown(): void {Monkey\tearDown();parent::tearDown();}
    private function call(string $m,array $a): mixed {return (new \ReflectionMethod(ProjectEditing::class,$m))->invoke(null,...$a);}
    private function row(array $o=[]): array {return $o+['changed'=>['theme-bool'],'created'=>false,'content_changed'=>false,'links'=>['design_sha256'=>str_repeat('c',64)],'sent_links'=>['design_sha256'=>str_repeat('c',64)]];}

    public function test_config_only_references_are_recorded_verified_and_never_touch_posts(): void
    {
        $this->call('recordConfigReferences',[['x'=>1],$this->row(),str_repeat('a',48),42]);
        $keys=array_keys($this->options);self::assertCount(1,$keys);self::assertMatchesRegularExpression(ProjectEditing::CONFIG_RECEIPT_PATTERN,$keys[0]);
        $r=$this->options[$keys[0]];self::assertSame(['design_sha256'=>str_repeat('c',64)],$r['links']);self::assertSame('applied',$r['status']);self::assertSame(42,$r['post_id']);self::assertSame('config-only-design-references',$r['kind']);
        self::assertSame([['add_option',$keys[0],false]],$this->writes,'one non-autoloaded add, nothing else');
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('already exists');$this->call('recordConfigReferences',[['x'=>1],$this->row(),str_repeat('a',48),42]);
    }
    public function test_nothing_is_recorded_when_no_references_were_sent_or_content_was_saved(): void
    {
        foreach([$this->row(['sent_links'=>[]]),$this->row(['content_changed'=>true]),$this->row(['created'=>true])]as $row)$this->call('recordConfigReferences',[['x'=>1],$row,str_repeat('a',48),42]);
        self::assertSame([],$this->options);self::assertSame([],$this->writes);
    }
    public function test_a_receipt_that_cannot_be_read_back_as_written_fails(): void
    {
        Functions\when('add_option')->justReturn(true);   // pretends to store, stores nothing
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('not stored as written');
        $this->call('recordConfigReferences',[['x'=>1],$this->row(),str_repeat('a',48),42]);
    }
    public function test_recovery_marks_the_record_recovered_and_keeps_it_for_audit(): void
    {
        $this->call('recordConfigReferences',[['x'=>1],$this->row(),str_repeat('a',48),0]);$name=array_key_first($this->options);$before=$this->options[$name];
        $this->call('settleConfigReferences',[$this->row(),str_repeat('a',48)]);
        self::assertSame('recovered',$this->options[$name]['status']);self::assertSame($before['links'],$this->options[$name]['links'],'the references stay as audit evidence');
    }
    public function test_recovery_without_its_receipt_is_refused_rather_than_silently_unaudited(): void
    {
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('recovery cannot be audited');$this->call('settleConfigReferences',[$this->row(),str_repeat('b',48)]);
    }
    public function test_preservation_masks_only_exact_receipt_names(): void
    {
        self::assertSame(1,preg_match(ProjectEditing::CONFIG_RECEIPT_PATTERN,ProjectEditing::CONFIG_RECEIPT_PREFIX.str_repeat('0',64)));
        foreach(['taipb_design_receipt_','taipb_design_receipt_'.str_repeat('0',63),'x'.ProjectEditing::CONFIG_RECEIPT_PREFIX.str_repeat('0',64),'taipb_design_receipt_'.str_repeat('G',64)]as $n)self::assertSame(0,preg_match(ProjectEditing::CONFIG_RECEIPT_PATTERN,$n),$n);
        self::assertStringContainsString('ProjectEditing::CONFIG_RECEIPT_PATTERN',(string)file_get_contents((new \ReflectionClass(PromotionPreservation::class))->getFileName()));
    }
}
