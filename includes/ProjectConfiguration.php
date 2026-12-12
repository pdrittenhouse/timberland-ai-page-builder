<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Allowlisted configuration resources, read/written through their native WordPress/ACF APIs. */
final class ProjectConfiguration
{
    private array $definitions=[];
    private static ?string $auditKey=null;
    private ?\WP_Customize_Manager $customizer=null;
    public function __construct(private array $policy,private int $post) {}

    public function definition(string $id): array
    {
        if(isset($this->definitions[$id]))return $this->definitions[$id];
        $resource=$this->policy['resources'][$id]??null;
        if(!is_array($resource)||array_diff(array_keys($resource),['kind','key','group','options_page','option_id','widget_id','scope']))throw new \RuntimeException('Configuration resource is not explicitly allowlisted.');
        $kind=$resource['kind']??'';$key=$resource['key']??'';$schema=[];$native=null;
        if(!in_array($resource['scope']??'', ['site','post'],true))throw new \RuntimeException('Explicit resource scope is required.');
        if($resource['scope']==='post'&&(!$this->post||!current_user_can('edit_post',$this->post)))throw new \RuntimeException('Configuration post is unavailable.');
        if($resource['scope']==='site'&&!current_user_can('edit_theme_options'))throw new \RuntimeException('Cannot change site configuration.');
        switch($kind){
            case 'theme_mod':
                if(str_contains($key,'['))throw new \RuntimeException('Compound Customizer settings need a dedicated adapter.');
                $manager=$this->customizer();$setting=$manager->get_setting($key);$control=$manager->get_control($key);
                if(!$setting||!$control||$setting->type!=='theme_mod'||!$setting->check_capabilities())throw new \RuntimeException('Unknown or inaccessible Customizer setting.');
                $schema=match($control->type){'checkbox'=>['type'=>'boolean'],'number','range'=>['anyOf'=>[['type'=>'number'],['type'=>'string','enum'=>['']]]],'select','radio'=>['type'=>'string','enum'=>array_map('strval',array_keys($control->choices))],'text','textarea','color','url','email'=>['type'=>'string'],default=>throw new \RuntimeException('Unsupported Customizer control schema.')};$native=$setting;break;
            case 'post_meta':
                if(str_starts_with($key,'_taipb')||!current_user_can('edit_post_meta',$this->post,$key))throw new \RuntimeException('Reserved or inaccessible metadata.');
                $meta=get_registered_meta_keys('post',get_post_type($this->post)) + get_registered_meta_keys('post','');$native=$meta[$key]??null;
                if(!$native||!$native['single']||empty($native['show_in_rest'])||!in_array($native['type'],['boolean','integer','number','string','array','object'],true))throw new \RuntimeException('Metadata requires an actual single registered REST schema.');
                $schema=is_array($native['show_in_rest'])?($native['show_in_rest']['schema']??[]):[];$schema+=['type'=>$native['type']];break;
            case 'acf_option':case 'acf_post':
                $group=acf_get_field_group($resource['group']??'');
                $screen=$kind==='acf_post'?['post_id'=>$this->post,'post_type'=>get_post_type($this->post)]:['options_page'=>$resource['options_page']??''];
                if(!$group||!acf_get_field_group_visibility($group,$screen))throw new \RuntimeException('ACF group is not active at this actual target.');
                if($kind==='acf_option'){
                    $page=acf_get_options_page($resource['options_page']??'');
                    if(!$page||!current_user_can($page['capability'])||($page['post_id']??'options')!==($resource['option_id']??'options'))throw new \RuntimeException('Unknown or inaccessible ACF options page/storage.');
                }
                foreach(acf_get_fields($group)as $field)if($field['key']===$key)$native=$field;
                if(!$native)throw new \RuntimeException('Use the actual resolved top-level ACF field key, not a guessed clone path.');
                $schema=ConfigurationValue::acfSchema($native);break;
            case 'template':
                $schema=['type'=>'string','enum'=>array_merge(['default'],array_keys(wp_get_theme()->get_page_templates(get_post($this->post))))];break;
            case 'taxonomy':
                $native=get_taxonomy($key);
                if(!$native||!is_object_in_taxonomy(get_post_type($this->post),$key)||!current_user_can($native->cap->assign_terms))throw new \RuntimeException('Taxonomy is unavailable or cannot be assigned.');
                $schema=['type'=>'array','items'=>['type'=>'integer','minimum'=>1],'uniqueItems'=>true];break;
            case 'thumbnail':$schema=['type'=>'integer','minimum'=>1];break;
            case 'menu_location':
                if(!array_key_exists($key,get_registered_nav_menus()))throw new \RuntimeException('Unknown registered menu location.');
                $schema=['type'=>'integer','minimum'=>0];break;
            case 'menu_item':
                $item=wp_setup_nav_menu_item(get_post((int)($resource['option_id']??0)));
                if(!$item||$item->post_type!=='nav_menu_item'||!current_user_can('edit_post',$item->ID)||!in_array($key,['title','url','attr_title','description','target','classes','xfn','menu_order','menu_item_parent'],true))throw new \RuntimeException('Unknown or inaccessible menu item field.');
                $schema=in_array($key,['menu_order','menu_item_parent'],true)?['type'=>'integer','minimum'=>0]:($key==='classes'?['type'=>'array','items'=>['type'=>'string']]:['type'=>'string']);$native=$item;break;
            case 'sidebar':
                global $wp_registered_sidebars;
                if($key!=='wp_inactive_widgets'&&!isset($wp_registered_sidebars[$key]))throw new \RuntimeException('Unknown registered sidebar.');
                $schema=['type'=>'array','items'=>['type'=>'string'],'uniqueItems'=>true];break;
            case 'widget':
                global $wp_registered_widgets;
                $widget=$wp_registered_widgets[$resource['widget_id']??'']??null;$object=$widget['callback'][0]??null;$number=$widget['params'][0]['number']??null;
                if(!$object instanceof \WP_Widget||!is_int($number)||$object->option_name!==($resource['option_id']??''))throw new \RuntimeException('Widget instance is not actually registered.');
                $registered=get_registered_settings()[$object->option_name]??[];
                $schema=$registered['show_in_rest']['schema']['additionalProperties']['properties'][$key]??[];
                if(!$schema)throw new \RuntimeException('Widget field needs a provider-registered typed settings schema.');
                $native=['number'=>$number,'option'=>$object->option_name,'widget'=>$object];break;
            default:throw new \RuntimeException('Unsupported configuration resource adapter.');
        }
        $expectedScope=in_array($kind,['post_meta','acf_post','template','taxonomy','thumbnail'],true)?'post':'site';
        if($resource['scope']!==$expectedScope)throw new \RuntimeException('Configuration scope does not match its native adapter.');
        return $this->definitions[$id]=['resource'=>$resource,'schema'=>$schema,'native'=>$native];
    }

