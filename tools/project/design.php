<?php
/** Normalize private design input or emit a bound advisory development handoff. No WordPress/DB/network bootstrap. */
declare(strict_types=1);
define('ABSPATH',sys_get_temp_dir().'/no-wordpress-runtime/');
$loader=require dirname(__DIR__,2).'/vendor/autoload.php';
use TimberlandAIPageBuilder\DesignSpecification;
use TimberlandAIPageBuilder\DevelopmentHandoff;
$options=getopt('',['framework-root:','input:','references:','reference-root:','reading:','spec:','catalogue:','matching:','work:','review:','fresh-snapshot:','roots:','allow-tier:','output:','reader-key-file:']);
function document(string $file): array {
 if(!is_file($file)||filesize($file)>16777216)throw new RuntimeException('A bounded JSON document is required.');
 $bytes=file_get_contents($file);return [json_decode($bytes,true,128,JSON_THROW_ON_ERROR),hash('sha256',$bytes)];
}
try {
 $framework=isset($options['framework-root'])?realpath($options['framework-root']):false;
 if($framework===false||!is_file($framework.'/src/FigmaStructure.php'))throw new RuntimeException('An explicit valid --framework-root is required for design normalization and handoff.');
 $loader->addPsr4('Timberland\\Framework\\',$framework.'/src');
 if(isset($options['reader-key-file'])){$key=trim((string)file_get_contents($options['reader-key-file']));DesignSpecification::provideReaderKey($key);}
 if(isset($options['input'])) {
  [$request]=document($options['input']);[$claims]=document($options['references']);
  $refs=DesignSpecification::references($claims,$options['reference-root']);$reading=isset($options['reading'])?document($options['reading'])[0]:null;
  $result=DesignSpecification::normalize($request,$refs,$reading);
 } else {
  [$spec,$sh]=document($options['spec']);[$catalogue,$ch]=document($options['catalogue']);[$matching,$mh]=document($options['matching']);[$work,$wh]=document($options['work']);[$review]=document($options['review']);
  $tiers=$options['allow-tier']??['child'];$tiers=is_array($tiers)?$tiers:[$tiers];
  \TimberlandAIPageBuilder\CatalogueIntegrity::files($catalogue,$options['roots']??'',$options['fresh-snapshot']??'');
  $result=DevelopmentHandoff::create($spec,$sh,$catalogue,$ch,$matching,$mh,$work,$review,$wh,$tiers);
 }
 $json=json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
 if(isset($options['output'])){if(file_put_contents($options['output'],$json)===false)throw new RuntimeException('Cannot write design output.');}
 elseif(strlen($json)>65536)throw new RuntimeException('Use an output file or select a smaller design region.');else echo $json;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
