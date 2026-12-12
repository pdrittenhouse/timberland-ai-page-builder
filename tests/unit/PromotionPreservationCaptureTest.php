<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{PromotionGrant,PromotionPreservation};
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;

/**
 * R10 (M4): preservation must be captured when NO promotion lease/grant exists (an ordinary native edit),
 * and the capture must see actual row contents. A lease-dependent bypass returns null and leaves hook writes unguarded.
 */
final class PromotionPreservationCaptureTest extends TestCase
{
    use WordPressStubs;
    private ?object $previous=null;
    protected function setUp():void {
        $this->stubWordPress();
        if(!defined('ARRAY_A'))define('ARRAY_A','ARRAY_A'); // WordPress's own constant; the stubbed wpdb ignores the value.
        \Brain\Monkey\Functions\when('maybe_unserialize')->alias(static fn($v)=>is_string($v)&&@unserialize($v)!==false?unserialize($v):$v);
        \Brain\Monkey\Functions\when('is_taxonomy_hierarchical')->justReturn(false);
        $this->previous=$GLOBALS['wpdb']??null;
    }
    protected function tearDown():void {$GLOBALS['wpdb']=$this->previous;$this->unstubWordPress();}

    private function db(array $tables):object
    {
        return $GLOBALS['wpdb']=new class($tables){
            public string $prefix='t_';public string $posts='t_posts';public string $postmeta='t_postmeta';public string $terms='t_terms';public string $termmeta='t_termmeta';
            public string $term_taxonomy='t_term_taxonomy';public string $term_relationships='t_term_relationships';public string $options='t_options';public string $last_error='';
            public function __construct(public array $tables){}
            public function prepare(string $q,mixed ...$args):string{return strtr($q,['%i'=>(string)($args[0]??'')]);}
            public function get_col(string $q):array{return array_keys($this->tables);}
            public function get_results(string $q,mixed $output=null):array{
                if(preg_match('/FROM (\S+)/',$q,$m)!==1)return [];$name=$m[1];
                if(str_contains($q,"post_type='revision'"))return [];
                return $this->tables[$name]??[];
            }
        };
    }
    private function world(string $optionValue='original'):array
    {
        return [
            't_posts'=>[['ID'=>'7','post_title'=>'Human page','post_parent'=>'0','post_type'=>'page','post_modified'=>'2026-01-01']],
            't_postmeta'=>[['meta_id'=>'1','post_id'=>'7','meta_key'=>'_human','meta_value'=>'keep']],
            't_terms'=>[],'t_termmeta'=>[],'t_term_taxonomy'=>[],'t_term_relationships'=>[],
            't_options'=>[
                ['option_id'=>'1','option_name'=>'blogname','option_value'=>$optionValue,'autoload'=>'yes'],
                ['option_id'=>'2','option_name'=>'_transient_noise','option_value'=>'volatile','autoload'=>'no'],
                ['option_id'=>'3','option_name'=>'timberland_cache_ver_timberland_blocks','option_value'=>'4','autoload'=>'yes'],
            ],
        ];
    }
    private function row():array{return ['before'=>['post_id'=>0],'changed'=>[],'content_changed'=>false,'created'=>false];}

    public function test_capture_works_with_no_grant_or_lease_and_returns_real_preservation_data():void
    {
        self::assertNull(PromotionGrant::current(),'precondition: no promotion grant is active');
        $this->db($this->world());
        $captured=PromotionPreservation::capture([],$this->row());
        self::assertIsArray($captured,'capture must not be skipped when there is no lease');
        self::assertSame(['t_options','t_postmeta','t_posts','t_term_relationships','t_term_taxonomy','t_termmeta','t_terms'],array_keys($captured['tables']));
        self::assertSame(['timberland_cache_ver_timberland_blocks'=>4],$captured['cache_versions']);
        self::assertNull($captured['target_guard']);
        foreach($captured['tables'] as $hash)self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$hash);
    }

    public function test_capture_sees_a_native_hook_write_made_without_a_lease():void
    {
        $this->db($this->world());$before=PromotionPreservation::capture([],$this->row());
        $this->db($this->world('hook-changed-the-site-title'));$after=PromotionPreservation::capture([],$this->row());
        self::assertFalse(PromotionPreservation::same($before,$after),'an off-target options write must be detected');
        $this->db($this->world());
        self::assertTrue(PromotionPreservation::same($before,PromotionPreservation::capture([],$this->row())),'identical state compares equal');
    }

    public function test_volatile_derived_rows_do_not_count_as_changes():void
    {
        $world=$this->world();$this->db($world);$before=PromotionPreservation::capture([],$this->row());
        $world['t_options'][1]['option_value']='other-transient';$world['t_options'][2]['option_value']='5';$this->db($world);
        self::assertTrue(PromotionPreservation::same($before,PromotionPreservation::capture([],$this->row())));
    }

    public function test_capture_has_no_lease_dependence_in_source():void
    {
        $src=(string)file_get_contents(dirname(__DIR__,2).'/includes/PromotionPreservation.php');
        $capture=substr($src,(int)strpos($src,'public static function capture'),(int)strpos($src,'public static function rows')-(int)strpos($src,'public static function capture'));
        self::assertStringNotContainsString('PromotionGrant',$capture);
        self::assertStringNotContainsString('lease',strtolower($capture));
    }
}
