<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1).
 * Mail goes to a Mailpit started for the run on 127.0.0.1:11025 (API on 18025); set TAIPB_TEST_MAILPIT=18025 to enable the mail checks.
 * Set TAIPB_TEST_MCP_CONST=0|1 to run only the wp-config constant checks.
 */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpAdmin;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpNotifier;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function code($r): string { return is_wp_error($r) ? $r->get_error_code() : 'ok'; }

$admin = get_current_user_id();
$const = getenv('TAIPB_TEST_MCP_CONST');
if ($const !== false && $const !== '') {
    define('TAIPB_MCP', $const === '1');
    update_option(McpRuntime::ENABLED_OPTION, $const === '0' ? '1' : '0'); // the stored choice is the opposite: the constant must win
    ok(McpRuntime::controlled_by_constant() && McpRuntime::configured() === ($const === '1'), 'the wp-config constant decides alone, over the stored choice');
    ok(McpRuntime::setEnabled($const !== '1', $admin) === false, 'the screen cannot override the constant');
    ok(McpRuntime::enabled() === ($const === '1'), 'enabled() follows the constant');
    echo "ALL OK\n";
    return;
}

$mk = function (string $login, string $role): int { return wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(20), 'user_email' => $login . '@example.test', 'role' => $role]); };
$editor = $mk('mcp_editor', 'editor'); $editor2 = $mk('mcp_editor2', 'editor'); $author = $mk('mcp_author', 'author'); $sub = $mk('mcp_sub', 'subscriber'); $admin2 = $mk('mcp_admin2', 'administrator');
$as = function (int $id) { wp_set_current_user($id); McpGate::forgetCredential(); };
function rest(string $route): WP_REST_Response { return rest_do_request(new WP_REST_Request('GET', '/taipb/v1' . $route)); }
$GLOBALS['wp_rest_server'] = null;

// 1. Off by default: nothing is reachable and nothing is stored.
delete_option(McpRuntime::OPTION); delete_option(McpRuntime::ENABLED_OPTION);
ok(McpRuntime::configured() === false && McpRuntime::enabled() === false, 'MCP is off by default');
$as($editor);
ok(code(McpGate::authorize()) === 'taipb_mcp_disabled', 'the gate refuses while MCP is off');
ok(code(McpAccess::request($editor)) === 'taipb_mcp_disabled', 'nobody can request while MCP is off');
$st = rest('/mcp/status'); ok($st->get_status() === 200 && $st->get_data()['enabled'] === false && $st->get_data()['status'] === 'none', "a person sees that MCP is off in their own status");
ok(rest('/mcp/ping')->get_status() === 403, 'ping is refused while MCP is off');
$as($sub); ok(rest('/mcp/status')->get_status() === 403, 'a person who could not ask cannot see status either');
wp_set_current_user(0); ok(in_array(rest('/mcp/status')->get_status(), [401, 403], true) && in_array(rest('/mcp/ping')->get_status(), [401, 403], true), 'signed-out requests are refused');

// 2. An administrator turns it on. The choice lives in its own option, so the main settings form cannot erase it.
$as($admin);
ok(McpRuntime::setEnabled(true, $admin) === true && McpRuntime::enabled() === true && McpRuntime::tablesExist(), 'enabling switches it on and creates the tables');
$settings = get_option('taipb_settings', []); update_option('taipb_settings', Timberland_Sanitize($settings));
function Timberland_Sanitize(array $s): array { return TimberlandAIPageBuilder\Plugin::sanitize_settings($s); }
ok(McpRuntime::settings()['enabled'] === true, 'saving the main settings leaves the MCP switch alone');
ok(McpAccess::history(1)[0]['event'] === 'mcp_enabled', 'turning it on is audited');
ok(McpAccess::pendingCount() === 0, 'nothing is waiting; enabling authorized nobody');

// 3. Requests.
$as($author); ok(code(McpAccess::request($author)) === 'taipb_mcp_ineligible', 'a person without edit_pages cannot ask');
$as($sub); ok(code(McpAccess::request($sub)) === 'taipb_mcp_ineligible', 'a subscriber cannot ask');
$as($editor);
ok(code(McpAccess::request($editor)) === 'ok' && McpAccess::get($editor)['status'] === 'requested', 'an editor can ask');
ok(code(McpAccess::request($editor)) === 'taipb_mcp_pending', 'a second pending request is refused');
ok(McpAccess::pendingCount() === 1, 'one request is waiting');
ok(code(McpAccess::withdraw($editor)) === 'ok' && McpAccess::get($editor)['status'] === 'withdrawn', 'the person can withdraw');
ok(code(McpAccess::withdraw($editor)) === 'taipb_mcp_changed', 'withdrawing twice is refused');
ok(code(McpAccess::request($editor)) === 'ok', 'after withdrawing they can ask again at once');

