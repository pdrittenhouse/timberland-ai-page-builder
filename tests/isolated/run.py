#!/usr/bin/env python3
"""Offline synthetic WordPress integration. Only runner-created containers/DB/files are mutable."""
import sys
if sys.version_info<(3,9):raise SystemExit('Python 3.9 or newer is required')
sys.dont_write_bytecode=True
import argparse, json, os, pathlib, re, secrets, shutil, subprocess, tempfile, time, http.server, threading, base64, urllib.parse
import build_budget  # the one shared end-to-end budget for contained builds (build-budget.json)
import project_descriptor as pdesc  # the one validated project descriptor: theme slugs, vendoring, projections
parser=argparse.ArgumentParser()
parser.add_argument('--core-cache', required=True, type=pathlib.Path)
parser.add_argument('--output', required=True, type=pathlib.Path)
parser.add_argument('--project-cache', type=pathlib.Path)
parser.add_argument('--installed-framework',type=pathlib.Path)
parser.add_argument('--runtime-plugin-vendor',type=pathlib.Path,help='Private locked production-only Composer dependencies')
parser.add_argument('--runtime-framework',type=pathlib.Path,help='Physical private source projection without Composer development dependencies')
parser.add_argument('--handoff',action='store_true',help='Private manual-handoff editor acceptance; no model calls')
parser.add_argument('--catalogue-only', action='store_true')
parser.add_argument('--runtime-parent-theme',type=pathlib.Path,help='Physical projection of the reviewed parent theme (reviewed tree + receipted build outputs + production vendor)')
parser.add_argument('--runtime-child-theme',type=pathlib.Path,help='Physical projection of the reviewed child theme (reviewed tree + receipted build outputs)')
parser.add_argument('--handoff-chain',action='store_true',help='Native producer-to-application handoff chain (requires --development-project; no model calls)')
parser.add_argument('--build-development',action='store_true',help='Build private development fixtures from a genuine disposable icon scan')
parser.add_argument('--layout-project',type=pathlib.Path,help='Private generated-layout source')
parser.add_argument('--image-editor',action='store_true',help='Image-capable controlled-promotion fixture with host-owned runtime pins')
parser.add_argument('--webp',action='store_true',help='Real GD/WebP acceptance in the fixed disposable image')
parser.add_argument('--editing',action='store_true')
parser.add_argument('--template-lock',action='store_true',help='Developer-declared InnerBlocks lock control against the real acf/button and acf/table (needs --project-cache)')
parser.add_argument('--review',action='store_true')
parser.add_argument('--performance',action='store_true')
parser.add_argument('--promotion-control',type=pathlib.Path)
pdesc.add_arguments(parser)
parser.add_argument('--development-project',type=pathlib.Path)
a=parser.parse_args()
try:desc=pdesc.from_args(a,required=bool(a.project_cache))
except pdesc.DescriptorError as error:raise SystemExit('Project descriptor refused ['+error.code+']: '+str(error))
if desc:
 if desc.workspace!=pathlib.Path(__file__).resolve().parents[3].resolve():raise SystemExit('The project descriptor workspace must be the runner workspace (the parent of plugin/)')
 if not a.project_cache.resolve().is_relative_to(desc.workspace):raise SystemExit('The project cache must live inside the descriptor workspace')
 selected_layout='physical' if a.installed_framework else 'development-link'
 if selected_layout not in desc.layouts:raise SystemExit('The descriptor supports framework layouts '+str(desc.layouts)+' but the selected framework input is '+('an installed package' if a.installed_framework else 'a development runtime projection'))
if a.handoff_chain and(not a.development_project or not a.project_cache or a.editing or a.review or a.performance or a.build_development or a.handoff or a.catalogue_only or a.promotion_control or a.webp or a.layout_project):raise SystemExit('The handoff chain requires its own run: --development-project and --project-cache only')
if a.handoff_chain and not(pathlib.Path(__file__).resolve().parents[3]/'.handoff-isolated').is_file():raise SystemExit('Private marked handoff workspace required')
if a.performance and(a.editing or a.review or a.build_development):raise SystemExit('Performance, editing/review and standalone development-build runs require separate executions; no mode may mask another')
# Fail before provisioning if the selected cached browser is unavailable. No download fallback.
browser_executable=os.environ.get('PHASE2_BROWSER_EXECUTABLE')or os.environ.get('CHROME_PATH')or shutil.which('google-chrome')or shutil.which('chromium')or shutil.which('chromium-browser')
if not browser_executable or not pathlib.Path(browser_executable).is_file()or not os.access(browser_executable,os.X_OK):raise SystemExit('Set PHASE2_BROWSER_EXECUTABLE to an existing cached Chrome/Chromium executable before starting the isolated test')
if a.handoff and(not a.project_cache or a.development_project or a.catalogue_only or a.editing or a.review or a.performance or a.promotion_control or a.webp or a.layout_project or not(pathlib.Path(__file__).resolve().parents[3]/'.handoff-isolated').is_file()or not pathlib.Path(__file__).resolve().parents[3].is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve())):raise SystemExit('Private standalone handoff project required')
if a.layout_project and(not a.project_cache or not a.layout_project.resolve().is_relative_to(pathlib.Path(__file__).resolve().parents[3])or not(pathlib.Path(__file__).resolve().parents[3]/'.phase10-isolated').is_file()or a.webp or a.development_project or a.promotion_control or a.review or a.performance or a.catalogue_only):raise SystemExit('Private standalone layout fixture required')
if a.build_development and(not a.development_project or a.webp or a.promotion_control or not(pathlib.Path(__file__).resolve().parents[3]/'.phase10-isolated').is_file()):raise SystemExit('Private Phase 10 development build required')
if a.webp and(not a.project_cache or a.development_project or a.promotion_control or a.editing or a.review or a.performance or a.catalogue_only):raise SystemExit('WebP checks require their own disposable project run')
if a.webp and not(pathlib.Path(__file__).resolve().parents[3]/'.phase10-isolated').is_file():raise SystemExit('Private Phase 10 workspace required')
if a.image_editor and(not a.promotion_control or not(pathlib.Path(__file__).resolve().parents[3]/'.phase10-isolated').is_file()):raise SystemExit('Private controlled-promotion editor fixture required')
php_image=None
if a.installed_framework and a.runtime_framework:raise SystemExit('Select one framework runtime projection')
framework=(a.installed_framework or a.runtime_framework).resolve()if(a.installed_framework or a.runtime_framework)else pathlib.Path(__file__).resolve().parents[3]/'framework'
if a.runtime_framework and(not framework.is_relative_to(pathlib.Path(__file__).resolve().parents[3])or framework.is_symlink()or not(framework/'composer.json').is_file()):raise SystemExit('Private physical runtime projection required')
if a.installed_framework and(not (framework/'composer.json').is_file()or not (framework/'docs/agent-skills/design-to-site/SKILL.md').is_file()or not framework.is_relative_to(pathlib.Path(__file__).resolve().parents[3])):raise SystemExit('Private installed package required')
if bool(a.runtime_parent_theme)!=bool(a.runtime_child_theme) or((a.runtime_parent_theme or a.runtime_child_theme)and not a.promotion_control):raise SystemExit('Reviewed theme projections are a pair and belong to the controlled-promotion run')
if a.template_lock and(not a.project_cache or a.editing or a.review or a.performance or a.promotion_control or a.handoff or a.handoff_chain or a.webp or a.layout_project or a.catalogue_only or a.development_project or a.build_development):raise SystemExit('The template-lock control runs alone and needs the private project cache')
if a.template_lock and not any((pathlib.Path(__file__).resolve().parents[3]/n).is_file()for n in ['.phase5-isolated','.phase6-isolated','.phase9-isolated']):raise SystemExit('Template-lock control requires a marked private workspace')
if a.review or a.promotion_control:a.editing=True
if a.performance and (not a.project_cache or not a.development_project):raise SystemExit('Performance acceptance requires private project/build caches')
if (a.catalogue_only or a.development_project or a.editing) and not a.project_cache:raise SystemExit("Catalogue acceptance requires the private project cache")
runtime_images=json.loads((framework/'src/tools/project-promotion/runtime-images.json').read_text());php_image=runtime_images['php_webp']if(a.webp or a.image_editor)else runtime_images['php'];mysql_image=runtime_images['mysql']
plugin=pathlib.Path(__file__).resolve().parents[2]
runtime_vendor=a.runtime_plugin_vendor.resolve()if a.runtime_plugin_vendor else None
if runtime_vendor and(not runtime_vendor.is_relative_to(plugin.parent)or a.runtime_plugin_vendor.is_symlink()or not(runtime_vendor/'autoload.php').is_file()):raise SystemExit('Private physical production vendor required')
def vendor_mounts(*destinations):
 return sum([['--mount','type=bind,src='+str(runtime_vendor)+',dst='+d+',readonly']for d in destinations],[])if runtime_vendor else []
