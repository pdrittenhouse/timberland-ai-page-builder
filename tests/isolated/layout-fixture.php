<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require '/web/wp-load.php';
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong layout DB');
wp_set_current_user(1);$template='page-template-phase-10-acceptance-layout.php';if(!in_array('Phase10 Acceptance Layout',wp_get_theme()->get_page_templates(),true))throw new RuntimeException('Generated template not registered');
$id=wp_insert_post(wp_slash(['post_type'=>'page','post_status'=>'publish','post_title'=>'Native generated layout context','post_content'=>'<!-- wp:paragraph --><p>Real native content in generated layout.</p><!-- /wp:paragraph -->']));if(is_wp_error($id)||!$id)throw new RuntimeException('Layout page creation failed');update_post_meta($id,'_wp_page_template',$template);update_option('phase10_layout_page',$id);
$modes=[];
foreach([['page-phase-acceptance-slug','page','phase-acceptance-slug'],['single-acceptance-book','acceptance-book','book-one'],['single-acceptance-book','acceptance-book','book-two']]as $i=>$row){[$mode,$type,$slug]=$row;$content='Native generated mode content '.$i;$created=wp_insert_post(wp_slash(['post_type'=>$type,'post_name'=>$slug,'post_status'=>'publish','post_title'=>'Generated mode '.$i,'post_content'=>'<!-- wp:paragraph --><p>'.$content.'</p><!-- /wp:paragraph -->']),true);if(is_wp_error($created)||!$created)throw new RuntimeException('Cannot seed generated mode');$modes[]=['mode'=>$mode,'post_id'=>$created,'title'=>'Generated mode '.$i,'content'=>$content,'permalink'=>get_permalink($created),'query'=>$type==='page'?'?page_id='.$created:'?post_type=acceptance-book&p='.$created];}
update_option('phase10_generated_modes',$modes);
echo wp_json_encode(['post_id'=>$id,'template'=>$template,'site_name'=>get_bloginfo('name'),'modes'=>$modes,'real_project_ready'=>false]);
