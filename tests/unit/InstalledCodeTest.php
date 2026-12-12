<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\InstalledCode;

final class InstalledCodeTest extends TestCase
{
    private string $dir='';
    protected function setUp(): void {parent::setUp();$this->dir=realpath(sys_get_temp_dir()).'/taipb-installed-'.bin2hex(random_bytes(6));mkdir($this->dir.'/repo/includes',0777,true);file_put_contents($this->dir.'/repo/includes/a.php','<?php // a');chmod($this->dir.'/repo/includes/a.php',0644);}
    protected function tearDown(): void {exec('rm -rf '.escapeshellarg($this->dir));parent::tearDown();}
    private function tree(): string {return InstalledCode::measure(['repo'=>$this->dir.'/repo'])['repo']['tree_sha256'];}
    private function put(string $rel,string $body='<?php evil();',int $mode=0644): void {$f=$this->dir.'/repo/'.$rel;if(!is_dir(dirname($f)))mkdir(dirname($f),0777,true);file_put_contents($f,$body);chmod($f,$mode);}

    public function test_authorized_root_development_directories_are_not_measured(): void
    {
        $base=$this->tree();foreach(['.git/HEAD','node_modules/x/y.js','.webpack-cache/c','.phpunit.cache/r']as $rel)$this->put($rel);
        self::assertSame($base,$this->tree());$this->put('node_modules/x/y.js','changed');self::assertSame($base,$this->tree());
    }
    public function test_only_the_exact_regenerable_precompressed_siblings_are_exempt(): void
    {
        $base=$this->tree();
        foreach(['dist/wp/css/patterns/organisms/header.css.gz','dist/wp/css/patterns/atoms/a.css.gz','dist/wp/css/patterns/molecules/m.css.gz']as $rel){$this->put($rel,'gz');self::assertSame($base,$this->tree(),$rel.' is a regenerable sibling and is not measured');}
        // Anything that merely resembles it is ordinary installed code.
        foreach(['dist/wp/css/patterns/organisms/header.css','dist/wp/css/patterns/organisms/sub/header.css.gz','dist/wp/css/patterns/organisms/header.php.gz','dist/wp/css/patterns/other/x.css.gz','dist/wp/css/patterns/organisms/header.css.gz.php','includes/dist/wp/css/patterns/organisms/x.css.gz','dist/wp/css/x.css.gz']as $rel){
            $before=$this->tree();$this->put($rel,'x');self::assertNotSame($before,$this->tree(),$rel.' must still be measured');unlink($this->dir.'/repo/'.$rel);self::assertSame($before,$this->tree());
        }
    }
    /** @dataProvider impostors */
    public function test_same_named_directories_below_the_root_are_measured(string $rel): void
    {
        $base=$this->tree();$this->put($rel);$with=$this->tree();self::assertNotSame($base,$with,'an impostor under '.$rel.' must change the measured tree');
        $this->put($rel,'<?php changed();');self::assertNotSame($with,$this->tree(),'changed bytes are measured');
        $this->put($rel,'<?php changed();',0755);$m=$this->tree();$this->put($rel,'<?php changed();',0644);self::assertNotSame($m,$this->tree(),'a mode change is measured');
        unlink($this->dir.'/repo/'.$rel);self::assertSame($base,$this->tree(),'removing the extra file restores the tree');
    }
    public static function impostors(): array {return array_map(static fn($r)=>[$r],['includes/.cache/x.php','includes/coverage/y.php','includes/node_modules/z.php','includes/.git/hook.php','includes/.webpack-cache/w.php','includes/.phpunit.cache/v.php','includes/vendor/node_modules/q.php']);}
    public function test_symlinked_authorized_directory_cannot_hide_files(): void
    {
        mkdir($this->dir.'/outside');file_put_contents($this->dir.'/outside/evil.php','<?php');symlink($this->dir.'/outside',$this->dir.'/repo/node_modules');
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('real directory');$this->tree();
    }
    public function test_nested_symlink_escape_is_refused(): void
    {
        mkdir($this->dir.'/outside');file_put_contents($this->dir.'/outside/evil.php','<?php');mkdir($this->dir.'/repo/includes/node_modules');symlink($this->dir.'/outside',$this->dir.'/repo/includes/node_modules/escape');
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('separate declared repository root');$this->tree();
    }
    public function test_a_file_posing_as_an_authorized_directory_is_refused(): void
    {
        file_put_contents($this->dir.'/repo/node_modules','not a directory');$this->expectException(\RuntimeException::class);$this->tree();
    }

