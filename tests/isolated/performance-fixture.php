<?php
// Synthetic factory/read-only inspection only; never installed on a real site.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong performance fixture database');
add_action('rest_api_init',static function(){
 $id=static function(){ $f=json_decode(file_get_contents(ABSPATH.'browser-fixture.json'),true);return (int)$f['pages']['structured']; };
 register_rest_route('phase8-fixture/v1','/publish',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function()use($id){$post=$id();if(get_post_type($post)!=='page')throw new RuntimeException('Wrong synthetic page');$result=wp_update_post(['ID'=>$post,'post_status'=>'publish'],true);if(is_wp_error($result))throw new RuntimeException('Publish failed');return ['post_id'=>$post,'url'=>get_permalink($post)];}]);
 register_rest_route('phase8-fixture/v1','/state',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function()use($id){$post=$id();return ['inputs'=>TimberlandAIPageBuilder\VerificationInputAdapter::inputs($post),'preservation_sha256'=>hash('sha256',get_post_field('post_content',$post)),'url'=>get_permalink($post),'post_id'=>$post];}]);
 register_rest_route('phase8-fixture/v1','/icons',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>Timberland\Framework\IconScan::scan()]);
 register_rest_route('phase8-fixture/v1','/scan',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>Timberland\Framework\SafelistScan::scan()]);
});
