<?php
// Only installed in a runner-created scratch WordPress tree.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong editing fixture DB');
add_action('customize_register',static function($c){$c->add_setting('phase5_toggle',['type'=>'theme_mod','default'=>false,'sanitize_callback'=>static fn($v)=>$v]);$c->add_control('phase5_toggle',['type'=>'checkbox','section'=>'title_tagline']);});
add_action('init',static function(){
 register_post_meta('page','phase5_text',['type'=>'string','single'=>true,'show_in_rest'=>true,'sanitize_callback'=>static fn($v)=>$v,'auth_callback'=>static fn()=>current_user_can('manage_options')]);
 register_post_meta('page','phase5_bool',['type'=>'boolean','single'=>true,'show_in_rest'=>true,'auth_callback'=>static fn()=>current_user_can('manage_options')]);
 register_post_meta('page','phase5_zero',['type'=>'integer','single'=>true,'show_in_rest'=>true,'auth_callback'=>static fn()=>current_user_can('manage_options')]);
 register_taxonomy_for_object_type('category','page');register_nav_menu('phase5-menu','Phase 5 fixture');register_sidebar(['id'=>'phase5-sidebar','name'=>'Fixture sidebar','before_widget'=>'<section>','after_widget'=>'</section>','before_title'=>'<h2>','after_title'=>'</h2>']);
 register_setting('phase5','widget_text',['type'=>'object','show_in_rest'=>['schema'=>['type'=>'object','additionalProperties'=>['type'=>'object','properties'=>['title'=>['type'=>'string'],'text'=>['type'=>'string'],'visual'=>['type'=>'boolean'],'filter'=>['type'=>'boolean']]]]]]);
});
add_action('acf/init',static function(){
 acf_add_options_page(['page_title'=>'Phase 5 fixture','menu_slug'=>'phase5-options','post_id'=>'phase5_settings','capability'=>'manage_options']);
 acf_add_local_field_group(['key'=>'group_phase5_post','title'=>'Phase 5 typed page controls','active'=>true,'location'=>[[['param'=>'post_type','operator'=>'==','value'=>'page']]],'fields'=>[
 ['key'=>'field_phase5_mode','name'=>'phase5_mode','label'=>'Mode','type'=>'select','choices'=>['plain'=>'Plain','custom'=>'Custom'],'default_value'=>'plain'],
 ['key'=>'field_phase5_detail','name'=>'phase5_detail','label'=>'Detail','type'=>'text','required'=>true,'conditional_logic'=>[[['field'=>'field_phase5_mode','operator'=>'==','value'=>'custom']]]],
 ['key'=>'field_phase5_consent','name'=>'phase5_consent','label'=>'Consent fixture','type'=>'true_false','required'=>true,'default_value'=>0],
 ['key'=>'field_phase5_shared_a','name'=>'phase5_shared','label'=>'Shared equivalent A','type'=>'text'],
 ['key'=>'field_phase5_shared_b','name'=>'phase5_shared','label'=>'Shared equivalent B','type'=>'text'],
 ['key'=>'field_phase5_number','name'=>'phase5_number','label'=>'Number','type'=>'number','min'=>0,'max'=>12],
 ]]);
 acf_add_local_field_group(['key'=>'group_phase5_options','title'=>'Phase 5 typed options','active'=>true,'location'=>[[['param'=>'options_page','operator'=>'==','value'=>'phase5-options']]],'fields'=>[['key'=>'field_phase5_site','name'=>'phase5_site','label'=>'Fixture site switch','type'=>'true_false','default_value'=>0]]]);
});
add_filter('taipb/project/edit-policy',static function(){
 $f=get_option('phase5_fixture');if(!$f)return null;
 $post=static fn($kind,$key,$extra=[])=>['kind'=>$kind,'key'=>$key,'scope'=>'post']+$extra;
 $site=static fn($kind,$key,$extra=[])=>['kind'=>$kind,'key'=>$key,'scope'=>'site']+$extra;
 return ['review_sources'=>['notice-source'=>['owner'=>'child','path'=>'src/design-system/patterns/02-molecules/design-notice/_design-notice.tpl.twig']],'id'=>'phase5-fixture-v1','core_blocks'=>['core/paragraph','core/group'],'posts'=>[$f['draft'],$f['published']],'create_types'=>['page'],'allow_site'=>true,'allow_replace_page'=>false,'content_ops'=>['identify','update','replace','append','append-page','insert-before','insert-after','replace-page'],'media'=>['hero'=>$f['attachment']],'artifacts'=>['design-fixture'=>['id'=>'synthetic-design-node','role'=>'design','sha256'=>hash_file('sha256',TAIPB_PLUGIN_DIR.'tests/Fixture/phase4/design-node.json')]],
 'resources'=>[
 'theme-bool'=>$site('theme_mod','phase5_toggle'),'theme-padding'=>$site('theme_mod','header_padding_top'),
 'text'=>$post('post_meta','phase5_text'),'bool'=>$post('post_meta','phase5_bool'),'zero'=>$post('post_meta','phase5_zero'),
 'mode'=>$post('acf_post','field_phase5_mode',['group'=>'group_phase5_post']),'detail'=>$post('acf_post','field_phase5_detail',['group'=>'group_phase5_post']),'consent'=>$post('acf_post','field_phase5_consent',['group'=>'group_phase5_post']),'number'=>$post('acf_post','field_phase5_number',['group'=>'group_phase5_post']),
 'alias-a'=>$post('acf_post','field_phase5_shared_a',['group'=>'group_phase5_post']),'alias-b'=>$post('acf_post','field_phase5_shared_b',['group'=>'group_phase5_post']),
 'acf-site'=>$site('acf_option','field_phase5_site',['group'=>'group_phase5_options','options_page'=>'phase5-options','option_id'=>'phase5_settings']),
 'template'=>$post('template','_wp_page_template'),'terms'=>$post('taxonomy','category'),'hero'=>$post('thumbnail','_thumbnail_id'),
 'menu'=>$site('menu_location','phase5-menu'),'menu-label'=>$site('menu_item','title',['option_id'=>$f['menu_item']]),'menu-classes'=>$site('menu_item','classes',['option_id'=>$f['menu_item']]),
 'inactive'=>$site('sidebar','wp_inactive_widgets'),'sidebar'=>$site('sidebar','phase5-sidebar'),'widget-title'=>$site('widget','title',['option_id'=>'widget_text','widget_id'=>'text-2'])]];
});
add_filter('update_post_metadata',static function($check,$id,$key){if(($_SERVER['HTTP_X_PHASE5_FAULT']??'')==='1'&&$key==='phase5_text')return false;return $check;},10,3);
add_filter('delete_post_metadata',static function($check,$id,$key){if(($_SERVER['HTTP_X_PHASE5_RECOVERY_FAULT']??'')==='1'&&$key==='phase5_text')return false;return $check;},10,3);
add_filter('wp_insert_post_data',static function($data){if(($_SERVER['HTTP_X_PHASE5_RECOVERY_CONTENT_FAULT']??'')==='1')$data['post_content']='Intentional unauthorized recovery control';return $data;});
foreach(['added_post_meta','updated_post_meta']as $hook)add_action($hook,static function($meta,$id,$key){if($key!==TimberlandAIPageBuilder\GenerationReceipt::STATE)return;$trace=get_transient('phase5_native_trace')?:[];$trace[]=['post'=>get_post($id,ARRAY_A),'meta'=>get_post_meta($id)];set_transient('phase5_native_trace',$trace,3600);},10,3);
foreach(['added_post_meta','updated_post_meta']as $hook)add_action($hook,static function($meta,$id,$key){if(($_SERVER['HTTP_X_PHASE5_SCOPE_FAULT']??'')==='1'&&$key==='phase5_text')update_post_meta($id,'phase5_unrelated','Unapproved native hook write');},10,3);

