<?php
// Executed only inside the runner-created container against its synthetic DB.
require '/web/wp-load.php';
use TimberlandAIPageBuilder\{GenerationReceipt, CheckQueue, VerificationRun};
if (!defined('TAIPB_DISPOSABLE_JOB') || get_option('taipb_disposable_job') !== TAIPB_DISPOSABLE_JOB
    || DB_HOST !== 'db' || DB_NAME !== 'phase2_test') { throw new RuntimeException('Disposable identity guard failed'); }
wp_set_current_user(1);
$count = 0;
function check($condition, string $label): void { global $count; if (!$condition) { fwrite(STDERR, 'ASSERTION_FAILED:' . $label . PHP_EOL); throw new RuntimeException($label); } ++$count; echo "PASS: $label\n"; }
function request(string $method, string $path, array $data = []): WP_REST_Response {
    $r = new WP_REST_Request($method, '/taipb/v1/' . $path);
    foreach ($data as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
function begin(int $id): array { $r = request('POST', 'checks/start', ['post_id' => $id]); check($r->get_status() === 200, 'start captures current state'); return $r->get_data(); }
function report(): array { return ['ok' => true, 'exit_code' => 0, 'covered_nothing' => [], 'specs' => array_map(static fn($spec) => ['spec' => $spec, 'ran' => 1, 'failed' => 0], ['canary.spec.js', 'css-complement.spec.js', 'accessibility.spec.js', 'load-order.spec.js', 'css-budget.spec.js', 'generated-media.spec.js'])]; }
function finish(int $id, array $run, ?array $payload = null): WP_REST_Response { return request('POST', 'checks/report', ['post_id' => $id, 'run_id' => $run['run_id'], 'report' => $payload ?? report()]); }
$ids = [];
foreach (['direct', 'structured', 'targeted-edit'] as $path) {
    $id = wp_insert_post(['post_title' => 'Fixture ' . $path, 'post_type' => 'page', 'post_status' => 'draft']);
    $markup = '<!-- wp:paragraph --><p>Generated ' . $path . ' fixture</p><!-- /wp:paragraph -->';
    $receipt = GenerationReceipt::offer($id, $markup, $path);
    check(!get_post_meta($id, CheckQueue::GENERATED_META, true), "$path generation alone does not enroll");
    wp_update_post(['ID' => $id, 'post_content' => $markup]);
    check((bool) get_post_meta($id, CheckQueue::GENERATED_META, true), "$path actual save enrolls");
    check(GenerationReceipt::apply($id, $receipt['id']), "$path save acknowledgement is idempotent");
    $ids[] = $id;
}
$id = wp_insert_post(['post_title' => 'Missing content', 'post_type' => 'page', 'post_status' => 'draft']);
$receipt = GenerationReceipt::offer($id, '<!-- wp:paragraph --><p>Must exist exactly</p><!-- /wp:paragraph -->', 'direct');
wp_update_post(['ID' => $id, 'post_content' => '<!-- wp:paragraph --><p>Different text</p><!-- /wp:paragraph -->']);
check(!get_post_meta($id, CheckQueue::GENERATED_META, true), 'missing or different output never enrolls');
$receipt = GenerationReceipt::offer(null, '<!-- wp:paragraph --><p>New ID output</p><!-- /wp:paragraph -->', 'structured');
check(!GenerationReceipt::apply($id, $receipt['id']), 'new post acknowledgement refuses missing output');
wp_update_post(['ID' => $id, 'post_content' => '<!-- wp:paragraph --><p>New ID output</p><!-- /wp:paragraph -->']);
check(GenerationReceipt::apply($id, $receipt['id']), 'new post explicit acknowledgement enrolls saved content');
$id = $ids[0];
$run = begin($id);
wp_update_post(['ID' => $id, 'post_title' => 'Changed while browser runs']);
check(finish($id, $run)->get_status() === 409, 'mid-run content change rejected');
foreach (['source', 'build', 'configuration', 'media', 'reference'] as $input) {
    $run = begin($id);
    file_put_contents('/web/inputs/' . $input, 'changed-' . random_bytes(8));
    check(finish($id, $run)->get_status() === 409, "$input change rejected independently");
}
$run = begin($id);
$bad = report(); $bad['specs'] = [];
check(finish($id, $run, $bad)->get_status() === 409, 'zero coverage rejected');
$bad = report(); $bad['specs'][0]['ran'] = 0;
check(finish($id, $run, $bad)->get_status() === 409, 'one empty spec rejected');
$bad = report(); $bad['exit_code'] = 1;
check(finish($id, $run, $bad)->get_status() === 200, 'runner error recorded');
check(CheckQueue::report_for($id)['ok'] === false, 'runner error cannot be reported as green');
check(finish($id, $run)->get_status() === 409, 'consumed run replay refused');
$run = begin($id);
check(finish($id, $run)->get_status() === 200, 'current complete report accepted');
check(!CheckQueue::pending_for($id), 'unchanged tested fingerprint is current');
update_post_meta($id, 'fixture_layout', 'changed');
check(CheckQueue::pending_for($id), 'rendered post options invalidate report without timestamp reliance');
$run = begin($id);
$user = wp_insert_user(['user_login' => 'other-editor', 'user_pass' => wp_generate_password(), 'role' => 'administrator']);
wp_set_current_user($user);
check(finish($id, $run)->get_status() === 409, 'different principal cannot submit another run');
wp_set_current_user(1);
$stored = get_post_meta($id, VerificationRun::META, true); $stored['expires'] = time() - 1; update_post_meta($id, VerificationRun::META, $stored);
check(finish($id, $run)->get_status() === 409, 'expired run refused');
$ids[] = $id;
$pending = CheckQueue::pending();
check(in_array($id, array_column($pending, 'id'), true), 'drafts are offered to authorized verification clients');
wp_set_current_user(0);
check(CheckQueue::pending() === [], 'anonymous clients cannot enumerate pending pages');
wp_set_current_user(1);
update_option('taipb_disposable_job', 'wrong-job');
check(request('POST', 'checks/start', ['post_id' => $id])->get_status() === 409, 'wrong disposable identity fails closed');
update_option('taipb_disposable_job', TAIPB_DISPOSABLE_JOB);
// Drive the real direct and structured orchestration through the existing scripted LLM
// interface. No external model/network, fabricated validation result or production key.
TimberlandAIPageBuilder\Plugin::instance()->activate();
$manifest = TimberlandAIPageBuilder\Tests\Fixture\ManifestFixture::manifest();
$manifest['version'] = TAIPB_VERSION;
set_transient('taipb_manifest_cache', $manifest, 3600);
update_option('taipb_settings', ['context_mode' => 'tools', 'token_budget' => 12000]);
$tool_calls = [
    ['name' => 'get_block_fields', 'input' => ['slugs' => ['card']]],
    ['name' => 'report_gap', 'input' => ['need' => 'Synthetic missing map', 'why' => 'No matching component in fixture catalogue']],
];
$plan = ['sections' => [['intent' => 'Fixture card', 'styles' => ['opacity' => 0], 'responsive' => ['mobile' => ['gap' => 12.5]], 'behaviour' => ['autoplay' => false]]]];
$tree = ['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'Fixture generated card']]]];
$client = new TimberlandAIPageBuilder\Tests\Fixture\FakeLLMClient([$tool_calls, json_encode($tree)]);
$controller = new TimberlandAIPageBuilder\RestController(static fn($model) => $client);
$r = new WP_REST_Request('POST', '/taipb/v1/structure');
foreach (['prompt' => 'Fixture card', 'decomposition' => $plan, 'use_patterns' => []] as $k => $v) { $r->set_param($k, $v); }
$result = $controller->handle_structure($r);
check($result instanceof WP_REST_Response && 200 === $result->get_status(), 'structured orchestration succeeds with admitted fields');
$data = $result->get_data();
check($data['gaps']['has_gaps'] && count($data['gaps']['reported']) === 1, 'structured response preserves reported gap');
check($data['context']['withheld'] === [], 'gaps remain distinct from withheld context');
check(count(TimberlandAIPageBuilder\GapLog::all()) === 1, 'structured gap is persisted');
check(str_contains($client->call(0)['system'], '"opacity":0') && str_contains($client->call(0)['system'], '"autoplay":false'), 'structured prompt preserves exact design values');
$markup = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Fixture generated card"}} /-->';
$direct_client = new TimberlandAIPageBuilder\Tests\Fixture\FakeLLMClient([$tool_calls, $markup]);
$direct = new TimberlandAIPageBuilder\MarkupGenerator(new TimberlandAIPageBuilder\Tests\Fixture\FakeManifestStore($manifest), new TimberlandAIPageBuilder\Tests\Fixture\FakeRateLimiter(), static fn($model) => $direct_client);
$direct_id = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Direct orchestration']);
$direct_result = $direct->generate('Fixture card', 'page', $direct_id, [], null, $plan);
check($direct_result['validation']['valid'] === true, 'direct pipeline produces validated markup');
check($direct_result['gaps']['reported'] === $data['gaps']['reported'], 'direct and structured gap contracts match');
check(str_contains($direct_client->call(0)['system'], '"opacity":0') && str_contains($direct_client->call(0)['system'], '"autoplay":false'), 'direct prompt preserves exact design values');
check(!get_post_meta($direct_id, CheckQueue::GENERATED_META, true), 'direct API result is not marked saved prematurely');
wp_update_post(['ID' => $direct_id, 'post_content' => $direct_result['markup']]);
check((bool) get_post_meta($direct_id, CheckQueue::GENERATED_META, true), 'direct API actual output enrolls on real save');
$assembly = new WP_REST_Request('POST', '/taipb/v1/assemble');
$structured_id = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Structured orchestration']);
foreach (['block_tree' => $tree, 'post_id' => $structured_id, 'decomposition' => $plan, 'gaps' => $data['gaps']['reported']] as $k => $v) { $assembly->set_param($k, $v); }
$assembled = $controller->handle_assemble($assembly)->get_data();
check($assembled['validation']['valid'] === true && $assembled['generation']['state'] === 'awaiting-save', 'structured assembly has the same awaiting-save enrollment contract');
wp_update_post(['ID' => $structured_id, 'post_content' => $assembled['markup']]);
check((bool) get_post_meta($structured_id, CheckQueue::GENERATED_META, true), 'structured API actual output enrolls on real save');
$invalid = new TimberlandAIPageBuilder\Tests\Fixture\FakeLLMClient([$tool_calls, json_encode(['blocks' => [['block' => 'core/paragraph']]])]);
$invalid_result = (new TimberlandAIPageBuilder\RestController(static fn($model) => $invalid))->handle_structure($r);
check(is_wp_error($invalid_result) && $invalid_result->get_error_data()['status'] === 422, 'unlisted core downgrade is explicitly refused');
$invalid = new TimberlandAIPageBuilder\Tests\Fixture\FakeLLMClient([$tool_calls, 'not-json']);
$invalid_result = (new TimberlandAIPageBuilder\RestController(static fn($model) => $invalid))->handle_structure($r);
check(is_wp_error($invalid_result), 'invalid structure is explicit, never a direct-generation fallback');
check(count(TimberlandAIPageBuilder\GapLog::all()) === 4, 'reported gaps survive invalid structure output too');
require_once ABSPATH . 'wp-admin/includes/image.php';
$upload = wp_upload_bits('fixture.png', null, file_get_contents('/plugin/tests/Fixture/media/fixture.png'));
check(empty($upload['error']), 'synthetic PNG uploaded to disposable storage');
$attachment = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Synthetic asset', 'post_status' => 'inherit'], $upload['file']);
foreach (['fixture.webp', 'fixture-32x24.png', 'fixture-32x24.webp'] as $file) { copy('/plugin/tests/Fixture/media/' . $file, dirname($upload['file']) . '/' . $file); }
wp_update_attachment_metadata($attachment, ['width' => 64, 'height' => 48, 'file' => _wp_relative_upload_path($upload['file']),
    'sizes' => ['fixture-small' => ['file' => 'fixture-32x24.png', 'width' => 32, 'height' => 24, 'mime-type' => 'image/png']]]);
$draft = wp_insert_post(['post_title' => 'Unpublished synthetic preview', 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => '<!-- wp:paragraph --><p id="fixture-secret">Synthetic draft content</p><!-- /wp:paragraph -->']);
$private = wp_insert_post(['post_title' => 'Private synthetic preview', 'post_type' => 'page', 'post_status' => 'private', 'post_content' => '<!-- wp:paragraph --><p id="fixture-private">Synthetic private content</p><!-- /wp:paragraph -->']);
foreach ([$draft, $private] as $preview_id) {
    $content = get_post_field('post_content', $preview_id) . '<!-- wp:phase2/asset {"id":' . $attachment . '} /-->';
    wp_update_post(['ID' => $preview_id, 'post_content' => $content]);
    update_post_meta($preview_id, GenerationReceipt::STATE, ['state' => ['design' => ['sections' => [['structure' => [['image_ids' => [$attachment]]]]]]]]);
}
$background = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Background asset', 'post_content' => '<!-- wp:phase2/asset {"id":' . $attachment . ',"background":true} /-->']);
$missing_media = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Missing expected resource', 'post_content' => '<!-- wp:paragraph --><p>The expected image is absent.</p><!-- /wp:paragraph -->']);
foreach ([$background, $missing_media] as $preview_id) {
    update_post_meta($preview_id, GenerationReceipt::STATE, ['state' => ['design' => ['sections' => [['structure' => [['image_ids' => [$attachment]]]]]]]]);
}
file_put_contents('/web/browser-fixture.json', json_encode(['background' => $background, 'missing_media' => $missing_media, 'image' => $attachment, 'draft' => $draft, 'private' => $private, 'user' => 'fixture-admin', 'password' => WP_Application_Passwords::create_new_application_password(1, ['name' => 'disposable-verifier'])[0]], JSON_THROW_ON_ERROR));
echo "Assertions: $count\n";