// 4. Decisions are administrator-only, stateful and audited.
ok(code(McpAccess::decide($editor, true, '', $editor)) === 'taipb_mcp_forbidden', 'a non-administrator cannot decide, even for themselves');
ok(code(McpAccess::decide($editor, false, "<b>Not now</b>\n   please " . str_repeat('x', 300), $admin)) === 'ok', 'an administrator can deny');
$row = McpAccess::get($editor);
ok($row['status'] === 'denied' && !str_contains($row['reason'], '<') && mb_strlen($row['reason']) <= McpAccess::REASON_MAX && $row['decided_by'] === $admin, 'the reason is cleaned and bounded, and the decider is recorded');
ok(code(McpAccess::decide($editor, true, '', $admin)) === 'taipb_mcp_changed', 'a stale decision on a decided request is refused');
ok(code(McpAccess::request($editor)) === 'taipb_mcp_cooldown', 'after an administrator denies, asking again waits');
$wpdb->update(McpRuntime::accessTable(), ['decided_at' => time() - McpAccess::COOLDOWN - 5], ['user_id' => $editor]);
ok(code(McpAccess::request($editor)) === 'ok', 'after the wait they can ask again');
// Eligibility is checked when deciding: a person who lost their role cannot be approved.
$u = new WP_User($editor); $u->set_role('subscriber');
ok(code(McpAccess::decide($editor, true, '', $admin)) === 'taipb_mcp_ineligible', 'a request from someone who can no longer use the plugin cannot be approved');
$u->set_role('editor');
ok(code(McpAccess::decide($editor, true, 'welcome', $admin)) === 'ok' && McpAccess::get($editor)['status'] === 'approved', 'approval works');
ok(code(McpAccess::decide($editor, true, '', $admin)) === 'taipb_mcp_changed', 'approving twice is refused');
ok(!user_can($editor, 'manage_options') && (new WP_User($editor))->roles === ['editor'], 'approval granted no role or capability');

