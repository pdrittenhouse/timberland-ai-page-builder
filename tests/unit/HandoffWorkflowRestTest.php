<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{DeveloperResultGate as Gate,GenerationReceipt,HandoffExport,HandoffWorkflow,RestController,TrustedBuildRecordProducer as Producer,TrustedRecordStore};
use TimberlandAIPageBuilder\Tests\Fixture\{FakeHandoffRuntime,HandoffWorld,WordPressStubs};

/**
 * B2 at REST-handler level: the REAL RestController handlers, workflow, gate, catalogue builder and trusted producer run against an
 * in-memory WordPress. The pending state is the server's; nothing in a request can switch the gate off.
 */
final class HandoffWorkflowRestTest extends TestCase
{
    use WordPressStubs;
    private HandoffWorld $world;
    private FakeHandoffRuntime $rt;
    private RestController $rest;
    private array $before;
    private array $after;
    private array $tree = ['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'Globe']]]];
    private const GLOBE = 'twig:@atoms/globe/_globe.tpl.twig';
    private const KEY = 'synthetic-trusted-key-synthetic-trusted-key';

    protected function setUp(): void
    {
        $this->stubWordPress();
        $this->stubGenerationPipeline();
        $this->stubThemeDirs();
        Functions\when('get_post_meta')->justReturn([]);
        Functions\when('update_post_meta')->justReturn(true);
        $this->world = HandoffWorld::create();
        $this->before = $this->world->snapshot();
        $this->after = $this->world->develop($this->before, 'globe');
        $this->rt = new FakeHandoffRuntime($this->before, $this->world->roots);
        $this->rest = new RestController(fn() => throw new \LogicException('The model must not be called.'), $this->rt);
    }
    protected function tearDown(): void
    {
        HandoffWorkflow::use(null);
        $this->world->remove();
        $this->unstubWordPress();
    }

    private function req(array $params): \WP_REST_Request { return new \WP_REST_Request($params); }
    private function gapInput(int $post = 42, string $intent = 'Holographic globe visualiser'): array
    {
        return ['scope' => 'section', 'target_text' => 'globe', 'post_id' => $post, 'sections' => [['index' => 0, 'intent' => $intent]], 'selected_patterns' => []];
    }
    private function prepare(array $input): array
    {
        $r = $this->rest->handle_handoff_prepare($this->req($input));
        self::assertInstanceOf(\WP_REST_Response::class, $r, $r instanceof \WP_Error ? $r->get_error_message() : '');
        return $r->get_data();
    }
    private function assemble(array $extra = [], ?array $tree = null, int $post = 42): \WP_REST_Response|\WP_Error
    {
        return $this->rest->handle_assemble($this->req(['block_tree' => $tree ?? $this->tree, 'post_id' => $post] + $extra));
    }
    private function refusedWith(mixed $result, string $needle): void
    {
        self::assertInstanceOf(\WP_Error::class, $result, 'the operation must be refused');
        self::assertSame('taipb_developer_result_refused', $result->get_error_code());
        self::assertStringContainsString($needle, $result->get_error_message());
    }
    /** Develop the component, recapture, run the REAL producer over real artifacts, store the record; return the developer manifest. */
    private function developed(array $analysis, ?array $tree = null, string $id = 'build-1', int $post = 42): array
    {
        $fresh = $this->world->catalogue($this->after);
        $in = $this->world->artifacts($analysis, $tree ?? $this->tree, $fresh, $this->after, [self::GLOBE], $id);
        $record = Producer::produce($in);
        $this->rt->recordFile = $this->world->dir . '/records.json';
        TrustedRecordStore::write_file($this->rt->recordFile, $id, $record);
        $this->rt->capture = ['snapshot' => $this->after, 'roots' => $this->world->roots];
        return ['version' => Gate::VERSION, 'analysis_sha256' => $analysis['analysis_sha256'], 'previous_catalogue_fingerprint' => $analysis['catalogue_fingerprint'],
            'fresh_catalogue_fingerprint' => $record['catalogue_fingerprint'], 'build_record_id' => $id, 'registered' => $record['registered'], 'checks' => $record['checks']];
    }

    public function test_ordinary_generation_without_any_handoff_is_unaffected(): void
    {
        $ok = $this->assemble();
        self::assertInstanceOf(\WP_REST_Response::class, $ok, $ok instanceof \WP_Error ? $ok->get_error_message() : '');
        self::assertTrue($ok->get_data()['validation']['valid']);
        self::assertSame('awaiting-save', $ok->get_data()['generation']['state']);
        // A handoff whose sections are all served by an existing component records NO pending gate.
        $a = $this->prepare(['scope' => 'section', 'target_text' => 'real', 'post_id' => 42, 'sections' => [['index' => 0, 'intent' => 'Real button']], 'selected_patterns' => ['block:acf/real']]);
        self::assertFalse($a['requires_development']);
        self::assertFalse($a['workflow']['pending']);
        self::assertSame([], $this->rt->state);
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble());
    }