if a.editing:
 private=plugin.parent.resolve()
 if not any((private/name).is_file()for name in ['.phase5-isolated','.phase6-isolated','.phase9-isolated'])or not private.is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve()):raise SystemExit('Editing requires a marked private Phase 5 workspace')
 if not a.development_project or not a.development_project.resolve().is_relative_to(private):raise SystemExit('Editing build source must remain inside the private workspace')

a.output.mkdir(parents=True,exist_ok=True)
if not (a.core_cache/'wp-load.php').is_file() or not (plugin/'vendor/autoload.php').is_file(): raise SystemExit('Core and cached Composer dependencies are required; no download/install is attempted.')
scratch=pathlib.Path(tempfile.mkdtemp(prefix='taipb-phase2-')).resolve()
web=scratch/'web';web.mkdir()
job='p2-'+secrets.token_hex(6); invocation=os.environ.get('TAIPB_INVOCATION_ID'); inv_label=['--label','taipb.invocation='+invocation] if invocation and re.fullmatch(r'[0-9a-f]{24}',invocation) else []
net=job+'-net'; db=job+'-db'; app=job+'-php'; collector=job+'-collector'
control=scratch/'control';control.mkdir(mode=0o700)
references=scratch/'references';references.mkdir()
def run(args, **kwargs):
 r=subprocess.run(args,text=True,capture_output=True,**kwargs)
 if r.returncode: raise RuntimeError('Command failed: '+ ' '.join(args[:4])+'\n'+r.stdout+'\n'+r.stderr)
 return r.stdout
for lint_file in [plugin/'tests/isolated/assertions.php', plugin/'tests/isolated/project-install.php', plugin/'tools/verification/collector.php', plugin/'includes/Verification/ProjectMeasurement.php']:
 run(['php','-l',str(lint_file)])
