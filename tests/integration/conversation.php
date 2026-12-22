<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database. */

use TimberlandAIPageBuilder\ConversationRuntime as Runtime;
use TimberlandAIPageBuilder\ConversationStore as Store;
use TimberlandAIPageBuilder\DraftProposal as Proposal;
use TimberlandAIPageBuilder\DraftService as Draft;
use TimberlandAIPageBuilder\ConversationClient;
use TimberlandAIPageBuilder\ConversationTurn;
use TimberlandAIPageBuilder\CheckQueue;
use TimberlandAIPageBuilder\GenerationReceipt;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST')
    || TAIPB_SYNTHETIC_TEST !== true || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_'
    || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}

function expectPhase(bool $ok, string $label): void {
    if (!$ok) {
        throw new LogicException($label);
    }
    echo "OK $label\n";
}
function applyPhase(Proposal $proposal, string $key): array {
    return Draft::apply($proposal, $proposal->reviewToken($key), $key);
}
function refusePhase(callable $attempt, string $part): void {
    try {
        $attempt();
    } catch (RuntimeException $e) {
        expectPhase(str_contains($e->getMessage(), $part), $part . ' / ' . $e->getMessage());
        return;
    }
    throw new LogicException("Expected rejection: $part");
}

if (!TAIPB_CONVERSATIONS) {
    refusePhase(fn() => Proposal::context(0), 'unavailable');
    return;
}
expectPhase(TimberlandAIPageBuilder\Plugin::sanitize_settings(['conversation_months'=>'18'])['conversation_months'] === 18, 'settings save');
expectPhase(TimberlandAIPageBuilder\Plugin::sanitize_settings(['conversation_months'=>'0'])['conversation_months'] === (get_option('taipb_settings')['conversation_months'] ?? 12), 'invalid settings preserve prior value');
expectPhase(Runtime::enabled() && wp_next_scheduled(Runtime::CRON), 'enabled with cleanup scheduled');
$uuid = wp_generate_uuid4();
$owner = get_current_user_id();
$payload = ['messages' => [['role' => 'user', 'content' => 'A/B “菊”']]];
expectPhase(Store::save($uuid, 0, $payload) === 1 && Store::save($uuid, 0, []) === 0, 'create once');
expectPhase(Store::save($uuid, 1, $payload) === 2 && !Store::save($uuid, 1, []), 'optimistic revision');
expectPhase(Store::load($uuid) === ['revision' => 2, 'payload' => $payload], 'session round trip');
$other = wp_insert_user(['user_login' => 'editor-' . $uuid, 'user_pass' => wp_generate_password(), 'role' => 'editor']);
wp_set_current_user($other);
Store::delete($uuid);
expectPhase(Store::load($uuid) === null && !Store::save($uuid, 2, []), 'second editor cannot read, edit or delete');
wp_set_current_user($owner);
expectPhase(Store::load($uuid)['revision'] === 2, 'owner retains conversation');
$markup = '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->';
$context = Proposal::context(0);
$fake = new class($markup) implements ConversationClient {
    public int $count = 0;
    public function __construct(private string $markup) {}
    public function converse(string $system_prompt, array $messages, array $tools = [], ?callable $dispatch = null,
        ?callable $should_cancel = null, array $limits = []): array {
        ++$this->count;
        expectPhase($tools[0]['read_only'] && count($messages) === 3, 'bounded server context');
        return ['content'=>$this->markup, 'model'=>'fixture', 'calls'=>[], 'stop_reason'=>'end_turn'];
    }
};
$history = [['role'=>'user','content'=>'Create'],['role'=>'assistant','content'=>'Clarify'],['role'=>'user','content'=>'Greeting']];
update_user_option($owner, 'taipb_handoff_pending', ['p0'=>['blog_id'=>get_current_blog_id(),'user_id'=>$owner]]);
refusePhase(fn() => ConversationTurn::propose($fake, 0, 'Fixture', $history), 'pending');
delete_user_option($owner, 'taipb_handoff_pending');
expectPhase($fake->count === 0, 'no provider call during pending handoff');
// Explicitly test a denied request, then initialize the synthetic user's counters for the success case.
set_transient('taipb_rate_hour_' . $owner, PHP_INT_MAX, HOUR_IN_SECONDS);
refusePhase(fn() => ConversationTurn::propose($fake, 0, 'Fixture', $history), 'rate limit');
expectPhase($fake->count === 0, 'rate limit before model call');
delete_transient('taipb_rate_hour_' . $owner);
delete_transient('taipb_rate_day_' . $owner);
$turn = ConversationTurn::propose($fake, 0, 'Fixture', $history, ['brief:1']);
expectPhase($fake->count === 1 && $turn['proposal']->markup === $markup, 'offline multi-turn proposal');
$export = Store::exporters([])['taipb-conversations']['callback'];
expectPhase(count($export(wp_get_current_user()->user_email)['data']) > 0, 'privacy export');
update_option('taipb_conversation_schema', '0');
Store::install();
expectPhase(Store::load($uuid)['revision'] === 2, 'schema reconciliation preserves data');
$p = Proposal::inspect($context, 'Fixture', $markup, ['brief:1']);
expectPhase($p->inspection['validation']['valid'], 'valid proposal');
foreach (['<!-- wp:missing/unknown /-->', '<!-- wp:block {"ref":99999999} /-->', str_replace('Hello', '<script>alert(1)</script>', $markup)] as $bad) {
    expectPhase(!Proposal::inspect($context, 'Unsafe', $bad)->inspection['validation']['valid'], 'invalid proposal refused');
}
foreach ([
    '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->',
    '<!-- wp:image --><figure class="wp-block-image"><img src="https://fixture.invalid/test.jpg" alt=""/></figure><!-- /wp:image -->',
] as $native) {
    expectPhase(Proposal::inspect($context, 'Native', $native)->inspection['validation']['valid'], 'void-element normalization');
}
foreach (['[gallery]', '<img src="test" onerror="bad()"/>'] as $unsafe) {
    expectPhase(!Proposal::inspect($context, 'Unsafe', str_replace('Hello', $unsafe, $markup))->inspection['validation']['valid'], 'executable content rejected');
}
$retries = $wpdb->reconnect_retries;
$key = wp_generate_uuid4();
refusePhase(fn() => Draft::apply($p, str_repeat('0',64), $key), 'unconfirmed');
$created = applyPhase($p, $key);
$id = $created['post_id'];
expectPhase(!$created['replayed'] && get_post_status($id) === 'draft' && get_post_field('post_content', $id, 'raw') === $markup, 'native draft');
expectPhase(get_post_meta($id, GenerationReceipt::STATE, true)['receipt'] === $created['receipt'] && CheckQueue::pending_for($id), 'verification pending');
$again = applyPhase($p, $key);
expectPhase($again['replayed'] && $again['post_id'] === $id, 'durable retry');
$otherP = Proposal::inspect($context, 'Different', $markup);
refusePhase(fn() => applyPhase($otherP, $key), 'already used');
$metaChange = Proposal::inspect(Proposal::context($id), 'Fixture', $markup);
update_post_meta($id, 'colour', 'blue');
refusePhase(fn() => applyPhase($metaChange, wp_generate_uuid4()), 'context changed');
update_post_meta($id, '_colour', 'field_synthetic');
update_post_meta($id, '_wp_page_template', 'default');
$change = Proposal::inspect(Proposal::context($id), 'Edited', str_replace('Hello', 'Changed', $markup));
$editKey = wp_generate_uuid4();
applyPhase($change, $editKey);
expectPhase(get_post_meta($id, 'colour', true) === 'blue' && get_post_meta($id, '_colour', true) === 'field_synthetic'
    && get_post_meta($id, '_wp_page_template', true) === 'default', 'ACF companion and template preserved');
