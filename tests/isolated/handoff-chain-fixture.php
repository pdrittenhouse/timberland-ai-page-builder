<?php
// Disposable project controller only, never loaded by the production plugin. Observation and one fault-injection seam for the native handoff chain.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong handoff chain fixture database');
add_action('rest_api_init',static function(){
 register_rest_route('phase4-fixture/v1','/handoff-state',['methods'=>'GET','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(WP_REST_Request $r){
  $id=(int)$r['post_id'];$row=TimberlandAIPageBuilder\HandoffWorkflow::current()->pending($id);
  return ['pending'=>$row!==null,'approved'=>$row!==null&&is_array($row['approval']??null),'handoff_id'=>$row['id']??null,'generation'=>get_post_meta($id,TimberlandAIPageBuilder\GenerationReceipt::STATE,true)?:null,'content_sha256'=>hash('sha256',(string)get_post_field('post_content',$id)),'queued_receipts'=>array_values((array)get_post_meta($id,'_taipb_pending_generation',true)),'live_receipts'=>array_values(array_filter((array)get_post_meta($id,'_taipb_pending_generation',true),static fn($rc)=>is_string($rc)&&get_transient('taipb_generation_'.$rc)!==false)),'row'=>$row?['id'=>$row['id'],'approval_keys'=>is_array($row['approval']??null)?array_keys($row['approval']):null,'page_hash_matches'=>($row['page_content_sha256']??null)===hash('sha256',(string)get_post_field('post_content',$id))]:null];
 }]);
 // Fault injection for the trusted store: take the producer's records away and put them back unchanged.
 register_rest_route('phase4-fixture/v1','/records',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(WP_REST_Request $r){
  $op=(string)$r['op'];$opt=TimberlandAIPageBuilder\TrustedRecordStore::OPTION;
  if($op==='drop'){$all=get_option($opt,[]);update_option('phase4_records_backup',$all,false);delete_option($opt);return ['dropped'=>count((array)$all)];}
  if($op==='restore'){$all=get_option('phase4_records_backup',[]);update_option($opt,$all,false);delete_option('phase4_records_backup');return ['restored'=>count((array)$all)];}
  throw new RuntimeException('unknown op');
 }]);
});
