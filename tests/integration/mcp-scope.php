<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). A connection made by the plugin reaches the MCP routes only. */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function call(string $route): WP_REST_Response { return rest_do_request(new WP_REST_Request('GET', $route)); }
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$ed = wp_insert_user(['user_login' => 'mcps_editor', 'user_pass' => wp_generate_password(20), 'user_email' => 'mcps@example.test', 'role' => 'editor']);
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin);
wp_set_current_user($ed); $mcp = McpAccess::createConnection($ed);
$other = WP_Application_Passwords::create_new_application_password($ed, ['name' => 'Their own tool', 'app_id' => wp_generate_uuid4()]);
add_filter('application_password_is_api_request', '__return_true');
$login = function (string $secret) use ($ed) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'mcps_editor', $secret); wp_set_current_user($ed); };

$login($mcp['secret']);
ok(McpGate::scoped() === true, 'a connection the plugin issued is recognised as scoped');
ok(call('/taipb/v1/mcp/ping')->get_status() === 200 && call('/taipb/v1/mcp/pages')->get_status() === 200 && call('/taipb/v1/mcp/status')->get_status() === 200, 'it reaches the MCP routes');
foreach (['/wp/v2/users/me', '/wp/v2/pages', '/wp/v2/settings', '/taipb/v1/conversations', '/'] as $route) {
    $r = call($route);
    ok($r->get_status() === 403 && ($r->get_data()['code'] ?? '') === 'taipb_mcp_scope', "it is refused on $route");
}
$batch = new WP_REST_Request('POST', '/batch/v1'); $batch->set_body_params(['requests' => [['path' => '/wp/v2/users/me']]]);
ok(rest_do_request($batch)->get_status() === 403, 'it cannot reach other routes through the batch route either');
ok(McpGate::SCOPE_PREFIX === '/taipb/v1/mcp/' && McpGate::limitToMcpRoutes('x', null, new WP_REST_Request('GET', '/taipb/v1/mcp-other')) instanceof WP_Error, 'the scope is the exact MCP prefix, not a lookalike');

$login($other[0]);
ok(McpGate::scoped() === false, 'a person\'s own application password is not scoped');
ok(call('/wp/v2/users/me')->get_status() === 200, 'and still works everywhere, as before');
ok(call('/taipb/v1/mcp/ping')->get_status() === 403 && call('/taipb/v1/mcp/ping')->get_data()['code'] === 'taipb_mcp_credential', 'but it is still not the MCP connection for the MCP routes');

// Cookie-style sign-in (no application password) is not scoped.
McpGate::forgetCredential(); wp_set_current_user($ed);
ok(McpGate::scoped() === false && call('/wp/v2/users/me')->get_status() === 200, 'a normal signed-in request is untouched');

// The scope does not carry over to the next request in a long-lived process.
$login($mcp['secret']); ok(McpGate::scoped() === true, 'scoped again after the connection authenticates');
apply_filters('determine_current_user', $ed);
ok(McpGate::scoped() === false, 'a new authentication pass clears it');

// The refusal decision, for every context (the CLI harness has no web request, so the web cases are decided here and proven over HTTP).
$app = McpAccess::APP_ID;
ok(McpGate::shouldRefuse($app, true, false, false, true) === false, 'a REST request\'s own authentication pass is accepted');
ok(McpGate::shouldRefuse($app, true, false, false, false) === true, 'a login a REST route makes itself (token endpoint) is refused');
ok(McpGate::shouldRefuse($app, false, true, false, true) === true, 'XML-RPC is refused');
ok(McpGate::shouldRefuse($app, false, false, false, true) === true, 'a web request that is not REST is refused');
ok(McpGate::shouldRefuse($app, false, false, true, false) === false && McpGate::shouldRefuse($app, false, true, true, false) === true, 'the command line is left alone, except for XML-RPC');
ok(McpGate::shouldRefuse(wp_generate_uuid4(), false, true, false, false) === false && McpGate::shouldRefuse('', false, true, false, false) === false, 'any other application is never refused here');
// Deactivation and uninstall remove what the plugin issued, and only that.
ok(McpAccess::deleteAllCredentials() >= 1 && WP_Application_Passwords::get_user_application_password($ed, $mcp['uuid']) === null, 'deleting what the plugin issued removes the MCP connection');
ok(McpAccess::get($ed)['credential_uuid'] === '' && in_array('credential_deleted', array_column(McpAccess::history(5), 'event'), true), 'the approval no longer points at it, and the deletion is audited');
wp_set_current_user($ed); ok(!is_wp_error(McpAccess::createConnection($ed)), 'after that the person can make a new connection');
ok(WP_Application_Passwords::get_user_application_password($ed, $other[1]['uuid']) !== null, 'and leaves a person\'s own application password');
// The XML-RPC / non-REST refusal, called as core calls it.
$err = new WP_Error();
McpGate::refuseOutsideRest($err, new WP_User($ed), ['app_id' => McpAccess::APP_ID]);
ok($err->has_errors() === false, 'in the CLI harness the non-REST check stays quiet (the web run proves it)');
echo "ALL OK\n";