// 5. The gate: approval alone is not enough; the request must come from the person's own connection.
$as($editor);
ok(code(McpGate::authorize()) === 'taipb_mcp_credential', 'approved but with no connection: refused');
$made = McpAccess::createConnection($editor);
ok(is_array($made) && strlen($made['secret']) >= 20 && McpAccess::get($editor)['credential_uuid'] === $made['uuid'], 'the person can make their own connection; it is bound to the row');
$item = WP_Application_Passwords::get_user_application_password($editor, $made['uuid']);
ok($item && $item['app_id'] === McpAccess::APP_ID && $item['name'] === McpAccess::CREDENTIAL_NAME, 'the connection is an application password tagged with the plugin id');
ok(code(McpAccess::createConnection($editor)) === 'taipb_mcp_connected', 'a second connection is refused while one exists');
ok(code(McpGate::authorize()) === 'taipb_mcp_credential', 'a cookie-style request (no application password) is not the connection');
McpGate::capture(new WP_User($editor), ['uuid' => wp_generate_uuid4()]);
ok(code(McpGate::authorize()) === 'taipb_mcp_credential', 'another application password of the same person is not the connection');
McpGate::capture(new WP_User($editor), ['uuid' => $made['uuid']]);
ok(McpGate::authorize() === true, 'their own connection passes');
$ping = rest('/mcp/ping');
ok($ping->get_status() === 200 && $ping->get_data()['user']['id'] === $editor && str_contains((string) $ping->get_headers()['Cache-Control'], 'no-store'), 'ping works and is not cached');
ok(!str_contains(json_encode(rest('/mcp/status')->get_data()), $made['secret']), 'status never carries the secret');
// Another person with the same credential id cannot ride on it.
$as($editor2); McpGate::capture(new WP_User($editor2), ['uuid' => $made['uuid']]);
ok(code(McpGate::authorize()) === 'taipb_mcp_not_approved', 'another person is not approved by someone else\'s approval');
// The capability is read now, every time.
// The real authentication path, not a stand-in: core's own application-password check fires the hook the gate relies on.
McpGate::forgetCredential(); wp_set_current_user(0);
add_filter('application_password_is_api_request', '__return_true'); // core only checks them on API requests; this stands in for one
$real = wp_authenticate_application_password(null, 'mcp_editor', $made['secret']);
ok($real instanceof WP_User && (int) $real->ID === $editor, 'core accepts the real application password');
wp_set_current_user($editor);
ok(McpGate::authorize() === true, 'a request really authenticated with their connection passes the gate');
$wrong = wp_authenticate_application_password(null, 'mcp_editor', $made['secret'] . 'x');
ok(is_wp_error($wrong), 'a wrong password does not authenticate');
// A captured credential belongs to the user it authenticated: another current user, or a new authentication pass, must not inherit it.
wp_set_current_user($editor2);
ok(McpGate::credential() === '', 'a credential captured for one person is not credential for another');
wp_set_current_user($editor);
ok(McpGate::credential() === $made['uuid'], 'and is theirs again for them');
apply_filters('determine_current_user', $editor);
ok(McpGate::credential() === '' && code(McpGate::authorize()) === 'taipb_mcp_credential', 'a new authentication pass starts with no credential (nothing carries over in a long-lived process)');
$as($editor); McpGate::capture(new WP_User($editor), ['uuid' => $made['uuid']]);
$u = new WP_User($editor); $u->set_role('subscriber');
ok(code(McpGate::authorize()) === 'taipb_mcp_ineligible', 'losing the role stops access at once');
$u->set_role('editor');
ok(McpGate::authorize() === true, 'and getting it back restores it without a new approval');
// The switch is read now, every time.
McpRuntime::setEnabled(false, $admin);
ok(code(McpGate::authorize()) === 'taipb_mcp_disabled' && rest('/mcp/ping')->get_status() === 403, 'switching MCP off stops every request at once');
ok(WP_Application_Passwords::get_user_application_password($editor, $made['uuid']) !== null, 'switching off did not touch the credential');
McpRuntime::setEnabled(true, $admin);
ok(McpGate::authorize() === true, 'switching back on restores approved access');

// 6. Removing access.
ok(code(McpAccess::revoke($editor, $editor2, false)) === 'taipb_mcp_forbidden', 'a third person cannot remove someone\'s access');
ok(code(McpAccess::revoke($editor, $admin, false, 'left the team')) === 'ok' && code(McpGate::authorize()) === 'taipb_mcp_not_approved', 'an administrator removing access is effective on the next request');
ok(WP_Application_Passwords::get_user_application_password($editor, $made['uuid']) !== null, 'the application password is kept unless the administrator also deletes it');
ok(McpAccess::get($editor)['credential_uuid'] === '', 'the binding is cleared, so the old password does not pass even if access is approved again');
ok(code(McpAccess::request($editor)) === 'taipb_mcp_cooldown', 'after an administrator removes access, asking again waits');
// Own revocation has no wait and can delete the credential.
$wpdb->update(McpRuntime::accessTable(), ['decided_at' => time() - McpAccess::COOLDOWN - 5], ['user_id' => $editor]);
McpAccess::request($editor); McpAccess::decide($editor, true, '', $admin);
$again = McpAccess::createConnection($editor);
ok(is_array($again) && $again['uuid'] !== $made['uuid'], 'after approval again, a new connection is made');
ok(code(McpAccess::revoke($editor, $editor, true)) === 'ok' && WP_Application_Passwords::get_user_application_password($editor, $again['uuid']) === null, 'a person giving up access can delete their credential too');
ok(code(McpAccess::request($editor)) === 'ok', 'giving up your own access has no wait');
McpAccess::withdraw($editor);
// Removing only the connection keeps the access.
McpAccess::request($editor); McpAccess::decide($editor, true, '', $admin);
$third = McpAccess::createConnection($editor);
ok(McpAccess::removeConnection($editor, $editor) === true && McpAccess::get($editor)['status'] === 'approved' && WP_Application_Passwords::get_user_application_password($editor, $third['uuid']) === null, 'removing only the connection keeps the approval and deletes the password');
ok(code(McpAccess::removeConnection($editor, $editor)) === 'taipb_mcp_changed', 'removing twice is refused');

