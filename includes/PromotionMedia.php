<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Native attachment import into an exclusively owned package directory; no arbitrary path or URL input. */
// phpcs:disable WordPress.WP.AlternativeFunctions -- Local exclusive-create, atomic rename and manifest-guarded cleanup require local filesystem semantics, never remote HTTP/FTP or native deletion filters.
final class PromotionMedia
{
    public static function directory(string $hash): string
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new \RuntimeException('Invalid media owner.');
        $u=wp_upload_dir();if($u['error'])throw new \RuntimeException('Uploads unavailable.');
        if(!realpath($u['basedir'])||is_link($u['basedir'].'/taipb-promotions'))throw new \RuntimeException('Unsafe upload ancestry.');return $u['basedir'].'/taipb-promotions/'.$hash;
    }
    public static function validate(array $imports,array $policy): void
    {
        if(!array_is_list($imports)||count($imports)>20)throw new \RuntimeException('Bounded media import list required.');$seen=[];
        foreach($imports as $m){if(!is_array($m)||array_diff(array_keys($m),['ref','sha256','mime','title','alt'])||!isset($m['ref'],$m['sha256'],$m['mime'])||isset($seen[$m['ref']]))throw new \RuntimeException('Invalid or duplicate import.');if(!is_string($m['ref'])||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$m['ref'])||!is_string($m['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$m['sha256'])||!is_string($m['mime']))throw new \RuntimeException('Invalid media identity.');$seen[$m['ref']]=true;
            $source=$policy['import_sources'][$m['ref']]??null;if(!is_array($source)||$source['sha256']!==$m['sha256']||$source['mime']!==$m['mime']||!is_file($source['path'])||is_link($source['path'])||hash_file('sha256',$source['path'])!==$m['sha256'])throw new \RuntimeException('Unprovisioned or changed media source.');
            foreach(['title','alt']as $k)if(isset($m[$k])&&(!is_string($m[$k])||strlen($m[$k])>500||sanitize_text_field($m[$k])!==$m[$k]))throw new \RuntimeException('Invalid media text.');
            if(filesize($source['path'])>20*1024*1024)throw new \RuntimeException('Media import exceeds byte limit.');
            $extensions=['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp','image/avif'=>'avif','application/pdf'=>'pdf'];
            if(!isset($extensions[$m['mime']]))throw new \RuntimeException('Unsupported or executable media MIME.');
            if(str_starts_with($m['mime'],'image/')){$dimensions=wp_getimagesize($source['path']);if(!$dimensions||$dimensions[0]>8192||$dimensions[1]>8192||$dimensions[0]*$dimensions[1]>40000000)throw new \RuntimeException('Unsafe decoded image dimensions.');}$check=wp_check_filetype_and_ext($source['path'],'asset.'.$extensions[$m['mime']]);$actual=(new \finfo(FILEINFO_MIME_TYPE))->file($source['path']);
            if($actual!==$m['mime']||($check['type']??null)!==$m['mime']||!current_user_can('upload_files'))throw new \RuntimeException('Actual media type or upload capability refused.');
        }
    }
    public static function files(string $dir): array
    {
        if(!is_dir($dir)||is_link($dir))throw new \RuntimeException('Owned media directory missing or replaced.');$out=[];
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS));
        foreach($it as $f){$relative=substr($f->getPathname(),strlen($dir)+1);if($f->isLink()||!$f->isFile()||str_contains($relative,'..'))throw new \RuntimeException('Unsafe owned media entry.');if($relative==='.owner.json')continue;$out[$relative]=['sha256'=>hash_file('sha256',$f->getPathname()),'bytes'=>$f->getSize(),'mode'=>$f->getPerms()&0777];}ksort($out);return $out;
    }
    public static function stage(array $imports,array $policy,string $hash,array &$journal): array
    {
        self::validate($imports,$policy);if(!$imports)return [];$dir=self::directory($hash);if(file_exists($dir)||is_link($dir))throw new \RuntimeException('Import residue exists; inspect/recover instead of replaying.');
        if(!wp_mkdir_p(dirname($dir))||!mkdir($dir,0755))throw new \RuntimeException('Cannot reserve package upload directory.');
        $journal=['version'=>1,'job'=>constant('TAIPB_DISPOSABLE_JOB'),'package'=>$hash,'directory'=>$dir,'files'=>[],'attachments'=>[]];self::save($journal);
        require_once ABSPATH.'wp-admin/includes/image.php';$map=[];
        foreach($imports as $m){$source=$policy['import_sources'][$m['ref']];$ext=wp_check_filetype_and_ext($source['path'],'asset.'.(['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp','image/avif'=>'avif','application/pdf'=>'pdf'][$m['mime']]))['ext'];$dest=$dir.'/'.sanitize_key($m['ref']).'.'.$ext;
            $handle=fopen($dest,'xb');if(!$handle)throw new \RuntimeException('Cannot reserve import file.');$input=fopen($source['path'],'rb');try{if(!$input||stream_copy_to_stream($input,$handle)!==filesize($source['path']))throw new \RuntimeException('Incomplete media copy.');}finally{if($input)fclose($input);fclose($handle);}
            if(hash_file('sha256',$dest)!==$m['sha256'])throw new \RuntimeException('Imported bytes differ.');$journal['files']=self::files($dir);self::save($journal);
            $id=wp_insert_attachment(wp_slash(['post_mime_type'=>$m['mime'],'post_title'=>$m['title']??$m['ref'],'post_status'=>'inherit']),$dest,0,true);if(is_wp_error($id)||!$id)throw new \RuntimeException('Native attachment creation failed.');$map[$m['ref']]=(int)$id;$journal['attachments'][$m['ref']]=(int)$id;
            update_post_meta($id,'_taipb_promotion_owner',$hash);update_post_meta($id,'_wp_attachment_image_alt',$m['alt']??'');
            try{$metadata=wp_generate_attachment_metadata($id,$dest);if(!is_array($metadata))throw new \RuntimeException('Native media metadata failed.');wp_update_attachment_metadata($id,$metadata);if(str_starts_with($m['mime'],'image/')){foreach(array_unique(array_merge(['full','thumbnail'],array_keys($metadata['sizes']??[])))as $size)wp_get_attachment_image($id,$size);}}
            finally{$journal['files']=self::files($dir);self::save($journal);}
        }
        return $map;
    }
    private static function save(array $j): void {$bytes=wp_json_encode($j);if(file_put_contents($j['directory'].'/.owner.json',$bytes,LOCK_EX)===false)throw new \RuntimeException('Cannot persist media ownership.');}
    public static function assertOwned(array $j): void
    {
        if(!$j)return;$dir=self::directory($j['package']);if($j['directory']!==$dir||$j['job']!==constant('TAIPB_DISPOSABLE_JOB')||self::files($dir)!==$j['files'])throw new \RuntimeException('Imported files changed; refuse cleanup.');
        $disk=json_decode(file_get_contents($dir.'/.owner.json'),true,64,JSON_THROW_ON_ERROR);if($disk!==$j)throw new \RuntimeException('Media ownership journal changed.');
    }
    public static function discard(array $j): void
    {
        if(!$j)return;self::assertOwned($j);$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($j['directory'],\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($j['directory']);
    }
    public static function quarantine(array $j): array
    {
        if(!$j)return [];self::assertOwned($j);$q=$j['directory'].'.recover';if(file_exists($q)||!rename($j['directory'],$q))throw new \RuntimeException('Cannot quarantine owned media.');return ['original'=>$j['directory'],'quarantine'=>$q];
    }
    public static function restoreQuarantine(array $q): void {if($q&&(!is_dir($q['quarantine'])||file_exists($q['original'])||!rename($q['quarantine'],$q['original'])))throw new \RuntimeException('Media quarantine needs manual inspection.');}
    public static function finishQuarantine(array $q,array $j): void
    {
        if(!$q)return;if(json_decode(file_get_contents($q['quarantine'].'/.owner.json'),true)!==$j||self::files($q['quarantine'])!==$j['files'])throw new \RuntimeException('Quarantined files changed.');$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($q['quarantine'],\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($q['quarantine']);
    }
}

// phpcs:enable WordPress.WP.AlternativeFunctions