    private function customizer(): \WP_Customize_Manager
    {
        if(!$this->customizer){
            require_once ABSPATH.constant('WPINC').'/class-wp-customize-manager.php';
            $this->customizer=new \WP_Customize_Manager(['settings_previewed'=>false]);
            $this->customizer->register_controls();do_action('customize_register',$this->customizer);
        }
        return $this->customizer;
    }

    public function read(string $id): array
    {
        $d=$this->definition($id);$r=$d['resource'];$key=$r['key'];$kind=$r['kind'];$native=$d['native'];$present=false;$value=null;
        switch($kind){
            case 'theme_mod':$all=get_theme_mods();$present=is_array($all)&&array_key_exists($key,$all);$value=$present?$all[$key]:null;break;
            case 'post_meta':case 'template':case 'thumbnail':
                $name=match($kind){'template'=>'_wp_page_template','thumbnail'=>'_thumbnail_id',default=>$key};$present=metadata_exists('post',$this->post,$name);$value=$present?get_post_meta($this->post,$name,true):null;
                if($present&&$kind==='post_meta')$value=self::typed($value,$d['schema']);
                if($present&&$kind==='thumbnail')$value=(int)$value;break;
            case 'acf_option':case 'acf_post':
                $target=$kind==='acf_post'?$this->post:($r['option_id']??'options');$raw=acf_get_metadata($target,$native['name']);$present=$raw!==null;$value=$present?get_field($key,$target,false):null;
                if($present)$value=self::typed($value,$d['schema']);break;
            case 'taxonomy':$value=wp_get_object_terms($this->post,$key,['fields'=>'ids']);if(is_wp_error($value))throw new \RuntimeException('Taxonomy read failed.');sort($value);$present=$value!==[];break;
            case 'menu_location':$all=get_nav_menu_locations();$present=array_key_exists($key,$all);$value=$present?(int)$all[$key]:null;break;
            case 'menu_item':$present=true;$value=$native->$key;if(in_array($key,['menu_order','menu_item_parent'],true))$value=(int)$value;break;
            case 'sidebar':$all=wp_get_sidebars_widgets();$present=array_key_exists($key,$all);$value=$all[$key]??[];break;
            case 'widget':$all=get_option($native['option'],[]);$present=isset($all[$native['number']])&&array_key_exists($key,$all[$native['number']]);$value=$present?$all[$native['number']][$key]:null;break;
        }
        $default=match($kind){'theme_mod'=>$native->default,'post_meta'=>$native['default']??null,'acf_post','acf_option'=>$native['default_value']??null,'template'=>'default',default=>null};
        return ['present'=>$present,'value'=>$value,'declared_default'=>$default,'render_precedence'=>'Consumer-specific; stored false/zero/empty never imply inheritance.','schema'=>$d['schema'],'kind'=>$kind,'scope'=>$r['scope'],'native_reference'=>in_array($kind,['acf_option','acf_post'],true)?acf_get_metadata($kind==='acf_post'?$this->post:($r['option_id']??'options'),$native['name'],true):null,'source'=>$kind==='theme_mod'?'registered Customizer control':($kind==='acf_option'||$kind==='acf_post'?'registered resolved ACF field':'registered native WordPress resource')];
    }

