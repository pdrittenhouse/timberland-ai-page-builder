<?php
// Only installed in a runner-created scratch WordPress tree. Developer-declared InnerBlocks lock control.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong template-lock fixture DB');
add_filter('taipb/project/edit-policy',static function(){
 return ['id'=>'template-lock-fixture-v1','core_blocks'=>['core/paragraph','core/group'],'posts'=>(array)(get_option('tlock_posts')?:[]),'create_types'=>['page'],'allow_site'=>false,'allow_replace_page'=>false,'content_ops'=>['identify','update','replace','append','append-page','insert-before','insert-after','replace-page'],'media'=>[],'artifacts'=>[],'resources'=>[]];
});
add_action('rest_api_init',static function(){
 $can=static fn()=>current_user_can('manage_options');
 // The registry view of the two real block types: what the scoped-edit code can learn about a developer-declared lock.
 register_rest_route('tlock-fixture/v1','/registry',['methods'=>'POST','permission_callback'=>$can,'callback'=>static function(){
  $out=[];foreach(['acf/button','acf/table','acf/button-text','acf/table-head','acf/table-body','acf/table-foot','acf/table-row','acf/table-cell']as $name){$t=WP_Block_Type_Registry::get_instance()->get_registered($name);$out[$name]=$t?['registered'=>true,'supports'=>$t->supports,'allowed_blocks'=>$t->allowed_blocks??null]:['registered'=>false];}
  return $out;}]);
 register_rest_route('tlock-fixture/v1','/track',['methods'=>'POST','permission_callback'=>$can,'callback'=>static function($r){$ids=array_values(array_unique(array_merge((array)(get_option('tlock_posts')?:[]),[(int)$r['post_id']])));update_option('tlock_posts',$ids,false);return $ids;}]);
 register_rest_route('tlock-fixture/v1','/inspect',['methods'=>'POST','permission_callback'=>$can,'callback'=>static function($r){$id=(int)$r['post_id'];$p=get_post($id);return ['content'=>$p?$p->post_content:null,'sha256'=>$p?hash('sha256',$p->post_content):null,'revisions'=>count(wp_get_post_revisions($id)),'modified'=>$p?$p->post_modified_gmt:null];}]);
 // Test-only content write standing in for a human editor: sets saved attributes on the first block of a type.
 register_rest_route('tlock-fixture/v1','/set-attrs',['methods'=>'POST','permission_callback'=>$can,'callback'=>static function($r){
  $id=(int)$r['post_id'];$name=(string)$r['block'];$attrs=(array)$r['attrs'];$blocks=parse_blocks(get_post_field('post_content',$id));$done=false;
  $walk=static function(array &$nodes)use(&$walk,&$done,$name,$attrs){foreach($nodes as &$n){if(!$done&&($n['blockName']??null)===$name){$n['attrs']=array_replace($n['attrs']??[],$attrs);$done=true;}if(!$done)$walk($n['innerBlocks']);}};$walk($blocks);
  if(!$done)throw new RuntimeException('No such block');wp_update_post(wp_slash(['ID'=>$id,'post_content'=>serialize_blocks($blocks)]));return ['ok'=>true];}]);
 // Renders the stored content through WordPress's real block renderer, so the declared lock reaches the same markup an editor preview receives.
 register_rest_route('tlock-fixture/v1','/render-block',['methods'=>'POST','permission_callback'=>$can,'callback'=>static function($r){$p=get_post((int)$r['post_id']);return ['html'=>do_blocks($p->post_content)];}]);
});