server=None
security=['--cap-drop=ALL','--security-opt=no-new-privileges','--pids-limit=128','--memory=512m','--cpus=1','--cgroupns=private']
try:
 for name in ['wp-admin','wp-includes']: shutil.copytree(a.core_cache/name,web/name)
 for file in a.core_cache.glob('*.php'):
  if file.name!='wp-config.php': shutil.copy2(file,web/file.name)
 content=web/'wp-content';theme=content/'themes/phase2-fixture';theme.mkdir(parents=True)
 (content/'mu-plugins').mkdir(); (web/'inputs').mkdir(); (web/'phase2-control').mkdir()
 for name in ['source','build','configuration','media','reference']: (web/'inputs'/name).write_text('Synthetic measured '+name)
 (theme/'style.css').write_text('/*\nTheme Name: Isolated Phase 2 Fixture\n*/\nbody{font-family:sans-serif}')
 (theme/'index.php').write_text('''<!doctype html><html lang="en"><head><meta charset="UTF-8"><title><?php echo esc_html(get_the_title()); ?></title><?php wp_head(); ?></head><body><main><?php while(have_posts()){the_post();the_content();} ?></main><?php wp_footer(); ?></body></html>''')
 if a.project_cache:
  if not (a.project_cache/'wp-content/themes'/desc.child/'functions.php').is_file():raise RuntimeError('Incomplete private project cache')
  shutil.copytree(a.project_cache/'wp-content',content,symlinks=True,dirs_exist_ok=True,ignore=shutil.ignore_patterns('.git','node_modules','.webpack-cache'))
  shutil.copytree(a.project_cache/'references',references,dirs_exist_ok=True)
  runtime_view=desc.write_runtime(web,selected_layout)  # names and relative layout only; PHP reads /web/project-runtime.json, node reads TAIPB_PROJECT_RUNTIME
  framework_link=content/'themes'/desc.parent/desc.vendor_path
  if framework_link.is_symlink():framework_link.unlink()
  elif a.installed_framework and framework_link.is_dir():shutil.rmtree(framework_link)
  else:raise RuntimeError('Expected isolated development link or explicit installed package')
  if a.installed_framework:shutil.copytree(framework,framework_link,ignore=shutil.ignore_patterns('.git','node_modules'))
  else:framework_link.symlink_to('/framework',target_is_directory=True)
  (content/'plugins/timberland-ai-page-builder').mkdir(exist_ok=True)
  if a.runtime_parent_theme:
   # The destination parent/child are the REVIEWED themes (physical projections), not the stale project-cache copies, so their installed code can be bound to reviewed artifacts.
   private=plugin.parent.resolve()
   for projection,name in [(a.runtime_parent_theme,desc.parent),(a.runtime_child_theme,desc.child)]:
    projection=projection.resolve()
    if not projection.is_relative_to(private) or projection.is_symlink() or not(projection/'style.css').is_file():raise SystemExit('Private physical reviewed theme projection required')
    unused=scratch/'unused-project-cache-themes';unused.mkdir(exist_ok=True)
    (content/'themes'/name).rename(unused/name)
    shutil.copytree(projection,content/'themes'/name,symlinks=True)
   framework_link=content/'themes'/desc.parent/desc.vendor_path
   if a.installed_framework:
    # INSTALLED layout: the framework is a real extracted package inside the parent's vendor/ (as Composer leaves it for a customer); there is no link at all.
    if framework_link.is_symlink() or not(framework_link/'composer.json').is_file():raise RuntimeError('The installed-layout parent projection must carry the framework as a real directory')
   else:
    if not framework_link.is_symlink():raise RuntimeError('The reviewed parent projection must carry its declared framework link')
    # Retarget atomically: os.replace swaps the link in one step (it is not a deleter, so the reviewed inventory of file deleters in this runner stays exact).
    retarget=framework_link.with_name('.retarget-framework-link');retarget.symlink_to('/framework',target_is_directory=True);os.replace(retarget,framework_link)
 password=secrets.token_hex(24)
 collector_config=''
 if os.environ.get('PHASE10_GENERATED_CHILD'):
  child=pathlib.Path(os.environ['PHASE10_GENERATED_CHILD']).resolve()
  if not(child/'style.css').is_file()or not child.is_relative_to(plugin.parent)or child.parent.name!='themes'or child.parent.parent.name!='wp-content'or child.parents[2]==plugin.parent:raise RuntimeError('Private generated child required')
  shutil.copytree(child,content/'themes/phase10-child',dirs_exist_ok=True,ignore=shutil.ignore_patterns('node_modules','.git','.webpack-cache'))
 if a.project_cache:
  profile={'version':1,'job_id':job,'database':{'host':'db','name':'phase2_test','prefix':'p2_'},
   'roots':{'wordpress':'/web','framework':'/framework','reference':'/references'},
   'source':[{'root':'wordpress','path':''},{'root':'framework','path':''}],
   'build':[{'root':'wordpress','path':'wp-content/themes/'+desc.parent+'/dist'}, {'root':'wordpress','path':'wp-content/themes/'+desc.child+'/dist'},
     {'root':'framework','path':'dist'}, {'root':'wordpress','path':'wp-content/plugins/timberland-ai-page-builder/build'},
     {'root':'wordpress','path':'wp-content/uploads','optional':True}],
   'media':[{'root':'wordpress','path':'wp-content/uploads','optional':True}],
   'reference':[{'root':'reference','path':'design.json'}]}
  if a.review:
   (web/'phase6-control.html').write_text('<!doctype html><html lang="en"><meta charset="utf-8"><title>Read-only browser control</title><p>Protocol control only.</p></html>')
   (web/'phase6-worker.js').write_text("self.addEventListener('install',()=>self.skipWaiting());self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));")
  if a.review:profile['reference'].append({'root':'reference','path':'visual-review','optional':True})
  profile['runtime']={'php_image':run(['docker','image','inspect',php_image,'--format','{{.Id}}']).strip(), 'mysql_image':run(['docker','image','inspect',mysql_image,'--format','{{.Id}}']).strip(), 'node':run(['node','--version']).strip(), 'app_php_memory':'768M'}
  profile_bytes=json.dumps(profile,sort_keys=True,separators=(',',':')).encode()
  (control/'profile.json').write_bytes(profile_bytes)
  import hashlib
  profile_hash=hashlib.sha256(profile_bytes).hexdigest()
  collector_password=secrets.token_hex(24)
  seed=secrets.token_hex(32)
  public=run(['php','-r',"echo bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(hex2bin($argv[1]))));",seed]).strip()
  (control/'secret.json').write_text(json.dumps({'database_user':'collector','database_password':collector_password,'database_hmac':secrets.token_hex(32),'signing_seed':seed}))
  shutil.copy2(plugin/'includes/Verification/ProjectMeasurement.php',control/'ProjectMeasurement.php')
  shutil.copy2(plugin/'tools/verification/collector.php',control/'collector.php')
  (a.output/'project-profile.json').write_text(json.dumps({'profile':profile,'profile_sha256':profile_hash,'collector_public_key':public},indent=2)+'\n')
  collector_config="define('TAIPB_VERIFICATION_COLLECTOR_URL','http://collector:8090/measure');define('WP_ACCESSIBLE_HOSTS','collector');"+"define('TAIPB_VERIFICATION_COLLECTOR_KEY',"+json.dumps(public)+");define('TAIPB_VERIFICATION_PROFILE_SHA256',"+json.dumps(profile_hash)+");"

 config="""<?php
define('DB_NAME','phase2_test'); define('DB_USER','root'); define('DB_PASSWORD',%s); define('DB_HOST','db');
define('DB_CHARSET','utf8mb4'); define('DB_COLLATE',''); $table_prefix='p2_';
define('WP_ENVIRONMENT_TYPE','local'); define('WP_DEBUG',true); define('WP_DEBUG_DISPLAY',false); define('WP_DEBUG_LOG','/tmp/wordpress.log');
define('WP_HTTP_BLOCK_EXTERNAL',true); define('AUTOMATIC_UPDATER_DISABLED',true); define('DISABLE_WP_CRON',true);
define('TAIPB_ISOLATED_VERIFICATION',true); define('TAIPB_SYNTHETIC_INPUTS',true); define('TAIPB_DISPOSABLE_JOB',%s);
define('AUTH_KEY',%s); define('SECURE_AUTH_KEY',%s); define('LOGGED_IN_KEY',%s); define('NONCE_KEY',%s);
if('cli'===PHP_SAPI){$_SERVER['HTTP_HOST']=parse_url(getenv('FIXTURE_BASE'),PHP_URL_HOST).':'.parse_url(getenv('FIXTURE_BASE'),PHP_URL_PORT);}
if(!defined('ABSPATH'))define('ABSPATH',__DIR__.'/'); require ABSPATH.'wp-settings.php';
""" % tuple(json.dumps(x) for x in [password,job]+[secrets.token_hex(32) for _ in range(4)])
 config=config.replace("define('WP_DEBUG',true);","if(!defined('WP_DEBUG'))define('WP_DEBUG',"+('false' if a.project_cache else 'true')+");")
 if a.installed_framework:collector_config+="define('TAIPB_TEST_INSTALLED_PACKAGE',true);"
 config=config.replace("if(!defined('ABSPATH'))",collector_config+"\nif(!defined('ABSPATH'))")
 if a.project_cache: config=config.replace("define('TAIPB_SYNTHETIC_INPUTS',true);","define('TAIPB_SYNTHETIC_INPUTS',false);")
 if a.promotion_control:
  if not a.promotion_control.resolve().is_relative_to(plugin.parent.resolve()):raise RuntimeError('Promotion provisioning must remain private')
  public=(a.promotion_control/'public-key').read_text().strip()
  if len(public)!=64 or any(x not in '0123456789abcdef'for x in public):raise RuntimeError('Invalid host public key')
  config=config.replace("if(!defined('ABSPATH'))","define('TAIPB_ISOLATED_PROMOTION',true);define('TAIPB_PROMOTION_LEASE','/promotion/lease.json');define('TAIPB_PROMOTION_PUBLIC_KEY',"+json.dumps(public)+");\nif(!defined('ABSPATH'))")
 if a.handoff_chain:
  chain_key=web/'chain-key';chain_key.mkdir(mode=0o700);(chain_key/'trusted.key').write_text(secrets.token_hex(24));(chain_key/'trusted.key').chmod(0o600)
  config=config.replace("if(!defined('ABSPATH'))","define('TAIPB_TRUSTED_BUILD_KEY_FILE','/web/chain-key/trusted.key');\nif(!defined('ABSPATH'))",1)
 (web/'wp-config.php').write_text(config)
 if a.handoff_chain:
  # The provisioner marks THIS root for the trusted producer: HMAC over job, root, fixture DB identity and the exact wp-load/wp-config bytes.
  (a.output/'provisioning.log').write_text(run(['php',str(plugin/'tools/handoff/provision-disposable-root.php'),'--root',str(web),'--seen-as','/web','--job',job,'--key-file',str(web/'chain-key/trusted.key')]))
 (content/'mu-plugins/phase2.php').write_text('''<?php
require '/plugin/vendor/autoload.php';
// The plugin's Figma layer lives in the framework (Timberland\\Framework\\*). A synthetic core has no theme to load it, so resolve it from the read-only framework mount the same way a theme's Composer autoloader does.
spl_autoload_register(static function($class){if(strncmp($class,'Timberland\\\\Framework\\\\',21)!==0)return;$f='/framework/src/'.str_replace('\\\\','/',substr($class,21)).'.php';if(is_file($f))require_once $f;});
define('TAIPB_VERSION','phase2-fixture'); define('TAIPB_PLUGIN_DIR','/plugin/'); define('TAIPB_PLUGIN_FILE','/plugin/timberland-ai-page-builder.php');
add_action('rest_api_init',static function(){(new TimberlandAIPageBuilder\\RestController())->register_routes();});
add_action('wp_after_insert_post',[TimberlandAIPageBuilder\\GenerationReceipt::class,'on_save']);
add_action('parse_request',[TimberlandAIPageBuilder\\VerificationRun::class,'preview']);
add_action('init',static function(){register_block_type('phase2/asset',['render_callback'=>static function($attrs){
 $id=(int)$attrs['id'];$url=wp_get_attachment_url($id);$base=substr($url,0,strrpos($url,'/')+1);
 if(!empty($attrs['background']))return '<div id="fixture-background" style="width:32px;height:24px;background-image:url('.esc_url($base.'fixture-32x24.webp').')"></div>';
 return '<picture><source type="image/webp" srcset="'.esc_url($base.'fixture-32x24.webp').'">'.wp_get_attachment_image($id,'full').'</picture>';
}]);});
add_filter('taipb_verification_inputs',static function(){
 $inputs=[]; foreach(TimberlandAIPageBuilder\\VerificationRun::INPUTS as $name){$inputs[$name]=hash_file('sha256','/web/inputs/'.$name);}
 // Actual implementation and compiled asset bytes are part of the tested candidate too.
 $files=glob('/plugin/includes/*.php');sort($files);$source='';foreach($files as $file){$source.=basename($file).hash_file('sha256',$file);}
 $inputs['source']=hash('sha256',$inputs['source'].$source);
 $inputs['build']=hash('sha256',$inputs['build'].hash_file('sha256','/plugin/build/index.js'));
 return $inputs;
});
''')
 if a.project_cache:
  (content/'mu-plugins/phase2.php').write_text('''<?php
// The fixture is isolated even during installer boot, before the real plugin is activated.
add_filter('acf/settings/show_updates','__return_false');
// Preserve PHP E_ALL diagnostics while serving the real production-style asset graph.
error_reporting(E_ALL);ini_set('log_errors','1');ini_set('error_log','/tmp/wordpress.log');
add_filter('timberland/block/template_path',static function($path,$block){$GLOBALS['phase2_templates'][$block['name']]=realpath($path)?:$path;return $path;},PHP_INT_MAX,2);
add_filter('template_include',static function($path){$GLOBALS['phase2_controller']=$path;return $path;},PHP_INT_MAX);
add_action('wp_footer',static function(){echo '<script type="application/json" id="phase2-provenance">'.wp_json_encode(['controller'=>$GLOBALS['phase2_controller']??null,'blocks'=>$GLOBALS['phase2_templates']??[]]).'</script>';});
add_action('rest_api_init',static function(){register_rest_route('phase2-fixture/v1','/inputs',['methods'=>'GET','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static fn()=>TimberlandAIPageBuilder\\VerificationInputAdapter::inputs(0)]);});
add_filter('rest_pre_insert_page',static function($prepared,$request){if((int)$request['id']===(int)get_option('phase2_editor_page')&&file_exists('/web/phase2-control/deny-save'))return new WP_Error('fixture_save_refusal','Intentional isolated save refusal',['status'=>503]);return $prepared;},10,2);
add_filter('rest_pre_dispatch',static function($result,$server,$request){if($request->get_route()==='/taipb/v1/generation/applied'&&file_exists('/web/phase2-control/deny-ack'))return new WP_Error('fixture_ack_refusal','Intentional isolated acknowledgement refusal',['status'=>503]);return $result;},10,3);
add_action('rest_api_init',static function(){register_rest_route('phase2-fixture/v1','/status',['methods'=>'GET','permission_callback'=>static fn()=>current_user_can('manage_options'),'callback'=>static function(){ $id=(int)get_option('phase2_editor_page');return ['generated'=>(bool)get_post_meta($id,TimberlandAIPageBuilder\\CheckQueue::GENERATED_META,true),'content'=>get_post_field('post_content',$id)];}]);});
// A hostile worker-provided hash callback must be irrelevant when a collector is configured.
add_filter('taipb_verification_inputs',static fn()=>array_fill_keys(['source','build','configuration','media','reference'],str_repeat('0',64)));

''')
 shutil.copy2(plugin/'tests/isolated/assertions.php',web/'assertions.php')
 (web/'install.php').write_text('''<?php
define('WP_INSTALLING',true);require '/web/wp-load.php';require ABSPATH.'wp-admin/includes/upgrade.php';
if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||!str_starts_with(TAIPB_DISPOSABLE_JOB,'p2-'))throw new RuntimeException('Refuse non-fixture database');
wp_install('Phase 2 Fixture','fixture-admin','fixture@example.test',true,'',bin2hex(random_bytes(24)));
update_option('taipb_disposable_job',TAIPB_DISPOSABLE_JOB);switch_theme('phase2-fixture');
update_option('home',getenv('FIXTURE_BASE'));update_option('siteurl',getenv('FIXTURE_BASE'));update_option('permalink_structure','/%postname%/');flush_rewrite_rules(false);
''')
 run(['docker','network','create','--internal','--label','taipb.phase2='+job,*inv_label,net])
 run(['docker','run','-d','--name',db,'--label','taipb.phase2='+job,*inv_label,'--network',net,'--network-alias','db',*security,'--user','999:999','--read-only','--tmpfs','/var/lib/mysql:rw,uid=999,gid=999,size=512m','--tmpfs','/var/run/mysqld:rw,uid=999,gid=999,size=16m','--tmpfs','/tmp:rw,size=64m','-e','MYSQL_ROOT_PASSWORD='+password,'-e','MYSQL_DATABASE=phase2_test',mysql_image])
 for attempt in range(60):
  result=subprocess.run(['docker','exec',db,'mysqladmin','ping','-h127.0.0.1','-uroot','-p'+password],capture_output=True)
  if result.returncode==0:break
  time.sleep(.5)
 else:raise RuntimeError('Disposable DB not healthy')
 if a.project_cache:
  run(['docker','exec',db,'mysql','-uroot','-p'+password,'-e',"CREATE USER 'collector'@'%' IDENTIFIED BY '"+collector_password+"'; GRANT SELECT ON phase2_test.* TO 'collector'@'%';"])
  run(['docker','run','-d','--name',collector,'--label','taipb.phase2='+job,*inv_label,'--network',net,'--network-alias','collector',*security,'--user',str(os.getuid())+':'+str(os.getgid()),'--read-only','--tmpfs','/tmp:rw,size=64m',
   '--mount','type=bind,src='+str(web)+',dst=/web,readonly',
   '--mount','type=bind,src='+str(control)+',dst=/control,readonly',
   '--mount','type=bind,src='+str(plugin)+',dst=/web/wp-content/plugins/timberland-ai-page-builder,readonly',
   '--mount','type=bind,src='+str(framework)+',dst=/framework,readonly',
   '--mount','type=bind,src='+str(references)+',dst=/references,readonly',
   *vendor_mounts('/web/wp-content/plugins/timberland-ai-page-builder/vendor'),runtime_images['php'],'php','-d','memory_limit=384M','-S','0.0.0.0:8090','-t','/control','/control/collector.php'])
 extra_mounts=['--mount','type=bind,src='+str(framework)+',dst=/framework,readonly']if not a.project_cache else []
 if a.promotion_control:extra_mounts+=['--mount','type=bind,src='+str(a.promotion_control.resolve())+',dst=/promotion,readonly']
 if a.project_cache:
  extra_mounts+=['--mount','type=bind,src='+str(plugin)+',dst=/web/wp-content/plugins/timberland-ai-page-builder,readonly',
   '--mount','type=bind,src='+str(framework)+',dst=/framework,readonly']
 run(['docker','run','-d','--name',app,'--label','taipb.phase2='+job,*inv_label,'--network',net,*security,'--memory','1g','--user',str(os.getuid())+':'+str(os.getgid()),'--read-only','--tmpfs','/tmp:rw,size=128m','--mount','type=bind,src='+str(web)+',dst=/web','--mount','type=bind,src='+str(plugin)+',dst=/plugin,readonly',*extra_mounts,*vendor_mounts('/plugin/vendor',*(['/web/wp-content/plugins/timberland-ai-page-builder/vendor']if a.project_cache else[])),php_image,'php','-d','memory_limit=768M','-S','0.0.0.0:8080','-t','/web'])
 # Docker's internal network deliberately has no host-published ports. Forward only
 # this loopback fixture server through docker exec; neither container can reach the host.
 (web/'request.php').write_text('''<?php
$r=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$ctx=stream_context_create(['http'=>['method'=>$r['method'],'header'=>implode("\\r\\n",$r['headers']), 'content'=>base64_decode($r['body']),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>30]]);
$body=file_get_contents('http://127.0.0.1:8080'.$r['path'],false,$ctx);
echo json_encode(['headers'=>$http_response_header??[],'body'=>base64_encode($body===false?'':$body)],JSON_THROW_ON_ERROR);
''')
 if a.promotion_control:(web/'request.php').write_text((web/'request.php').read_text().replace("'timeout'=>30","'timeout'=>110"))
 class Proxy(http.server.BaseHTTPRequestHandler):
  def handle_one_request(self):
   try:super().handle_one_request()
   except (BrokenPipeError,ConnectionResetError):pass
  def do_OPTIONS(self): self.forward()
  def do_CONNECT(self): self.send_error(403,'Only the disposable HTTP origin is allowed')
  def do_GET(self): self.forward()
  def do_POST(self): self.forward()
  def do_HEAD(self): self.forward()
  def log_message(self,*args): pass
  def forward(self):
   try:
    if a.performance and self.headers.get('X-Phase8-Audit')=='1' and self.command not in ['GET','HEAD']:self.send_error(403,'Audit is read-only');return
    parsed=urllib.parse.urlsplit(self.path)
    if parsed.scheme:
     if parsed.scheme+'://'+parsed.netloc != base: self.send_error(403,'Only the disposable origin is allowed');return
     self.path=parsed.path+('?' + parsed.query if parsed.query else '')
    if self.headers.get('Host') != urllib.parse.urlsplit(base).netloc:self.send_error(403,'Wrong origin');return
    if a.promotion_control and any(part in urllib.parse.unquote(self.path).split('?')[0].split('/') for part in ['browser-fixture.json','request.php','install.php','project-install.php','assertions.php','wp-config.php','phase2-control']):self.send_error(403);return
    if any(part in self.path.split('?')[0].split('/') for part in ['node_modules','.git','.env','auth.json']): self.send_error(403);return
    body=self.rfile.read(int(self.headers.get('Content-Length','0')))
    headers=[k+': '+v for k,v in self.headers.items() if k.lower() not in ['connection','accept-encoding','content-length']]
    data={'method':self.command,'path':self.path,'headers':headers,'body':base64.b64encode(body).decode()}
    result=json.loads(run(['docker','exec','-i',app,'php','/web/request.php'],input=json.dumps(data)))
    hs=result['headers'];self.send_response(int(hs[0].split()[1]))
    for h in hs[1:]:
     k,sep,val=h.partition(':')
     if sep and k.lower() not in ['connection','transfer-encoding','content-length']:self.send_header(k,val.strip())
    data=base64.b64decode(result['body']);self.send_header('Content-Length',str(len(data)));self.end_headers();
    if self.command!='HEAD':self.wfile.write(data)
   except (BrokenPipeError,ConnectionResetError):
    # Browser navigation cancellation is a transport event, never a successful test.
    pass
   except Exception as error:
    try:self.send_error(502,str(error))
    except (BrokenPipeError,ConnectionResetError):pass
 server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Proxy)
 threading.Thread(target=server.serve_forever,daemon=True).start()
 base='http://127.0.0.1:'+str(server.server_port)
 run(['docker','exec','-e','FIXTURE_BASE='+base,app,'php','/web/install.php'])
 if a.project_cache:
  shutil.copy2(plugin/'tests/isolated/project-install.php',web/'project-install.php')
  log=run(['docker','exec','-e','FIXTURE_BASE='+base,app,'php','-d','memory_limit=768M','/web/project-install.php'])
  log+=run(['docker','exec','-e','FIXTURE_BASE='+base,'-e','PROJECT_SEED=1',app,'php','-d','memory_limit=768M','/web/project-install.php'])
  (a.output/'project-install.log').write_text(log)
  if a.image_editor:
   run(['docker','exec',app,'php','-r',"require '/web/wp-load.php';if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong editor fixture DB');update_option('options_enable_webp_generation',true);"])
  if a.build_development:
   scan_code="require '/web/wp-load.php';if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong development scan DB');echo wp_json_encode(Timberland\\Framework\\IconScan::scan());"
   scan=run(['docker','exec',app,'php','-r',scan_code]);json.loads(scan);scan_file=a.output/'development-icon-scan.json';scan_file.write_text(scan)
   code,built_out,built_err,outer_hit=build_budget.supervised(['python3',str(plugin/'tests/isolated/build-development.py')],env={**os.environ,'TIMBERLAND_ICON_SCAN':str(scan_file.resolve()),pdesc.ENV:str(a.project_descriptor.resolve())});built=built_out+built_err;(a.output/'development-build.log').write_text(built)
   if code!=0 or outer_hit:raise RuntimeError('Development build failed (exit %s%s)\n'%(code,'; the OUTER budget was hit' if outer_hit else '')+built[-4000:])
  if os.environ.get('PHASE10_GENERATED_CHILD'):
   shutil.copy2(plugin/'tests/isolated/phase10-fixture.php',content/'mu-plugins/phase10-fixture.php')
   scan_code="require '/web/wp-load.php';if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong icon-scan DB');$old=get_stylesheet();switch_theme('phase10-child');$scan=Timberland\\Framework\\IconScan::scan();switch_theme($old);echo wp_json_encode($scan);"
   scan=run(['docker','exec',app,'php','-r',scan_code]);json.loads(scan);scan_file=a.output/'generated-icon-scan.json';scan_file.write_text(scan)
   import importlib.util
   build_spec=importlib.util.spec_from_file_location('isolated_build',framework/'src/tools/isolated-build.py');build_module=importlib.util.module_from_spec(build_spec);build_spec.loader.exec_module(build_module)
   build_root=child.parents[2]
   parent_package=child.parent/desc.parent/'package.json';package_bytes=parent_package.read_bytes();package_stat=parent_package.stat();package=json.loads(package_bytes);package.setdefault('timberland',{})['childTheme']=child.name;parent_package.write_text(json.dumps(package,indent=2)+'\n')
   # Stage the actual native scan at the supported per-theme scan paths.
   for generated_theme in [parent_package.parent,child]:
    icon_dir=generated_theme/'tests/icons';icon_dir.mkdir(parents=True,exist_ok=True);(icon_dir/'stored-values.json').write_text(scan)
   generated_driver="const {spawnSync}=require('node:child_process');for(const cwd of "+json.dumps(['/build/project/'+str(parent_package.parent.relative_to(build_root)),'/build/project/'+str(child.relative_to(build_root))])+"){const r=spawnSync('npm',['run','build:prod'],{cwd,env:process.env,stdio:'inherit'});if(r.status!==0)process.exit(r.status||1)}"
   from installed_build_input import prepared_framework
   framework_cache=(plugin.parent/'framework/node_modules').resolve(strict=True)
   try:
    with prepared_framework(framework,parent_package.parent,framework_cache,'installed-package'if a.installed_framework else'runtime-projection'if a.runtime_framework else'source-checkout',vendor_path=desc.vendor_path)as(build_framework,input_provenance):
     input_provenance['installed_package_selected']=a.installed_framework is not None
     (a.output/'generated-build-input.json').write_text(json.dumps(input_provenance,indent=2)+'\n')
     build_receipt=build_module.run_build(build_root,build_framework,build_root,['node','-e',generated_driver],environment={'TIMBERLAND_ICON_SCAN':str(scan_file.resolve()),'TIMBERLAND_ACTIVE_STYLESHEET':child.name},dependency_roots=[(parent_package.parent/'node_modules').resolve(strict=True),(child/'node_modules').resolve(strict=True),framework_cache],output=a.output/'generated-build.log',budget_seconds=build_budget.load()['end_to_end_seconds'])
     build_receipt['input_provenance']=input_provenance
   finally:parent_package.write_bytes(package_bytes);os.utime(parent_package,ns=(package_stat.st_atime_ns,package_stat.st_mtime_ns))
   (a.output/'generated-build-isolation.json').write_text(json.dumps(build_receipt,indent=2)+'\n')
   built_parent=child.parent/desc.parent
   # Generated-child artifacts stay in their own project until its separate smoke phase.
   shutil.copytree(child,content/'themes/phase10-child',dirs_exist_ok=True,ignore=shutil.ignore_patterns('node_modules','.git','.webpack-cache'))
  if not (a.catalogue_only or a.development_project or a.editing or a.handoff):
   shutil.copy2(plugin/'tests/isolated/project-smoke.php',web/'project-smoke.php')
   log+=run(['docker','exec','-e','FIXTURE_BASE='+base,app,'php','-d','memory_limit=768M','-d','display_errors=stderr','-d','error_reporting=-1','/web/project-smoke.php'])
   (a.output/'project-install.log').write_text(log)
   sql_probe=r'''$s=json_decode(file_get_contents('/control/secret.json'),true);$db=new mysqli('db',$s['database_user'],$s['database_password'],'phase2_test');if(!$db->query('SELECT COUNT(*) FROM p2_options'))throw new RuntimeException('SELECT failed');try{$db->query('UPDATE p2_options SET option_value=option_value WHERE 1=0');throw new RuntimeException('Collector unexpectedly has write access');}catch(mysqli_sql_exception $e){if($e->getCode()!==1142)throw $e;}echo 'PASS: collector SELECT works and UPDATE permission is denied'.PHP_EOL;'''
   log+=run(['docker','exec',collector,'php','-r',sql_probe])
   (a.output/'project-install.log').write_text(log)
  if a.layout_project:
   source=a.layout_project/'wp-content/themes'/desc.child
   for name in ['page-template-phase-10-acceptance-layout.php', 'src/templates/pages/page-template-phase-10-acceptance-layout.twig', 'page-phase-acceptance-slug.php', 'single-acceptance-book.php', 'archive-acceptance-book.php', 'src/templates/pages/page-phase-acceptance-slug.twig', 'src/templates/pages/single-acceptance-book.twig', 'src/templates/pages/archive-acceptance-book.twig']:
    target=content/'themes'/desc.child/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(source/name,target)
   shutil.copy2(plugin/'tests/isolated/layout-provenance.php',content/'mu-plugins/phase10-layout.php')
   shutil.copy2(plugin/'tests/isolated/layout-fixture.php',web/'layout-fixture.php')
   (a.output/'layout-native.json').write_text(run(['docker','exec',app,'php','/web/layout-fixture.php']))
  if a.webp:
   shutil.copy2(plugin/'tests/isolated/webp-fixture.php',web/'webp-fixture.php')
   (a.output/'webp-native.json').write_text(run(['docker','exec',app,'php','/web/webp-fixture.php']))
  browser_script='project-browser.cjs'
  if a.handoff:browser_script='handoff-browser.cjs'
  if a.webp:browser_script='webp-browser.cjs'
  if a.layout_project:browser_script='layout-browser.cjs'
  if a.catalogue_only:
   shutil.copy2(plugin/'tests/isolated/catalogue-fixture.php',web/'wp-content/mu-plugins/catalogue-fixture.php')
   browser_script='catalogue-browser.cjs'
  if a.development_project:
   shutil.copy2(plugin/'tests/isolated/development-fixture.php',web/'wp-content/mu-plugins/development-fixture.php')
   browser_script='development-browser.cjs'
   if a.handoff_chain:
    scan_code="require '/web/wp-load.php';if(DB_HOST!=='db'||DB_NAME!=='phase2_test'||get_option('taipb_disposable_job')!==TAIPB_DISPOSABLE_JOB)throw new RuntimeException('Wrong development scan DB');echo wp_json_encode(Timberland\\Framework\\IconScan::scan());"
    scan=run(['docker','exec',app,'php','-r',scan_code]);json.loads(scan);(a.output/'chain-icon-scan.json').write_text(scan)
    shutil.copy2(plugin/'tests/isolated/handoff-chain-fixture.php',web/'wp-content/mu-plugins/handoff-chain-fixture.php')
    browser_script='handoff-chain.cjs'
  if a.template_lock:
   shutil.copy2(plugin/'tests/isolated/template-lock-fixture.php',web/'wp-content/mu-plugins/template-lock-fixture.php')
   browser_script='template-lock-entry.cjs'
  if a.editing:
   shutil.copy2(plugin/'tests/isolated/editing-fixture.php',web/'wp-content/mu-plugins/editing-fixture.php')
   browser_script='review-entry.cjs'if a.review else'editing-browser.cjs'
   if a.review:
    shutil.copy2(plugin/'tests/isolated/review-fixture.php',web/'wp-content/mu-plugins/review-fixture.php')
    shutil.copy2(plugin/'tests/isolated/review-markers.php',web/'review-markers.php')
    (a.output/'native-marker-controls.log').write_text(run(['docker','exec','-e','FIXTURE_BASE='+base,app,'php','/web/review-markers.php']))
  if a.performance:
   shutil.copy2(plugin/'tests/isolated/performance-fixture.php',web/'wp-content/mu-plugins/performance-fixture.php')
   browser_script='performance-entry.cjs'
  if a.promotion_control:
   shutil.copy2(plugin/'tests/isolated/promotion-fixture.php',web/'wp-content/mu-plugins/promotion-fixture.php')
   browser_script='promotion-adapters-entry.mjs'if os.environ.get('PHASE9_ADAPTER_ONLY')else'promotion-entry.mjs'
  # Only synthetic credentials/IDs are returned by this fixture, never a real site's data.
  fixture=str(web/'browser-fixture.json')
 else:
  log=run(['docker','exec','-e','FIXTURE_BASE='+base,app,'php','/web/assertions.php'])
  browser_script='browser.cjs';fixture=str(web/'browser-fixture.json')
 if a.promotion_control:
  protected_fixture=a.promotion_control.parent/'host-fixture.json';shutil.move(web/'browser-fixture.json',protected_fixture);fixture=str(protected_fixture)
 (a.output/'wordpress-assertions.log').write_text(log)
 env={**os.environ,'PHASE2_BROWSER_EXECUTABLE':browser_executable,'CHROME_PATH':browser_executable,'PHASE2_RUNTIME_FRAMEWORK':str(framework)if a.runtime_framework else'','PHASE2_INSTALLED_FRAMEWORK':str(framework)if a.installed_framework else'','PHASE2_RUNTIME_PLUGIN_VENDOR':str(runtime_vendor)if runtime_vendor else'','PHASE9_DB':db,'PHASE9_APP':app,'PHASE9_COLLECTOR':collector,'PHASE9_JOB':job,'PHASE9_CONTROL':str(a.promotion_control.resolve())if a.promotion_control else'','PHASE6_REVIEW':'1'if a.review else '0','PHASE2_BASE':base,'PHASE2_FIXTURE':fixture,'PHASE2_OUTPUT':str(a.output.resolve()),'TAIPB_PROJECT_RUNTIME':str(runtime_view)if desc else '','TAIPB_PROJECT_CACHE':str(a.project_cache.resolve())if a.project_cache else '','PHASE2_PROJECT_WEB':str(web), 'PHASE2_PROJECT_REFERENCES':str(references), 'TAIPB_ISOLATED_PROXY':base,'PHASE4_DEVELOPMENT_PROJECT':str(a.development_project.resolve()) if a.development_project else '','PHASE_CHAIN_SCAN':str((a.output/'chain-icon-scan.json').resolve()) if a.handoff_chain else ''}
 browser=run(['node',str(plugin/'tests/isolated'/browser_script)],env=env);(a.output/'browser.log').write_text(browser)
 if a.promotion_control and not os.environ.get('PHASE9_ADAPTER_ONLY'):
  adapter_browser=run(['node',str(plugin/'tests/isolated/promotion-adapters-entry.mjs')],env={**env,'PHASE9_SEEDED':'1'});(a.output/'adapters-browser.log').write_text(adapter_browser);browser+=adapter_browser
 if os.environ.get('PHASE10_GENERATED_CHILD'):
  shutil.copytree(built_parent/'dist',content/'themes'/desc.parent/'dist',dirs_exist_ok=True)
  runtime_package=content/'themes'/desc.parent/'package.json';selected=json.loads(runtime_package.read_text());selected.setdefault('timberland',{})['childTheme']='phase10-child';runtime_package.write_text(json.dumps(selected,indent=2)+'\n')
  scaffold=run(['node',str(plugin/'tests/isolated/phase10-generated-child.mjs')],env=env);(a.output/'generated-child.log').write_text(scaffold)
 logs=run(['docker','exec',app,'sh','-c','if [ -f /tmp/wordpress.log ]; then cat /tmp/wordpress.log; fi']);(a.output/'wordpress-errors.log').write_text(logs)
 import importlib.util
 audit_module=importlib.util.spec_from_file_location('phase2_log_audit',plugin/'tests/isolated/log-audit.py');log_audit=importlib.util.module_from_spec(audit_module);audit_module.loader.exec_module(log_audit)
 audited=log_audit.audit(logs);(a.output/'log-audit.json').write_text(json.dumps(audited,indent=2)+'\n')
 if audited['unexpected']:raise RuntimeError('WordPress log audit failed; see log-audit.json for retained diagnostics')
 (a.output/'result.json').write_text(json.dumps({'ok':True,'scope':'actual copied parent/child/framework/plugin code; synthetic data' if a.project_cache else 'synthetic WordPress core / real REST and template pipeline','wordpress_assertions':log.count('PASS:'),'browser':browser.strip()},indent=2)+'\n')
 print(log+browser)
