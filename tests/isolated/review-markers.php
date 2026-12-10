<?php
require '/web/wp-load.php';
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong marker fixture DB');
$_GET['taipb_run']=str_repeat('a',32);$_GET['p']='42';$_COOKIE['taipb_preview']=str_repeat('b',64);
$id=str_repeat('c',32);$block=['attrs'=>['metadata'=>['taipbId'=>$id]]];if(TimberlandAIPageBuilder\ProjectEditing::mark_target('<div>Spoof attempt</div>',$block)!=='<div>Spoof attempt</div>')throw new RuntimeException('Syntactic GET/cookie spoof authenticated a preview');$property=new ReflectionProperty(TimberlandAIPageBuilder\VerificationRun::class,'preview_marker_binding');$property->setValue(null,['post_id'=>42,'run_id'=>str_repeat('a',32),'token'=>str_repeat('b',64)]);$proof=hash_hmac('sha256',"42\0".$id."\0".str_repeat('a',32),str_repeat('b',64));
foreach(['<div><span>Actual root</span></div>','<img src="fixture.png" alt="Fixture">']as $html){$out=TimberlandAIPageBuilder\ProjectEditing::mark_target($html,$block);if(!str_contains($out,'data-taipb-target="'.$id.'"')||!str_contains($out,'data-taipb-proof="'.$proof.'"'))throw new RuntimeException('Single native root marker/proof failed');}
echo 'PASS: native single/void roots receive exact per-ticket proofs'.PHP_EOL;
foreach(['<div>First</div><div>Second</div>','<div>Root</div>Stray','Text without a visual root']as $html)if(TimberlandAIPageBuilder\ProjectEditing::mark_target($html,$block)!==$html)throw new RuntimeException('A fragment was incorrectly marked as a complete root');
echo 'PASS: multi-root, stray-text and nonvisual blocks receive no fabricated root'.PHP_EOL;
$old=TimberlandAIPageBuilder\ProjectEditing::mark_target('<div>Actual</div>',$block);$_COOKIE['taipb_preview']=str_repeat('d',64);$property->setValue(null,['post_id'=>42,'run_id'=>str_repeat('a',32),'token'=>str_repeat('d',64)]);$new=TimberlandAIPageBuilder\ProjectEditing::mark_target('<div>Actual</div>',$block);if($old===$new)throw new RuntimeException('Proof replayed across tickets');
$property->setValue(null,null);unset($_GET['taipb_run']);if(TimberlandAIPageBuilder\ProjectEditing::mark_target('<div>Normal</div>',$block)!=='<div>Normal</div>')throw new RuntimeException('Normal rendering was changed');
echo 'PASS: proof rotates with ticket and normal output remains untouched'.PHP_EOL;