    private static function typed(mixed $v,array $schema): mixed
    {
        $type=$schema['type']??($schema['anyOf'][0]['type']??'');
        if($type==='array'&&($schema['items']['type']??'')==='integer'&&is_array($v))return array_map(static fn($id)=>is_numeric($id)?(int)$id:$id,$v);
        return match($type){'boolean'=>(bool)$v,'integer'=>is_numeric($v)?(int)$v:$v,'number'=>$v===''?'':(is_numeric($v)?0+$v:$v),default=>$v};
    }

    public function value(string $id,mixed $value): mixed
    {
        $d=$this->definition($id);$kind=$d['resource']['kind'];$native=$d['native'];
        $attachment=$kind==='thumbnail'||(in_array($kind,['acf_post','acf_option'],true)&&in_array($native['type'],['image','file','gallery'],true));
        if($attachment){
            $resolve=function(mixed $ref):int{
                if(!is_array($ref)||array_keys($ref)!==['media_ref']||!is_string($ref['media_ref'])||!isset($this->policy['media'][$ref['media_ref']]))throw new \RuntimeException('Media writes require a provisioner-mapped logical reference.');
                $id=$this->policy['media'][$ref['media_ref']];if(!is_int($id)||get_post_type($id)!=='attachment'||!current_user_can('edit_post',$id))throw new \RuntimeException('Mapped media is unavailable.');return $id;
            };
            $value=($native['type']??'')==='gallery'?array_map($resolve,$value):$resolve($value);
        }
        ConfigurationValue::validate($value,$d['schema']);
        if($kind==='theme_mod'){
            $valid=$native->validate($value);if(is_wp_error($valid))throw new \RuntimeException('Customizer validation failed.');$clean=$native->sanitize($value);if(is_wp_error($clean)||$clean===null||$clean!==$value)throw new \RuntimeException('Customizer sanitizer would change the submitted typed value.');
        }
        if($kind==='post_meta'){
            $clean=sanitize_meta($d['resource']['key'],$value,'post',get_post_type($this->post));if($clean!==$value)throw new \RuntimeException('Metadata sanitizer would change the submitted typed value.');
        }
        if($kind==='taxonomy')foreach($value as $term)if(!term_exists($term,$d['resource']['key']))throw new \RuntimeException('Unknown taxonomy term; terms are never guessed or implicitly created.');
        if($kind==='menu_location'&&$value!==0&&!is_nav_menu($value))throw new \RuntimeException('Unknown menu.');
        if($kind==='menu_item'&&$d['resource']['key']==='url'&&esc_url_raw($value)!==$value)throw new \RuntimeException('Invalid menu URL.');
        return $value;
    }


