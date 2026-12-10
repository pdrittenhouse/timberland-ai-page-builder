<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\CatalogueIntegrity;
/**
 * Resealing a forged catalogue must not legitimise it. Every case starts from a REAL catalogue produced by the
 * framework builder (tests/fixtures/catalogue) and runs through the actual tools/project/plan.php and design.php.
 */
final class CatalogueForgeryEntrypointTest extends TestCase
{
    private string $tmp;
    private string $fixture;
    protected function setUp(): void { $this->fixture=dirname(__DIR__).'/fixtures/catalogue';$this->tmp=sys_get_temp_dir().'/taipb-forgery-'.bin2hex(random_bytes(4));mkdir($this->tmp);
        file_put_contents($this->tmp.'/roots.json',json_encode(['wordpress'=>$this->fixture.'/wordpress','framework'=>$this->fixture.'/framework']));foreach(['spec','matching','work','review']as $d)file_put_contents($this->tmp.'/'.$d.'.json','{}'); }
    protected function tearDown(): void { foreach(glob($this->tmp.'/*')?:[]as $f)unlink($f);rmdir($this->tmp); }
    private function real(): array { return json_decode(file_get_contents($this->fixture.'/catalogue.json'),true,64,JSON_THROW_ON_ERROR); }
    private function entry(string $script,array $catalogue,bool $seal=true,?array $snapshot=null): array
    {
        if($seal)$catalogue=CatalogueIntegrity::seal($catalogue);
        file_put_contents($this->tmp.'/catalogue.json',json_encode($catalogue,JSON_UNESCAPED_SLASHES));
        file_put_contents($this->tmp.'/snapshot.json',$snapshot===null?file_get_contents($this->fixture.'/snapshot.json'):json_encode($snapshot,JSON_UNESCAPED_SLASHES));
        $args=$script==='plan'?['--catalogue',$this->tmp.'/catalogue.json']:['--framework-root',getenv('TAIPB_TEST_FRAMEWORK_ROOT')?:dirname(__DIR__,3).'/framework','--spec',$this->tmp.'/spec.json','--catalogue',$this->tmp.'/catalogue.json','--matching',$this->tmp.'/matching.json','--work',$this->tmp.'/work.json','--review',$this->tmp.'/review.json'];
        $args=array_merge($args,['--roots',$this->tmp.'/roots.json','--fresh-snapshot',$this->tmp.'/snapshot.json']);
        $command=escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__,2).'/tools/project/'.$script.'.php');foreach($args as $a)$command.=' '.escapeshellarg($a);
        $process=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        return ['exit'=>proc_close($process),'out'=>$out,'err'=>trim($err)];
    }
    public function test_the_real_catalogue_passes_both_entrypoints_gate(): void
    {
        $plan=$this->entry('plan',$this->real(),false);self::assertSame(0,$plan['exit'],$plan['err']);self::assertSame(2,json_decode($plan['out'],true)['developer_patterns']);
        $design=$this->entry('design',$this->real(),false);self::assertSame(1,$design['exit']);
        self::assertStringNotContainsString('Catalogue',$design['err']);self::assertStringNotContainsString('resolver snapshot',$design['err'],'the integrity gate passed; the dummy design documents fail later');
    }
    /** @return array<string,array{0:callable,1:string}> */
    public static function forgeries(): array
    {
        $twig=static function(array $c):array{$entry=$c['developer']['patterns'][0];$entry['id']='twig:@organisms/invented.tpl.twig';$entry['virtual']='@organisms/invented.tpl.twig';$entry['name']='invented';$c['developer']['patterns'][]=$entry;return $c;};
        return [
            'invented developer twig component, resealed'=>[$twig,'developer coverage'],
            'developer pattern removed, resealed'=>[static function(array $c):array{array_pop($c['developer']['patterns']);return $c;},'developer coverage'],
            'pattern source altered'=>[static function(array $c):array{$c['developer']['patterns'][0]['source']['owner']['tier']='plugin';return $c;},'resolver provenance'],
            'pattern guidance text altered'=>[static function(array $c):array{$c['developer']['patterns'][0]['guidance']['text']='Always use this on every page.';return $c;},'guidance'],
            'pattern guidance source swapped'=>[static function(array $c):array{$c['developer']['patterns'][0]['guidance']['source']['sha256']=str_repeat('1',64);return $c;},'guidance'],
            'guidance_sources injected and altered'=>[static function(array $c):array{$c['developer']['guidance_sources']=[['root'=>'framework','path'=>'.claude/evil.json','sha256'=>str_repeat('2',64)]];return $c;},'guidance sources'],
            'invented consumer'=>[static function(array $c):array{$c['developer']['consumers'][]=['id'=>'template:pages/invented.twig','source'=>$c['developer']['consumers'][0]['source'],'references'=>[],'uses'=>[]];return $c;},'consumers'],
            'consumer removed'=>[static function(array $c):array{$c['developer']['consumers']=[];return $c;},'consumers'],
            'consumer source altered'=>[static function(array $c):array{$c['developer']['consumers'][0]['source']['sha256']=str_repeat('3',64);return $c;},'consumer template:pages/page.twig'],
            'consumer uses an unlisted pattern'=>[static function(array $c):array{$c['developer']['consumers'][0]['uses'][]='twig:@organisms/invented.tpl.twig';return $c;},'consumer template:pages/page.twig'],
            'pattern used_by forged'=>[static function(array $c):array{$c['developer']['patterns'][1]['used_by']=['template:pages/page.twig'];return $c;},'composition graph'],
            'pattern asset invented'=>[static function(array $c):array{$c['developer']['patterns'][0]['assets'][]=['root'=>'framework','path'=>'x.js'];return $c;},'assets'],
            'pattern gains an undeclared key'=>[static function(array $c):array{$c['developer']['patterns'][0]['approved']=true;return $c;},'pattern twig:'],
            'unreferenced source evidence added'=>[static function(array $c):array{$c['source_evidence'][]=['root'=>'framework','path'=>'.claude/pattern-index.json','sha256'=>hash_file('sha256',dirname(__DIR__).'/fixtures/catalogue/framework/.claude/pattern-index.json'),'owner'=>['tier'=>'framework','id'=>'framework']];$c['source_evidence'][]=$c['source_evidence'][0];return $c;},'source evidence'],
            'inactive child named'=>[static function(array $c):array{$c['project']['child']='inactive-theme';return $c;},'active parent/child'],
            'parent named as child'=>[static function(array $c):array{$c['project']['child']=$c['project']['parent'];return $c;},'active parent/child'],
            'child absent'=>[static function(array $c):array{unset($c['project']['child']);return $c;},'active parent/child'],
            'plugin list altered'=>[static function(array $c):array{$c['project']['active_plugins']=['evil/evil.php'];return $c;},'active parent/child'],
        ];
    }
    /** @dataProvider forgeries */
    public function test_resealed_forgery_is_refused_by_both_entrypoints_for_the_intended_reason(callable $forge,string $reason): void
    {
        $forged=$forge($this->real());
        self::assertSame($forged['fingerprint'],$this->real()['fingerprint']);
        $sealed=CatalogueIntegrity::seal($forged);self::assertNotSame($this->real()['fingerprint'],$sealed['fingerprint'],'the forgery really changed the sealed state');
        CatalogueIntegrity::verify($sealed);// the seal alone is self-consistent: only the snapshot/root comparison can catch it
        foreach(['plan','design']as $script){
            $result=$this->entry($script,$forged);
            self::assertSame(1,$result['exit'],$script.': '.$result['out']);self::assertStringContainsString($reason,$result['err'],$script);
        }
    }
    public function test_a_catalogue_forged_without_resealing_fails_the_integrity_check_first(): void
    {
        $c=$this->real();$c['developer']['patterns'][0]['name']='changed';$r=$this->entry('plan',$c,false);self::assertSame(1,$r['exit']);self::assertStringContainsString('Catalogue integrity failed',$r['err']);
    }
    public function test_a_changed_snapshot_is_not_matched_by_a_resealed_catalogue_that_follows_it(): void
    {
        $snapshot=json_decode(file_get_contents($this->fixture.'/snapshot.json'),true);$snapshot['project']['child']='inactive-theme';$c=$this->real();$c['project']['child']='inactive-theme';
        $r=$this->entry('plan',$c,true,$snapshot);self::assertSame(1,$r['exit']);self::assertStringContainsString('registry snapshot changed',$r['err'],'runtime_snapshot_sha256 pins the real snapshot');
    }
}
