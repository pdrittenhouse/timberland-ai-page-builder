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

// Deterministic race seams for the save boundary (GuardedSave): a SECOND database connection acts exactly at the check/write boundary.
//   before-lock : a human write commits after the guard's unlocked pre-check and before it takes the row lock (the guard must refuse, losing nothing)
//   after-check : the guard holds the row lock; a second connection must not be able to write until the guarded save has finished (it times out on the lock)
function phase4_race_db(): mysqli
{
 mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
 return new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
}
add_action('taipb_guarded_save_before_lock', static function ($id) {
 if (get_option('phase4_race') !== 'before-lock') {
  return;
 }
 global $wpdb;
 $db = phase4_race_db();
 $db->query('UPDATE ' . $wpdb->posts . " SET post_content = CONCAT(post_content, '<!-- raced human edit -->') WHERE ID = " . (int) $id);
 $db->close();
 update_option('phase4_race_result', ['mode' => 'before-lock', 'wrote' => true], false);
});
add_action('taipb_guarded_save_after_check', static function ($id) {
 if (get_option('phase4_race') !== 'after-check') {
  return;
 }
 global $wpdb;
 $db = phase4_race_db();
 $db->query('SET SESSION innodb_lock_wait_timeout = 1');
 $result = ['mode' => 'after-check'];
 try {
  $db->query('UPDATE ' . $wpdb->posts . " SET post_content = 'would be a lost update' WHERE ID = " . (int) $id);
  $result['blocked'] = false;
 } catch (mysqli_sql_exception $e) {
  $result['blocked'] = 1205 === $e->getCode();
  $result['errno'] = $e->getCode();
 }
 $db->close();
 update_option('phase4_race_result', $result, false);
});
add_action('rest_api_init', static function () {
 register_rest_route('phase4-fixture/v1', '/race', ['methods' => 'POST', 'permission_callback' => static fn() => current_user_can('manage_options'), 'callback' => static function (WP_REST_Request $r) {
  $mode = (string) $r['mode'];
  if (!in_array($mode, ['off', 'before-lock', 'after-check'], true)) {
   throw new RuntimeException('unknown race mode');
  }
  update_option('phase4_race', $mode, false);
  delete_option('phase4_race_result');
  return ['mode' => $mode];
 }]);
 register_rest_route('phase4-fixture/v1', '/race-result', ['methods' => 'GET', 'permission_callback' => static fn() => current_user_can('manage_options'), 'callback' => static fn() => ['result' => get_option('phase4_race_result', null)]]);
});