    /** Equivalent ACF keys may intentionally address one native name; preserve that shared cell. */
    public function coalesceAliases(array &$states,array $changed): void
    {
        foreach(array_keys($changed)as $id){$definition=$this->definition($id);$resource=$definition['resource'];if(!in_array($resource['kind'],['acf_post','acf_option'],true))continue;
            $states[$id]['native_reference']=$states[$id]['present']?$definition['native']['key']:null;
            foreach(array_keys($states)as $other){if($other===$id)continue;$alias=$this->definition($other);$same=$alias['resource']['kind']===$resource['kind']&&($alias['resource']['option_id']??'options')===($resource['option_id']??'options')&&($alias['native']['name']??null)===$definition['native']['name'];if(!$same)continue;
                if(isset($changed[$other]))throw new \RuntimeException('Same-name ACF aliases address one native cell; submit one explicit change.');
                if($alias['schema']!==$definition['schema'])throw new \RuntimeException('Same-name ACF fields with incompatible schemas need a dedicated storage adapter.');
                foreach(['present','value','native_reference']as $key)$states[$other][$key]=$states[$id][$key];
            }
        }
    }

    /** $values includes only explicitly captured fields and the proposed changes. */
    public function conditions(array $states,array $changed): void
    {
        $fields=[];$fieldTypes=[];
        foreach($states as $id=>$state){$d=$this->definition($id);if(in_array($d['resource']['kind'],['acf_option','acf_post'],true)){$fields[$d['native']['key']]=$state['present']?$state['value']:($d['native']['default_value']??null);$fieldTypes[$d['native']['key']]=$d['native']['type'];}}
        $touched=[];
        foreach(array_keys($changed)as $id){$d=$this->definition($id);if(in_array($d['resource']['kind'],['acf_option','acf_post'],true))$touched[$d['native']['key']]=true;}
        foreach(array_keys($states)as $id){$d=$this->definition($id);if(!in_array($d['resource']['kind'],['acf_option','acf_post'],true))continue;
            foreach(acf_get_fields($d['resource']['group'])as $field){
                $deps=[];foreach($field['conditional_logic']?:[]as $and)foreach($and as $rule)$deps[]=$rule['field'];
                if(!empty($field['required'])&&array_intersect($deps,array_keys($touched))&&ConfigurationValue::visible($field['conditional_logic'],$fields,$fieldTypes)&&!array_key_exists($field['key'],$fields))throw new \RuntimeException('Newly active conditional fields require explicit allowlisted context.');
            }
        }
        foreach($states as $id=>$state){
            $d=$this->definition($id);if(!in_array($d['resource']['kind'],['acf_option','acf_post'],true))continue;$field=$d['native'];$visible=ConfigurationValue::visible($field['conditional_logic']?:[],$fields,$fieldTypes);$dependencies=[];foreach($field['conditional_logic']?:[]as $and)foreach($and as $rule)$dependencies[]=$rule['field'];$affected=isset($changed[$id])||array_intersect($dependencies,array_keys($touched));
            if(isset($changed[$id])&&$state['present']&&!$visible)throw new \RuntimeException('Cannot set an inactive conditional field.');
            $effective=$state['present']?$state['value']:($field['default_value']??null);
            if($affected&&$visible&&!empty($field['required'])&&($effective===null||$effective===''||$effective===[]))throw new \RuntimeException('An active required configuration field is missing.');
            if($visible&&$affected){acf_reset_validation_errors();acf_validate_value($field['type']==='true_false'?($effective?1:0):$effective,$field,$field['key']);if(acf_get_validation_errors())throw new \RuntimeException('Native ACF validation failed for '.esc_html($id).'.');}
        }
    }

