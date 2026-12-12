<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Exact cell projections for native scalar, graph and exclusively created resources. */
final class PromotionPreservation
{
    public static function capture(array $p,array $row): ?array
    {
        $data=self::rows($p,$row);$id=$row['before']['post_id'];
        return ['tables'=>array_map([ScopedContent::class,'hash'],$data['tables']),'cache_versions'=>$data['cache_versions'],'target_guard'=>$id?(new ProjectConfiguration($p,$id))->protected_state($row['changed'],$row['content_changed']):null];
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Preservation reads actual transactional rows; no direct data writes.
    public static function rows(array $p,array $row): array
    {
        global $wpdb;$id=$row['before']['post_id'];$prototype=$id?:($p['creation_prototype']??0);$cfg=new ProjectConfiguration($p,$prototype);$optionMasks=[];foreach($p['promotion_widget_options']??[]as $name)$optionMasks[$name]=[];$metaMasks=[];$postMasks=[];$taxonomies=$p['promotion_count_taxonomies']??[];
        foreach($row['changed']as $key){if(in_array($key,$p['promotion_pending_resources']??[],true))continue;$d=$cfg->definition($key);$r=$d['resource'];switch($r['kind']){
            case 'theme_mod':$optionMasks['theme_mods_'.get_stylesheet()][]=[ $r['key'] ];break;
            case 'acf_option':$name=($r['option_id']??'options').'_'.$d['native']['name'];$optionMasks[$name][]=null;$optionMasks['_'.$name][]=null;break;
            case 'menu_location':$optionMasks['theme_mods_'.get_stylesheet()][]=['nav_menu_locations',$r['key']];break;
            case 'sidebar':$optionMasks['sidebars_widgets'][]=[$r['key']];break;
            case 'widget':$optionMasks[$d['native']['option']][]=[ $d['native']['number'],$r['key'] ];break;
            case 'menu_item':$item=(int)$r['option_id'];$field=$r['key'];$column=match($field){'title'=>'post_title','description'=>'post_content','attr_title'=>'post_excerpt','menu_order'=>'menu_order',default=>null};if($column)$postMasks[$item][]=$column;else $metaMasks[$item][]='_menu_item_'.$field;$taxonomies[]='nav_menu';break;
            case 'taxonomy':$taxonomies[]=$r['key'];break;
            case 'post_meta':case 'acf_post':case 'template':case 'thumbnail':break;
            default:throw new \RuntimeException('Unrecognized preservation resource.');
        }}
        $owned=$p['promotion_owned']??[];if(($row['created']??false)&&!empty($row['applied_post']))$owned['posts'][]=(int)$row['applied_post'];$posts=array_map('intval',array_merge($id?[$id]:[],$owned['posts']??[]));
        if($posts){$all=$wpdb->get_results($wpdb->prepare("SELECT ID,post_parent FROM %i WHERE post_type='revision'",$wpdb->posts),ARRAY_A);foreach($all as $revision)if(in_array((int)$revision['post_parent'],$posts,true))$posts[]=(int)$revision['ID'];}
        $terms=array_map('intval',$owned['terms']??[]);$tt=[];$countTT=[];$taxRows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i',$wpdb->term_taxonomy),ARRAY_A);foreach($taxRows as $t){$tid=(int)$t['term_taxonomy_id'];if(in_array((int)$t['term_id'],$terms,true))$tt[]=$tid;if(in_array($t['taxonomy'],$taxonomies,true))$countTT[]=$tid;}
        foreach($owned['widgets']??[]as $widget){preg_match('/^(.+)-([0-9]+)$/D',$widget,$m);$optionMasks['widget_'.$m[1]][]=[(int)$m[2]];}
        $hierarchies=[];usort($taxRows,static fn($a,$b)=>(int)$a['term_id']<=>(int)$b['term_id']);foreach(array_unique($taxonomies)as $taxonomy)if(is_taxonomy_hierarchical($taxonomy)){$tree=[];foreach($taxRows as $term)if($term['taxonomy']===$taxonomy&&(int)$term['parent']>0)$tree[(int)$term['parent']][]=(int)$term['term_id'];$hierarchies[$taxonomy.'_children']=$tree;}
        $tables=$wpdb->get_col('SHOW TABLES');sort($tables);$out=[];$versions=[];
        foreach($tables as $table){if(!str_starts_with($table,$wpdb->prefix))throw new \RuntimeException('Foreign table.');$rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i',$table),ARRAY_A);if($wpdb->last_error)throw new \RuntimeException('Cannot inspect protected table.');$kept=[];
            foreach($rows as $v){
                if($table===$wpdb->posts){$pid=(int)$v['ID'];if(in_array($pid,$posts,true))continue;if(isset($postMasks[$pid])||isset($metaMasks[$pid])){foreach(array_merge($postMasks[$pid]??[],['post_modified','post_modified_gmt'])as $key)unset($v[$key]);}}
                if($table===$wpdb->postmeta){$pid=(int)$v['post_id'];if(in_array($pid,$posts,true))continue;if(in_array($v['meta_key'],$metaMasks[$pid]??[],true))continue;}
                if($table===$wpdb->terms&&in_array((int)$v['term_id'],$terms,true))continue;
                if($table===$wpdb->termmeta&&in_array((int)$v['term_id'],$terms,true))continue;
                if($table===$wpdb->term_taxonomy){if(in_array((int)$v['term_taxonomy_id'],$tt,true))continue;if(in_array((int)$v['term_taxonomy_id'],$countTT,true))unset($v['count']);}
                if($table===$wpdb->term_relationships&&(in_array((int)$v['object_id'],$owned['posts']??[],true)||((int)$v['object_id']===$id&&in_array((int)$v['term_taxonomy_id'],$countTT,true))))continue;
                if($table===$wpdb->options){$name=$v['option_name'];if(array_key_exists($name,$hierarchies)){if(maybe_unserialize($v['option_value'])!==$hierarchies[$name])throw new \RuntimeException('Native taxonomy hierarchy cache is inconsistent.');continue;}if($name===($p['promotion_map_key']??null))continue;
                    if(in_array($name,['timberland_cache_ver_timberland_page_cache','timberland_cache_ver_timberland_blocks','timberland_cache_ver_timberland_child_blocks','timberland_cache_ver_timberland_templates'],true)){if(!preg_match('/^[1-9][0-9]*$/D',$v['option_value'])||(string)(int)$v['option_value']!==$v['option_value']||!in_array($v['autoload'],['yes','on','auto-on'],true))throw new \RuntimeException('Invalid derived cache generation state.');$versions[$name]=(int)$v['option_value'];continue;}
                    if(str_starts_with($name,'_transient_')||str_starts_with($name,'_site_transient_')||$name==='cron'||preg_match(PromotionGrant::NONCE_PATTERN,$name)===1||preg_match(ProjectEditing::CONFIG_RECEIPT_PATTERN,$name)===1)continue;
                    if(isset($optionMasks[$name])){if(in_array(null,$optionMasks[$name],true))continue;$value=maybe_unserialize($v['option_value']);if(!is_array($value))throw new \RuntimeException('Native option container changed type.');foreach($optionMasks[$name]as $path)self::erase($value,$path);if($name==='sidebars_widgets'){if(($value['array_version']??null)!==3)throw new \RuntimeException('Native sidebar container flag is inconsistent.');unset($value['array_version']);}if(str_starts_with($name,'widget_')){if(($value['_multiwidget']??null)!==1)throw new \RuntimeException('Native widget container flag is inconsistent.');unset($value['_multiwidget']);}if(!$value)continue;$v['option_value']=serialize($value);}
                    unset($v['option_id']);
                }
                $kept[]=serialize($v);
            }sort($kept);$out[$table]=$kept;
        }
        ksort($versions);return ['tables'=>$out,'cache_versions'=>$versions];
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    private static function erase(array &$v,array $path): void {$key=array_shift($path);if(!$path){unset($v[$key]);return;}if(isset($v[$key])&&is_array($v[$key])){self::erase($v[$key],$path);if(!$v[$key])unset($v[$key]);}}
    public static function same(?array $before,?array $after): bool
    {
        if($before===null||$after===null)return $before===$after;if($before['tables']!==$after['tables']||($before['target_guard']??null)!==($after['target_guard']??null))return false;
        foreach($after['cache_versions']as $value)if(!is_int($value)||$value<1)return false;foreach($before['cache_versions']as $name=>$value)if(!isset($after['cache_versions'][$name])||$after['cache_versions'][$name]<$value)return false;return true;
    }
}