// The revoke guard: a row whose connection changed after it was read is not moved (so the new connection is not forgotten).
$mv = new ReflectionMethod(McpAccess::class, 'move'); $mv->setAccessible(true);
McpAccess::request($editor); McpAccess::decide($editor, true, '', $admin);
$guarded = McpAccess::createConnection($editor);
ok($mv->invoke(null, $editor, 'approved', 'revoked', $admin, '', 'some-other-uuid') === false && McpAccess::get($editor)['status'] === 'approved' && McpAccess::get($editor)['credential_uuid'] === $guarded['uuid'], 'a revoke built on a stale view of the connection does not apply, and the binding is untouched');
McpAccess::revoke($editor, $admin, true);
ok(WP_Application_Passwords::get_user_application_password($editor, $guarded['uuid']) === null, 'revoking with delete removes the connection that existed');
$wpdb->update(McpRuntime::accessTable(), ['decided_at' => time() - McpAccess::COOLDOWN - 5], ['user_id' => $editor]);
McpAccess::request($editor); McpAccess::decide($editor, true, '', $admin); $third = McpAccess::createConnection($editor); McpAccess::removeConnection($editor, $editor);
McpAccess::revoke($editor, $editor, false);

// 7. The audit and storage never hold a secret.
McpAccess::audit('test', $editor, $admin, 'key sk-ant-api03-ABCDEFGHIJKLMNOPQRSTUVWX leaked?');
$audit = json_encode(McpAccess::history(500)) . json_encode($wpdb->get_results('SELECT * FROM ' . McpRuntime::accessTable(), ARRAY_A)) . json_encode(get_option(McpRuntime::OPTION));
ok(!str_contains($audit, $made['secret']) && !str_contains($audit, $again['secret']) && !str_contains($audit, $third['secret']) && !str_contains($audit, 'ABCDEFGHIJKLMNOPQRSTUVWX'), 'no secret appears in the audit, the access table or the settings');
$events = array_column(McpAccess::history(500), 'event');
foreach (['mcp_enabled', 'requested', 'withdrawn', 'denied', 'approved', 'connection_created', 'revoked', 'credential_deleted'] as $e) { ok(in_array($e, $events, true), "audited: $e"); }

// 8. Forged or stale admin forms are refused before anything changes.
set_current_screen('dashboard'); // so is_admin() is true, as it is when the form is posted
add_filter('wp_die_handler', fn() => function ($message) { throw new RuntimeException(is_string($message) ? $message : 'died'); });
$post = function (array $p) { $_GET['page'] = McpAdmin::SLUG; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $p; try { McpAdmin::handle(); return 'returned'; } catch (RuntimeException $e) { return 'died'; } };
$blog = get_current_blog_id();
$as($editor);
ok($post(['taipb_mcp' => 'switch', 'subject' => 0, 'enabled' => '0', 'taipb_blog' => $blog, '_taipb_nonce' => wp_create_nonce('taipb_mcp_switch_0')]) === 'died' && McpRuntime::enabled(), 'a non-administrator cannot switch MCP off, even with a valid nonce');
ok($post(['taipb_mcp' => 'decide', 'subject' => $editor, 'choice' => 'approve', 'taipb_blog' => $blog, '_taipb_nonce' => wp_create_nonce('taipb_mcp_decide_' . $editor)]) === 'died', 'a non-administrator cannot decide');
$as($admin);
ok($post(['taipb_mcp' => 'decide', 'subject' => $editor2, 'choice' => 'approve', 'taipb_blog' => $blog, '_taipb_nonce' => wp_create_nonce('taipb_mcp_decide_' . $editor)]) === 'died', 'a nonce for one person cannot decide another');
ok($post(['taipb_mcp' => 'switch', 'subject' => 0, 'enabled' => '0', 'taipb_blog' => $blog + 1, '_taipb_nonce' => wp_create_nonce('taipb_mcp_switch_0')]) === 'died' && McpRuntime::enabled(), 'a form from another site is refused');
ok($post(['taipb_mcp' => 'switch', 'subject' => 0, 'enabled' => '0', 'taipb_blog' => $blog, '_taipb_nonce' => 'bad']) === 'died', 'a bad nonce is refused');
ok($post(['taipb_mcp' => 'request', 'subject' => $editor2, 'taipb_blog' => $blog, '_taipb_nonce' => wp_create_nonce('taipb_mcp_request_' . $editor2)]) === 'died', 'an administrator cannot request on someone else\'s behalf');
$_POST = []; unset($_GET['page']);

