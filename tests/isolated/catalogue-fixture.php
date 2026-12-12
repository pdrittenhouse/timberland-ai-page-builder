<?php
// Disposable fixture control only. This file is never a production plugin entrypoint.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong catalogue fixture DB');
add_action('rest_api_init',static function(){
 register_rest_route('phase3-fixture/v1','/activate',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  require_once ABSPATH.'wp-admin/includes/plugin.php';$result=activate_plugin('phase3-active/plugin.php');
  if(is_wp_error($result))throw new RuntimeException('Fixture activation failed');
  $id=wp_insert_post(['post_type'=>'wp_block','post_status'=>'publish','post_title'=>'Phase 3 synced fixture','post_content'=>'<!-- wp:acf/image {"name":"acf/image","data":{}} /-->']);
  update_post_meta($id,'taipb_usage_notes','Use as an existing synced image region.');
  $unsynced=wp_insert_post(['post_type'=>'wp_block','post_status'=>'publish','post_title'=>'Not a synced pattern','post_content'=>'<!-- wp:paragraph --><p>Unsynced</p><!-- /wp:paragraph -->']);
  update_post_meta($unsynced,'wp_pattern_sync_status','unsynced');
  return ['synced'=>$id,'unsynced'=>$unsynced];
 }]);
 register_rest_route('phase3-fixture/v1','/render-pill',['methods'=>'GET','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){return ['html'=>do_blocks('<!-- wp:acf/phase3-pill {"name":"acf/phase3-pill","data":{}} /-->')];}]);
 register_rest_route('phase3-fixture/v1','/render',['methods'=>'GET','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  $twig=(new Timber\Loader())->get_twig();return ['active'=>get_option('active_plugins'),'paths'=>$twig->getLoader()->getPaths('atoms'),'filter'=>apply_filters('timberland/loader/plugin_paths',[]),'source'=>$twig->getLoader()->getSourceContext('@atoms/badge/_badge.tpl.twig')->getPath(),'html'=>$twig->render('@atoms/badge/_badge.tpl.twig',['badge_content'=>'fixture'])];
 }]);
});