finally:
 if server: server.shutdown();server.server_close()
 try:
  logs=run(['docker','exec',app,'sh','-c','if [ -f /tmp/wordpress.log ]; then cat /tmp/wordpress.log; fi'])
  (a.output/'wordpress-errors.log').write_text(logs)
  import importlib.util
  spec=importlib.util.spec_from_file_location('audit_final',plugin/'tests/isolated/log-audit.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
  (a.output/'log-audit.json').write_text(json.dumps(module.audit(logs),indent=2)+'\n')
 except Exception: pass
 if a.promotion_control:
  for name,container in [('app',app),('database',db)]:
   diagnostic=subprocess.run(['docker','logs',container],text=True,capture_output=True);(a.output/(name+'-container.log')).write_text(diagnostic.stdout+diagnostic.stderr)
  states=subprocess.run(['docker','inspect','--format','{{json .State}}',app,collector,db],text=True,capture_output=True);(a.output/'runtime-state.jsonl').write_text(states.stdout)
  processes=subprocess.run(['docker','exec',db,'sh','-c',"MYSQL_PWD=\"$MYSQL_ROOT_PASSWORD\" exec mysql -uroot --batch -e 'SELECT ID,USER,COMMAND,TIME,STATE FROM information_schema.PROCESSLIST'"],text=True,capture_output=True);(a.output/'database-processes.log').write_text(processes.stdout+processes.stderr)
 if a.project_cache:
  diagnostic=subprocess.run(['docker','logs',collector],text=True,capture_output=True);(a.output/'collector.log').write_text(diagnostic.stdout+diagnostic.stderr)
 for container in [app,collector,db]: subprocess.run(['docker','rm','-f',container],capture_output=True)
 subprocess.run(['docker','network','rm',net],capture_output=True)
 shutil.rmtree(scratch)