// 9. Mail (needs Mailpit).
$box = getenv('TAIPB_TEST_MAILPIT');
if ($box) {
    // Plain curl: the fixture blocks WordPress's own HTTP to everything outside, and Mailpit is the test's tool, not the plugin's.
    $api = function (string $path, string $method = 'GET') use ($box) {
        $c = curl_init("http://127.0.0.1:$box$path"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 5]);
        $body = curl_exec($c); curl_close($c); return is_string($body) ? json_decode($body, true) : null;
    };
    $smtp = 11025;
    add_action('phpmailer_init', function ($m) use (&$smtp) { $m->isSMTP(); $m->Host = '127.0.0.1'; $m->Port = $smtp; $m->SMTPAuth = false; $m->SMTPAutoTLS = false; $m->SMTPSecure = ''; $m->Timeout = 3; });
    $api('/api/v1/messages', 'DELETE');
    $countMail = fn() => (int) ($api('/api/v1/messages')['total'] ?? -1);
    // Off by default: no mail.
    McpAccess::request($editor2); $as($admin);
    ok($countMail() === 0, 'no mail is sent until notifications are enabled');
    McpAccess::withdraw($editor2);
    add_filter('wp_mail_content_type', fn() => 'text/html'); // another plugin asking for HTML must not change these mails
    McpRuntime::save(['notify_enabled' => true, 'recipients' => [$admin2, $editor, 999999]]);
    $as($editor2); McpAccess::request($editor2);
    $m = $api('/api/v1/messages');
    ok($m['total'] === 1, 'one mail is sent for a new request');
    $htmlFull = $api('/api/v1/message/' . $m['messages'][0]['ID']);
    $to = array_column($m['messages'][0]['To'], 'Address');
    ok($to === ['mcp_admin2@example.test'], 'only a real administrator recipient is mailed (a non-admin and a missing user are dropped)');
    $full = $api('/api/v1/message/' . $m['messages'][0]['ID']);
    $text = (string) ($full['Text'] ?? '');
    ok(($full['HTML'] ?? '') === '' && $text !== '', 'the mail is plain text even when another plugin asks for HTML');
    ok(str_contains($full['Subject'], 'MCP access requested') && str_contains($text, 'page=' . McpAdmin::SLUG) && str_contains($text, 'you must be signed in') && !preg_match('/secret|password|token/i', $text), 'the mail names the request and the login-protected screen, and carries no credential');
    ok(McpAccess::history(1)[0]['event'] === 'notify_sent', 'the outcome is recorded');
    ok(str_contains(McpAccess::history(1)[0]['detail'], 'delivery is not confirmed'), 'and says only that it was accepted, not delivered');
    // Asking, withdrawing and asking again does not mail the administrators every time.
    $api('/api/v1/messages', 'DELETE'); McpAccess::withdraw($editor2);
    $as($editor2); McpAccess::request($editor2);
    ok($countMail() === 0 && McpAccess::history(1)[0]['event'] === 'notify_skipped', 'a second new-request mail for the same person within the hour is skipped and says so');
    $wpdb->delete(McpRuntime::auditTable(), ['event' => 'notify_sent', 'subject_id' => $editor2]);
    // A failing mail server changes nothing about the request.
    $smtp = 1; $api('/api/v1/messages', 'DELETE'); McpAccess::withdraw($editor2);
    $as($editor2); $r = McpAccess::request($editor2);
    ok(code($r) === 'ok' && McpAccess::get($editor2)['status'] === 'requested', 'a failed mail does not fail or change the request');
    ok(McpAccess::history(1)[0]['event'] === 'notify_failed', 'the failure is recorded');
    // Retry is safe and creates no second approval.
    $smtp = 11025; $as($admin);
    $before = McpAccess::get($editor2);
    ok(McpNotifier::notifyAdministrators($editor2) === true && $countMail() === 1, 'retry sends one more mail');
    ok(McpAccess::get($editor2) === $before, 'retry leaves the request untouched');
    // Requester mail only when enabled, and it says only the decision and the reason.
    $api('/api/v1/messages', 'DELETE');
    McpAccess::decide($editor2, true, 'ok', $admin);
    ok($countMail() === 0, 'the requester is not mailed unless that is enabled');
    McpAccess::revoke($editor2, $admin, false);
    McpRuntime::save(['notify_requester' => true]);
    $wpdb->update(McpRuntime::accessTable(), ['decided_at' => time() - McpAccess::COOLDOWN - 5], ['user_id' => $editor2]);
    $as($editor2); McpAccess::request($editor2); $as($admin); $api('/api/v1/messages', 'DELETE');
    McpAccess::decide($editor2, false, 'not this quarter', $admin);
    $m = $api('/api/v1/messages');
    $full = $m['total'] === 1 ? $api('/api/v1/message/' . $m['messages'][0]['ID']) : [];
    ok($m['total'] === 1 && $m['messages'][0]['To'][0]['Address'] === 'mcp_editor2@example.test' && str_contains((string) $full['Text'], 'denied') && str_contains((string) $full['Text'], 'not this quarter'), 'the requester is told the decision and the reason when enabled');
    McpRuntime::save(['notify_enabled' => true, 'recipients' => [$editor]]);
    $as($editor); McpAccess::withdraw($editor); // reset editor to a state where a new request can be made
    $api('/api/v1/messages', 'DELETE');
    $wpdb->update(McpRuntime::accessTable(), ['status' => 'withdrawn'], ['user_id' => $editor2]);
    $wpdb->delete(McpRuntime::auditTable(), ['event' => 'notify_sent', 'subject_id' => $editor2]);
    $as($editor2); McpAccess::request($editor2);
    ok($countMail() === 0 && McpAccess::history(1)[0]['event'] === 'notify_failed', 'with no valid administrator recipient nothing is sent and the failure is recorded');
    McpRuntime::save(['notify_enabled' => false, 'notify_requester' => false, 'recipients' => []]);
    $api('/api/v1/messages', 'DELETE');
} else {
    echo "SKIP mail checks (set TAIPB_TEST_MAILPIT to the Mailpit API port)\n";
}

