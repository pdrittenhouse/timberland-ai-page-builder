<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). */

use TimberlandAIPageBuilder\ConversationClient;
use TimberlandAIPageBuilder\ConversationRestController;
use TimberlandAIPageBuilder\ConversationStore as Store;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }

$markup = '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->';
$fake = new class($markup) implements ConversationClient {
    public int $count = 0; public string $reply;
    public function __construct(string $m) { $this->reply = $m; }
    public function converse(string $s, array $m, array $t = [], ?callable $d = null, ?callable $c = null, array $l = []): array {
        ++$this->count;
        return ['content' => $this->reply, 'model' => 'fixture', 'calls' => [['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_tokens' => null, 'cache_write_tokens' => null]], 'stop_reason' => 'end_turn', 'tool_turns' => 0];
    }
};
remove_all_actions('rest_api_init');
add_action('rest_api_init', fn() => (new ConversationRestController(fn() => $fake))->register_routes());
$GLOBALS['wp_rest_server'] = null;
function call(string $method, string $route, array $body = []): WP_REST_Response {
    $r = new WP_REST_Request($method, '/taipb/v1' . $route);
    foreach ($body as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}

$owner = get_current_user_id();
$drafts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page' AND post_status='draft'");
$list = call('GET', '/conversations');
ok($list->get_status() === 200 && $list->get_data()['conversations'] === [], 'empty list');
ok(($list->get_headers()['Cache-Control'] ?? '') === 'private, no-store', 'no-store header');
$c = call('POST', '/conversations', ['title' => 'First']);
ok($c->get_status() === 201, 'create');
$u = $c->get_data()['uuid'];
ok(call('GET', "/conversations/$u")->get_data()['revision'] === 1, 'load');
ok(call('POST', "/conversations/$u/turn", ['message' => 'Hi', 'revision' => 7])->get_status() === 409 && $fake->count === 0, 'stale revision refused before provider');
$t = call('POST', "/conversations/$u/turn", ['message' => 'Make a greeting', 'revision' => 1]);
$d = $t->get_data();
ok($t->get_status() === 200 && $d['revision'] === 2 && $fake->count === 1 && count($d['messages']) === 2, 'turn stores both messages');
ok($d['proposal']['validation']['valid'] === true && strlen($d['proposal']['digest']) === 64, 'proposal validated with digest');
ok(!isset($d['usage']) && !isset($d['proposal']['context']), 'no usage rows or context leaked');
$rid = wp_generate_uuid4();
ok(call('POST', "/conversations/$u/apply", ['request_id' => $rid, 'digest' => str_repeat('0', 64), 'revision' => 2])->get_status() === 409, 'wrong digest refused');
ok(call('POST', "/conversations/$u/apply", ['request_id' => 'nope', 'digest' => $d['proposal']['digest'], 'revision' => 2])->get_status() === 400, 'bad request id refused');
$a = call('POST', "/conversations/$u/apply", ['request_id' => $rid, 'digest' => $d['proposal']['digest'], 'revision' => 2]);
$ad = $a->get_data();
ok($a->get_status() === 200 && $ad['applied']['post_id'] > 0 && get_post_status($ad['applied']['post_id']) === 'draft' && $ad['proposal'] === null, 'apply creates exactly one draft');
ok(call('POST', "/conversations/$u/turn", ['message' => 'More', 'revision' => $ad['revision']])->get_status() === 409, 'applied conversation takes no more turns');
$fake->reply = 'not blocks at all';
$c2 = call('POST', '/conversations')->get_data()['uuid'];
$bad = call('POST', "/conversations/$c2/turn", ['message' => 'x', 'revision' => 1]);
$bd = $bad->get_data();
ok($bad->get_status() === 200 && $bd['proposal']['validation']['valid'] === false, 'reply without blocks becomes an invalid proposal');
ok(call('POST', "/conversations/$c2/apply", ['request_id' => wp_generate_uuid4(), 'digest' => $bd['proposal']['digest'], 'revision' => $bd['revision']])->get_status() === 422, 'invalid proposal cannot be applied');
ok((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page' AND post_status='draft'") === $drafts + 1, 'exactly one draft was created');
// A second user cannot see, turn, apply or delete.
$other = wp_insert_user(['user_login' => 'ed-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'editor']);
wp_set_current_user($other);
ok(call('GET', "/conversations/$u")->get_status() === 404 && call('GET', '/conversations')->get_data()['conversations'] === [], 'other user sees nothing');
ok(call('POST', "/conversations/$u/turn", ['message' => 'x', 'revision' => 3])->get_status() === 404, 'other user cannot turn');
call('DELETE', "/conversations/$u");
wp_set_current_user($owner);
ok(call('GET', "/conversations/$u")->get_status() === 200, 'other user cannot delete');
// Roles
$sub = wp_insert_user(['user_login' => 'sub-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
wp_set_current_user($sub);
ok(in_array(call('GET', '/conversations')->get_status(), [401, 403], true), 'subscriber refused');
wp_set_current_user(0);
ok(in_array(call('GET', '/conversations')->get_status(), [401, 403], true), 'anonymous refused');
wp_set_current_user($owner);
ok(count(call('GET', '/conversations')->get_data()['conversations']) === 2, 'list shows own conversations');
ok(call('DELETE', "/conversations/$u")->get_status() === 200 && call('GET', "/conversations/$u")->get_status() === 404, 'delete');
echo "ALL OK\n";