    /** HMAC protected post fields/metadata/terms without copying private values into records or prompts. */
    public function protected_state(array $changed,bool $content): string
    {
        if(!$this->post)return '';
        $ignore=[];$taxonomies=[];
        foreach($changed as $id){$d=$this->definition($id);$r=$d['resource'];if($r['scope']!=='post')continue;
            switch($r['kind']){
                case 'post_meta':$ignore[]=$r['key'];break;
                case 'template':$ignore[]='_wp_page_template';break;
                case 'thumbnail':$ignore[]='_thumbnail_id';break;
                case 'acf_post':$ignore[]=$d['native']['name'];$ignore[]='_'.$d['native']['name'];break;
                case 'taxonomy':$taxonomies[]=$r['key'];break;
            }
        }
        $post=get_post($this->post,ARRAY_A);$meta=get_post_meta($this->post);
        foreach(array_merge($content?['post_modified','post_modified_gmt']:[],['ancestors','page_template','post_category','tags_input','filter'])as $key)unset($post[$key]);
        if($content){unset($post['post_content'],$post['post_status']);}
        foreach(array_keys($meta)as $key)if(($content&&str_starts_with((string)$key,'_taipb_'))||($content&&in_array($key,['_edit_last','_edit_lock'],true))||in_array($key,$ignore,true))unset($meta[$key]);
        $terms=[];
        foreach(get_object_taxonomies(get_post_type($this->post))as $taxonomy)if(!in_array($taxonomy,$taxonomies,true)){$ids=wp_get_object_terms($this->post,$taxonomy,['fields'=>'ids']);if(is_wp_error($ids))throw new \RuntimeException('Cannot audit untouched taxonomy relationships.');sort($ids);$terms[$taxonomy]=$ids;}
        ksort($post);ksort($meta);ksort($terms);return hash_hmac('sha256',serialize([$post,$meta,$terms]),self::$auditKey??=random_bytes(32));
    }

