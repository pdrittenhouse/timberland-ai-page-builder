<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Exact installed code inventory under separately provisioned repository roots. */
final class InstalledCode
{
    /** Top-level development/cache directories that are not installed code; never matched by basename at depth. */
    public const AUTHORIZED_ROOT_EXCLUSIONS=['.git','node_modules','.webpack-cache','.phpunit.cache'];
    /**
     * Regenerable pre-compressed siblings, the ONLY generated-cache exemption: the framework deletes and rewrites these during ordinary operation (Cache::clear_all_cache()
     * unlinks every dist/wp/css/patterns/<level>/*.css.gz), so measuring them would make a running site fail its own identity check. Exact, root-relative, static
     * (never executable); the `.css` they accompany is measured. Mirrored by REGENERABLE_SIBLINGS in framework reviewed-provenance.mjs and the harness host oracle.
     */
    public const REGENERABLE_SIBLINGS='#^dist/wp/css/patterns/(?:atoms|molecules|organisms)/[^/]+\.css\.gz$#D';
    public static function measure(array $roots): array
    {
        if(!$roots)throw new \RuntimeException('Installed repository roots must be provisioned.');
        $out=[];$resolved=[];foreach($roots as $name=>$path)if(is_string($path)&&realpath($path)!==false)$resolved[$name]=realpath($path);
        foreach($roots as $id=>$root){
            if(!is_string($id)||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$id)||!is_string($root)||is_link($root)||!is_dir($root))throw new \RuntimeException('Invalid installed repository root.');
            $base=realpath($root);$files=[];$walk=static function(string $dir)use(&$walk,&$files,$base,$resolved):void{
                foreach(scandir($dir)as $name){if($name==='.'||$name==='..')continue;$path=$dir.'/'.$name;$relative=substr($path,strlen($base)+1);
                    // Authorized development/cache exclusions are ROOT-relative only. A same-named entry anywhere deeper is ordinary installed code and is measured.
                    if($dir===$base&&in_array($name,self::AUTHORIZED_ROOT_EXCLUSIONS,true)){if(is_link($path)||!is_dir($path))throw new \RuntimeException('Authorized development exclusion must be a real directory.');continue;}
                    if(is_link($path)){ $target=realpath($path);$owner=$target?array_search($target,$resolved,true):false;if($owner===false)throw new \RuntimeException('Installed repository link needs a separate declared repository root.');$files[$relative]=['repository_ref'=>$owner];continue;}
                    if(is_dir($path)){$walk($path);continue;}
                    if(!is_file($path)||count($files)>=50000)throw new \RuntimeException('Unsupported or excessive installed code inventory.');
                    if(preg_match(self::REGENERABLE_SIBLINGS,$relative)===1)continue;
                    $files[$relative]=['sha256'=>hash_file('sha256',$path),'mode'=>fileperms($path)&0777];
                }
            };$walk($base);ksort($files);$out[$id]=['tree_sha256'=>ScopedContent::hash($files),'file_count'=>count($files)];
        }ksort($out);return $out;
    }
    public static function requireReferences(array $references,array $installed): void
    {
        if(!$references||!array_is_list($references))throw new \RuntimeException('Reviewed installed code references required.');$seen=[];
        foreach($references as $ref){$id=$ref['repository']??null;if(!is_string($id)||isset($seen[$id])||!isset($installed[$id])||($ref['installed_tree_sha256']??null)!==$installed[$id]['tree_sha256'])throw new \RuntimeException('Required repository tree is not exactly installed.');$seen[$id]=true;}
        $wanted=array_keys($installed);$actual=array_keys($seen);sort($wanted);sort($actual);if($actual!==$wanted)throw new \RuntimeException('Every provisioned installed repository requires an exact reviewed reference.');
    }

    /**
     * Separately provisioned trusted expected identity (derived from reviewed base/patch artifacts plus verified build and dependency
     * outputs; see framework/src/tools/project-promotion/expected-identity.mjs). Absent or malformed BLOCKS the feature: the destination's own
     * measurement is never promoted to the expected value (no trust-on-first-use).
     */
    public static function trusted(mixed $record,string $destination,string $job): array
    {
        $hex=static fn($v)=>is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1;
        if(!is_array($record)||($record['kind']??null)!=='trusted-expected-code-identity'||($record['version']??null)!=='1.0.0'||($record['synthetic_only']??null)!==true)throw new \RuntimeException('Trusted expected code identity is not provisioned.');
        if(($record['destination']??null)!==$destination||($record['job']??null)!==$job||!is_array($record['repositories']??null)||!$record['repositories'])throw new \RuntimeException('Trusted expected code identity is not bound to this destination and job.');
        foreach($record['repositories']as $id=>$r){
            if(!is_string($id)||!is_array($r)||!is_string($r['base_commit']??null)||!preg_match('/^[a-f0-9]{40}$/D',$r['base_commit'])||!$hex($r['candidate_patch_sha256']??null)||!$hex($r['build_sha256']??null)||!$hex($r['expected_tree_sha256']??null))throw new \RuntimeException('Trusted expected code identity is malformed.');
        }
        return $record['repositories'];
    }
    /** Installed trees must equal the trusted expected identity exactly (same repository set, same tree hashes). */
    public static function requireTrusted(mixed $record,array $installed,string $destination,string $job): array
    {
        $expected=self::trusted($record,$destination,$job);$want=array_keys($expected);$have=array_keys($installed);sort($want);sort($have);
        if($want!==$have)throw new \RuntimeException('Installed repositories differ from the trusted expected code identity.');
        foreach($expected as $id=>$r)if(!hash_equals($r['expected_tree_sha256'],(string)($installed[$id]['tree_sha256']??'')))throw new \RuntimeException('Installed code differs from the trusted expected code identity.');
        return $expected;
    }
    /** A package reference is acceptable only if it names exactly the trusted base/patch/build/tree for its repository. */
    public static function requireReferencesMatchTrusted(array $references,array $expected): void
    {
        foreach($references as $ref){$r=$expected[$ref['repository']??'']??null;if(!$r||($ref['base_commit']??null)!==$r['base_commit']||($ref['candidate_patch_sha256']??null)!==$r['candidate_patch_sha256']||($ref['build_sha256']??null)!==$r['build_sha256']||($ref['installed_tree_sha256']??null)!==$r['expected_tree_sha256'])throw new \RuntimeException('Package code reference differs from the trusted expected code identity.');}
    }
}
