<?php
// Exercise debug-mode registration/enqueue warnings separately from the production asset graph.
define('WP_DEBUG', true);
// Diagnostics: WordPress may swallow fatals; make any failure visible on stderr.
set_exception_handler(static function($e){fwrite(STDERR,'UNCAUGHT '.get_class($e).': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n");exit(1);});
register_shutdown_function(static function(){$e=error_get_last();if($e)fwrite(STDERR,'SHUTDOWN '.json_encode($e)."\n");});
require '/web/wp-load.php';
if (DB_NAME !== 'phase2_test' || get_option('taipb_disposable_job') !== TAIPB_DISPOSABLE_JOB) { throw new RuntimeException('Wrong debug-smoke DB'); }
$ids=get_posts(['post_type'=>'page','post_status'=>'draft','fields'=>'ids','numberposts'=>1]);
query_posts(['page_id'=>$ids[0],'post_type'=>'page','post_status'=>'draft']);
$wrong=[];add_action('doing_it_wrong_run',static function($function,$message) use (&$wrong){if($function==='WP_Scripts::add_data')$wrong[]=$message;},10,2);
do_action('wp_enqueue_scripts');
if ($wrong || wp_scripts()->get_data('jquery','strategy')) { fwrite(STDERR,"ASSERTION_FAILED:aliases have no loading strategy\n");throw new RuntimeException('jQuery alias strategy regression'); }
if (wp_scripts()->get_data('jquery-core','strategy')!=='defer') { throw new RuntimeException('Concrete jQuery dependency lost defer'); }
echo "PASS: real script graph leaves aliases alone and defers concrete dependencies\n";
if (file_exists('/control/secret.json') || file_exists('/var/run/docker.sock')) { throw new RuntimeException('Collector key/socket visible to worker'); }
echo "PASS: collector signing material and Docker socket absent from worker namespace\n";

$before = TimberlandAIPageBuilder\VerificationInputAdapter::inputs(0);
$key = 'timberland_config_classes_phase2_probe';
try {
    set_transient($key, ['fingerprint'=>'synthetic-probe','classes'=>['site-header--fixed']], 60);
    $selected = TimberlandAIPageBuilder\VerificationInputAdapter::inputs(0);
    if ($before['configuration'] === $selected['configuration']) { throw new RuntimeException('CSS-selection payload was omitted'); }
    set_transient($key, ['fingerprint'=>'synthetic-probe','classes'=>['site-header--fixed']], 900);
    if ($selected !== TimberlandAIPageBuilder\VerificationInputAdapter::inputs(0)) { throw new RuntimeException('TTL refresh changed selection identity'); }
    update_option('_transient_timeout_' . $key, time()-1);
    if ($before !== TimberlandAIPageBuilder\VerificationInputAdapter::inputs(0)) { throw new RuntimeException('Expired selection payload was treated as active'); }
} finally { delete_transient($key); }
if ($before !== TimberlandAIPageBuilder\VerificationInputAdapter::inputs(0)) { throw new RuntimeException('Selection probe did not restore measured state'); }
echo "PASS: active CSS selection measured; TTL refresh normalized; expired payload absent; probe restored\n";