// Fault injection for the TRANSACTION lifecycle of a guarded save (disposable project only). The faults act on the real SQL statements of a real save:
//   commit-false : the statement `COMMIT` is replaced by invalid SQL, so wpdb->query('COMMIT') really returns false; the guard's ROLLBACK is the real one
//   update-fail  : the UPDATE of the post row's content is replaced by invalid SQL, so core's own write fails after the guard took the row lock
// Reading the flag from inside a `query` filter must not recurse into the filter.
add_filter('query', static function ($sql) {
 static $busy = false;
 if ($busy) {
  return $sql;
 }
 $busy = true;
 $fault = get_option('phase4_tx_fault', 'off');
 $busy = false;
 if ('off' === $fault || !is_string($fault)) {
  return $sql;
 }
 global $wpdb;
 $statement = trim($sql);
 if ('commit-false' === $fault && 'COMMIT' === $statement) {
  return 'COMMIT_FAULT_INJECTED_BY_FIXTURE';
 }
 if ('update-fail' === $fault && preg_match('/^UPDATE\s+`?' . preg_quote($wpdb->posts, '/') . '`?\s+SET\s.*`post_content`\s*=/is', $statement)) {
  return 'UPDATE_FAULT_INJECTED_BY_FIXTURE';
 }
 return $sql;
});
// What THIS request itself sees right after a failed commit (before any new request could re-read the database): the object caches must not hold the rolled-back write.
add_filter('rest_request_after_callbacks', static function ($response, $handler, $request) {
 if ('commit-false' !== get_option('phase4_tx_fault', 'off') || !($request instanceof WP_REST_Request) || !is_numeric($request->get_param('id'))) {
  return $response;
 }
 $id = (int) $request->get_param('id');
 $row = TimberlandAIPageBuilder\HandoffWorkflow::current()->pending($id);
 update_option('phase4_tx_observed', ['post_content_sha256' => hash('sha256', (string) get_post($id)->post_content), 'generation_state_present' => metadata_exists('post', $id, TimberlandAIPageBuilder\GenerationReceipt::STATE),
  'pending' => null !== $row, 'approved' => null !== $row && is_array($row['approval'] ?? null),
  'live_receipts' => array_values(array_filter((array) get_post_meta($id, '_taipb_pending_generation', true), static fn($rc) => is_string($rc) && false !== get_transient('taipb_generation_' . $rc)))], false);
 return $response;
}, 20, 3);
add_action('rest_api_init', static function () {
 register_rest_route('phase4-fixture/v1', '/tx-fault', ['methods' => 'POST', 'permission_callback' => static fn() => current_user_can('manage_options'), 'callback' => static function (WP_REST_Request $r) {
  $mode = (string) $r['mode'];
  if (!in_array($mode, ['off', 'commit-false', 'update-fail'], true)) {
   throw new RuntimeException('unknown fault');
  }
  update_option('phase4_tx_fault', $mode, false);
  delete_option('phase4_tx_observed');
  return ['mode' => $mode];
 }]);
 register_rest_route('phase4-fixture/v1', '/tx-observed', ['methods' => 'GET', 'permission_callback' => static fn() => current_user_can('manage_options'), 'callback' => static fn() => ['result' => get_option('phase4_tx_observed', null)]]);
 // A guarded save INSIDE the enclosing transaction ProjectEditing owns (its real, private transaction()): the owner fails, either by throwing after the save or because its own COMMIT fails.
 register_rest_route('phase4-fixture/v1', '/tx-outer', ['methods' => 'POST', 'permission_callback' => static fn() => current_user_can('manage_options'), 'callback' => static function (WP_REST_Request $r) {
  $id = (int) $r['post_id'];
  $markup = (string) $r['markup'];
  $mode = (string) $r['mode'];
  if (!in_array($mode, ['throw', 'commit-false'], true)) {
   throw new RuntimeException('unknown mode');
  }
  update_option('phase4_tx_fault', 'commit-false' === $mode ? 'commit-false' : 'off', false);
  $method = new ReflectionMethod(TimberlandAIPageBuilder\ProjectEditing::class, 'transaction');
  $error = null;
  $saved = null;
  try {
   $method->invoke(null, static function () use ($id, $markup, $mode, &$saved): array {
    $result = wp_update_post(wp_slash(['ID' => $id, 'post_content' => $markup]), true);
    if (is_wp_error($result) || !$result) {
     throw new RuntimeException('the guarded save inside the owner transaction failed: ' . (is_wp_error($result) ? $result->get_error_message() : 'no id'));
    }
    $saved = ['content_sha256_inside' => hash('sha256', (string) get_post($id)->post_content), 'generation_state_inside' => metadata_exists('post', $id, TimberlandAIPageBuilder\GenerationReceipt::STATE),
     'pending_inside' => null !== TimberlandAIPageBuilder\HandoffWorkflow::current()->pending($id)];
    if ('throw' === $mode) {
     throw new RuntimeException('owner failure after the guarded save');
    }
    return ['ok' => true];
   });
  } catch (Throwable $e) {
   $error = $e->getMessage();
  }
  update_option('phase4_tx_fault', 'off', false);
  $row = TimberlandAIPageBuilder\HandoffWorkflow::current()->pending($id);
  return ['error' => $error, 'inside' => $saved, 'after' => ['post_content_sha256' => hash('sha256', (string) get_post($id)->post_content), 'generation_state_present' => metadata_exists('post', $id, TimberlandAIPageBuilder\GenerationReceipt::STATE),
   'pending' => null !== $row, 'approved' => null !== $row && is_array($row['approval'] ?? null)]];
 }]);
});