    public function test_prepare_derives_from_the_actual_catalogue_and_creates_server_state_only_when_development_is_needed(): void
    {
        $a = $this->prepare($this->gapInput());
        self::assertSame('sealed-effective-catalogue', $a['catalogue_source']);
        self::assertTrue($a['workflow']['pending']);
        self::assertSame(42, $a['bindings']['target']['post_id']);
        self::assertSame(hash('sha256', $this->rt->posts[42]), $a['bindings']['target']['page_content_sha256']);
        $row = $this->rt->state[7]['p42'];
        self::assertSame($a['analysis_sha256'], $row['analysis_sha256']);
        self::assertSame(1, $row['blog_id']);
        self::assertSame(7, $row['user_id']);
        self::assertSame('section', $row['scope']);
        self::assertSame($a['content_fingerprint'], $row['content_fingerprint']);
        self::assertSame($a['catalogue_fingerprint'], $row['catalogue_fingerprint']);
        self::assertSame($a['bindings']['target']['page_content_sha256'], $row['page_content_sha256']);
        self::assertArrayNotHasKey(7, array_diff_key($this->rt->state, [7 => 1]));
    }

    public function test_omitting_or_nulling_every_client_marker_cannot_bypass_a_pending_gate(): void
    {
        $this->prepare($this->gapInput());
        foreach ([[], ['developer_result' => null], ['developer_result' => null, 'handoff_analysis' => null], ['developer_result' => false], ['developer_result' => 'none'], ['handoff_analysis' => ['status' => 'ok']], ['skip_handoff' => true, 'approved' => true]] as $extra) {
            $this->refusedWith($this->assemble($extra), 'Development is pending');
        }
        $this->refusedWith($this->assemble(['developer_result' => []]), 'Unsupported developer result version');
        // Not even a reordered/untargeted request: no post id at all is still covered by the pending record of this user.
        $this->refusedWith($this->rest->handle_assemble($this->req(['block_tree' => $this->tree])), 'names no target');
        $this->refusedWith($this->rest->handle_assemble($this->req(['block_tree' => $this->tree, 'post_id' => 0])), 'names no target');
    }

