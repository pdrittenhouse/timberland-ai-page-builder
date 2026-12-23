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

// A bare ampersand copied from a design ("Sleep & Rest") is written the way WordPress's filter expects, so the proposal is not refused as unsafe.
$amp = '<!-- wp:acf/section {"name":"acf/section","data":[],"mode":"preview"} -->'
    . '<!-- wp:acf/row {"name":"acf/row","data":[],"mode":"preview"} -->'
    . '<!-- wp:acf/column {"name":"acf/column","data":{"col_width":1,"col_width_0_breakpoint":"lg","col_width_0_width":"12"},"mode":"preview"} -->'
    . '<!-- wp:paragraph --><p>Sleep & Rest &amp; Calm &#8217;s <a href="https://example.com/?a=1&b=2">Tea & Co</a></p><!-- /wp:paragraph -->'
    . '<!-- /wp:acf/column --><!-- /wp:acf/row --><!-- /wp:acf/section -->';
$before = DraftProposal::analyze($amp)['validation'];
ok(in_array('Markup requires unsafe HTML filtering.', $before['errors'], true), 'a reply with bare ampersands is refused as "unsafe HTML" as it stands (the failure seen live)');
$client = new class($amp) implements ConversationClient {
    public function __construct(private string $reply) {}
    public function converse(string $s, array $m, array $t = [], ?callable $d = null, ?callable $c = null, array $l = []): array {
        return ['content' => $this->reply, 'model' => 'fixture', 'calls' => [], 'stop_reason' => 'end_turn', 'tool_turns' => 0];
    }
};
$page = wp_insert_post(['post_type' => 'page', 'post_title' => 'Amp test', 'post_status' => 'draft']);
$turn = ConversationTurn::proposeForEditor($client, $page, 'page', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', [['role' => 'user', 'content' => 'Tea & Co page']]);
$mk = $turn['analysis']['markup'];
ok($turn['analysis']['validation']['valid'] === true, 'the same reply validates after the turn: ' . implode(' | ', $turn['analysis']['validation']['errors']));
ok(str_contains($mk, 'Sleep &amp; Rest') && str_contains($mk, 'Rest &amp; Calm') && !str_contains($mk, '&amp;amp;') && str_contains($mk, '&#8217;s') && str_contains($mk, 'a=1&amp;b=2'), 'text and attributes get &amp;, existing entities are left alone');
wp_delete_post($page, true);
// Inside a block comment the JSON escape is used, with the same meaning.
$n = ConversationTurn::normaliseAmpersands('<!-- wp:acf/card {"name":"acf/card","data":{"title":"Sleep & Rest","body":"a \u0026 b"}} --><p>x & y</p><!-- /wp:acf/card -->');
$json = json_decode(substr($n, strlen('<!-- wp:acf/card '), strpos($n, ' -->') - strlen('<!-- wp:acf/card ')), true);
ok($json['data']['title'] === 'Sleep & Rest' && $json['data']['body'] === 'a & b' && str_contains($n, '<p>x &amp; y</p>') && substr_count($n, '\u0026') === 2, 'a block comment keeps its JSON valid and its meaning (it still needs the prompt rule to pass the filter)');
ok(ConversationTurn::normaliseAmpersands('<!-- wp:paragraph --><p>a &foo; b &amp; c</p><!-- /wp:paragraph -->') === '<!-- wp:paragraph --><p>a &amp;foo; b &amp; c</p><!-- /wp:paragraph -->', 'an unknown named entity is escaped, a known one is kept');
ok(ConversationTurn::normaliseAmpersands('<!-- wp:paragraph --><p>Rock &amp; roll &copy; 5 &lt; 6</p><!-- /wp:paragraph -->') === '<!-- wp:paragraph --><p>Rock &amp; roll &copy; 5 &lt; 6</p><!-- /wp:paragraph -->', 'markup that is already correct is unchanged');

// An ampersand in block field data cannot be kept by WordPress's filter: the refusal says so plainly, and the prompt tells the model to avoid it.
$field = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Sleep \u0026 Rest"},"mode":"preview"} --><!-- /wp:acf/card -->';
$why = DraftProposal::analyze($field)['validation']['errors'];
ok(count(array_filter($why, fn($e) => str_contains($e, 'In a text field write "and"'))) === 1 && !in_array('Markup requires unsafe HTML filtering.', $why, true), 'a "&" in block field data is refused with the reason and the fix');
$same = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Sleep and Rest"},"mode":"preview"} --><!-- /wp:acf/card -->';
ok(!count(array_filter(DraftProposal::analyze($same)['validation']['errors'], fn($e) => str_contains($e, 'filter'))), 'the same field written with "and" passes the filter check');
$other = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"x"},"mode":"preview"} --><p onclick="x()">hi</p><!-- /wp:acf/card -->';
ok(in_array('Markup requires unsafe HTML filtering.', DraftProposal::analyze($other)['validation']['errors'], true), 'a genuinely unsafe attribute still gets the generic refusal');
ok(str_contains((string) (new ReflectionClassConstant('TimberlandAIPageBuilder\ConversationTurn', 'AMPERSAND_RULES'))->getValue(), 'write "and"'), 'the prompt rule exists');

