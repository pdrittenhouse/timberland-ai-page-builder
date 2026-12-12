<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Logical graph identities resolved only through provisioner grants and native registries/APIs. */
final class PromotionGraph
{
    public static function validate(array $nodes,array $policy): void
    {
        if(!array_is_list($nodes)||count($nodes)>40)throw new \RuntimeException('Bounded graph list required.');$seen=[];
        foreach($nodes as $n){if(!is_array($n)||!is_string($n['ref']??null)||isset($seen[$n['ref']])||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$n['ref']))throw new \RuntimeException('Invalid/duplicate graph identity.');$seen[$n['ref']]=true;foreach(['parent_ref','menu_ref','post_ref']as $field)if(isset($n[$field])&&(!is_string($n[$field])||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$n[$field])))throw new \RuntimeException('Invalid graph reference.');if(isset($n['order'])&&(!is_int($n['order'])||$n['order']<0||$n['order']>10000))throw new \RuntimeException('Invalid menu order.');$grant=$policy['graph_create'][$n['ref']]??null;
            if(!is_array($grant)||($grant['kind']??null)!==($n['kind']??null))throw new \RuntimeException('Graph creation exceeds the provisioned grant.');
            $allowed=match($n['kind']){'term'=>['ref','kind','taxonomy','name','slug','parent_ref'],'menu'=>['ref','kind','name'],'menu_item'=>['ref','kind','menu_ref','parent_ref','title','url','post_ref','order'],'widget'=>['ref','kind','id_base','settings'],default=>throw new \RuntimeException('Unsupported graph kind.')};
            if(array_diff(array_keys($n),$allowed))throw new \RuntimeException('Unknown graph fields.');
            if($n['kind']==='term'&&(($n['taxonomy']??null)!==($grant['taxonomy']??null)||!taxonomy_exists($n['taxonomy'])||!current_user_can(get_taxonomy($n['taxonomy'])->cap->manage_terms)))throw new \RuntimeException('Taxonomy grant or capability refused.');
            if($n['kind']==='widget'&&(($n['id_base']??null)!==($grant['id_base']??null)||!is_array($n['settings']??null)))throw new \RuntimeException('Widget grant mismatch.');
            foreach(['name','title','slug']as $k)if(isset($n[$k])&&(!is_string($n[$k])||trim($n[$k])===''||strlen($n[$k])>500||sanitize_text_field($n[$k])!==$n[$k]))throw new \RuntimeException('Unsafe graph text.');
            if(in_array($n['kind'],['menu','menu_item','widget'],true)&&!current_user_can('edit_theme_options'))throw new \RuntimeException('Cannot edit theme graph.');
            if($n['kind']==='term'&&(!isset($n['name'],$n['slug'])||sanitize_title($n['slug'])!==$n['slug']))throw new \RuntimeException('Explicit canonical term slug required.');
            if($n['kind']==='menu'&&!isset($n['name']))throw new \RuntimeException('Menu name required.');
            if($n['kind']==='menu_item'&&(!isset($n['title'],$n['menu_ref'])||(isset($n['url'])===isset($n['post_ref']))||isset($n['url'])&&(!is_string($n['url'])||esc_url_raw($n['url'])!==$n['url'])))throw new \RuntimeException('Explicit valid menu destination required.');
        }
        $by=array_column($nodes,null,'ref');$visiting=[];$visited=[];$walk=static function($ref)use(&$walk,$by,&$visiting,&$visited):void{if(isset($visited[$ref])||!isset($by[$ref]))return;if(isset($visiting[$ref]))throw new \RuntimeException('Cyclic graph parents.');$visiting[$ref]=true;if(isset($by[$ref]['parent_ref']))$walk($by[$ref]['parent_ref']);unset($visiting[$ref]);$visited[$ref]=true;};foreach(array_keys($by)as $ref)$walk($ref);
    }
    public static function resolve(string $kind,mixed $ref,array $maps): int|string
    {
        if(!is_string($ref)||!array_key_exists($ref,$maps[$kind]??[]))throw new \RuntimeException('Unmapped logical graph reference.');return $maps[$kind][$ref];
    }
    public static function create(array $nodes,array $policy,array $maps,array $posts,array &$owned): array
    {
        self::validate($nodes,$policy);$remaining=$nodes;
        for($pass=0;$remaining&&$pass<42;$pass++){$progress=false;foreach($remaining as $i=>$n){$kind=$n['kind'];$bucket=match($kind){'term'=>'terms','menu'=>'menus','menu_item'=>'menu_items','widget'=>'widgets',default=>throw new \RuntimeException('Unknown graph kind.')};$id=null;$post=0;
            if(isset($maps[$bucket][$n['ref']]))throw new \RuntimeException('Graph identity already exists; use scoped edits.');
            if(isset($n['parent_ref'])&&!isset($maps[$bucket][$n['parent_ref']]))continue;
            if($kind==='menu_item'&&!isset($maps['menus'][$n['menu_ref']]))continue;
            switch($kind){
                case 'term':$args=['slug'=>$n['slug'],'parent'=>isset($n['parent_ref'])?(int)self::resolve('terms',$n['parent_ref'],$maps):0];if($args['parent']&&get_term($args['parent'])->taxonomy!==$n['taxonomy'])throw new \RuntimeException('Foreign taxonomy parent.');$made=wp_insert_term($n['name'],$n['taxonomy'],$args);if(is_wp_error($made))throw new \RuntimeException('Native term creation refused.');$id=(int)$made['term_id'];$term=get_term($id);if((int)$term->parent!==$args['parent']||$term->slug!==$n['slug']||$term->name!==$n['name'])throw new \RuntimeException('Term normalizer changed reviewed identity.');break;
                case 'menu':$id=wp_create_nav_menu($n['name']);if(is_wp_error($id))throw new \RuntimeException('Native menu creation refused.');$id=(int)$id;if(wp_get_nav_menu_object($id)->name!==$n['name'])throw new \RuntimeException('Menu identity changed during native creation.');break;
                case 'menu_item':$menu=(int)self::resolve('menus',$n['menu_ref'],$maps);$parent=isset($n['parent_ref'])?(int)self::resolve('menu_items',$n['parent_ref'],$maps):0;
                    if($parent&&!has_term($menu,'nav_menu',$parent))throw new \RuntimeException('Cross-menu parent.');
                    $args=['menu-item-title'=>$n['title'],'menu-item-parent-id'=>$parent,'menu-item-position'=>$n['order']??0,'menu-item-status'=>'publish'];
                    if(isset($n['post_ref'])){if(!isset($posts[$n['post_ref']]))throw new \RuntimeException('Unknown post link target.');$post=(int)$posts[$n['post_ref']];$args+=['menu-item-type'=>'post_type','menu-item-object'=>get_post_type($post),'menu-item-object-id'=>$post];}else $args+=['menu-item-type'=>'custom','menu-item-url'=>$n['url']];
                    $id=wp_update_nav_menu_item($menu,0,wp_slash($args));if(is_wp_error($id)||!$id)throw new \RuntimeException('Native menu item creation refused.');$id=(int)$id;$item=wp_setup_nav_menu_item(get_post($id));if($item->title!==$n['title']||(int)$item->menu_item_parent!==$parent||!has_term($menu,'nav_menu',$id)||isset($n['url'])&&$item->url!==$n['url']||isset($n['post_ref'])&&(int)$item->object_id!==$post)throw new \RuntimeException('Native menu item differs from reviewed graph.');break;
                case 'widget':$widget=self::widget($n['id_base']);$schema=get_registered_settings()[$widget->option_name]['show_in_rest']['schema']['additionalProperties']??null;if(!is_array($schema))throw new \RuntimeException('Widget needs a registered native settings schema.');ConfigurationValue::validate($n['settings'],$schema);
                    $settings=$widget->get_settings();$number=max(array_merge([1],array_map('intval',array_filter(array_keys($settings),'is_numeric'))))+1;$widget->_set($number);$next=$widget->update($n['settings'],[]);if(!is_array($next)||$next!==$n['settings'])throw new \RuntimeException('Widget sanitizer/defaults differ; supply the complete reviewed settings.');$settings[$number]=$next;$widget->save_settings($settings);$widget->_register_one($number);$id=$widget->id;break;
            }
            if(!is_int($id)&&!is_string($id))throw new \RuntimeException('Native graph creation returned no identity.');$maps[$bucket][$n['ref']]=$id;$owned[$bucket][$n['ref']]=$id;unset($remaining[$i]);$progress=true;
        }if(!$progress&&$remaining)throw new \RuntimeException('Missing or cyclic graph dependency.');}
        if($remaining)throw new \RuntimeException('Graph dependency bound exceeded.');return $maps;
    }
    private static function widget(string $base): \WP_Widget
    {
        global $wp_widget_factory;foreach($wp_widget_factory->widgets as $widget)if($widget instanceof \WP_Widget&&$widget->id_base===$base)return clone $widget;throw new \RuntimeException('Unknown registered widget type.');
    }
    public static function registerWidgets(array $maps): void
    {
        foreach($maps['widgets']??[]as $id){if(!is_string($id)||!preg_match('/^(.+)-([0-9]+)$/D',$id,$m))throw new \RuntimeException('Invalid widget mapping.');$w=self::widget($m[1]);$w->_set((int)$m[2]);$w->_register_one((int)$m[2]);}
    }
    public static function policy(array $base,array $maps,int $post): array
    {
        if($post&&!in_array($post,$base['posts'],true))$base['posts'][]=$post;
        foreach($base['graph_resources']??[]as $resource=>$binding){$ref=$binding['ref'];if($binding['kind']==='menu_item')$base['resources'][$resource]['option_id']=(int)self::resolve('menu_items',$ref,$maps);elseif($binding['kind']==='widget'){$id=(string)self::resolve('widgets',$ref,$maps);preg_match('/^(.+)-([0-9]+)$/D',$id,$m);$base['resources'][$resource]['widget_id']=$id;$base['resources'][$resource]['option_id']='widget_'.$m[1];}else throw new \RuntimeException('Unsupported graph binding.');}
        self::registerWidgets($maps);return $base;
    }
    public static function operation(array $op,array $p,array $maps,int $post): array
    {
        $cfg=new ProjectConfiguration($p,$post);// Resolve a copy; never rewrite the reviewed bytes.
        $changes=$op['changes']??[];
        foreach($changes as &$c){if(($c['op']??'')!=='set')continue;$d=$cfg->definition($c['resource']);$kind=$d['resource']['kind'];$v=$c['value'];
            if($kind==='taxonomy'){$ids=[];foreach($v as $ref){if(!is_array($ref)||array_keys($ref)!==['term_ref'])throw new \RuntimeException('Taxonomy promotion requires logical references.');$id=(int)self::resolve('terms',$ref['term_ref'],$maps);if(get_term($id)->taxonomy!==$d['resource']['key'])throw new \RuntimeException('Foreign taxonomy reference.');$ids[]=$id;}$c['value']=$ids;}
            elseif($kind==='menu_location'){if($v===0)continue;if(!is_array($v)||array_keys($v)!==['menu_ref'])throw new \RuntimeException('Menu assignment requires logical reference.');$c['value']=(int)self::resolve('menus',$v['menu_ref'],$maps);}
            elseif($kind==='menu_item'&&$d['resource']['key']==='menu_item_parent'){if($v===0)continue;if(!is_array($v)||array_keys($v)!==['menu_item_ref'])throw new \RuntimeException('Menu parent requires logical reference.');$c['value']=(int)self::resolve('menu_items',$v['menu_item_ref'],$maps);}
            elseif($kind==='sidebar'){$ids=[];foreach($v as $ref){if(!is_array($ref)||array_keys($ref)!==['widget_ref'])throw new \RuntimeException('Sidebar promotion requires logical widget references.');$ids[]=(string)self::resolve('widgets',$ref['widget_ref'],$maps);}$c['value']=$ids;}
        }unset($c);return array_intersect_key(array_replace($op,['changes'=>$changes]),array_flip(['changes','content','links']));
    }
    public static function validateMenus(array $maps): void
    {
        foreach(array_unique(array_values($maps['menus']??[]))as $menu){$items=wp_get_nav_menu_items((int)$menu,['post_status'=>'any'])?:[];$by=[];foreach($items as $item)$by[$item->ID]=(int)$item->menu_item_parent;
            foreach($by as $id=>$parent){$seen=[$id=>true];while($parent){if(isset($seen[$parent])||!isset($by[$parent]))throw new \RuntimeException('Cyclic or foreign menu parent after native save.');$seen[$parent]=true;$parent=$by[$parent];}}
        }
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Native count callback verified under a savepoint, without retaining its writes.
    public static function counts(array $taxonomies): void
    {
        global $wpdb;foreach(array_unique($taxonomies)as $name){$tax=get_taxonomy($name);if(!$tax||!in_array($tax->update_count_callback,['','_update_post_term_count','_update_generic_term_count'],true))throw new \RuntimeException('Custom term-count callback requires a declared verifier.');$ids=$wpdb->get_col($wpdb->prepare('SELECT term_taxonomy_id FROM %i WHERE taxonomy=%s ORDER BY term_taxonomy_id',$wpdb->term_taxonomy,$name));$before=$wpdb->get_results($wpdb->prepare('SELECT term_taxonomy_id,count FROM %i WHERE taxonomy=%s ORDER BY term_taxonomy_id',$wpdb->term_taxonomy,$name),ARRAY_A);$wpdb->query('SAVEPOINT taipb_counts');try{wp_update_term_count_now($ids,$name);$after=$wpdb->get_results($wpdb->prepare('SELECT term_taxonomy_id,count FROM %i WHERE taxonomy=%s ORDER BY term_taxonomy_id',$wpdb->term_taxonomy,$name),ARRAY_A);if($before!==$after)throw new \RuntimeException('Native taxonomy counts are inconsistent.');}finally{$wpdb->query('ROLLBACK TO SAVEPOINT taipb_counts');$wpdb->query('RELEASE SAVEPOINT taipb_counts');wp_cache_flush();}}
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    public static function snapshot(array $owned): array
    {
        $out=[];foreach($owned as $kind=>$nodes)foreach($nodes as $ref=>$id){$value=match($kind){'terms','menus'=>get_term((int)$id,'',ARRAY_A),'menu_items'=>['post'=>get_post((int)$id,ARRAY_A),'meta'=>get_post_meta((int)$id),'menus'=>wp_get_object_terms((int)$id,'nav_menu',['fields'=>'ids'])],'widgets'=>self::widgetState((string)$id),default=>throw new \RuntimeException('Unknown graph snapshot kind.')};if(!$value||is_wp_error($value))throw new \RuntimeException('Owned graph object disappeared.');$out[$kind][$ref]=$value;}return $out;
    }
    private static function widgetState(string $id): array {preg_match('/^(.+)-([0-9]+)$/D',$id,$m);$all=get_option('widget_'.$m[1],[]);$locations=[];foreach(wp_get_sidebars_widgets()as $key=>$widgets)if(is_array($widgets)&&in_array($id,$widgets,true))$locations[]=$key;return ['settings'=>$all[(int)$m[2]]??null,'locations'=>$locations];}
    public static function remove(array $owned): void
    {
        foreach(array_reverse($owned['menu_items']??[])as $id)if(!wp_delete_post((int)$id,true))throw new \RuntimeException('Cannot remove owned menu item.');
        foreach($owned['widgets']??[]as $id){preg_match('/^(.+)-([0-9]+)$/D',$id,$m);$w=self::widget($m[1]);$all=$w->get_settings();unset($all[(int)$m[2]]);$w->save_settings($all);wp_unregister_sidebar_widget($id);}
        foreach($owned['menus']??[]as $id)if(is_wp_error(wp_delete_nav_menu((int)$id)))throw new \RuntimeException('Cannot remove owned menu.');
        foreach(array_reverse($owned['terms']??[])as $id){$term=get_term((int)$id);if(!$term||is_wp_error(wp_delete_term((int)$id,$term->taxonomy)))throw new \RuntimeException('Cannot remove owned term.');}
    }
}
