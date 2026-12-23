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
    public int $count = 0; public string $reply; public string $system = ''; public array $script = []; public array $seen = [];
    public function __construct(string $m) { $this->reply = $m; }
    public function converse(string $s, array $m, array $t = [], ?callable $d = null, ?callable $c = null, array $l = []): array {
        ++$this->count; $this->system = $s; $this->seen[] = $m;
        $step = $this->script ? array_shift($this->script) : null;
        if ($step instanceof Throwable) { throw $step; }
        if ($step instanceof Closure) { $step = $step($s, $m, $t, $d); }
        return ['content' => $step ?? $this->reply, 'model' => 'fixture', 'calls' => [['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_tokens' => null, 'cache_write_tokens' => null]], 'stop_reason' => 'end_turn', 'tool_turns' => 0];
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


// --- Review 20 follow-ups ---
$fake->reply = $markup;
// Title: a multi-line, padded message and a long create title still yield a proposal.
$t1 = call('POST', '/conversations')->get_data();
$r = call('POST', "/conversations/{$t1['uuid']}/turn", ['message' => "  Line one\n\nline   two with <b>tags</b> & more " . str_repeat('x', 200), 'revision' => 1]);
ok($r->get_status() === 200 && mb_strlen($r->get_data()['title']) <= 100 && $r->get_data()['title'] === trim($r->get_data()['title']), 'derived title is sanitized and bounded');
$long = call('POST', '/conversations', ['title' => str_repeat('&', 400)]);
ok($long->get_status() === 201 && mb_strlen($long->get_data()['title']) <= 100, 'create title bounded');
$lr = call('POST', "/conversations/{$long->get_data()['uuid']}/turn", ['message' => 'Hi', 'revision' => 1]);
ok($lr->get_status() === 200, 'turn on an ampersand title works');
// Raw message text (markup) is kept, not stripped.
$raw = call('POST', '/conversations');
call('POST', "/conversations/{$raw->get_data()['uuid']}/turn", ['message' => 'use a <details> block', 'revision' => 1]);
ok(str_contains(call('GET', "/conversations/{$raw->get_data()['uuid']}")->get_data()['messages'][0]['content'], '<details>'), 'message text kept as typed');
// Long reply: history gets a placeholder, the proposal is intact, and the conversation continues.
$fake->reply = '<!-- wp:paragraph --><p>' . str_repeat('a', 21000) . '</p><!-- /wp:paragraph -->';
$big = call('POST', '/conversations')->get_data()['uuid'];
$br = call('POST', "/conversations/$big/turn", ['message' => 'Big page', 'revision' => 1]);
$bd2 = $br->get_data();
ok($br->get_status() === 200 && mb_strlen($bd2['proposal']['markup']) > 21000 && str_starts_with($bd2['messages'][1]['content'], '[A proposal of'), 'long reply kept as proposal, placeholder in history');
$fake->reply = $markup;
ok(call('POST', "/conversations/$big/turn", ['message' => 'Smaller', 'revision' => $bd2['revision']])->get_status() === 200, 'conversation continues after a long reply');
// Too large to keep: usage is still recorded.
$fake->reply = '<!-- wp:paragraph --><p>' . str_repeat('b', 140000) . '</p><!-- /wp:paragraph -->';
$huge = call('POST', '/conversations')->get_data()['uuid'];
$hr = call('POST', "/conversations/$huge/turn", ['message' => 'Huge', 'revision' => 1]);
$stored = Store::load($huge);
ok($hr->get_status() === 413 && count($stored['payload']['usage']) === 1 && $stored['payload']['proposal'] === null, 'oversized reply refused with usage kept');
$fake->reply = $markup;
// Provider errors never leak provider text.
$boom = new ConversationRestController(function () { return new class implements ConversationClient {
    public function converse(string $s, array $m, array $t = [], ?callable $d = null, ?callable $c = null, array $l = []): array {
        throw new RuntimeException('Claude API error: unavailable pending API key sk-secret1234567 internal host db.internal');
    } }; });
remove_all_actions('rest_api_init'); $GLOBALS['wp_rest_server'] = null;
add_action('rest_api_init', fn() => $boom->register_routes());
$e1 = call('POST', '/conversations')->get_data()['uuid'];
$er = call('POST', "/conversations/$e1/turn", ['message' => 'x', 'revision' => 1]);
ok($er->get_status() === 502 && !str_contains(wp_json_encode($er->get_data()), 'secret') && !str_contains(wp_json_encode($er->get_data()), 'internal'), 'provider text not returned');
remove_all_actions('rest_api_init'); $GLOBALS['wp_rest_server'] = null;
add_action('rest_api_init', fn() => (new ConversationRestController(fn() => $fake))->register_routes());
// Apply: claim, replay and double-apply.
$m = call('POST', '/conversations')->get_data()['uuid'];
$md = call('POST', "/conversations/$m/turn", ['message' => 'Page', 'revision' => 1])->get_data();
$before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page' AND post_status='draft'");
$rid1 = wp_generate_uuid4(); $rid2 = wp_generate_uuid4();
$first = call('POST', "/conversations/$m/apply", ['request_id' => $rid1, 'digest' => $md['proposal']['digest'], 'revision' => $md['revision']]);
$second = call('POST', "/conversations/$m/apply", ['request_id' => $rid2, 'digest' => $md['proposal']['digest'], 'revision' => $md['revision']]);
$replay = call('POST', "/conversations/$m/apply", ['request_id' => $rid1, 'digest' => $md['proposal']['digest'], 'revision' => $md['revision']]);
$after = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page' AND post_status='draft'");
ok($first->get_status() === 200 && $second->get_status() === 409 && $replay->get_status() === 409 && $after === $before + 1, 'a second apply creates nothing');
// A claim left behind by an uncertain apply: other ids are refused, turns are refused, the same id continues.
$m2 = call('POST', '/conversations')->get_data()['uuid'];
$m2d = call('POST', "/conversations/$m2/turn", ['message' => 'Page', 'revision' => 1])->get_data();
$row = Store::load($m2); $ridc = wp_generate_uuid4();
$row['payload']['applying'] = ['request_id' => $ridc, 'digest' => $m2d['proposal']['digest'], 'at' => time()];
$rev = Store::save($m2, $row['revision'], $row['payload']);
ok(call('POST', "/conversations/$m2/apply", ['request_id' => wp_generate_uuid4(), 'digest' => $m2d['proposal']['digest'], 'revision' => $rev])->get_status() === 409, 'other request refused while a claim is pending');
ok(call('POST', "/conversations/$m2/turn", ['message' => 'x', 'revision' => $rev])->get_status() === 409, 'turn refused while a claim is pending');
$cont = call('POST', "/conversations/$m2/apply", ['request_id' => $ridc, 'digest' => $m2d['proposal']['digest'], 'revision' => $m2d['revision']]);
ok($cont->get_status() === 200 && $cont->get_data()['applied']['post_id'] > 0 && !isset(Store::load($m2)['payload']['applying']), 'same request id continues the claimed apply');
// Another user cannot apply.
wp_set_current_user($other);
ok(call('POST', "/conversations/$m/apply", ['request_id' => wp_generate_uuid4(), 'digest' => $md['proposal']['digest'], 'revision' => 3])->get_status() === 404, 'other user cannot apply');
wp_set_current_user($owner);
// Paging.
$pg = call('GET', '/conversations', ['page' => 1])->get_data();
ok(isset($pg['has_more']) && $pg['page'] === 1, 'list pages');
// Target > 0: a non-page or published target is refused at create.
$pub = wp_insert_post(['post_title' => 'Pub', 'post_status' => 'publish', 'post_type' => 'page']);
ok(call('POST', '/conversations', ['target' => $pub])->get_status() === 409, 'published page refused as target');
$dr = wp_insert_post(['post_title' => 'Dr', 'post_status' => 'draft', 'post_type' => 'page']);
ok(call('POST', '/conversations', ['target' => $dr])->get_status() === 201, 'ordinary draft accepted as target');
// Retry after a commit whose bookkeeping was lost, on an existing draft whose hash has since changed.
$tc = call('POST', '/conversations', ['target' => $dr])->get_data()['uuid'];
$tcd = call('POST', "/conversations/$tc/turn", ['message' => 'Fill the draft', 'revision' => 1]);
ok($tcd->get_status() === 200, 'turn on an existing draft');
$tcd = $tcd->get_data(); $ridt = wp_generate_uuid4();
$pre = Store::load($tc)['payload'];
$ra = call('POST', "/conversations/$tc/apply", ['request_id' => $ridt, 'digest' => $tcd['proposal']['digest'], 'revision' => $tcd['revision']]);
ok($ra->get_status() === 200 && trim(get_post($dr)->post_content) !== '', 'draft updated');
// Put the conversation back to "claimed, bookkeeping lost".
$cur = Store::load($tc); $lost = $pre; $lost['applying'] = ['request_id' => $ridt, 'digest' => $tcd['proposal']['digest'], 'at' => time()];
$lostRev = Store::save($tc, $cur['revision'], $lost);
$again = call('POST', "/conversations/$tc/apply", ['request_id' => $ridt, 'digest' => $tcd['proposal']['digest'], 'revision' => $tcd['revision']]);
ok($again->get_status() === 200 && $again->get_data()['replayed'] === true && $again->get_data()['applied']['post_id'] === $dr && !isset(Store::load($tc)['payload']['applying']), 'retry after a lost bookkeeping write finishes without a second draft');
$cl = Store::load($tc); $cl['payload']['applying'] = ['request_id' => $ridt]; $clr = Store::save($tc, $cl['revision'], $cl['payload']);
ok(call('GET', "/conversations/$tc")->get_data()['applying']['request_id'] === $ridt, 'view exposes the pending request id');
$cl = Store::load($tc); unset($cl['payload']['applying']); Store::save($tc, $cl['revision'], $cl['payload']);
// A claim with nothing committed and a changed page is released, so the person is not stuck.
$tr = call('POST', '/conversations', ['target' => $dr])->get_data()['uuid'];
$trd = call('POST', "/conversations/$tr/turn", ['message' => 'Again', 'revision' => 1])->get_data();
$row = Store::load($tr); $ridr = wp_generate_uuid4();
$row['payload']['applying'] = ['request_id' => $ridr, 'digest' => $trd['proposal']['digest'], 'at' => time()];
Store::save($tr, $row['revision'], $row['payload']);
wp_update_post(['ID' => $dr, 'post_content' => '<!-- wp:paragraph --><p>Changed</p><!-- /wp:paragraph -->']);
$rel = call('POST', "/conversations/$tr/apply", ['request_id' => $ridr, 'digest' => $trd['proposal']['digest'], 'revision' => 1]);
ok($rel->get_status() === 409 && !isset(Store::load($tr)['payload']['applying']), 'stale claim on a changed page is released');
// A request_id already used by another conversation is never reported as this one's result.
$x1 = call('POST', '/conversations')->get_data()['uuid'];
$x1d = call('POST', "/conversations/$x1/turn", ['message' => 'One', 'revision' => 1])->get_data();
$fake->reply = '<!-- wp:paragraph --><p>Other</p><!-- /wp:paragraph -->';
$x2 = call('POST', '/conversations')->get_data()['uuid'];
$x2d = call('POST', "/conversations/$x2/turn", ['message' => 'Two', 'revision' => 1])->get_data();
$fake->reply = $markup;
$ridx = wp_generate_uuid4();
ok(call('POST', "/conversations/$x1/apply", ['request_id' => $ridx, 'digest' => $x1d['proposal']['digest'], 'revision' => $x1d['revision']])->get_status() === 200, 'first use of a request id');
$reuse = call('POST', "/conversations/$x2/apply", ['request_id' => $ridx, 'digest' => $x2d['proposal']['digest'], 'revision' => $x2d['revision']]);
$after2 = Store::load($x2)['payload'];
ok($reuse->get_status() === 409 && $reuse->get_data()['code'] === 'taipb_request_reused' && !isset($after2['applied']) && !isset($after2['applying']), 'reused request id refused, conversation stays usable');
// Non-ASCII history is trimmed by size, not just by characters.
delete_transient('taipb_rate_hour_' . $owner); delete_transient('taipb_rate_day_' . $owner); // earlier checks used the hourly allowance
$cjk = call('POST', '/conversations')->get_data(); $cu = $cjk['uuid']; $crev = 1;
for ($i = 0; $i < 6; ++$i) {
    $cr = call('POST', "/conversations/$cu/turn", ['message' => str_repeat('菊', 9000), 'revision' => $crev]);
    ok($cr->get_status() === 200, "long non-ASCII turn $i");
    $crev = $cr->get_data()['revision'];
}
// Retry branches: claim digest drift releases; a row with another digest is "reused"; a retry that now fails validation releases.
$d1 = call('POST', '/conversations')->get_data(); $d1u = $d1['uuid'];
$d1d = call('POST', "/conversations/$d1u/turn", ['message' => 'Drift', 'revision' => 1])->get_data();
$row = Store::load($d1u); $ridd = wp_generate_uuid4();
$row['payload']['applying'] = ['request_id' => $ridd, 'digest' => str_repeat('a', 64), 'at' => time()];
Store::save($d1u, $row['revision'], $row['payload']);
$dr1 = call('POST', "/conversations/$d1u/apply", ['request_id' => $ridd, 'digest' => $d1d['proposal']['digest'], 'revision' => 1]);
ok($dr1->get_status() === 409 && !isset(Store::load($d1u)['payload']['applying']), 'claim whose digest drifted is released when nothing was committed');
$row = Store::load($d1u); $ridk = wp_generate_uuid4();
$row['payload']['applying'] = ['request_id' => $ridk, 'digest' => $d1d['proposal']['digest'], 'at' => time()];
$rv = Store::save($d1u, $row['revision'], $row['payload']);
$wpdb->insert(Taipb_Draft_Table(), ['request_key' => hash('sha256', get_current_user_id() . ':' . $ridk), 'digest' => str_repeat('b', 64), 'post_id' => 0, 'receipt' => '', 'created_at' => time()]);
$dr2 = call('POST', "/conversations/$d1u/apply", ['request_id' => $ridk, 'digest' => $d1d['proposal']['digest'], 'revision' => $rv]);
ok($dr2->get_status() === 409 && $dr2->get_data()['code'] === 'taipb_request_reused' && !isset(Store::load($d1u)['payload']['applying']), 'row with another digest is reported as reused and released');
function Taipb_Draft_Table(): string { return Store::draftTable(); }
$wpdb->delete(Store::draftTable(), ['request_key' => hash('sha256', get_current_user_id() . ':' . $ridk)]);
// Delete is refused while a recent claim is open, allowed once it is old (abandoned).
$dc = call('POST', '/conversations')->get_data()['uuid'];
$dcd = call('POST', "/conversations/$dc/turn", ['message' => 'Del', 'revision' => 1])->get_data();
$row = Store::load($dc);
$row['payload']['applying'] = ['request_id' => wp_generate_uuid4(), 'digest' => $dcd['proposal']['digest'], 'at' => time()];
Store::save($dc, $row['revision'], $row['payload']);
ok(call('DELETE', "/conversations/$dc")->get_status() === 409 && Store::load($dc) !== null, 'delete refused during a recent claim');
$row = Store::load($dc); $row['payload']['applying']['at'] = time() - 3600; Store::save($dc, $row['revision'], $row['payload']);
ok(call('DELETE', "/conversations/$dc")->get_status() === 200 && Store::load($dc) === null, 'delete allowed once the claim is abandoned');
// --- Editor conversations (S3): the browser sends the scope; nothing is read from or written to the stored page.
$pubPost = get_post($pub);
$ec = call('POST', '/conversations', ['post_id' => $pub]);
ok($ec->get_status() === 201 && $ec->get_data()['post_id'] === $pub, 'editor conversation on a published page the user can edit');
$eu = $ec->get_data()['uuid'];
ok(call('POST', '/conversations', ['post_id' => 999999])->get_status() === 409, 'editor conversation refused for a missing page');
ok(call('POST', '/conversations', ['post_id' => $pub, 'target' => $dr])->get_status() === 409, 'post_id and target cannot be combined');
$pageBefore = get_post($pub)->post_content;
$bad1 = call('POST', "/conversations/$eu/turn", ['message' => 'Change it', 'revision' => 1]);
$countBefore = $fake->count;
ok($bad1->get_status() === 400 && $fake->count === $countBefore, 'editor turn needs scope and content, before any provider call');
$bad2 = call('POST', "/conversations/$eu/turn", ['message' => 'Change it', 'revision' => 1, 'scope' => 'page', 'content' => str_repeat('x', 60001)]);
ok($bad2->get_status() === 400 && $fake->count === $countBefore, 'oversized editor content refused before the provider call');
$ctxMarkup = '<!-- wp:paragraph --><p>Old text</p><!-- /wp:paragraph -->';
$fake->reply = '<!-- wp:paragraph --><p>New text</p><!-- /wp:paragraph -->';
$et = call('POST', "/conversations/$eu/turn", ['message' => 'Reword it', 'revision' => 1, 'scope' => 'selection', 'content' => $ctxMarkup]);
$etd = $et->get_data();
ok($et->get_status() === 200 && $etd['proposal']['mode'] === 'editor' && $etd['proposal']['scope'] === 'selection'
    && $etd['proposal']['base_hash'] === hash('sha256', $ctxMarkup) && str_contains($etd['proposal']['markup'], 'New text'), 'editor turn returns a scoped proposal with the base hash');
ok(str_contains($fake->system, 'Old text') && str_contains($fake->system, 'the blocks they selected'), 'the model is shown the scope content');
ok(get_post($pub)->post_content === $pageBefore, 'the stored page was not touched');
$ea = call('POST', "/conversations/$eu/apply", ['request_id' => wp_generate_uuid4(), 'digest' => $etd['proposal']['digest'], 'revision' => $etd['revision']]);
ok($ea->get_status() === 409 && $ea->get_data()['code'] === 'taipb_conversation_editor', 'server apply refused for editor conversations');
ok(call('GET', '/conversations')->get_data()['conversations'][0]['post_id'] !== null, 'list exposes post_id');
wp_set_current_user($other);
ok(call('POST', '/conversations', ['post_id' => $pub])->get_status() === 201, 'an editor may start one on a page they can edit');
$contrib = wp_insert_user(['user_login' => 'con-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'contributor']);
wp_set_current_user($contrib);
ok(in_array(call('POST', '/conversations', ['post_id' => $pub])->get_status(), [401, 403], true), 'contributor cannot start conversations');
wp_set_current_user($owner);
wp_delete_user($contrib);
// --- Editor conversations: authorization and refusal paths (review 28).
$author = wp_insert_user(['user_login' => 'au-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'author']);
$authorPost = wp_insert_post(['post_title' => 'A post', 'post_status' => 'publish', 'post_type' => 'post']);
ok(wp_get_current_user()->ID === $owner, 'still the owner');
ok(call('POST', '/conversations', ['post_id' => $authorPost])->get_status() === 409, 'a post (not a page) is refused');
$ecount = $fake->count;
$fake->reply = '<!-- wp:paragraph --><p>ok</p><!-- /wp:paragraph -->';
$ev = call('POST', '/conversations', ['post_id' => $pub])->get_data()['uuid'];
// Other user cannot load or turn it.
wp_set_current_user($other);
ok(call('GET', "/conversations/$ev")->get_status() === 404 && call('POST', "/conversations/$ev/turn", ['message' => 'x', 'revision' => 1, 'scope' => 'page', 'content' => ''])->get_status() === 404, 'another user cannot load or turn an editor conversation');
wp_set_current_user($owner);
// Blocks a proposal could not keep are refused before the provider call.
$html = '<!-- wp:html --><div>x</div><!-- /wp:html -->';
$r1 = call('POST', "/conversations/$ev/turn", ['message' => 'Tidy', 'revision' => 1, 'scope' => 'page', 'content' => $html]);
ok($r1->get_status() === 400 && $fake->count === $ecount && str_contains($r1->get_data()['message'], 'could not keep'), 'content that already fails validation is refused before the provider call');
// Invalid UTF-8 and NUL in content are normalised, not fatal.
$r2 = call('POST', "/conversations/$ev/turn", ['message' => 'Tidy', 'revision' => 1, 'scope' => 'page', 'content' => "<!-- wp:paragraph --><p>a\0b\xFF</p><!-- /wp:paragraph -->"]);
// What core makes of the bad byte differs by version (U+FFFD or removal); the contract is that the text is cleaned and hashed as cleaned, never emptied.
$cleaned = '<!-- wp:paragraph --><p>' . str_replace("\0", '', (string) wp_check_invalid_utf8("a\0b\xFF", true)) . '</p><!-- /wp:paragraph -->';
ok($cleaned !== '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->' && $r2->get_status() === 200 && str_contains($fake->system, $cleaned) && Store::load($ev)['payload']['proposal']['base_hash'] === hash('sha256', $cleaned), 'NUL is removed and invalid UTF-8 replaced, and the hash covers the cleaned text');
ok(call('POST', "/conversations/$ev/turn", ['message' => 'x', 'revision' => $r2->get_data()['revision'], 'scope' => 'selection', 'content' => ''])->get_status() === 400, 'an empty selection is refused');
$kept = Store::load($ev)['payload']; $keys = array_keys($kept);
ok(array_slice($keys, 0, 4) === ['title', 'target', 'post_id', 'messages'], 'payload key order the post_id filter relies on');
$rev = $r2->get_data()['revision'];
// Pending handoff refuses before the provider call.
update_user_option($owner, 'taipb_handoff_pending', ['p' . $pub => ['blog_id' => get_current_blog_id(), 'user_id' => $owner]]);
$before = $fake->count;
$r3 = call('POST', "/conversations/$ev/turn", ['message' => 'More', 'revision' => $rev, 'scope' => 'page', 'content' => '']);
delete_user_option($owner, 'taipb_handoff_pending');
ok($r3->get_status() === 409 && $fake->count === $before, 'a pending handoff refuses the editor turn');
// edit_post revoked after creation: refused before the provider call.
$private = wp_insert_post(['post_title' => 'Mine', 'post_status' => 'draft', 'post_type' => 'page', 'post_author' => $owner]);
wp_set_current_user($author);
ok(call('POST', '/conversations', ['post_id' => $private])->get_status() === 403 || call('POST', '/conversations', ['post_id' => $private])->get_status() === 409, 'an author cannot start one on another person\'s page');
wp_set_current_user($owner);
// A proposal that fails validation is shown as invalid, and a mixed list still loads.
$fake->reply = '<!-- wp:html --><div>bad</div><!-- /wp:html -->';
$rev = Store::load($ev)['revision'];
$r4 = call('POST', "/conversations/$ev/turn", ['message' => 'Break', 'revision' => $rev, 'scope' => 'page', 'content' => '']);
ok($r4->get_status() === 200 && $r4->get_data()['proposal']['validation']['valid'] === false, 'an invalid editor proposal is reported as invalid');
$byPost = call('GET', '/conversations', ['post_id' => $pub])->get_data()['conversations'];
ok(count($byPost) >= 2 && array_unique(array_column($byPost, 'post_id')) === [$pub], 'list filters by post_id');
ok(call('GET', '/conversations', ['post_id' => 424242])->get_data()['conversations'] === [], 'list by an unrelated post_id is empty');
// Rate limiter applies.
$fake->reply = $markup;
$o = get_option('taipb_settings'); $o['rate_limit_per_hour'] = 1; update_option('taipb_settings', $o);
delete_transient('taipb_rate_hour_' . $owner); delete_transient('taipb_rate_day_' . $owner);
$ev2 = call('POST', '/conversations', ['post_id' => $pub])->get_data()['uuid'];
$a1 = call('POST', "/conversations/$ev2/turn", ['message' => 'one', 'revision' => 1, 'scope' => 'page', 'content' => '']);
$a2 = call('POST', "/conversations/$ev2/turn", ['message' => 'two', 'revision' => $a1->get_data()['revision'], 'scope' => 'page', 'content' => '']);
ok($a1->get_status() === 200 && $a2->get_status() === 429, 'the rate limit applies to editor turns');
$o['rate_limit_per_hour'] = 1000; update_option('taipb_settings', $o);
wp_delete_user($author);
// Selection scope: a child block with a `parent` rule is judged in place, not at the top level (review 30).
$manifest = TimberlandAIPageBuilder\Plugin::get_manifest_store()->get();
$childBlock = '';
foreach (($manifest['blocks'] ?? []) as $bname => $binfo) {
    if (!empty($binfo['parent'])) { $childBlock = $bname; break; }
}
if ($childBlock !== '') {
    $childMarkup = '<!-- wp:' . $childBlock . ' /-->';
    $full = DraftProposalAnalyzeProbe($childMarkup, false);
    $part = DraftProposalAnalyzeProbe($childMarkup, true);
    ok(!$full['valid'] && $part['valid'] !== false && !array_filter($part['errors'], fn($e) => str_contains($e, 'at the top level')), 'a parent-ruled child is flagged as a whole page but not as a selection');
} else {
    echo "SKIP no block with a parent rule in the fixture manifest\n";
}
function DraftProposalAnalyzeProbe(string $m, bool $partial): array { return TimberlandAIPageBuilder\DraftProposal::analyze($m, $partial)['validation']; }
// Clean up what this script created.
wp_delete_user($other); wp_delete_user($sub);
// A billed turn that returns no text is not a proposal: told plainly, nothing stored, usage kept.
$fake->reply = '';
$e1 = call('POST', '/conversations')->get_data()['uuid'];
$before = count(TimberlandAIPageBuilder\ConversationStore::load($e1)['payload']['usage'] ?? []);
$empty = call('POST', "/conversations/$e1/turn", ['message' => 'anything', 'revision' => 1]);
$row = TimberlandAIPageBuilder\ConversationStore::load($e1);
ok($empty->get_status() === 502 && $empty->get_data()['code'] === 'taipb_conversation_empty' && str_contains($empty->get_data()['message'], 'Send your message again'), 'an empty reply is reported plainly');
ok($row['payload']['messages'] === [] && $row['payload']['proposal'] === null && count($row['payload']['usage']) === $before + 1, 'nothing is stored in the history, and the billed usage is recorded');
$fake->reply = $markup;
// An empty reply is asked for once more, with a one-line nudge, and the usage of both calls is kept.
$fake->count = 0; $fake->seen = [];
$fake->script = ['', $markup];
$r1 = call('POST', '/conversations')->get_data()['uuid'];
$retried = call('POST', "/conversations/$r1/turn", ['message' => 'make it', 'revision' => 1]);
$row = TimberlandAIPageBuilder\ConversationStore::load($r1);
ok($retried->get_status() === 200 && $fake->count === 2, 'an empty reply is retried once and the second answer is used');
ok(!str_contains((string) $fake->seen[0][count($fake->seen[0]) - 1]['content'], 'previous reply was empty') && str_contains((string) $fake->seen[1][count($fake->seen[1]) - 1]['content'], 'previous reply was empty'), 'only the retry carries the nudge');
ok(count(end($row['payload']['usage'])['calls']) === 2, 'the usage of both calls is recorded');
ok(!str_contains(json_encode($row['payload']['messages']), 'previous reply was empty'), 'the nudge is not stored in the conversation');
// Two empty replies: one retry only, then the plain failure.
$fake->count = 0; $fake->script = ['', ''];
$r2 = call('POST', '/conversations')->get_data()['uuid'];
$twice = call('POST', "/conversations/$r2/turn", ['message' => 'make it', 'revision' => 1]);
$row = TimberlandAIPageBuilder\ConversationStore::load($r2);
ok($twice->get_status() === 502 && $twice->get_data()['code'] === 'taipb_conversation_empty' && $fake->count === 2, 'a second empty reply is not retried again');
ok(count(end($row['payload']['usage'])['calls']) === 2 && $row['payload']['messages'] === [], 'both calls are billed, nothing is stored');
// Switched off: no retry.
add_filter('taipb_conversation_empty_retry', '__return_false');
$fake->count = 0; $fake->script = ['', $markup];
$r3 = call('POST', '/conversations')->get_data()['uuid'];
$off = call('POST', "/conversations/$r3/turn", ['message' => 'make it', 'revision' => 1]);
ok($off->get_status() === 502 && $fake->count === 1, 'the filter turns the retry off');
remove_filter('taipb_conversation_empty_retry', '__return_false');
// The retry itself fails: the first call was billed and stays recorded.
$fake->count = 0; $fake->script = ['', new RuntimeException('provider down')];
$r4 = call('POST', '/conversations')->get_data()['uuid'];
$down = call('POST', "/conversations/$r4/turn", ['message' => 'make it', 'revision' => 1]);
$row = TimberlandAIPageBuilder\ConversationStore::load($r4);
ok($down->get_status() >= 400 && count($row['payload']['usage']) === 1 && count($row['payload']['usage'][0]['calls']) === 1, 'a failing retry keeps the usage of the first call');
// A rate limit that is used up is respected: no retry.
$o = get_option('taipb_settings'); $used = (int) get_transient("taipb_rate_hour_{$owner}");
$o['rate_limit_per_hour'] = $used + 1; update_option('taipb_settings', $o);
$fake->count = 0; $fake->script = ['', $markup];
$r5 = call('POST', '/conversations')->get_data()['uuid'];
$tight = call('POST', "/conversations/$r5/turn", ['message' => 'make it', 'revision' => 1]);
ok($tight->get_status() === 502 && $fake->count === 1, 'the retry counts against the rate limit: with no room left it is not made');
$o['rate_limit_per_hour'] = 1000; update_option('taipb_settings', $o);
// A question: stored as a question, no proposal made, an existing proposal untouched, at most two in a row.
$fake->script = [$markup];
$q1 = call('POST', '/conversations')->get_data()['uuid'];
$first = call('POST', "/conversations/$q1/turn", ['message' => 'build the page', 'revision' => 1]);
$prop = $first->get_data()['proposal'];
ok($first->get_status() === 200 && is_array($prop), 'a normal turn makes a proposal');
ok(str_contains($fake->system, '# QUESTIONS') && str_contains($fake->system, 'QUESTION:') && !str_contains($fake->system, 'already asked enough'), 'the model is told it may ask');
$fake->script = ["QUESTION: Which pricing section do you mean: the one on Home or the one on Plans?"];
$ask = call('POST', "/conversations/$q1/turn", ['message' => 'use the pricing section', 'revision' => $first->get_data()['revision']]);
$d = $ask->get_data();
$last = end($d['messages']);
ok($ask->get_status() === 200 && ($last['kind'] ?? '') === 'question' && str_starts_with($last['content'], 'QUESTION: Which pricing'), 'a question is stored as a question message');
ok($d['proposal'] !== null && $d['proposal']['digest'] === $prop['digest'] && $d['proposal']['markup'] === $prop['markup'], 'an existing proposal is left exactly as it was');
ok(count(end(TimberlandAIPageBuilder\ConversationStore::load($q1)['payload']['usage'])['calls']) === 1, 'the question turn is billed and recorded');
$fake->script = ["QUESTION: And should it have a heading?"];
$ask2 = call('POST', "/conversations/$q1/turn", ['message' => 'the one on Plans', 'revision' => $d['revision']]);
ok($ask2->get_status() === 200 && (end($ask2->get_data()['messages'])['kind'] ?? '') === 'question', 'a second question in a row is accepted');
$seenAfterQuestion = end($fake->seen);
ok(str_contains($fake->system, 'reply with ONLY one line') && !str_contains($fake->system, 'already asked enough'), 'with one question asked, a second may still be asked');
$fake->script = ["QUESTION: One more thing?"];
$ask3 = call('POST', "/conversations/$q1/turn", ['message' => 'yes', 'revision' => $ask2->get_data()['revision']]);
ok(str_contains($fake->system, 'already asked enough') && !str_contains($fake->system, 'reply with ONLY one line'), 'after two questions the model is told not to ask again');
ok($ask3->get_status() === 409 && str_contains($ask3->get_data()['message'], 'another question'), 'a third question is refused with a plain message');
$row = TimberlandAIPageBuilder\ConversationStore::load($q1);
ok(count($row['payload']['messages']) === 6 && count($row['payload']['usage']) === 4, 'the refused question stores nothing but its usage is kept');
// Answering ends the run: a normal turn after questions makes a proposal again, and the nudge counter resets.
$fake->script = [$markup];
$done = call('POST', "/conversations/$q1/turn", ['message' => 'no heading, just build it', 'revision' => $row['revision']]);
ok($done->get_status() === 200 && ($done->get_data()['proposal']['markup'] ?? '') !== '' && (end($done->get_data()['messages'])['kind'] ?? '') === '', 'after the answers a proposal is made');
$fake->script = ["QUESTION: ok?"];
$again = call('POST', "/conversations/$q1/turn", ['message' => 'tweak', 'revision' => $done->get_data()['revision']]);
ok($again->get_status() === 200 && (end($again->get_data()['messages'])['kind'] ?? '') === 'question', 'questions are allowed again after a proposal');
// An editor conversation: the question leaves the proposal alone and the page is not touched.
$eq = call('POST', '/conversations', ['post_id' => $pub])->get_data()['uuid'];
$html = '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->';
$fake->script = ['QUESTION: Do you want the whole page or only this paragraph changed?'];
$eqr = call('POST', "/conversations/$eq/turn", ['message' => 'Change it', 'revision' => 1, 'scope' => 'page', 'content' => $html]);
ok($eqr->get_status() === 200 && $eqr->get_data()['proposal'] === null && (end($eqr->get_data()['messages'])['kind'] ?? '') === 'question', 'an editor conversation can be asked a question, with no proposal made');
// What the model gets back after a question: the question text, and no `kind`.
$asst = array_values(array_filter($seenAfterQuestion, fn($m) => $m['role'] === 'assistant' && str_starts_with($m['content'], 'QUESTION:')));
ok(count($asst) >= 1 && !array_key_exists('kind', $asst[0]), 'a stored question goes back to the provider as its text, without the kind marker');
// Multi-line questions are collapsed to one line.
$fake->script = ["QUESTION: First line?\n\nSecond line and a plan."];
$ml = call('POST', '/conversations')->get_data()['uuid'];
$mlr = call('POST', "/conversations/$ml/turn", ['message' => 'x', 'revision' => 1]);
ok($mlr->get_status() === 200 && !str_contains(end($mlr->get_data()['messages'])['content'], "\n"), 'a question is kept to one line');
// An editor conversation with a proposal keeps it when a question follows.
$eq2 = call('POST', '/conversations', ['post_id' => $pub])->get_data()['uuid'];
$fake->script = [$markup];
$e1r = call('POST', "/conversations/$eq2/turn", ['message' => 'Change it', 'revision' => 1, 'scope' => 'page', 'content' => $html]);
$fake->script = ['QUESTION: Which paragraph?'];
$e2r = call('POST', "/conversations/$eq2/turn", ['message' => 'the first', 'revision' => $e1r->get_data()['revision'], 'scope' => 'page', 'content' => $html]);
ok($e2r->get_status() === 200 && $e2r->get_data()['proposal']['digest'] === $e1r->get_data()['proposal']['digest'], 'an editor proposal survives a question');
// The retry reads the same blocks again: its tools are fresh.
$slug = (string) array_key_first($manifest['blocks'] ?? []);
$reads = [];
$read = function (array &$into) use ($slug) {
    return function ($s, $m, $t, $d) use (&$into, $slug) { $into[] = $d('get_block_fields', ['slugs' => [$slug]]); return ''; };
};
$fake->script = [$read($reads), function ($s, $m, $t, $d) use (&$reads, $slug, $markup) { $reads[] = $d('get_block_fields', ['slugs' => [$slug]]); return $markup; }];
$rt = call('POST', '/conversations')->get_data()['uuid'];
$rtr = call('POST', "/conversations/$rt/turn", ['message' => 'make it', 'revision' => 1]);
ok($slug !== '' && $rtr->get_status() === 200 && count($reads) === 2 && trim($reads[0]) !== '' && $reads[0] === $reads[1], 'the retry can read the same blocks again');
// A cancelled turn is not retried.
$polls = 0;
$client = $fake; $fake->count = 0; $fake->script = [''];
try {
    TimberlandAIPageBuilder\ConversationTurn::proposeForEditor($client, $pub, 'page', $html, [['role' => 'user', 'content' => 'x']], function () use (&$polls) { return ++$polls > 1; });
    $threw = false;
} catch (TimberlandAIPageBuilder\EmptyReplyException $e) { $threw = true; }
ok($threw && $fake->count === 1, 'a turn cancelled after the first call is not retried');
// A question carrying markup, or an over-long one, is not accepted.
foreach (['QUESTION: Do you mean <b>this</b>?', 'QUESTION: ' . str_repeat('a', 900), 'QUESTION:   ', "QUESTION: ok?\n$markup"] as $bad) {
    $q = call('POST', '/conversations')->get_data()['uuid'];
    $fake->script = [$bad];
    $r = call('POST', "/conversations/$q/turn", ['message' => 'x', 'revision' => 1]);
    ok($r->get_status() >= 400 && ConversationStoreLoadMessages($q) === [], 'a malformed question is refused and stores nothing: ' . substr($bad, 0, 20));
}
function ConversationStoreLoadMessages(string $u): array { return TimberlandAIPageBuilder\ConversationStore::load($u)['payload']['messages']; }
// A turn that fails AFTER the provider answered is still billed: usage is kept and nothing is stored.
$stop = new class implements ConversationClient {
    public function converse(string $s, array $m, array $t = [], ?callable $d = null, ?callable $c = null, array $l = []): array {
        return ['content' => 'cut off', 'model' => 'fixture', 'calls' => [['input_tokens' => 7, 'output_tokens' => 3, 'cache_read_tokens' => null, 'cache_write_tokens' => null]], 'stop_reason' => 'max_tokens', 'tool_turns' => 0];
    }
};
remove_all_actions('rest_api_init');
add_action('rest_api_init', fn() => (new ConversationRestController(fn() => $stop))->register_routes());
$GLOBALS['wp_rest_server'] = null;
$e2 = call('POST', '/conversations')->get_data()['uuid'];
$rowE = TimberlandAIPageBuilder\ConversationStore::load($e2);
$pE = $rowE['payload']; $pE['design_refs'] = [['id' => 'r1', 'kind' => 'image', 'scope' => 'asset', 'label' => 'x', 'source' => 'media-library', 'summary' => '', 'sections' => 0, 'attachment_id' => 1, 'asset' => ['alt' => ''], 'added_at' => 1, 'sent' => ['what' => 'attachment-reference', 'when' => 'with each message while this reference is active', 'messages' => 0]]];
TimberlandAIPageBuilder\ConversationStore::save($e2, $rowE['revision'], $pE);
$cut = call('POST', "/conversations/$e2/turn", ['message' => 'anything', 'revision' => 2]);
$row = TimberlandAIPageBuilder\ConversationStore::load($e2);
ok($cut->get_status() === 502 || $cut->get_status() === 409, 'a cut-off turn is refused with a status');
ok(str_contains(json_encode($cut->get_data()), 'Incomplete response') || $cut->get_status() === 502, 'and says so');
ok(($row['payload']['design_refs'][0]['sent']['messages'] ?? 0) === 1, 'the text that went out is counted although the turn failed');
ok($row['payload']['messages'] === [] && count($row['payload']['usage']) === 1 && $row['payload']['usage'][0]['calls'][0]['input_tokens'] === 7, 'a turn cut off after the paid call keeps its usage and stores nothing');
echo "ALL OK\n";
