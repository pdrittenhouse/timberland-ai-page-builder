<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Integrity is not authenticity; fresh registry snapshots come from the isolated collector. */
final class CatalogueIntegrity
{
    private static function canonical(mixed $value): mixed
    {
        if(!is_array($value))return $value;
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$entry)$entry=self::canonical($entry);return $value;
    }
    public static function digest(array $value): string
    {
        return hash('sha256',json_encode(self::canonical($value),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_LINE_TERMINATORS));
    }
    public static function state(array $value): array {unset($value['fingerprint'],$value['project']['job_id']);return $value;}
    public static function seal(array $value): array
    {
        $value['fingerprint_algorithm']='catalogue-state-2';$value['runtime_snapshot_sha256']=$value['runtime_snapshot_sha256']??str_repeat('0',64);$value['source_evidence']=$value['source_evidence']??[];
        $value['fingerprint']=self::digest(self::state($value));return $value;
    }
    private const ENTRY_KEYS=['id','virtual','source','candidates','name','variant_of','editor_placeable','parameters','unresolved_inheritance','guidance','schema','schema_status','schema_candidates','assets','behaviour','references','composes','composed_by','used_by'];
    private const CONSUMER_KEYS=['id','source','references','uses'];
    private static function refuse(string $what): never {throw new \RuntimeException('Catalogue '.$what.' differs from the actual resolver snapshot; recapture and rematch.');}
    private static function same(mixed $left,mixed $right): bool {return self::digest([$left])===self::digest([$right]);}
    /** @return array<string,array> id-keyed list; duplicate or missing identities are a mismatch. */
    private static function byId(mixed $list,string $what): array
    {
        if(!is_array($list)||!array_is_list($list))self::refuse($what);$out=[];
        foreach($list as $entry){if(!is_array($entry)||!is_string($entry['id']??null)||isset($out[$entry['id']]))self::refuse($what.' identity');$out[$entry['id']]=$entry;}
        return $out;
    }
    private static function file(array $roots,array $ref): ?string
    {
        $root=realpath($roots[$ref['root']??'']??'');if(!$root||!is_string($ref['path']??null))return null;
        $file=realpath($root.'/'.$ref['path']);return $file&&str_starts_with($file,$root.DIRECTORY_SEPARATOR)&&is_file($file)?$file:null;
    }
    /** Companion file beside a source, derived from the roots exactly as the catalogue builder derives it. */
    private static function companion(array $roots,array $ref,string $name): ?array
    {
        $relative=(dirname($ref['path'])==='.'?'':dirname($ref['path']).'/').$name;$candidate=$ref;$candidate['path']=$relative;$file=self::file($roots,$candidate);if($file===null)return null;
        $candidate['component_path']=($ref['component_path']??null)?((dirname($ref['component_path'])==='.'?'':dirname($ref['component_path']).'/').$name):null;
        $candidate['sha256']=hash_file('sha256',$file);return $candidate;
    }
    /** @return list<string> */
    private static function siblings(array $roots,array $ref,callable $keep): array
    {
        $file=self::file($roots,$ref);if($file===null)self::refuse('source');$names=[];
        foreach(scandir(dirname($file))?:[]as $name)if(is_file(dirname($file).'/'.$name)&&$keep($name))$names[]=$name;
        sort($names,SORT_STRING);return $names;
    }
    /** Compare every authoritative structure in both directions; a recomputed seal never legitimises a forged one. */
    private static function compare(array $value,array $snapshot,?array $roots): void
    {
        $project=$value['project']??null;if(!is_array($project))self::refuse('project identity');unset($project['job_id']);
        if(!self::same($project,$snapshot['project']??null)||!is_string($project['parent']??null)||$project['parent']===''||!is_string($project['child']??null)||$project['child']==='')self::refuse('project identity or active parent/child');
        if(!self::same($value['editor'],$snapshot['editor']))throw new \RuntimeException('Catalogue editor entries differ from the actual registry snapshot.');
        $developer=$value['developer']??null;if(!is_array($developer)||array_diff(array_keys($developer),['patterns','consumers','guidance_sources']))self::refuse('developer sections');
        if(array_key_exists('guidance_sources',$developer)&&!self::same($developer['guidance_sources'],$snapshot['developer']['guidance_sources']??[]))self::refuse('guidance sources');
        $actual=self::byId($snapshot['developer']['patterns']??[],'developer patterns');$claimed=self::byId($developer['patterns']??null,'developer patterns');
        if(array_diff(array_keys($claimed),array_keys($actual))||array_diff(array_keys($actual),array_keys($claimed)))throw new \RuntimeException('Catalogue developer coverage differs from the resolver snapshot.');
        $consumersActual=self::byId($snapshot['developer']['consumers']??[],'consumers');$consumersClaimed=self::byId($developer['consumers']??[],'consumers');
        if(array_diff(array_keys($consumersClaimed),array_keys($consumersActual))||array_diff(array_keys($consumersActual),array_keys($consumersClaimed)))self::refuse('consumers');
        $composedBy=$usedBy=[];$expected=[];
        foreach($consumersClaimed as $id=>$consumer){
            if(array_diff(array_keys($consumer),self::CONSUMER_KEYS)||!self::same($consumer['source']??null,$consumersActual[$id]['source']??null))self::refuse('consumer '.$id);
            foreach($consumer['uses']??[]as $target){if(!is_string($target)||!isset($claimed[$target]))self::refuse('consumer '.$id);$usedBy[$target][]=$id;}
        }
        $evidence=[];$note=static function(mixed $ref)use(&$evidence):void{if(is_array($ref)&&isset($ref['root'],$ref['path'],$ref['sha256']))$evidence[$ref['root'].':'.$ref['path']]=$ref['sha256'];};
        foreach($consumersActual as $consumer)$note($consumer['source']??null);
        foreach($snapshot['developer']['guidance_sources']??[]as $ref)$note($ref);
        foreach($snapshot['editor']['blocks']??[]as $block){$note($block['source']??null);$note($block['template']??null);}
        foreach($snapshot['editor']['registered_patterns']??[]as $pattern)$note($pattern['source_file']??null);
        foreach($claimed as $id=>$entry){
            $pattern=$actual[$id];
            if(array_diff(array_keys($entry),self::ENTRY_KEYS)||array_diff(self::ENTRY_KEYS,array_keys($entry)))self::refuse('pattern '.$id);
            foreach(['id','virtual','source','candidates']as $key)if(!self::same($entry[$key]??null,$pattern[$key]??null))throw new \RuntimeException('Catalogue source differs from actual resolver provenance.');
            $note($pattern['source']);foreach($pattern['candidates']as $candidate)$note($candidate);
            foreach($entry['composes']as $target){if(!is_string($target)||!isset($claimed[$target]))self::refuse('pattern '.$id.' composition');$composedBy[$target][]=$id;}
            if($entry['editor_placeable']!==false)self::refuse('pattern '.$id);
            if($roots===null){if(isset($entry['guidance']['source'])&&!in_array($entry['guidance']['source'],$snapshot['developer']['guidance_sources']??[],true))self::refuse('guidance sources');continue;}
            $file=self::file($roots,$pattern['source']);if($file===null)self::refuse('pattern source '.$id);
            $base=preg_replace('/\.tpl\.twig$/D','',preg_replace('/^_/','',basename($file)));
            $derived=['name'=>$base,'variant_of'=>str_contains($base,'~')?explode('~',$base)[0]:null];
            $guidance=['text'=>null,'source'=>null,'inherited'=>false,'review_required'=>false];
            foreach($pattern['candidates']as $candidate){
                $guide=null;foreach($snapshot['developer']['guidance_sources']??[]as $ref)if(($ref['owner']['tier']??null)===($candidate['owner']['tier']??0)&&($ref['owner']['id']??null)===($candidate['owner']['id']??0)){$guide=$ref;break;}
                if($guide===null)continue;$guideFile=self::file($roots,$guide);if($guideFile===null||hash_file('sha256',$guideFile)!==$guide['sha256'])self::refuse('guidance sources');
                $rows=json_decode((string)file_get_contents($guideFile),true)['patterns']??[];$row=null;foreach($rows as $candidateRow)if(is_array($candidateRow)&&($candidateRow['template']??null)===$candidate['component_path']){$row=$candidateRow;break;}
                if($row!==null&&($row['guidance']??null)!==null){$inherited=$candidate['root']!==$pattern['source']['root']||$candidate['path']!==$pattern['source']['path'];$guidance=['text'=>$row['guidance'],'source'=>$guide,'inherited'=>$inherited,'review_required'=>$inherited];break;}
            }
            $derived['guidance']=$guidance;
            $schemaName=$base.'.schema.json';$derived['schema']=self::companion($roots,$pattern['source'],$schemaName);$note($derived['schema']);
            $derived['schema_status']=$derived['schema']?'present-unvalidated':'missing-at-effective-template-owner';
            $derived['schema_candidates']=[];foreach($pattern['candidates']as $candidate){$c=self::companion($roots,$candidate,$schemaName);if($c){$derived['schema_candidates'][]=$c;$note($c);}}
            $derived['assets']=[];foreach(self::siblings($roots,$pattern['source'],static fn($n)=>(bool)preg_match('/\.(?:scss|js)$/D',$n)&&!str_ends_with($n,'.min.js'))as $n){$c=self::companion($roots,$pattern['source'],$n);$derived['assets'][]=$c;$note($c);}
            $upstream=null;foreach(array_slice($pattern['candidates'],1)as $candidate)if($candidate['root']!==$pattern['source']['root']||$candidate['path']!==$pattern['source']['path']){$upstream=$candidate;break;}
            if($upstream!==null){$source=[];foreach(self::siblings($roots,$upstream,static fn($n)=>str_ends_with($n,'.js')&&!str_ends_with($n,'.min.js'))as $n){$c=self::companion($roots,$upstream,$n);$source[]=$c;$note($c);}}
            else $source=array_values(array_filter($derived['assets'],static fn($a)=>str_ends_with($a['path'],'.js')));
            $derived['behaviour']=['status'=>'inspect-guidance-and-source','source_assets'=>$source];
            foreach($derived as $key=>$expectedValue)if(!self::same($entry[$key]??null,$expectedValue))self::refuse('pattern '.$id.' '.$key);
        }
        foreach($claimed as $id=>$entry){
            $by=array_values(array_unique($composedBy[$id]??[]));sort($by,SORT_STRING);$uses=array_values(array_unique($usedBy[$id]??[]));sort($uses,SORT_STRING);
            if(!self::same($entry['composed_by'],$by)||!self::same($entry['used_by'],$uses))self::refuse('pattern '.$id.' composition graph');
        }
        if($roots!==null){
            $present=[];foreach($value['source_evidence']as $ref)if(is_array($ref)&&isset($ref['root'],$ref['path'],$ref['sha256']))$present[$ref['root'].':'.$ref['path']]=$ref['sha256'];
            ksort($present,SORT_STRING);ksort($evidence,SORT_STRING);
            if(count($present)!==count($value['source_evidence'])||!self::same($present,$evidence))self::refuse('source evidence');
        }
    }
    public static function verify(array $value,?array $roots=null,?array $snapshot=null): void
    {
        if(($value['fingerprint_algorithm']??null)!=='catalogue-state-2'||!preg_match('/^[a-f0-9]{64}$/D',(string)($value['runtime_snapshot_sha256']??''))||!is_array($value['source_evidence']??null)||($value['fingerprint']??null)!==self::digest(self::state($value)))throw new \RuntimeException('Catalogue integrity failed; recapture, rebuild and rematch.');
        if($snapshot!==null){unset($snapshot['project']['job_id']);if(self::digest($snapshot)!==$value['runtime_snapshot_sha256'])throw new \RuntimeException('Catalogue registry snapshot changed; recapture and rematch.');self::compare($value,$snapshot,$roots);}
        if($roots!==null){if(!$value['source_evidence'])throw new \RuntimeException('A fresh catalogue requires actual source evidence.');foreach($value['source_evidence']as $ref){$root=realpath($roots[$ref['root']??'']??'');$file=$root?realpath($root.'/'.($ref['path']??'')):false;if(!$file||!str_starts_with($file,$root.DIRECTORY_SEPARATOR)||!is_file($file)||!hash_equals((string)($ref['sha256']??''),hash_file('sha256',$file)))throw new \RuntimeException('Catalogue source changed or escaped its root; recapture and rematch.');}}
    }
    public static function files(array $catalogue,string $rootsFile,string $snapshotFile): void
    {
        foreach([$rootsFile,$snapshotFile]as $file)if(!$file||!is_file($file)||filesize($file)>16777216)throw new \RuntimeException('Fresh isolated snapshot and explicit root map are required.');
        self::verify($catalogue,json_decode(file_get_contents($rootsFile),true,64,JSON_THROW_ON_ERROR),json_decode(file_get_contents($snapshotFile),true,128,JSON_THROW_ON_ERROR));
    }
}
