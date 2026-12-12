<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Provisioner-selected owning-tier file hashes; never caller paths or permission to edit source. */
final class ProjectSourceBindings
{
    public static function relative(string $path): string
    {
        if($path===''||str_contains($path,'\\')||str_contains($path,"\0")||strpbrk($path,':?#')!==false)throw new \RuntimeException('Unsafe review source path.');
        foreach(explode('/',$path)as $part)if($part===''||str_starts_with($part,'.')||in_array(strtolower($part),['vendor','node_modules','auth.json','wp-config.php'],true))throw new \RuntimeException('Protected review source path.');
        if(!in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),['php','twig','js','mjs','css','scss','json','svg','png','jpg','jpeg','webp','woff','woff2'],true))throw new \RuntimeException('Unsupported review source type.');return $path;
    }
    public static function capture(array $sources): array
    {
        if(!$sources)return [];if(count($sources)>40)throw new \RuntimeException('Review source selection is excessive.');
        $framework=(new \ReflectionClass(\Timberland\Framework\Framework::class))->getFileName();if(!$framework)throw new \RuntimeException('Framework source is unavailable.');
        $roots=['framework'=>dirname($framework,2),'parent'=>get_template_directory(),'child'=>get_stylesheet_directory(),'plugin'=>TAIPB_PLUGIN_DIR];$out=[];
        foreach($sources as $id=>$source){
            if(is_array($source)&&is_string($source['owner']??null)&&preg_match('/^plugin:([a-z0-9-]+)$/D',$source['owner'],$match))$roots[$source['owner']]=WP_PLUGIN_DIR.'/'.$match[1];
            if(!is_string($id)||!preg_match('/^[a-zA-Z0-9._:-]{1,120}$/D',$id)||!is_array($source)||array_diff(array_keys($source),['owner','path'])||!isset($roots[$source['owner']??''])||!is_string($source['path']??null))throw new \RuntimeException('Invalid provisioned review source.');
            $relative=self::relative($source['path']);$root=realpath($roots[$source['owner']]);$file=$root?realpath($root.'/'.$relative):false;
            if(!$root||!$file||!str_starts_with($file,$root.'/')||!is_file($file)||!is_readable($file)||filesize($file)>16777216)throw new \RuntimeException('Review source escaped its owner, is missing or exceeds its bound.');self::relative(substr($file,strlen($root)+1));$hash=hash_file('sha256',$file);if(!is_string($hash))throw new \RuntimeException('Cannot measure review source.');
            $out[$id]=['owner'=>$source['owner'],'relative_path'=>$relative,'sha256'=>$hash];
        }
        return $out;
    }
}
