<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Native reference inventory; hashes only, never private row values in outcome records. */
final class PromotionReferences
{
    private const MAX_DEPTH=16;
    private const MAX_NODES=20000;
    private const MAX_STRING=1048576;

    /**
     * Does any member of $value (at any depth, in any of the id / JSON / serialized / CSV encodings) equal one of $ids?
     * Every member of a composite is traversed, not just `id`. IDs are compared as whole integers, never as substrings.
     * Unknowable input (over the depth, node or size bounds, or a structured string that will not decode) fails CLOSED:
     * it counts as a reference, so recovery refuses rather than deleting something that may still be in use.
     */
    private static function contains(mixed $value,array $ids): bool
    {
        $budget=self::MAX_NODES;
        return self::walk($value,$ids,0,$budget);
    }
    private static function walk(mixed $value,array $ids,int $depth,int &$budget): bool
    {
        if(--$budget<0||$depth>self::MAX_DEPTH)return true;
        if(is_int($value))return in_array($value,$ids,true);
        if(is_float($value))return floor($value)===$value&&abs($value)<PHP_INT_MAX&&in_array((int)$value,$ids,true);
        if(is_object($value))$value=get_object_vars($value);
        if(is_array($value)){foreach($value as $item)if(self::walk($item,$ids,$depth+1,$budget))return true;return false;}
        if(!is_string($value))return false;
        $text=trim($value);
        if($text==='')return false;
        if(strlen($text)>self::MAX_STRING)return true;
        if(ctype_digit($text))return strlen($text)<=18&&in_array((int)$text,$ids,true);
        if(preg_match('/^(?:a:\d+:\{|O:\d+:"|s:\d+:"|i:-?\d+;|b:[01];|d:[-\d.eE+]+;|N;)/',$text)){
            $decoded=@unserialize($text,['allowed_classes'=>false,'max_depth'=>self::MAX_DEPTH]);
            if($decoded===false&&$text!=='b:0;')return true;
            return self::walk($decoded,$ids,$depth+1,$budget);
        }
        if($text[0]==='{'||$text[0]==='['){
            $decoded=json_decode($text,true,self::MAX_DEPTH);
            if($decoded===null)return json_last_error()!==JSON_ERROR_SYNTAX;
            return self::walk($decoded,$ids,$depth+1,$budget);
        }
        if(preg_match('/^\d+(?:\s*,\s*\d+)+$/',$text)){
            foreach(explode(',',$text)as $part){if(--$budget<0)return true;$part=trim($part);if(strlen($part)<=18&&in_array((int)$part,$ids,true))return true;}
        }
        return false;
    }
    private static function acf(mixed $value,mixed $key,array $media,array $posts,array $terms): bool
    {
        if(!is_string($key)||!str_starts_with($key,'field_'))return false;$field=acf_get_field($key);if(!$field)return false;
        $ids=match($field['type']??''){'image','file','gallery'=>$media,'post_object','relationship','page_link'=>$posts,'taxonomy'=>$terms,default=>[]};return $ids&&self::contains(maybe_unserialize($value),$ids);
    }
    private static function blocks(array $blocks,array $media,array $posts,array $terms,array $manifest): bool
    {
        foreach($blocks as $block){$name=$block['blockName']??'';$attrs=$block['attrs']??[];$types=$manifest['blocks'][$name]['field_type_map']??[];$data=$attrs['data']??[];
            foreach($data as $key=>$value){$ids=match($types[$key]??''){'image','file','gallery'=>$media,'post_object','relationship','page_link'=>$posts,'taxonomy'=>$terms,default=>[]};if($ids&&self::contains($value,$ids)||self::acf($value,$data['_'.$key]??null,$media,$posts,$terms))return true;}
            $keys=match($name){'core/image','core/file','core/video','core/audio','core/cover'=>['id'],'core/gallery'=>['ids'],'core/media-text'=>['mediaId'],default=>[]};foreach($keys as $key)if(self::contains($attrs[$key]??null,$media))return true;
            if($name==='core/navigation-link'&&self::contains($attrs['id']??null,$posts))return true;
            if(self::blocks($block['innerBlocks']??[],$media,$posts,$terms,$manifest))return true;
        }return false;
    }
    /** Built-in provider for the plugin-owned history schema; never a name-only allowlist. */
    private static function historySchema(array $columns): void
    {
        $expected=['id'=>'bigint unsigned','user_id'=>'bigint unsigned','prompt'=>'text','generated_markup'=>'longtext','post_id'=>'bigint unsigned','post_type'=>'varchar(50)','model'=>'varchar(100)','input_tokens'=>'int unsigned','output_tokens'=>'int unsigned','validation_result'=>'text','created_at'=>'datetime'];
        $actual=[];foreach($columns as $column){$name=$column['Field']??null;$type=preg_replace('/\b(bigint|int)\(\d+\)/','$1',strtolower((string)($column['Type']??'')));if(!is_string($name)||isset($actual[$name]))throw new \RuntimeException('Unsupported plugin history reference schema.');$actual[$name]=$type;}
        ksort($expected);ksort($actual);if($actual!==$expected)throw new \RuntimeException('Unsupported plugin history reference schema.');
    }
    private static function historyReferences(array $rows,array $media,array $owned,array $terms,array $manifest): array
    {
        $hits=[];foreach($rows as $row)if(self::contains($row['post_id']??null,$owned)||self::blocks(parse_blocks((string)($row['generated_markup']??'')),$media,$owned,$terms,$manifest))$hits[]=ScopedContent::hash($row);return $hits;
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare actual native relationship/reference rows before selective deletion; no database writes.
    public static function capture(array $r): array
    {
        global $wpdb;$media=array_map('intval',array_values($r['media']));$owned=array_map('intval',array_merge([$r['post_id']],array_values($r['owned']['menu_items']??[]),$media));$terms=array_map('intval',array_merge(array_values($r['owned']['terms']??[]),array_values($r['owned']['menus']??[])));$hits=[];$all=[];
        foreach($wpdb->get_col('SHOW TABLES')as $table){if(!str_starts_with($table,$wpdb->prefix))throw new \RuntimeException('Foreign reference table.');$all[$table]=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i',$table),ARRAY_A);if($wpdb->last_error)throw new \RuntimeException('Cannot inspect native references.');}

        $core=array_map(static fn($name)=>$wpdb->prefix.$name,['posts','postmeta','options','terms','termmeta','term_taxonomy','term_relationships','users','usermeta','comments','commentmeta','links']);
        $history=$wpdb->prefix.'taipb_history';
        foreach(array_keys($all)as $table)if(!in_array($table,$core,true)){
            if($table!==$history)throw new \RuntimeException('Custom tables require a provisioned reference-inventory adapter before selective recovery.');
            $columns=$wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i',$table),ARRAY_A);if($wpdb->last_error)throw new \RuntimeException('Cannot inspect plugin history reference schema.');self::historySchema($columns);
        }
        $referenceIds=array_values(array_unique(array_merge($media,$owned,$terms)));
        foreach([$wpdb->usermeta,$wpdb->commentmeta]as $table)foreach($all[$table]??[]as $row)if(self::contains($row['meta_value'],$referenceIds))$hits[]=ScopedContent::hash($row);
        foreach($all[$wpdb->comments]??[]as $row)if(in_array((int)$row['comment_post_ID'],$owned,true))$hits[]=ScopedContent::hash($row);
        foreach($all[$wpdb->term_relationships]as $row){$term=get_term_by('term_taxonomy_id',(int)$row['term_taxonomy_id']);if($term&&in_array((int)$term->term_id,$terms,true)&&!in_array((int)$row['object_id'],$owned,true))$hits[]=ScopedContent::hash($row);}
        $manifest=Plugin::get_manifest_store()->get();$hits=array_merge($hits,self::historyReferences($all[$history]??[],$media,$owned,$terms,$manifest));foreach($all[$wpdb->posts]as $row)if(!in_array((int)$row['ID'],$owned,true)){
            if(in_array((int)$row['post_parent'],$owned,true)||self::blocks(parse_blocks($row['post_content']),$media,$owned,$terms,$manifest))$hits[]=ScopedContent::hash($row);
            if(preg_match_all('/\[(?:gallery|playlist)\b([^\]]*)\]/',$row['post_content'],$matches))foreach($matches[1]as $attributes){$attrs=shortcode_parse_atts($attributes);if(is_array($attrs)&&self::contains(explode(',',(string)($attrs['ids']??'')),$media))$hits[]=ScopedContent::hash($row);}
        }
        $meta=[];foreach($all[$wpdb->postmeta]as $row)$meta[(int)$row['post_id']][$row['meta_key']]=$row['meta_value'];
        foreach($all[$wpdb->postmeta]as $row)if(!in_array((int)$row['post_id'],$owned,true)){
            if(in_array($row['meta_key'],['_thumbnail_id','_menu_item_object_id','_menu_item_menu_item_parent'],true)&&self::contains($row['meta_value'],$owned)||self::acf($row['meta_value'],$meta[(int)$row['post_id']]['_'.$row['meta_key']]??null,$media,$owned,$terms))$hits[]=ScopedContent::hash($row);
        }
        $termMeta=[];foreach($all[$wpdb->termmeta]as $row)$termMeta[(int)$row['term_id']][$row['meta_key']]=$row['meta_value'];foreach($all[$wpdb->termmeta]as $row)if(!in_array((int)$row['term_id'],$terms,true)&&self::acf($row['meta_value'],$termMeta[(int)$row['term_id']]['_'.$row['meta_key']]??null,$media,$owned,$terms))$hits[]=ScopedContent::hash($row);
        $options=[];foreach($all[$wpdb->options]as $row)$options[$row['option_name']]=$row['option_value'];foreach($all[$wpdb->options]as $row){$name=$row['option_name'];if(str_starts_with($name,'_transient_')||str_starts_with($name,'_site_transient_'))continue;
            if(self::acf($row['option_value'],$options['_'.$name]??null,$media,$owned,$terms))$hits[]=ScopedContent::hash($row);
            if($name==='site_icon'&&self::contains($row['option_value'],$media))$hits[]=ScopedContent::hash($row);
            if(str_starts_with($name,'theme_mods_')){$value=maybe_unserialize($row['option_value']);$header=is_array($value)?($value['header_image_data']??null):null;if(is_object($header))$header=get_object_vars($header);if(is_array($value)&&(self::contains($value['custom_logo']??null,$media)||self::contains(is_array($header)?($header['attachment_id']??null):null,$media)||self::contains($value['nav_menu_locations']??[],$terms)))$hits[]=ScopedContent::hash($row);}
            if(in_array($name,['widget_media_image','widget_media_gallery','widget_media_video','widget_media_audio'],true)){$value=maybe_unserialize($row['option_value']);foreach(is_array($value)?$value:[]as $number=>$settings){$id=substr($name,7).'-'.$number;if(in_array($id,$r['owned']['widgets']??[],true)||!is_array($settings))continue;if(self::contains($settings['attachment_id']??$settings['ids']??null,$media))$hits[]=ScopedContent::hash($row);}}
        }
        // One package-exclusive directory identifies every size/format variant without basename guessing.
        $needles=[];foreach($media as $id){$file=(string)get_post_meta($id,'_wp_attached_file',true);if($file!=='')$needles[]=dirname($file).'/';$needles[]='wp-image-'.$id;$needles[]='attachment_'.$id;}
        if($needles)foreach($all as $table=>$rows)foreach($rows as $row){if($table===$wpdb->options&&(str_starts_with($row['option_name'],'_transient_')||str_starts_with($row['option_name'],'_site_transient_')))continue;if(($table===$wpdb->posts&&in_array((int)$row['ID'],$owned,true))||($table===$wpdb->postmeta&&in_array((int)$row['post_id'],$owned,true)))continue;$raw=rawurldecode(str_replace('\\/','/',serialize($row)));foreach($needles as $needle)if(str_contains($raw,$needle)){$hits[]=ScopedContent::hash($row);break;}}
        sort($hits);return $hits;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}
