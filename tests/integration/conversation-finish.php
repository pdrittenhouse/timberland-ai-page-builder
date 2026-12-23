<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). */

use TimberlandAIPageBuilder\ConversationClient;
use TimberlandAIPageBuilder\ConversationTurn;
use TimberlandAIPageBuilder\DraftProposal;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }

// What the prompt tells the model to write: field names only, no `_field` companions. The server must add them, as generate() does.
$bare = '<!-- wp:acf/section {"name":"acf/section","data":[],"mode":"preview"} -->'
    . '<!-- wp:acf/row {"name":"acf/row","data":[],"mode":"preview"} -->'
    . '<!-- wp:acf/column {"name":"acf/column","data":{"col_width":1,"col_width_0_breakpoint":"lg","col_width_0_width":"12"},"mode":"preview"} -->'
    . '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->'
    . '<!-- /wp:acf/column --><!-- /wp:acf/row --><!-- /wp:acf/section -->';
$raw = DraftProposal::analyze($bare)['validation'];
ok($raw['valid'] === false && str_contains(implode(' ', $raw['errors']), 'companion'), 'bare markup (as the prompt asks for it) fails validation on its own');

$client = new class($bare) implements ConversationClient {
    public function __construct(private string $reply) {}
    public function converse(string $s, array $m, array $t = [], ?callable $d = null, ?callable $c = null, array $l = []): array {
        return ['content' => $this->reply, 'model' => 'fixture', 'calls' => [], 'stop_reason' => 'end_turn', 'tool_turns' => 0];
    }
};
$page = wp_insert_post(['post_type' => 'page', 'post_title' => 'Finish test', 'post_status' => 'draft']);
$turn = ConversationTurn::proposeForEditor($client, $page, 'page', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', [['role' => 'user', 'content' => 'Make a column']]);
$v = $turn['analysis']['validation'];
ok($v['valid'] === true && str_contains($turn['analysis']['markup'], '"_col_width"'), 'the server adds the companion keys, so the same reply validates: ' . implode(' | ', $v['errors']));
wp_delete_post($page, true);
echo "ALL OK\n";