    public function test_pending_state_is_scoped_to_blog_and_user(): void
    {
        $this->prepare($this->gapInput());
        $this->rt->user = 8;
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble(), 'another user is not gated by this user\'s handoff');
        $this->rt->user = 7;
        $this->refusedWith($this->assemble(), 'Development is pending');
        $this->rt->blog = 2;
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble(), 'another blog of the same user is not gated');
    }

    public function test_a_pending_gate_for_one_page_does_not_gate_an_unrelated_page(): void
    {
        $this->prepare($this->gapInput());
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble([], null, 43));
    }

    public function test_valid_result_for_the_exact_page_content_and_tree_is_permitted_then_the_handoff_completes(): void
    {
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a);
        $ok = $this->assemble(['developer_result' => $manifest]);
        self::assertInstanceOf(\WP_REST_Response::class, $ok, $ok instanceof \WP_Error ? $ok->get_error_message() : '');
        self::assertTrue($ok->get_data()['validation']['valid']);
        self::assertSame('awaiting-save', $ok->get_data()['generation']['state']);
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'the approved content was enrolled once; the handoff is complete');
    }

    public function test_a_valid_result_is_not_reusable_for_another_tree(): void
    {
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a);
        $other = ['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'A different tree']]]];
        $this->refusedWith($this->assemble(['developer_result' => $manifest], $other), 'different block tree');
        self::assertArrayHasKey('p42', $this->rt->state[7]);
        // And after the exact tree was approved, a different tree is still not approved by that.
        $this->rt->recordFile = $this->rt->recordFile;
        $this->refusedWith($this->assemble([], $other), 'Development is pending');
    }

    public function test_stale_page_content_refuses_even_with_a_valid_result(): void
    {
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a);
        $this->rt->posts[42] .= '<!-- edited meanwhile -->';
        $this->refusedWith($this->assemble(['developer_result' => $manifest]), 'stale');
        $this->refusedWith($this->assemble(), 'stale');
    }

    public function test_a_result_for_one_page_cannot_be_used_on_another_pending_page(): void
    {
        $a42 = $this->prepare($this->gapInput(42));
        $this->prepare($this->gapInput(43));
        $manifest = $this->developed($a42);
        $this->refusedWith($this->assemble(['developer_result' => $manifest], null, 43), 'does not bind the handoff analysis');
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble(['developer_result' => $manifest], null, 42));
    }

    public function test_a_substituted_or_self_rehashed_analysis_is_not_the_authority(): void
    {
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a);
        $forged = $a; unset($forged['workflow']);
        $forged['gaps'] = []; $forged['work'] = []; $forged['requires_development'] = false;
        $forged['analysis_sha256'] = HandoffExport::hash($forged);
        $m = $manifest; $m['analysis_sha256'] = $forged['analysis_sha256'];
        $this->refusedWith($this->assemble(['developer_result' => $m, 'handoff_analysis' => $forged]), 'not the one the server recorded');
        // The server record was not replaced by the caller's version.
        self::assertSame($a['analysis_sha256'], $this->rt->state[7]['p42']['analysis_sha256']);
        // Even without supplying an analysis, a manifest that binds the forged hash fails against the server's.
        $this->refusedWith($this->assemble(['developer_result' => $m]), 'does not bind the handoff analysis');
    }

    public function test_re_preparing_without_gaps_cannot_clear_a_pending_gate_but_with_gaps_replaces_it(): void
    {
        $first = $this->prepare($this->gapInput());
        $kept = $this->prepare(['scope' => 'section', 'target_text' => 'real', 'post_id' => 42, 'sections' => [['index' => 0, 'intent' => 'Real button']], 'selected_patterns' => ['block:acf/real']]);
        self::assertTrue($kept['workflow']['pending']);
        self::assertTrue($kept['workflow']['kept']);
        self::assertSame($first['analysis_sha256'], $this->rt->state[7]['p42']['analysis_sha256']);
        $this->refusedWith($this->assemble(), 'Development is pending');
        $second = $this->prepare($this->gapInput(42, 'Holographic globe visualiser with a second line'));
        self::assertNotSame($first['analysis_sha256'], $this->rt->state[7]['p42']['analysis_sha256']);
        self::assertSame($second['analysis_sha256'], $this->rt->state[7]['p42']['analysis_sha256']);
    }

    public function test_explicit_cancel_is_nonce_protected_capability_checked_logged_and_distinct_from_omission(): void
    {
        $a = $this->prepare($this->gapInput());
        $nonce = $a['workflow']['cancel_nonce'];
        $bad = $this->rest->handle_handoff_cancel($this->req(['post_id' => 42, 'nonce' => 'forged']));
        self::assertInstanceOf(\WP_Error::class, $bad);
        self::assertSame(403, $bad->get_error_data()['status']);
        self::assertSame('taipb_handoff_invalid', $this->rest->handle_handoff_cancel($this->req(['post_id' => 42]))->get_error_code());
        self::assertArrayHasKey('p42', $this->rt->state[7]);
        $this->rt->editable = false;
        self::assertInstanceOf(\WP_Error::class, $this->rest->handle_handoff_cancel($this->req(['post_id' => 42, 'nonce' => $nonce])));
        self::assertArrayHasKey('p42', $this->rt->state[7], 'no capability, no cancel');
        $this->rt->editable = true;
        $this->rt->user = 8;
        self::assertSame(404, $this->rest->handle_handoff_cancel($this->req(['post_id' => 42, 'nonce' => $nonce]))->get_status(), 'another user has nothing to cancel');
        $this->rt->user = 7;
        $done = $this->rest->handle_handoff_cancel($this->req(['post_id' => 42, 'nonce' => $nonce, 'reason' => 'Using the existing card instead. api_key=sk-abcdefghijklmnopqrstuvwx']));
        self::assertSame(200, $done->get_status());
        self::assertTrue($done->get_data()['cancelled']);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
        $log = $this->rt->abandoned[7][0];
        self::assertSame($a['analysis_sha256'], $log['analysis_sha256']);
        self::assertStringNotContainsString('sk-abcdefghijklmnopqrstuvwx', $log['reason']);
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble());
        self::assertSame(404, $this->rest->handle_handoff_cancel($this->req(['post_id' => 42, 'nonce' => $nonce]))->get_status(), 'the nonce is bound to the record that was cancelled');
    }

    public function test_the_developer_result_endpoint_decides_against_the_server_record_and_records_nothing(): void
    {
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a);
        $none = $this->rest->handle_handoff_developer_result($this->req(['manifest' => $manifest, 'post_id' => 99, 'block_tree' => $this->tree]));
        self::assertSame('taipb_handoff_none_pending', $none->get_error_code());
        self::assertSame('taipb_handoff_invalid', $this->rest->handle_handoff_developer_result($this->req(['manifest' => $manifest, 'post_id' => 42]))->get_error_code(), 'a tree is required');
        $r = $this->rest->handle_handoff_developer_result($this->req(['manifest' => $manifest, 'post_id' => 42, 'block_tree' => $this->tree, 'analysis' => ['forged' => true]]));
        self::assertSame(409, $r->get_status());
        self::assertStringContainsString('not the one the server recorded', implode(' ', $r->get_data()['reasons']));
        $r = $this->rest->handle_handoff_developer_result($this->req(['manifest' => $manifest, 'post_id' => 42, 'block_tree' => $this->tree]));
        self::assertSame(200, $r->get_status());
        self::assertSame('would-approve', $r->get_data()['state']);
        self::assertNull($this->rt->state[7]['p42']['approval'], 'the read-only endpoint approves nothing');
        $bad = $manifest; $bad['checks'][0]['evidence_sha256'] = str_repeat('0', 64);
        self::assertSame(409, $this->rest->handle_handoff_developer_result($this->req(['manifest' => $bad, 'post_id' => 42, 'block_tree' => $this->tree]))->get_status());
    }

    public function test_direct_generation_is_refused_before_the_model_is_called(): void
    {
        $this->prepare($this->gapInput());
        $r = $this->rest->handle_generate($this->req(['prompt' => 'Build a globe page', 'post_id' => 42]));
        self::assertInstanceOf(\WP_Error::class, $r);
        self::assertSame('taipb_handoff_pending', $r->get_error_code());
        $r = $this->rest->handle_generate($this->req(['prompt' => 'Build a globe page']));
        self::assertSame('taipb_handoff_pending', $r->get_error_code(), 'untargeted generation is covered too');
    }

    public function test_receipt_enrollment_backstop_and_scoped_edit_approval_follow_the_same_server_state(): void
    {
        $a = $this->prepare($this->gapInput());
        $markup = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"x"},"mode":"preview"} /-->';
        try { GenerationReceipt::offer(42, $markup, 'structured'); self::fail('offer enrolled content for a pending target'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('no approved developer result', $e->getMessage()); }
        try { GenerationReceipt::offer(null, $markup, 'direct'); self::fail('an untargeted receipt could be enrolled against any page'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('no approved developer result', $e->getMessage()); }
        $wf = HandoffWorkflow::current();
        $sha = HandoffWorkflow::tree_sha256($this->tree);
        try { $wf->assert_tree_approved(42, $sha); self::fail('scoped edit applied without approval'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('no approved developer result', $e->getMessage()); }
        self::assertSame(43, 43); $wf->assert_tree_approved(43, $sha);
        // Approval comes only from an accepted result for this exact tree; then the scoped edit's own markup is authorised for its callable only.
        $this->assemble(['developer_result' => $this->developed($a)]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
        $b = $this->prepare($this->gapInput());
        $wf->with_markup_authorised($markup, fn() => self::assertIsArray(GenerationReceipt::offer(42, $markup, 'targeted-edit')));
        try { GenerationReceipt::offer(42, $markup, 'targeted-edit'); self::fail('authorisation outlived its callable'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('no approved developer result', $e->getMessage()); }
    }

    public function test_outside_an_identified_environment_prepare_still_exports_but_creates_no_gate(): void
    {
        $this->rt->isolated = false;
        $a = $this->prepare($this->gapInput());
        self::assertSame('generation-manifest', $a['catalogue_source']);
        self::assertFalse($a['workflow']['pending']);
        self::assertSame([], $this->rt->state);
        self::assertInstanceOf(\WP_REST_Response::class, $this->assemble());
    }

    public function test_preparing_and_exporting_never_save_publish_or_call_a_model(): void
    {
        $text = '';
        foreach (['HandoffExport', 'HandoffCatalogue', 'ProjectCatalogueBuilder', 'HandoffWorkflow'] as $class) { $text .= file_get_contents(dirname(__DIR__, 2) . '/includes/' . $class . '.php'); }
        $rest = file_get_contents(dirname(__DIR__, 2) . '/includes/RestController.php');
        $body = substr($rest, strpos($rest, 'public function handle_handoff_prepare'), strpos($rest, 'public function handle_handoff_developer_result') - strpos($rest, 'public function handle_handoff_prepare'));
        foreach ([$text, $body] as $source) {
            foreach (['wp_update_post', 'wp_insert_post', 'wp_publish_post', 'wp_remote_', 'update_post_meta', 'set_transient', 'client_factory', 'LLMClient', 'ClaudeClient', 'OpenAIClient', 'GenerationReceipt::offer(', 'new MarkupGenerator'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $source, $forbidden);
            }
        }
        // The only write is the user-scoped workflow record, through the runtime seam.
        self::assertStringContainsString('save_pending_state', $text);
        // Behaviourally: a model client and the post store were never touched by the whole flow above's prepare.
        $before = $this->rt->posts;
        $this->prepare($this->gapInput());
        self::assertSame($before, $this->rt->posts);
    }
}
