<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\FigmaReading;
use Timberland\Framework\{FigmaClient,FigmaUrl};
use TimberlandAIPageBuilder\Tests\Fixture\WordPressStubs;
use Brain\Monkey\Functions;

/**
 * L18, directly. A failed shared-reading cache write must be an explicit error: Figma's rate limit is measured in days, and a
 * caller that treated an unretained fetch as cached would repeat the expensive fetch invisibly. Removing the
 * `if(!set_transient(...))` guard in FigmaReading::read makes test_a_failed_cache_write_is_explicit_and_not_reported_as_cached fail.
 */
final class FigmaReadingCacheWriteTest extends TestCase
{
    use WordPressStubs;
    private array $cache=[];private bool $writes=true;private array $attempts=[];
    protected function setUp():void {
        $this->stubWordPress();
        Functions\when('get_transient')->alias(fn($k)=>$this->cache[$k]??false);
        Functions\when('set_transient')->alias(function($k,$v){$this->attempts[]=$k;if(!$this->writes)return false;$this->cache[$k]=$v;return true;});
        Functions\when('wp_parse_url')->alias(static fn($u,$c=-1)=>parse_url($u,$c));
        Functions\when('wp_parse_str')->alias(static function($s,&$r){parse_str($s,$r);});
        Functions\when('delete_transient')->alias(function($k){unset($this->cache[$k]);return true;});
    }
    protected function tearDown():void {$this->unstubWordPress();}
    private function client(): FigmaClient
    {
        return new class extends FigmaClient{public int $calls=0;public function __construct(){parent::__construct('fixture');}public function fetch_node(FigmaUrl $r){$this->calls++;return ['version'=>'r1','nodes'=>['1:2'=>['document'=>['id'=>'1:2','type'=>'FRAME']]]];}};
    }
    private function ref(): FigmaUrl {return FigmaUrl::parse('https://www.figma.com/design/fixtureFile/Test?node-id=1-2');}

    public function test_a_failed_cache_write_is_explicit_and_not_reported_as_cached(): void
    {
        $this->writes=false;$client=$this->client();
        $result=FigmaReading::read($this->ref(),$client);
        self::assertInstanceOf(\WP_Error::class,$result,'an unretained fetch must not be returned as a successful reading');
        self::assertSame('taipb_figma_cache_unavailable',$result->get_error_code());
        self::assertSame(1,$client->calls);self::assertCount(1,$this->attempts,'the write was attempted exactly once');self::assertSame([],$this->cache,'nothing was retained');
    }
    public function test_a_successful_write_is_retained_and_the_second_read_is_served_without_a_second_fetch(): void
    {
        $client=$this->client();$first=FigmaReading::read($this->ref(),$client);$second=FigmaReading::read($this->ref(),$client);
        self::assertIsArray($first);self::assertFalse($first['cached']);self::assertTrue($second['cached']);self::assertSame(1,$client->calls);
    }
    public function test_a_cache_failure_clears_on_recovery_without_serving_a_phantom_entry(): void
    {
        $this->writes=false;$client=$this->client();FigmaReading::read($this->ref(),$client);
        $this->writes=true;$ok=FigmaReading::read($this->ref(),$client);
        self::assertIsArray($ok);self::assertFalse($ok['cached'],'after the failed write nothing was cached, so this is a fresh fetch');self::assertSame(2,$client->calls);
    }
}
