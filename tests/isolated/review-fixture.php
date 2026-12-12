<?php
// Native fixture configuration and read-only form controls; installed only in runner-owned synthetic WordPress.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong review fixture DB');
add_action('rest_api_init',static function(){
 register_rest_route('phase6-fixture/v1','/surface',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  // The protected component is tested on a defined native Customizer surface.
  // Inherited project photography otherwise changes with whole-page rasterization,
  // outside this component fixture's declared scope. Never used on a real site.
  set_theme_mod('background_image','');set_theme_mod('background_color','ffffff');
  return ['image'=>get_background_image(),'color'=>get_background_color(),'producer'=>'native WordPress Customizer theme mods','scope'=>'synthetic fixture only'];
 }]);
 register_rest_route('phase6-fixture/v1','/safe-search',['methods'=>'GET','permission_callback'=>'__return_true','callback'=>static function($r){$query=sanitize_text_field((string)$r['s']);return ['query'=>$query,'matches'=>get_posts(['s'=>$query,'post_type'=>'post','post_status'=>'publish','posts_per_page'=>1,'fields'=>'ids']),'write_performed'=>false];}]);
 register_rest_route('phase6-fixture/v1','/form-source',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  $form=new WP_HTML_Tag_Processor(get_search_form(false));if(!$form->next_tag('FORM'))throw new RuntimeException('Native search form did not render');$action=rest_url('phase6-fixture/v1/safe-search');$form->set_attribute('action',$action);$form->set_attribute('method','get');return ['html'=>$form->get_updated_html(),'search_url'=>$action,'producer'=>'WordPress get_search_form(false), provisioned read-only fixture action','side_effects'=>'native read-only WP query; no mail/webhooks/writes'];
 }]);
});
