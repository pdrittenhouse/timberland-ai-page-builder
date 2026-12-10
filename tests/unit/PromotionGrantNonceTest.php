<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;
use TimberlandAIPageBuilder\PromotionGrant;
use TimberlandAIPageBuilder\PromotionPreservation;

/**
 * Consumed promotion nonces must survive a bulk transient purge. Runs in its own process because the grant gate reads
 * PHP constants that must not leak into other tests.
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PromotionGrantNonceTest extends TestCase
{
    private array $options=[];
    private string $lease='';
    private array $pair=[];
    protected function setUp(): void
    {
        parent::setUp();Monkey\setUp();
        $this->pair=['secret'=>($kp=sodium_crypto_sign_keypair()),'public'=>bin2hex(sodium_crypto_sign_publickey($kp))];
        $this->lease=sys_get_temp_dir().'/taipb-lease-'.bin2hex(random_bytes(6)).'.json';
        define('TAIPB_ISOLATED_VERIFICATION',true);define('TAIPB_DISPOSABLE_JOB','job-1');define('TAIPB_ISOLATED_PROMOTION',true);
        define('TAIPB_PROMOTION_LEASE',$this->lease);define('TAIPB_PROMOTION_PUBLIC_KEY',$this->pair['public']);
        $this->options=['taipb_disposable_job'=>'job-1'];
        $o=&$this->options;
        Functions\when('get_option')->alias(static function($k,$d=false)use(&$o){return array_key_exists($k,$o)?$o[$k]:$d;});
        Functions\when('add_option')->alias(static function($k,$v='',$dep='',$auto=true)use(&$o){if(array_key_exists($k,$o))return false;$o[$k]=$v;return true;});
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('apply_filters')->alias(fn($tag,$v)=>['synthetic_only'=>true,'public_key'=>$this->pair['public'],'id'=>'dest-1']);
    }
    protected function tearDown(): void {if(is_file($this->lease))unlink($this->lease);Monkey\tearDown();parent::tearDown();}
    private function grant(string $nonce): array
    {
        $body=json_encode(['version'=>'1.0.0','purpose'=>'isolated-promotion','action'=>'prepare','package_sha256'=>str_repeat('a',64),'destination'=>'dest-1','job'=>'job-1','nonce'=>$nonce,'expires'=>time()+120,'post_status'=>'draft']);
        file_put_contents($this->lease,json_encode(['active'=>true,'grant_sha256'=>hash('sha256',$body)]));
        return ['payload'=>base64_encode($body),'signature'=>base64_encode(sodium_crypto_sign_detached($body,sodium_crypto_sign_secretkey($this->pair['secret'])))];
    }
    private function present(array $envelope): bool {return PromotionGrant::run($envelope,'prepare',str_repeat('a',64),static fn()=>['ok'=>true])['ok'];}
    private function purgeTransients(): int {$n=0;foreach(array_keys($this->options)as $k)if(str_starts_with($k,'_transient_')||str_starts_with($k,'_site_transient_')){unset($this->options[$k]);$n++;}return $n;}

    public function test_replay_stays_refused_after_a_bulk_transient_purge_with_the_lease_reactivated(): void
    {
        $envelope=$this->grant(bin2hex(random_bytes(16)));
        self::assertTrue($this->present($envelope));
        $keys=array_filter(array_keys($this->options),static fn($k)=>str_starts_with($k,'taipb_promotion_nonce_'));
        self::assertCount(1,$keys,'the consumed nonce is recorded in a dedicated non-transient option');
        self::assertSame(0,count(array_filter(array_keys($this->options),static fn($k)=>str_contains($k,'_transient_'))));
        $this->options['_transient_unrelated_cache']='x';self::assertSame(1,$this->purgeTransients());
        // The same still-valid permit, with its matching host lease active again, is still a replay.
        file_put_contents($this->lease,json_encode(['active'=>true,'grant_sha256'=>hash('sha256',base64_decode($envelope['payload']))]));
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('nonce already consumed');
        $this->present($envelope);
    }
    public function test_a_transient_stored_nonce_would_have_been_replayable_control(): void
    {
        // Negative control for the test above: if the record were purgeable, the replay would be accepted.
        $envelope=$this->grant(bin2hex(random_bytes(16)));self::assertTrue($this->present($envelope));
        foreach(array_keys($this->options)as $k)if(str_starts_with($k,'taipb_promotion_nonce_')){$this->options['_transient_'.$k]=$this->options[$k];unset($this->options[$k]);}
        $this->purgeTransients();
        self::assertTrue($this->present($envelope),'control: once the record is gone the grant is accepted again, so the dedicated row is what refuses');
    }
    public function test_preservation_ignores_only_exact_nonce_rows(): void
    {
        self::assertSame(1,preg_match(PromotionGrant::NONCE_PATTERN,PromotionGrant::NONCE_PREFIX.str_repeat('f',64)));
        foreach(['taipb_promotion_nonce_x','taipb_promotion_nonce_'.str_repeat('f',63),'taipb_promotion_nonce_'.str_repeat('f',64).'extra',"taipb_promotion_nonce_".str_repeat('f',64)."\n",'x_taipb_promotion_nonce_'.str_repeat('f',64)]as $name)self::assertSame(0,preg_match(PromotionGrant::NONCE_PATTERN,$name),$name);
        self::assertStringContainsString('PromotionGrant::NONCE_PATTERN',(string)file_get_contents((new \ReflectionClass(PromotionPreservation::class))->getFileName()));
    }
}