// Nested saves and receipt expiry (disposable project only). The nested saves are REAL wp_update_post() calls made by a save_post handler from INSIDE a guarded save, through real
// WordPress hooks; the plugin under test is not told about them. Receipt expiry is the receipt's one-hour transient being gone (deleted here instead of waiting an hour).
add_action('save_post', static function ($postId) {
 static $done = false;
 $arm = get_option('phase4_nested', null);
 if ($done || !is_array($arm) || (int) ($arm['trigger'] ?? 0) !== (int) $postId || wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
  return;
 }
 $done = true;
 $results = [];
 foreach ((array) ($arm['updates'] ?? []) as $update) {
  $result = wp_update_post(wp_slash(['ID' => (int) $update['id'], 'post_content' => (string) $update['content']]), true);
  $results[] = ['id' => (int) $update['id'], 'code' => is_wp_error($result) ? $result->get_error_code() : 'ok'];
 }
 $GLOBALS['phase4_nested_results'] = $results;
}, 20, 1);
add_filter('rest_request_after_callbacks', static function ($response) {
 if (isset($GLOBALS['phase4_nested_results'])) {
  update_option('phase4_nested_result', $GLOBALS['phase4_nested_results'], false);
  unset($GLOBALS['phase4_nested_results']);
 }
 return $response;
}, 30, 1);
add_action('rest_api_init', static function () {
 $admin = static fn() => current_user_can('manage_options');
 register_rest_route('phase4-fixture/v1', '/nested-arm', ['methods' => 'POST', 'permission_callback' => $admin, 'callback' => static function (WP_REST_Request $r) {
  update_option('phase4_nested', ['trigger' => (int) $r['trigger'], 'updates' => (array) $r['updates']], false);
  delete_option('phase4_nested_result');
  return ['armed' => true];
 }]);
 register_rest_route('phase4-fixture/v1', '/nested-disarm', ['methods' => 'POST', 'permission_callback' => $admin, 'callback' => static function () {
  delete_option('phase4_nested');
  return ['armed' => false];
 }]);
 register_rest_route('phase4-fixture/v1', '/nested-result', ['methods' => 'GET', 'permission_callback' => $admin, 'callback' => static fn() => ['result' => get_option('phase4_nested_result', null)]]);
 register_rest_route('phase4-fixture/v1', '/post-info', ['methods' => 'GET', 'permission_callback' => $admin, 'callback' => static function (WP_REST_Request $r) {
  $id = (int) $r['post_id'];
  return ['content_sha256' => hash('sha256', (string) get_post($id)->post_content), 'status' => get_post($id)->post_status, 'revisions' => count(wp_get_post_revisions($id))];
 }]);
 // A SECOND real editor with their own application password, so a native test can issue separate authenticated requests as two different users.
 register_rest_route('phase4-fixture/v1', '/second-editor', ['methods' => 'POST', 'permission_callback' => $admin, 'callback' => static function (WP_REST_Request $r) {
  $login = 'chain-editor-b';
  $user = get_user_by('login', $login);
  $id = $user ? $user->ID : wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(32), 'role' => 'editor', 'user_email' => 'chain-editor-b@example.invalid']);
  if (is_wp_error($id)) {
   throw new RuntimeException($id->get_error_message());
  }
  [$password] = WP_Application_Passwords::create_new_application_password((int) $id, ['name' => 'chain-' . bin2hex(random_bytes(4))]);
  return ['id' => (int) $id, 'user' => $login, 'password' => $password, 'admin_id' => get_current_user_id()];
 }]);
 // Observation only: the durable per-post offer record (owner, hash, count; never the blocks) and whether each owner's receipt transient is still live.
 register_rest_route('phase4-fixture/v1', '/ledger', ['methods' => 'GET', 'permission_callback' => $admin, 'callback' => static function (WP_REST_Request $r) {
  $id = (int) $r['post_id'];
  $ledger = get_post_meta($id, '_taipb_generation_ledger', true);
  $out = [];
  foreach (is_array($ledger) ? $ledger : [] as $receipt => $row) {
   $out[] = ['receipt' => (string) $receipt, 'user_id' => $row['user_id'] ?? null, 'blocks_sha256' => $row['blocks_sha256'] ?? null, 'transient_live' => false !== get_transient('taipb_generation_' . $receipt)];
  }
  return ['post_id' => $id, 'entries' => $out];
 }]);
 // S12: an AMBIGUOUS owner record. The disposable site's stored per-user pending-handoff option is made malformed (a present scalar record, or a malformed whole option) and
 // restored; the owner's state is read through the REAL production classification, never by switching the current user.
 register_rest_route('phase4-fixture/v1', '/owner-state', ['methods' => 'POST', 'permission_callback' => $admin, 'callback' => static function (WP_REST_Request $r) {
  $user = (int) $r['user_id']; $post = (int) $r['post_id']; $mode = (string) $r['mode'];
  $option = 'taipb_handoff_pending'; $backup = 'phase4_chain_owner_backup_' . $user;
  if ('malform-target' === $mode || 'malform-option' === $mode) {
   if (false === get_option($backup, false)) { update_option($backup, ['value' => get_user_option($option, $user)], false); }
   $stored = get_user_option($option, $user);
   update_user_option($user, $option, 'malform-option' === $mode ? 'garbage-not-an-array' : array_merge(is_array($stored) ? $stored : [], ['p' . $post => 'malformed persisted handoff row']));
  } elseif ('restore' === $mode) {
   $kept = get_option($backup, false);
   if (is_array($kept)) { update_user_option($user, $option, $kept['value']); delete_option($backup); }
  }
  return ['mode' => $mode, 'owner_state' => TimberlandAIPageBuilder\HandoffWorkflow::current()->owner_state($user, $post), 'stored_type' => gettype(get_user_option($option, $user)), 'current_user_unchanged' => get_current_user_id()];
 }]);
 register_rest_route('phase4-fixture/v1', '/expire-receipt', ['methods' => 'POST', 'permission_callback' => $admin, 'callback' => static function (WP_REST_Request $r) {
  $receipt = (string) $r['receipt'];
  return ['expired' => preg_match('/^[a-f0-9]{48}$/D', $receipt) && delete_transient('taipb_generation_' . $receipt)];
 }]);
});