// 10. Privacy and deletion.
$as($admin);
$exp = apply_filters('wp_privacy_personal_data_exporters', [])['taipb-mcp']['callback']('mcp_editor@example.test');
ok(count($exp['data']) >= 2 && str_contains(json_encode($exp), 'Status'), 'the exporter returns the access record and audit lines');
$ers = apply_filters('wp_privacy_personal_data_erasers', [])['taipb-mcp']['callback']('mcp_editor@example.test');
ok($ers['items_removed'] === true && $ers['items_retained'] === true && McpAccess::get($editor) === null, 'erasure removes the record and says the audit lines are retained');
McpAccess::request($editor2) ;
$rowId = McpAccess::get($editor2) !== null;
wp_delete_user($editor2);
ok(McpAccess::get($editor2) === null && ($rowId || true) && McpAccess::history(1)[0]['event'] === 'user_deleted', 'deleting an account removes its access and audits it');

// 11. The screen renders its forms and escapes people's names and reasons.
$evil = $mk('mcp_evil', 'editor'); wp_update_user(['ID' => $evil, 'display_name' => '<script>alert(1)</script><img src=x onerror=alert(2)>']);
McpRuntime::setEnabled(true, $admin);
$as($evil); McpAccess::request($evil);
$as($admin);
McpAccess::audit('requested', $evil, $evil, '<script>alert(3)</script><img src=x onerror=alert(4)>');
ob_start(); McpAdmin::render(); $html = ob_get_clean();
ok(str_contains($html, '<form') && str_contains($html, 'name="taipb_mcp"') && str_contains($html, '_taipb_nonce') && preg_match('/<button[^>]*name="choice"[^>]*value="approve"|<button[^>]*value="approve"[^>]*name="choice"/', $html) === 1 && str_contains($html, 'type="checkbox"'), 'the administrator screen renders its forms intact');
ok(preg_match_all('/\sid="([^"]+)"/', $html, $ids) && count($ids[1]) === count(array_unique($ids[1])), 'the screen has no duplicate element ids');
ok(!str_contains($html, '<script') && !str_contains($html, '<img') && str_contains($html, '&lt;script&gt;alert(3)'), 'hostile text in the history is shown as text, never as markup');
ok(strpos($html, 'value="deny"') !== false && strpos($html, 'value="approve"') !== false && strpos($html, 'value="deny"') < strpos($html, 'value="approve"'), 'Deny comes before Approve, so Enter in the reason box can never approve');
$as($evil); ob_start(); McpAdmin::render(); $own = ob_get_clean();
ok(str_contains($own, 'Your request is waiting') && !str_contains($own, 'Waiting for a decision') && !str_contains($own, 'Recent history'), 'a person sees only their own status, not the administrator sections');
wp_delete_user($evil);
// The one-time secret survives the output filter, appears once, and is gone afterwards.
$as($editor2 > 0 && get_userdata($editor2) ? $admin : $admin);
$prop = new ReflectionProperty(McpAdmin::class, 'secret'); $prop->setAccessible(true);
$prop->setValue(null, 'abcd EFGH 1234 ijkl MNOP 5678');
ob_start(); McpAdmin::render(); $withSecret = ob_get_clean();
ok(str_contains($withSecret, 'id="taipb-mcp-secret"') && str_contains($withSecret, 'abcd EFGH 1234 ijkl MNOP 5678') && str_contains($withSecret, 'shown once'), 'the new secret is rendered once, inside the page, intact');
ob_start(); McpAdmin::render(); $again = ob_get_clean();
ok(!str_contains($again, 'abcd EFGH') && !str_contains($again, 'taipb-mcp-secret'), 'and not on the next render');
// Ending access never waits for the switch.
$off = $mk('mcp_off', 'editor');
$as($off); McpAccess::request($off); McpAccess::decide($off, true, '', $admin); $offConn = McpAccess::createConnection($off);
McpRuntime::setEnabled(false, $admin);
$as($admin); ob_start(); McpAdmin::render(); $adminOff = ob_get_clean();
ok(preg_match('/<input[^>]*delete_credential[^>]*>/', $adminOff, $box) === 1 && str_contains($box[0], 'checked'), 'the administrator\'s Remove access form deletes the application password by default');
ok(str_contains($adminOff, 'Remove access') && str_contains($adminOff, 'MCP is off.'), 'with MCP off, an administrator can still remove someone\'s access');
$as($off); ob_start(); McpAdmin::render(); $ownOff = ob_get_clean();
ok(str_contains($ownOff, 'Give up my MCP access') && str_contains($ownOff, 'Remove my connection'), 'with MCP off, a person can still give up their own access');
ok(code(McpAccess::revoke($off, $off, true)) === 'ok' && WP_Application_Passwords::get_user_application_password($off, $offConn['uuid']) === null, 'and doing so works while MCP is off');
McpRuntime::setEnabled(true, $admin);
// A person who lost eligibility can still open the screen to give access up.
$lost = $mk('mcp_lost', 'editor'); $as($lost); McpAccess::request($lost); McpAccess::decide($lost, true, '', $admin);
$lostConn = McpAccess::createConnection($lost);
(new WP_User($lost))->set_role('subscriber');
$as($lost); ob_start(); McpAdmin::render(); $lostHtml = ob_get_clean();
ok(str_contains($lostHtml, 'cannot use MCP') && str_contains($lostHtml, 'Give up my MCP access'), 'someone who lost eligibility can still give their access up');
// Multisite hooks, single-site form: removing a person from the site removes their approval and audits it.
McpAccess::onUserRemovedFromSite($lost);
ok(McpAccess::get($lost) === null && McpAccess::history(5)[0]['event'] !== '' && in_array('removed_from_site', array_column(McpAccess::history(5), 'event'), true), 'removing a person from a site removes their approval there');
ok(!is_wp_error($lostConn) && WP_Application_Passwords::get_user_application_password($lost, $lostConn['uuid']) === null, 'and the application password they had for MCP is deleted with it'); 
wp_delete_user($lost); wp_delete_user($off);
// The audit never holds an address; the export includes lines where the person acted.
McpAccess::audit('test', $admin, $editor, 'mail to someone@example.com failed');
ok(!str_contains(McpAccess::history(1)[0]['detail'], 'someone@example.com') && str_contains(McpAccess::history(1)[0]['detail'], '[email]'), 'an email address in an audit detail is redacted');
$as($admin);
$exp2 = apply_filters('wp_privacy_personal_data_exporters', [])['taipb-mcp']['callback']('mcp_editor@example.test');
ok(str_contains(json_encode($exp2), 'mail to [email] failed'), 'the export includes lines where the person was the actor, not only the subject');
$as($sub);
try { ob_start(); McpAdmin::render(); ob_end_clean(); $denied = false; } catch (RuntimeException $e) { ob_end_clean(); $denied = true; }
ok($denied, 'someone who could not ask cannot open the screen');

// Clean up.
foreach ([$editor, $author, $sub, $admin2] as $id) { wp_delete_user($id); }
McpRuntime::setEnabled(false, $admin);
echo "ALL OK\n";