// Whatever entity forms a model writes, the normalised text is stable under the filter (so it is never refused as "unsafe").
$forms = '<!-- wp:paragraph --><p>it&#39;s &apos;x&apos; &#X41; &#0; &nbsp; &hellip; &check; a & b &#123 &foo;</p><!-- /wp:paragraph -->';
$norm = ConversationTurn::normaliseAmpersands($forms);
ok(wp_kses_post($norm) === $norm, 'normalised entity forms (&#39; &apos; &#X41; &#0; unknown names, bare &) are stable under the filter: ' . $norm);
// A tool result the validator would discard must not be charged to the budget or recorded as served.
use TimberlandAIPageBuilder\{BlockContextTool, PromptBudget, PromptBuilder, Plugin, ConversationValidator};
$manifest = Plugin::get_manifest_store()->get();
$pb = new PromptBuilder($manifest, Plugin::get_schema_oracle());
$budget = new PromptBudget(['post_type' => 'page'], 100000);
$tool = new BlockContextTool($manifest, $budget, $pb, ConversationValidator::MAX_TOOL_RESULT_BYTES - 512);
$slugs = ['acf/section', 'acf/hero-unit', 'acf/button', 'acf/card'];
$first = $tool->dispatch(BlockContextTool::NAME, ['slugs' => $slugs]);
ok(strlen($first) <= ConversationValidator::MAX_TOOL_RESULT_BYTES - 512, 'a multi-block request stays under the result limit: ' . strlen($first));
ok(str_contains($first, 'NOT SERVED'), 'blocks that do not fit are reported as not served');
$spent = $budget->report()['spent'];
$served = $tool->served();
ok(count($served) >= 1 && count($served) < count($slugs), 'only what was delivered is recorded as served');
$again = $tool->dispatch(BlockContextTool::NAME, ['slugs' => array_values(array_diff($slugs, $served))]);
ok(!str_contains($again, 'budget') && strlen($again) > 500, 'the rest can be requested again and is delivered, not skipped as a duplicate');
ok($budget->report()['spent'] > $spent, 'and only then charged');
// Many slugs: the notes for the ones that do not fit must not push the reply over the limit.
$budget2 = new PromptBudget(['post_type' => 'page'], 1000000);
$tool2 = new BlockContextTool($manifest, $budget2, $pb, ConversationValidator::MAX_TOOL_RESULT_BYTES - 512);
$many = array_merge(['acf/section', 'acf/hero-unit'], array_map(fn($i) => 'acf/nope-' . str_repeat('x', 300) . $i, range(1, 10)));
$r = $tool2->dispatch(BlockContextTool::NAME, ['slugs' => $many]);
ok(strlen($r) <= ConversationValidator::MAX_TOOL_RESULT_BYTES - 512, 'twelve slugs with long unknown names still fit the limit: ' . strlen($r));
$tight = new BlockContextTool($manifest, new PromptBudget(['post_type' => 'page'], 1000000), $pb, 3000);
$one = $tight->dispatch(BlockContextTool::NAME, ['slugs' => ['acf/section']]);
ok(str_contains($one, 'TOO LARGE') && str_contains($one, '`fields`') && $tight->served() === [], 'a block larger than the limit is told to be requested in pieces, and is not marked served');
$mixed = (new BlockContextTool($manifest, new PromptBudget(['post_type' => 'page'], 1000000), $pb, 3000))->dispatch(BlockContextTool::NAME, ['slugs' => ['acf/nope', 'acf/section']]);
ok(str_contains($mixed, 'TOO LARGE'), 'a too-large block is recognised even after an earlier unknown slug');
// An existing block in URL mode keeps its mode even if a stale attachment id is also present.
$card = '<!-- wp:acf/card {"name":"acf/card","data":{"include_image":"1","image_image_type":"url","image_image_url":"https://example.com/a.jpg","image_image":42},"mode":"preview"} /-->';
$gen = new TimberlandAIPageBuilder\MarkupGenerator(Plugin::get_manifest_store(), new TimberlandAIPageBuilder\RateLimiter());
$out = $gen->finalize_markup($card, 'Reword');
ok(str_contains($out, '"image_image_type":"url"') && str_contains($out, '"image_image_url":"https://example.com/a.jpg"'), 'an existing URL-mode image is not switched to file mode');
echo "ALL OK\n";