add_action('updated_option',static function($option){if(($_SERVER['HTTP_X_PHASE5_OFFTARGET_OPTION']??'')==='1'&&str_starts_with($option,'theme_mods_'))update_option('phase5_unrelated_option','Unapproved hook write');});
add_action('rest_api_init',static function(){

 register_rest_route('phase5-fixture/v1','/post-state',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function($r){$id=(int)$r['post_id'];return ['post'=>get_post($id,ARRAY_A),'revisions'=>array_map(static fn($p)=>(array)$p,wp_get_post_revisions($id)), 'links'=>get_post_meta($id,TimberlandAIPageBuilder\ProjectEditing::LINKS),'generation'=>get_post_meta($id,TimberlandAIPageBuilder\GenerationReceipt::STATE),'protected_option'=>get_option('phase5_unrelated_option')];}]);
 register_rest_route('phase5-fixture/v1','/status-control',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function($r){$f=get_option('phase5_fixture');if((int)$r['post_id']!==$f['published']||!in_array($r['status'],['pending','publish'],true))throw new RuntimeException('Invalid status fixture');wp_update_post(['ID'=>$f['published'],'post_status'=>$r['status']]);return ['ok'=>true];}]);
 register_rest_route('phase5-fixture/v1','/decorate',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function($r){$id=(int)$r['post_id'];$blocks=parse_blocks(get_post_field('post_content',$id));$blocks[0]['attrs']+=['lock'=>['move'=>true,'remove'=>true],'anchor'=>'human-anchor','className'=>'human-class'];$blocks[0]['attrs']['metadata']+=['name'=>'Human name','bindings'=>[]];wp_update_post(wp_slash(['ID'=>$id,'post_content'=>serialize_blocks($blocks)]));return ['attributes'=>$blocks[0]['attrs']];}]);
 register_rest_route('phase5-fixture/v1','/trace',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>get_transient('phase5_native_trace')?:[]]);
 register_rest_route('phase5-fixture/v1','/seed',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  if(get_option('phase5_fixture'))throw new RuntimeException('Fixture already seeded');
  $ids=get_posts(['post_type'=>'attachment','fields'=>'ids','posts_per_page'=>1]);$attachment=(int)$ids[0];
  $blocks='<!-- wp:core/paragraph {"metadata":{"name":"https:\\/\\/example.test\\/legacy"}} --><p>Untouched before \\u0026 text.</p><!-- /wp:core/paragraph -->' . "\n\n" . '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Selected legacy text.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Untouched nested sibling.</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
  $draft=wp_insert_post(wp_slash(['post_type'=>'page','post_status'=>'draft','post_title'=>'Scoped draft fixture','post_content'=>$blocks]));
  $published=wp_insert_post(wp_slash(['post_type'=>'page','post_status'=>'publish','post_title'=>'Published source fixture','post_content'=>$blocks]));
  foreach([$draft,$published]as $id){update_post_meta($id,'phase5_unrelated',wp_slash(['keep'=>false,'zero'=>0,'text'=>'\\u00e9']));update_post_meta($id,'phase5_bool',false);update_post_meta($id,'phase5_zero',0);update_field('field_phase5_mode','plain',$id);update_field('field_phase5_shared_b','Original shared cell',$id);}
  $menu=wp_create_nav_menu('Phase 5 fixture');$item=wp_update_nav_menu_item($menu,0,['menu-item-title'=>'Original menu label','menu-item-url'=>'https://example.test/','menu-item-type'=>'custom','menu-item-status'=>'publish']);
  $term=wp_insert_term('Phase 5 fixture','category');update_option('widget_text',[2=>['title'=>'Original widget','text'=>'Synthetic widget content','filter'=>false,'visual'=>false],'_multiwidget'=>1]);wp_set_sidebars_widgets(['wp_inactive_widgets'=>['text-2'],'phase5-sidebar'=>[]]);
  $row=['draft'=>$draft,'published'=>$published,'attachment'=>$attachment,'menu'=>$menu,'menu_item'=>$item,'term'=>(int)$term['term_id'],'design_sha256'=>hash_file('sha256',TAIPB_PLUGIN_DIR.'tests/Fixture/phase4/design-node.json')];update_option('phase5_unrelated_option','Original protected value',false);update_option('phase5_fixture',$row,false);return $row;
 }]);
 register_rest_route('phase5-fixture/v1','/inspect',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function($r){$id=(int)$r['post_id'];$post=get_post($id);return ['post'=>$post?['id'=>$id,'status'=>$post->post_status,'content'=>$post->post_content]:null,'unrelated'=>get_post_meta($id,'phase5_unrelated',true),'links'=>get_post_meta($id,TimberlandAIPageBuilder\ProjectEditing::LINKS,true),'receipt'=>get_post_meta($id,TimberlandAIPageBuilder\GenerationReceipt::STATE,true),'theme_bool'=>get_theme_mod('phase5_toggle','absent'),'text'=>get_post_meta($id,'phase5_text',true),'widget'=>get_option('widget_text'),'sidebars'=>wp_get_sidebars_widgets()];}]);
 register_rest_route('phase5-fixture/v1','/design-receipts',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){global $wpdb;$rows=$wpdb->get_results("SELECT option_name,option_value,autoload FROM {$wpdb->options} WHERE option_name LIKE 'taipb\\_design\\_receipt\\_%' ORDER BY option_name",ARRAY_A);return array_map(static fn($r)=>['name'=>$r['option_name'],'autoload'=>$r['autoload'],'value'=>maybe_unserialize($r['option_value'])],$rows);}]);
 register_rest_route('phase5-fixture/v1','/manual',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function($r){$f=get_option('phase5_fixture');$id=(int)$r['post_id'];if(!in_array($id,[$f['draft'],$f['published']],true))throw new RuntimeException('Wrong manual-control post');update_post_meta($id,'phase5_unrelated',$r['value']);return ['ok'=>true];}]);
 register_rest_route('phase5-fixture/v1','/native-consumers',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){ob_start();dynamic_sidebar('phase5-sidebar');$widget=ob_get_clean();return ['menu'=>wp_nav_menu(['theme_location'=>'phase5-menu','echo'=>false,'fallback_cb'=>false]),'widget'=>$widget];}]);
 register_rest_route('phase5-fixture/v1','/icons',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>Timberland\Framework\IconScan::scan()]);
 register_rest_route('phase5-fixture/v1','/scan',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>Timberland\Framework\SafelistScan::scan()]);
 register_rest_route('phase5-fixture/v1','/cleanup',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){ $f=get_option('phase5_fixture');foreach([$f['draft'],$f['published']]as $id)wp_delete_post($id,true);return ['ok'=>true];}]);
});

add_action('set_object_terms',static function(){if(($_SERVER['HTTP_X_PHASE5_COUNT_FAULT']??'')==='1'){global $wpdb;$wpdb->query("UPDATE {$wpdb->term_taxonomy} SET count=count+5 WHERE taxonomy='category'");}},99);
