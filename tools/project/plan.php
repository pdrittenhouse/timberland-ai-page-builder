<?php
/** Offline bounded catalogue lookup and advisory matching plan. Never loads WordPress or a database. */
declare(strict_types=1);
define('ABSPATH',sys_get_temp_dir().'/no-wordpress-runtime/');
require dirname(__DIR__,2).'/vendor/autoload.php';
use TimberlandAIPageBuilder\MatchingPlan;
$options=getopt('',['catalogue:','request:','output:','query:','surface:','offset:','limit:','detail:','fresh-snapshot:','roots:','allow-tier:']);
try {
    $file=$options['catalogue']??'';
    if(!is_string($file)||!is_file($file)||filesize($file)>16777216)throw new RuntimeException('A bounded catalogue file is required.');
    $bytes=file_get_contents($file);$catalogue=json_decode($bytes,true,64,JSON_THROW_ON_ERROR);$hash=hash('sha256',$bytes);
    \TimberlandAIPageBuilder\CatalogueIntegrity::files($catalogue,$options['roots']??'',$options['fresh-snapshot']??'');
    if(($catalogue['version']??'')!=='1.0.0')throw new RuntimeException('Unsupported catalogue version.');
    if(isset($options['detail'])) {
        $out=MatchingPlan::entries($catalogue)[$options['detail']]??null;
        if(!$out)throw new RuntimeException('Unknown catalogue identity.');
    } elseif(isset($options['query'])) {
        $out=MatchingPlan::candidates($catalogue,$options['query'],$options['surface']??'editor',(int)($options['offset']??0),(int)($options['limit']??12));
        $out['catalogue_sha256']=$hash;
    } elseif(isset($options['request'])) {
        if(filesize($options['request'])>131072)throw new RuntimeException('Matching request exceeds bounds.');
        $request=json_decode(file_get_contents($options['request']),true,32,JSON_THROW_ON_ERROR);
        $tiers=$options['allow-tier']??['child'];$tiers=is_array($tiers)?$tiers:[$tiers];
        if(array_diff($tiers,['child','parent','plugin','framework']))throw new RuntimeException('Unknown allowed development tier.');
        $out=MatchingPlan::create($catalogue,$hash,$request,$tiers);
    } else { $out=['catalogue_sha256'=>$hash,'fingerprint'=>$catalogue['fingerprint'],'counts'=>array_map('count',$catalogue['editor']),'developer_patterns'=>count($catalogue['developer']['patterns'])]; }
    $json=json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    if(strlen($json)>65536&&!isset($options['output']))throw new RuntimeException('Projection exceeds 64 KiB. Narrow the query or use an explicit output file.');
    if(isset($options['output'])){if(file_put_contents($options['output'],$json)===false)throw new RuntimeException('Cannot write matching output.');}else echo $json;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
