<?php
// Disposable project controller only, never loaded by the production plugin.
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong development fixture database');
add_action('rest_api_init',static function(){
 register_rest_route('phase4-fixture/v1','/reader-key',['methods'=>'GET','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>['key'=>(string)get_option('taipb_design_reader_key','')]]);
 register_rest_route('phase4-fixture/v1','/prepare',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  $payload=json_decode(file_get_contents('/plugin/tests/Fixture/phase4/design-node.json'),true);
  $client=new class($payload)extends Timberland\Framework\FigmaClient{public int $calls=0;public function __construct(private array $payload){parent::__construct('synthetic-fixture');}public function fetch_node(Timberland\Framework\FigmaUrl $ref){$this->calls++;return $this->payload;}};
  $ref=Timberland\Framework\FigmaUrl::parse('https://www.figma.com/design/phase4Fixture/Test?node-id=100-1');
  TimberlandAIPageBuilder\FigmaReading::read($ref,$client);
  return ['synthetic_fetches'=>$client->calls,'real_figma_calls'=>0];
 }]);
 register_rest_route('phase4-fixture/v1','/seed',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){
  $manifest=TimberlandAIPageBuilder\Plugin::get_manifest_store()->regenerate();
  if(!isset($manifest['blocks']['acf/design-notice']['field_key_map']['notice_label']))throw new RuntimeException('New ACF fields absent from actual manifest');
  $attachment=(int)get_option('phase4_reference_attachment');
  if(!$attachment){$ids=get_posts(['post_type'=>'attachment','fields'=>'ids','posts_per_page'=>1]);$attachment=(int)$ids[0];}
  $tree=['blocks'=>[['block'=>'acf/design-notice','data'=>['notice_label'=>'Show details','notice_details'=>'Synthetic acceptance detail text','notice_tone'=>'amber']],['block'=>'acf/section','children'=>[['block'=>'acf/row','children'=>[['block'=>'acf/column','data'=>['col_width'=>1,'col_width_0_breakpoint'=>'lg','col_width_0_width'=>'12'],'children'=>[['block'=>'acf/image','data'=>['image_image_type'=>'file','image_image'=>$attachment,'image_size'=>'full','image_variant'=>'picture','alt_text'=>'Synthetic acceptance image']]]]]]]]]];
  $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Isolated development acceptance','post_author'=>get_current_user_id()]);
  $request=new WP_REST_Request('POST','/taipb/v1/assemble');$request->set_param('block_tree',$tree);$request->set_param('post_id',$id);$request->set_param('decomposition',['sections'=>[['intent'=>'Approved synthetic notice and image','structure'=>[['image_ids'=>[$attachment],'images'=>1]]]]]);
  $response=(new TimberlandAIPageBuilder\RestController())->handle_assemble($request);
  if(is_wp_error($response))throw new RuntimeException($response->get_error_message());
  $data=$response->get_data();if(!($data['validation']['valid']??false))throw new RuntimeException('Actual assembly/field validation failed');
  wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$data['markup']]));
  if(!get_post_meta($id,TimberlandAIPageBuilder\CheckQueue::GENERATED_META,true))throw new RuntimeException('Actual saved component was not enrolled');
  return ['id'=>$id,'path'=>wp_make_link_relative(get_permalink($id)),'field_key_map'=>$manifest['blocks']['acf/design-notice']['field_key_map'],'generation'=>$data['generation']];
 }]);
});