    /** Recovery calls use captured native values, never another environment's attachment IDs. */
    public function write(string $id,array $state): void
    {
        $d=$this->definition($id);$r=$d['resource'];$key=$r['key'];$kind=$r['kind'];$n=$d['native'];$v=$state['value'];$set=$state['present'];
        switch($kind){
            case 'theme_mod':if($set)set_theme_mod($key,$v);else remove_theme_mod($key);break;
            case 'thumbnail':if($set)set_post_thumbnail($this->post,$v);else delete_post_thumbnail($this->post);break;
            case 'post_meta':case 'template':
                $name=match($kind){'template'=>'_wp_page_template',default=>$key};if($set)update_post_meta($this->post,$name,wp_slash($v));else delete_post_meta($this->post,$name);break;
            case 'acf_option':case 'acf_post':$target=$kind==='acf_post'?$this->post:($r['option_id']??'options');if($set)update_field($key,$n['type']==='true_false'?($v?1:0):wp_slash($v),$target);else delete_field($key,$target);if(array_key_exists('native_reference',$state)){if($state['native_reference']===null)acf_delete_metadata($target,$n['name'],true);else acf_update_metadata($target,$n['name'],$state['native_reference'],true);}acf_flush_value_cache($target,$n['name']);break;
            case 'taxonomy':$result=wp_set_object_terms($this->post,$set?$v:[],$key,false);if(is_wp_error($result))throw new \RuntimeException('Taxonomy update failed.');break;
            case 'menu_location':$all=get_nav_menu_locations();if($set)$all[$key]=$v;else unset($all[$key]);set_theme_mod('nav_menu_locations',$all);break;
            case 'menu_item':
                if(!$set)throw new \RuntimeException('Menu-item fields cannot be unset; set an explicit empty value.');
                $item=wp_setup_nav_menu_item(get_post((int)$r['option_id']));$terms=wp_get_object_terms($item->ID,'nav_menu',['fields'=>'ids']);if(is_wp_error($terms)||count($terms)!==1)throw new \RuntimeException('Menu item must belong to one actual menu.');
                $args=['menu-item-db-id'=>$item->ID,'menu-item-post-date'=>$item->post_date,'menu-item-post-date-gmt'=>$item->post_date_gmt,'menu-item-object-id'=>$item->object_id,'menu-item-object'=>$item->object,'menu-item-type'=>$item->type,'menu-item-title'=>$item->title,'menu-item-url'=>$item->url,'menu-item-description'=>$item->description,'menu-item-attr-title'=>$item->attr_title,'menu-item-target'=>$item->target,'menu-item-classes'=>implode(' ',$item->classes),'menu-item-xfn'=>$item->xfn,'menu-item-position'=>$item->menu_order,'menu-item-parent-id'=>$item->menu_item_parent,'menu-item-status'=>$item->post_status];
                $mapped=match($key){'menu_order'=>'position','menu_item_parent'=>'parent-id',default=>str_replace('_','-',$key)};$args['menu-item-'.$mapped]=$key==='classes'&&is_array($v)?implode(' ',$v):$v;
                if(is_wp_error(wp_update_nav_menu_item((int)$terms[0],$item->ID,array_map(static fn($value)=>is_string($value)?wp_slash($value):$value,$args))))throw new \RuntimeException('Menu item update failed.');
                // Core interprets zero position as append. Restore only that reviewed native column.
                $wantedOrder=$key==='menu_order'?(int)$v:(int)$item->menu_order;
                if((int)get_post($item->ID)->menu_order!==$wantedOrder){$fixed=wp_update_post(wp_slash(['ID'=>$item->ID,'menu_order'=>$wantedOrder,'post_date'=>$item->post_date,'post_date_gmt'=>$item->post_date_gmt,'edit_date'=>true]),true);if(is_wp_error($fixed)||!$fixed)throw new \RuntimeException('Cannot preserve native menu position.');}break;
            case 'sidebar':$all=wp_get_sidebars_widgets();if($set)$all[$key]=$v;else unset($all[$key]);wp_set_sidebars_widgets($all);break;
            case 'widget':$all=get_option($n['option'],[]);$old=$all[$n['number']];$next=$old;if($set)$next[$key]=$v;else unset($next[$key]);$n['widget']->_set($n['number']);$normalized=$n['widget']->update($next,$old);$normalized=apply_filters('widget_update_callback',$normalized,$next,$old,$n['widget']);if(!is_array($normalized)||$normalized!==$next)throw new \RuntimeException('Widget normalizer would change unapproved fields; submit an explicitly reviewed instance contract.');$all[$n['number']]=$normalized;update_option($n['option'],$all);if(ScopedContent::hash(get_option($n['option']))!==ScopedContent::hash($all))throw new \RuntimeException('Widget save changed an unapproved instance.');break;
        }
        unset($this->definitions[$id]);
        $actual=$this->read($id);if($actual['present']!==$set||($set&&$actual['value']!==$v))throw new \RuntimeException('Native configuration write did not preserve intended state for '.esc_html($id).'.');
    }
}