    private function record(array $over=[],string $tree=''): array
    {
        $tree=$tree?:$this->tree();
        return $over+['kind'=>'trusted-expected-code-identity','version'=>'1.0.0','synthetic_only'=>true,'destination'=>'dest','job'=>'job-1','repositories'=>['repo'=>['base_commit'=>str_repeat('1',40),'candidate_patch_sha256'=>str_repeat('b',64),'build_sha256'=>str_repeat('c',64),'expected_tree_sha256'=>$tree]]];
    }
    private function measured(): array {return InstalledCode::measure(['repo'=>$this->dir.'/repo']);}
    public function test_trusted_expected_identity_is_required_and_never_derived_from_the_destination(): void
    {
        foreach([null,[],['kind'=>'x'],$this->record(['synthetic_only'=>false]),$this->record(['version'=>'0.9']),$this->record(['repositories'=>[]])]as $bad){
            try{InstalledCode::requireTrusted($bad,$this->measured(),'dest','job-1');self::fail('absent or malformed identity must block');}catch(\RuntimeException $e){self::assertStringContainsString('Trusted expected code identity',$e->getMessage());}
        }
        InstalledCode::requireTrusted($this->record(),$this->measured(),'dest','job-1');$this->addToAssertionCount(1);
    }
    public function test_binding_to_destination_and_job_is_enforced(): void
    {
        foreach([['dest2','job-1'],['dest','job-2']]as [$d,$j]){try{InstalledCode::requireTrusted($this->record(),$this->measured(),$d,$j);self::fail('wrong binding accepted');}catch(\RuntimeException $e){self::assertStringContainsString('not bound',$e->getMessage());}}
    }
    public function test_code_altered_before_inspect_differs_from_the_reviewed_identity_and_so_does_code_altered_after(): void
    {
        $reviewed=$this->tree();$record=$this->record([],$reviewed);
        InstalledCode::requireTrusted($record,$this->measured(),'dest','job-1');
        $this->put('includes/a.php','<?php // altered before the destination was ever inspected');   // the old TOFU flow would have adopted this tree
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('differs from the trusted expected code identity');
        InstalledCode::requireTrusted($record,$this->measured(),'dest','job-1');
    }
    public function test_extra_missing_and_mode_changed_files_differ_from_the_reviewed_identity(): void
    {
        $record=$this->record();
        foreach([fn()=>$this->put('includes/extra.php'),fn()=>chmod($this->dir.'/repo/includes/a.php',0755)]as $alter){$alter();try{InstalledCode::requireTrusted($record,$this->measured(),'dest','job-1');self::fail('altered tree accepted');}catch(\RuntimeException $e){self::assertStringContainsString('differs from the trusted',$e->getMessage());}@unlink($this->dir.'/repo/includes/extra.php');chmod($this->dir.'/repo/includes/a.php',0644);}
        InstalledCode::requireTrusted($record,$this->measured(),'dest','job-1');
        $this->expectException(\RuntimeException::class);InstalledCode::requireTrusted($record,[],'dest','job-1');
    }
    public function test_repository_set_must_match_and_package_references_must_name_the_trusted_identity(): void
    {
        $extra=['repo'=>$this->measured()['repo'],'other'=>['tree_sha256'=>str_repeat('9',64),'file_count'=>1]];
        try{InstalledCode::requireTrusted($this->record(),$extra,'dest','job-1');self::fail('extra repository accepted');}catch(\RuntimeException $e){self::assertStringContainsString('repositories differ',$e->getMessage());}
        $expected=InstalledCode::requireTrusted($this->record(),$this->measured(),'dest','job-1');$ref=['repository'=>'repo','base_commit'=>str_repeat('1',40),'candidate_patch_sha256'=>str_repeat('b',64),'build_sha256'=>str_repeat('c',64),'installed_tree_sha256'=>$this->tree()];
        InstalledCode::requireReferencesMatchTrusted([$ref],$expected);
        foreach(['base_commit'=>str_repeat('2',40),'candidate_patch_sha256'=>str_repeat('a',64),'build_sha256'=>str_repeat('a',64),'installed_tree_sha256'=>str_repeat('a',64),'repository'=>'nope']as $k=>$v){try{InstalledCode::requireReferencesMatchTrusted([[$k=>$v]+$ref],$expected);self::fail($k.' accepted');}catch(\RuntimeException $e){self::assertStringContainsString('differs from the trusted',$e->getMessage());}}
    }
}