expectPhase(applyPhase($change, $editKey)['replayed'], 'update replay');
$stale = Proposal::inspect(Proposal::context($id), 'Replacement', $markup);
wp_update_post(['ID' => $id, 'post_title' => 'Human']);
refusePhase(fn() => applyPhase($stale, wp_generate_uuid4()), 'context changed');
expectPhase(get_post($id)->post_title === 'Human', 'manual change preserved');
update_post_meta($id, '_edit_lock', time() . ':' . $owner);
refusePhase(fn() => Proposal::context($id), 'active editor');
delete_post_meta($id, '_edit_lock');
update_post_meta($id, '_tlx_rev_original', 42);
refusePhase(fn() => Proposal::context($id), 'ordinary');
delete_post_meta($id, '_tlx_rev_original');
wp_update_post(['ID' => $id, 'post_status' => 'publish']);
refusePhase(fn() => Proposal::context($id), 'ordinary');
$token = $p->reviewToken($key);
refusePhase(fn() => Draft::apply($p, $token, wp_generate_uuid4()), 'unconfirmed');
wp_set_current_user(0);
refusePhase(fn() => Draft::apply($p, $token, $key), 'unauthorized');
wp_set_current_user($owner);

$mutate = static function ($data) {
    if ($data['post_type'] === 'page') {
        expectPhase($GLOBALS['wpdb']->reconnect_retries === 0, 'no reconnect in save hook');
        $data['post_title'] = 'Unexpected change';
    }
    return $data;
};
$retry = wp_generate_uuid4();
$before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'");
add_filter('wp_insert_post_data', $mutate);
refusePhase(fn() => applyPhase($p, $retry), 'did not match');
remove_filter('wp_insert_post_data', $mutate);
expectPhase($wpdb->reconnect_retries === $retries, 'reconnection policy restored');
expectPhase($before === (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'"), 'write rolled back');
expectPhase(!applyPhase($p, $retry)['replayed'], 'retry after rollback');

$table = $wpdb->prefix . 'taipb_conversations';
$wpdb->update($table, ['updated_at' => strtotime('-2 months')], ['uuid' => $uuid]);
$settings = get_option('taipb_settings', []);
update_option('taipb_settings', array_merge($settings, ['conversation_months' => 1]));
expectPhase(Store::load($uuid) === null && !Store::save($uuid, 2, []), 'shorter retention enforced before cron');
do_action(Runtime::CRON);
update_option('taipb_settings', $settings);
expectPhase(Store::load($uuid) === null && applyPhase($p, $key)['replayed'], 'cleanup preserves draft keys');

Store::save($uuid, 0, $payload);
$erase = Store::erasers([])['taipb-conversations']['callback'];
expectPhase($erase(wp_get_current_user()->user_email)['items_removed'] && !Store::load($uuid), 'privacy erasure');

$acfMarkup = '<!-- wp:acf/alert {"name":"acf/alert","data":{"alert_title":"News","_alert_title":"field_696ef00d95db5"},"mode":"preview"} /-->';
$acfProposal = Proposal::inspect(Proposal::context(0), 'ACF', $acfMarkup);
expectPhase($acfProposal->inspection['validation']['valid'], 'registered native ACF alert');
$acfId = applyPhase($acfProposal, wp_generate_uuid4())['post_id'];
expectPhase(get_post($acfId)->post_content === $acfMarkup, 'native ACF block data round trip');
$pattern = wp_insert_post(['post_type'=>'wp_block','post_status'=>'publish','post_title'=>'Shared','post_content'=>$markup]);
$reference = '<!-- wp:block {"ref":' . $pattern . '} /-->';
$patternProposal = Proposal::inspect(Proposal::context(0), 'Shared', $reference);
expectPhase($patternProposal->inspection['patterns'][0]['id'] === $pattern, 'synced pattern identity');
wp_update_post(['ID'=>$pattern,'post_content'=>str_replace('Hello','New', $markup)]);
refusePhase(fn() => applyPhase($patternProposal, wp_generate_uuid4()), 'Proposal changed');
