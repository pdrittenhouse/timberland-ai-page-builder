<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{DeveloperResultGate as Gate,GenerationReceipt,GuardedSave,HandoffExport,HandoffWorkflow,RestController,TrustedBuildRecordProducer as Producer,TrustedRecordStore};
use TimberlandAIPageBuilder\Tests\Fixture\{FakeHandoffRuntime,HandoffWorld,LockWaitTimeout,WordPressStubs};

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
        GuardedSave::reset();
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
        self::assertArrayHasKey('p42', $this->rt->state[7], 'offering approved markup is NOT completion; the handoff stays pending until a verified save');
        self::assertNotNull($this->rt->state[7]['p42']['approval']);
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
        self::assertArrayHasKey('p42', $this->rt->state[7], 'offering never completes');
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

    // ---------------------------------------------------------------- A/B: revalidation and completion only after a verified save

    private array $transients = [];
    private array $meta = [];

    /** An in-memory WordPress for the receipt path; the REAL GenerationReceipt, CheckQueue and workflow run against it. */
    private function memoryWp(): void
    {
        Functions\when('get_current_user_id')->justReturn(7);
        Functions\when('set_transient')->alias(function ($k, $v) { $this->transients[$k] = $v; return true; });
        Functions\when('get_transient')->alias(fn($k) => $this->transients[$k] ?? false);
        Functions\when('delete_transient')->alias(function ($k) { $had = isset($this->transients[$k]); unset($this->transients[$k]); return $had; });
        Functions\when('get_post_meta')->alias(fn($id, $k, $single = false) => $this->meta[$id][$k] ?? '');
        Functions\when('update_post_meta')->alias(function ($id, $k, $v) { $this->meta[$id][$k] = $v; return true; });
        Functions\when('get_post')->alias(fn($id) => isset($this->rt->posts[$id]) ? (object) ['post_content' => $this->rt->posts[$id]] : null);
        Functions\when('wp_unslash')->alias(static fn($v) => is_string($v) ? stripslashes($v) : $v);
    }

    /** Legitimate approval through the real assemble path; returns [manifest, markup, receipt id]. The page is NOT saved. */
    private string $approvedBaseline = '';

    private function approvedOffer(): array
    {
        $this->memoryWp();
        $this->approvedBaseline = $this->rt->posts[42];
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a);
        $ok = $this->assemble(['developer_result' => $manifest]);
        self::assertInstanceOf(\WP_REST_Response::class, $ok, $ok instanceof \WP_Error ? $ok->get_error_message() : '');
        return [$manifest, $ok->get_data()['markup'], $ok->get_data()['generation']['id']];
    }

    /** An UNGUARDED store: the page changes with no WordPress save behind it (a human edit simulated, or a path that bypassed the save hooks). */
    private function save(int $post, string $markup): void { $this->rt->posts[$post] = $markup; }

    /**
     * What core's wp_insert_post does for an UPDATE of $post, in order, with the plugin's REAL hooks: the empty-content abort point, the final data filter,
     * the write, then the after-insert hooks (evidence first, then GenerationReceipt::on_save, then the commit).
     *
     * @param ?string $persisted what the database ends up holding when it differs from the content core was handed (a later filter or a failed write)
     * @return array{aborted:bool,refusal:?array}
     */
    private function coreSave(int $post, string $markup, ?string $persisted = null, ?callable $during = null): array
    {
        $postarr = ['ID' => $post, 'post_content' => addslashes($markup)];
        if (true === GuardedSave::before_write(false, $postarr)) {
            return ['aborted' => true, 'refusal' => GuardedSave::last_refusal()];
        }
        GuardedSave::record_final_content(['post_content' => addslashes($markup)], $postarr);
        $this->rt->posts[$post] = $persisted ?? $markup;
        if (null !== $during) {
            $during(); // save_post and friends: core runs these between the write and wp_after_insert_post
        }
        GuardedSave::record_evidence($post, (object) ['post_content' => $this->rt->posts[$post]]);
        GenerationReceipt::on_save($post);
        GuardedSave::finish($post);
        return ['aborted' => false, 'refusal' => null];
    }
    private function pendingApproved(): bool { return isset($this->rt->state[7]['p42']) && is_array($this->rt->state[7]['p42']['approval']); }

    public function test_offer_keeps_the_handoff_and_only_a_verified_save_completes_it(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        self::assertTrue($this->pendingApproved(), 'offered, unsaved: still pending');
        // Failed save: the stored page does not hold the offered blocks.
        self::assertFalse(GenerationReceipt::apply(42, $receipt));
        self::assertTrue($this->pendingApproved());
        // Unrelated generation cannot ride on the failed offer/save.
        try { HandoffWorkflow::current()->assert_no_pending(42, 'direct generation'); self::fail('bypass'); } catch (\RuntimeException $e) { self::assertStringContainsString('pending', $e->getMessage()); }
        try { GenerationReceipt::offer(42, '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"unrelated"},"mode":"preview"} /-->', 'direct'); self::fail('bypass'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('no approved developer result', $e->getMessage()); }
        // Wrong-target acknowledgement: the content lands on another page.
        $this->save(43, $markup);
        self::assertFalse(GenerationReceipt::apply(43, $receipt));
        self::assertTrue($this->pendingApproved());
        // Content that differs from the offer does not verify either.
        $this->save(42, str_replace('Globe', 'Other', $markup));
        self::assertFalse(GenerationReceipt::apply(42, $receipt));
        self::assertTrue($this->pendingApproved());
        // The same content stored with no guarded save behind it (a bypassed save, a direct database write) is not evidence of anything.
        $this->save(42, $markup);
        self::assertFalse(GenerationReceipt::apply(42, $receipt), 'no guarded save, no completion, and the receipt is not consumed');
        self::assertTrue($this->pendingApproved());
        // Verified persistence through the guarded save to the intended target completes it.
        $this->save(42, $this->approvedBaseline);
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertTrue(GenerationReceipt::apply(42, $receipt));
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'verified persisted content completes the handoff');
        self::assertSame($receipt, $this->meta[42][GenerationReceipt::STATE]['receipt']);
        // Replay: the same acknowledgement does nothing further, and generation is no longer gated.
        self::assertTrue(GenerationReceipt::apply(42, $receipt));
        HandoffWorkflow::current()->assert_no_pending(42, 'direct generation');
    }

    public function test_invalid_markup_and_receipt_storage_failure_cannot_complete_and_leave_the_handoff_pending(): void
    {
        [, $markup] = $this->approvedOffer();
        $wf = HandoffWorkflow::current();
        // Invalid (unbalanced) markup through the authorised application seam: refused before any storage, handoff retained.
        $stored = count($this->transients);
        $bad = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"x"}} -->';
        try { $wf->with_markup_authorised($bad, fn() => GenerationReceipt::offer(42, $bad, 'targeted-edit')); self::fail('invalid markup enrolled'); }
        catch (\RuntimeException) {}
        self::assertTrue($this->pendingApproved());
        self::assertCount($stored, $this->transients, 'nothing was stored for the invalid markup');
        // Receipt storage failure: nothing is enrolled and nothing completes.
        Functions\when('set_transient')->justReturn(false);
        try { GenerationReceipt::offer(42, $markup, 'structured'); self::fail('storage failure ignored'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('could not be stored', $e->getMessage()); }
        self::assertTrue($this->pendingApproved());
    }

    public function test_a_stale_acknowledgement_from_a_replaced_handoff_cannot_complete_the_new_one(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $old = $this->rt->state[7]['p42']['id'];
        $this->prepare($this->gapInput());          // a newer prepare replaces the record and drops the approval
        self::assertNotSame($old, $this->rt->state[7]['p42']['id']);
        $this->save(42, $markup);
        GenerationReceipt::apply(42, $receipt);     // the page really holds the content, but the receipt belongs to the replaced handoff
        self::assertArrayHasKey('p42', $this->rt->state[7], 'a stale receipt does not complete a newer handoff');
        self::assertNull($this->rt->state[7]['p42']['approval']);
    }

    public function test_offer_after_the_source_content_changed_is_refused(): void
    {
        [, $markup] = $this->approvedOffer();
        $this->rt->posts[42] .= '<!-- someone edited the page -->';
        try { GenerationReceipt::offer(42, $markup, 'structured'); self::fail('offered against changed source'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('no longer holds', $e->getMessage()); }
        self::assertTrue($this->pendingApproved());
    }

    /** @return array<string,array{0:string}> */
    public static function dependencyChanges(): array
    {
        return ['catalogue/code identity: registry no longer lists the artifact' => ['registry'], 'catalogue/code identity: source file changed under the sealed catalogue' => ['source'],
            'trusted record removed' => ['record-removed'], 'trusted record not authentic (MAC key changed)' => ['mac'],
            'required evidence invalidated by a legitimately re-signed failing check' => ['evidence-failed'], 'record bound to different evidence digest' => ['evidence-digest']];
    }

    /** @dataProvider dependencyChanges */
    public function test_every_use_of_a_cached_approval_revalidates_its_dependencies(string $change): void
    {
        [$manifest, $markup, $receipt] = $this->approvedOffer();
        $wf = HandoffWorkflow::current();
        $tree = HandoffWorkflow::tree_sha256($this->tree);
        $contentBefore = $this->rt->posts[42];
        // Unchanged legitimate case passes on EVERY path, including with developer_result omitted after the prior approval.
        self::assertTrue($this->assemble()->get_data()['validation']['valid']);
        $wf->assert_tree_approved(42, $tree);
        self::assertNotNull($wf->assert_offer(42, $markup));
        // Now break exactly one dependency; page content and tree/markup stay byte-identical.
        $file = $this->rt->recordFile;
        match ($change) {
            'registry' => $this->rt->capture = ['snapshot' => $this->before, 'roots' => $this->world->roots],
            'source' => file_put_contents($this->world->roots['framework'] . '/src/design-system/patterns/01-atoms/globe/_globe.tpl.twig', '{# * - title [string] - Title. #}<div class="changed"></div>'),
            'record-removed' => file_put_contents($file, '{}'),
            'mac' => $this->rt->key = 'a-different-trusted-key-a-different-trusted-key',
            'evidence-failed' => (function () use ($file, $manifest) {
                $all = json_decode((string) file_get_contents($file), true);
                $rec = $all[$manifest['build_record_id']] ?? reset($all);
                $rec['checks'][0]['status'] = 'failed';
                TrustedRecordStore::write_file($file, $manifest['build_record_id'], Gate::sign_build_record($rec, 'synthetic-trusted-key-synthetic-trusted-key'));
            })(),
            'evidence-digest' => (function () use ($file, $manifest) {
                $all = json_decode((string) file_get_contents($file), true);
                $rec = $all[$manifest['build_record_id']] ?? reset($all);
                $rec['checks'][0]['evidence_sha256'] = str_repeat('a', 64);
                TrustedRecordStore::write_file($file, $manifest['build_record_id'], Gate::sign_build_record($rec, 'synthetic-trusted-key-synthetic-trusted-key'));
            })(),
        };
        self::assertSame($contentBefore, $this->rt->posts[42], 'page content is untouched');
        // assemble, with and without developer_result
        $r = $this->assemble();
        self::assertInstanceOf(\WP_Error::class, $r, "[$change] assemble (omitted result) must refuse");
        self::assertSame('taipb_developer_result_refused', $r->get_error_code());
        self::assertInstanceOf(\WP_Error::class, $this->assemble(['developer_result' => $manifest]), "[$change] assemble (result supplied) must refuse");
        // scoped edit
        try { $wf->assert_tree_approved(42, $tree); self::fail("[$change] scoped edit accepted a cached approval"); } catch (\RuntimeException) {}
        // receipt enrollment
        try { $wf->assert_offer(42, $markup); self::fail("[$change] enrollment accepted a cached approval"); } catch (\RuntimeException) {}
        // The receipt enrolled BEFORE the change cannot be applied after it: the guarded save refuses before writing, nothing is consumed, the handoff stays pending.
        $save = $this->coreSave(42, $markup);
        self::assertTrue($save['aborted'], "[$change] the guarded save must refuse");
        self::assertSame($contentBefore, $this->rt->posts[42], "[$change] nothing was written");
        self::assertArrayHasKey('p42', $this->rt->state[7], "[$change] the handoff stays pending");
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], "[$change] nothing was enrolled");
        self::assertTrue($this->receiptStillUsable($receipt), "[$change] the receipt is not consumed by the refusal");
        self::assertSame([], $this->rt->lockLog, "[$change] refused before any lock");
        // Even the completion path alone (a write that reached the page by other means) cannot complete on a broken dependency.
        $this->save(42, $markup);
        self::assertFalse(GenerationReceipt::apply(42, $receipt));
        self::assertArrayHasKey('p42', $this->rt->state[7], "[$change] completion must revalidate");
    }

    // ---- the save boundary (GuardedSave): stale generated saves must not overwrite intervening edits -------------------------------------------------

    private function receiptStillUsable(string $receipt): bool
    {
        return isset($this->transients['taipb_generation_' . $receipt]) && in_array($receipt, (array) $this->meta[42]['_taipb_pending_generation'], true);
    }

    public function test_A_unchanged_baseline_guarded_save_persists_exactly_and_completes_the_correct_handoff(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $baselineSha = hash('sha256', $this->approvedBaseline);
        $result = $this->coreSave(42, $markup);
        self::assertFalse($result['aborted']);
        self::assertSame($markup, $this->rt->posts[42], 'exact intended persistence');
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'completion');
        $state = $this->meta[42][GenerationReceipt::STATE];
        self::assertSame($receipt, $state['receipt']);
        self::assertSame($baselineSha, $state['guarded_save']['source_sha256'], 'the evidence records the content that was stored under the lock immediately before the write');
        self::assertSame(hash('sha256', $markup), $state['guarded_save']['content_sha256']);
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog, 'one lock, one commit');
        self::assertFalse($this->rt->lockHeld);
    }

    public function test_B_human_edit_after_the_offer_makes_the_stale_generated_save_refuse_and_the_human_bytes_survive(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $human = $this->approvedBaseline . '<!-- a colleague edited the page after the offer -->';
        $this->save(42, $human);
        $result = $this->coreSave(42, $markup);
        self::assertTrue($result['aborted'], 'the stale generated save is aborted before the write');
        self::assertSame(GuardedSave::REFUSAL_CODE, $result['refusal']['code']);
        self::assertStringContainsString('stale', $result['refusal']['message']);
        self::assertSame($human, $this->rt->posts[42], 'the human content is byte-identical: nothing was overwritten');
        self::assertTrue($this->pendingApproved(), 'the handoff stays unresolved');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], 'no completion/enrollment was recorded');
        self::assertSame([], $this->rt->lockLog, 'a page that is already visibly stale is refused before any lock is taken');
        self::assertFalse($this->rt->lockHeld);
        // Retry without consuming the only usable receipt: the same receipt still works once the page is back at the approved content.
        self::assertTrue($this->receiptStillUsable($receipt));
        self::assertTrue($this->coreSave(42, $markup)['aborted'], 'a second attempt against the changed page refuses again');
        $this->save(42, $this->approvedBaseline);
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertSame($markup, $this->rt->posts[42]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
    }

    public function test_B_acknowledging_a_refused_stale_save_cannot_complete_the_handoff(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $this->save(42, $this->approvedBaseline . '<!-- human -->');
        self::assertTrue($this->coreSave(42, $markup)['aborted']);
        // Even if the offered fragment later appears in the stored page by some other route, an acknowledgement is not evidence.
        $this->save(42, $this->approvedBaseline . '<!-- human -->' . $markup);
        self::assertFalse(GenerationReceipt::apply(42, $receipt));
        self::assertTrue($this->pendingApproved());
        self::assertTrue($this->receiptStillUsable($receipt));
    }

    public function test_C_a_concurrent_change_at_the_check_write_boundary_cannot_be_lost(): void
    {
        // (1) the other writer wins the race for the row: the guard locks, sees the changed content and refuses; nothing of theirs is lost.
        [, $markup] = $this->approvedOffer();
        $this->rt->beforeLock = function (int $post): void { $this->rt->concurrentHumanWrite($post, $this->approvedBaseline . '<!-- landed in the window -->'); };
        $result = $this->coreSave(42, $markup);
        self::assertTrue($result['aborted']);
        self::assertSame($this->approvedBaseline . '<!-- landed in the window -->', $this->rt->posts[42]);
        self::assertTrue($this->pendingApproved());
        self::assertSame(['lock:42', 'rollback'], $this->rt->lockLog, 'the change landed AFTER the unlocked pre-check, so only the check under the row lock caught it');
        self::assertStringContainsString('stale save', GuardedSave::last_refusal()['message']);
        self::assertFalse($this->rt->lockHeld);
        $this->rt->beforeLock = null;
        // (2) the guard wins the race: once it has checked, the row is locked, so a concurrent writer cannot slip in between the check and the write.
        $this->save(42, $this->approvedBaseline);
        $blocked = null;
        $observed = [];
        Functions\when('do_action')->alias(function (string $hook, ...$args) use (&$blocked, &$observed) {
            if ('taipb_guarded_save_after_check' === $hook) {
                try { $this->rt->concurrentHumanWrite((int) $args[0], 'would be lost'); $blocked = false; } catch (LockWaitTimeout) { $blocked = true; }
                $observed[] = $this->rt->posts[42];
            }
        });
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertTrue($blocked, 'a writer arriving between the check and the write had to wait for the row lock');
        self::assertSame([$this->approvedBaseline], $observed, 'the page was untouched until the guarded write');
        self::assertSame($markup, $this->rt->posts[42]);
    }

    public function test_the_guard_fails_closed_when_the_row_cannot_be_locked(): void
    {
        [, $markup] = $this->approvedOffer();
        $this->rt->lockUnavailable = true;
        $result = $this->coreSave(42, $markup);
        self::assertTrue($result['aborted']);
        self::assertStringContainsString('could not be locked', $result['refusal']['message']);
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
        self::assertTrue($this->pendingApproved());
    }

    public function test_D_wrong_target_replayed_and_replaced_handoff_receipts_remain_refused(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        // wrong target: the offered content saved on another page is an ordinary save there and completes nothing here
        self::assertFalse($this->coreSave(43, $markup)['aborted']);
        self::assertFalse(GenerationReceipt::apply(43, $receipt));
        self::assertTrue($this->pendingApproved());
        // replaced handoff: a newer prepare drops the approval. The old offer is OBSOLETE: saving it over an intervening human edit is refused before the write.
        $this->prepare($this->gapInput());
        $human = $this->approvedBaseline . '<!-- human -->';
        $this->save(42, $human);
        $result = $this->coreSave(42, $markup);
        self::assertTrue($result['aborted'], 'an obsolete offer is not an unchecked human save');
        self::assertSame($human, $this->rt->posts[42], 'the human bytes are untouched');
        self::assertArrayHasKey('p42', $this->rt->state[7]);
        self::assertNull($this->rt->state[7]['p42']['approval']);
    }

    public function test_D_a_replayed_receipt_after_completion_changes_nothing(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        $state = $this->meta[42][GenerationReceipt::STATE];
        self::assertTrue(GenerationReceipt::apply(42, $receipt), 'an acknowledgement replayed after completion is idempotent');
        self::assertSame($state, $this->meta[42][GenerationReceipt::STATE]);
        // a stale replay of the same markup after the page moved on is an ordinary save: no handoff is pending any more
        $this->save(42, $markup . '<!-- later edit -->');
        self::assertFalse($this->coreSave(42, $markup . '<!-- later edit 2 -->')['aborted']);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
    }

    public function test_F_ordinary_manual_edits_and_normalised_saves_still_work(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        // a human edit that does not carry the offered blocks is never guarded, never refused, and consumes nothing
        $human = $this->approvedBaseline . '<!-- manual edit -->';
        self::assertFalse($this->coreSave(42, $human)['aborted']);
        self::assertSame($human, $this->rt->posts[42]);
        self::assertSame([], $this->rt->lockLog, 'an ordinary save takes no lock');
        self::assertTrue($this->receiptStillUsable($receipt));
        self::assertTrue($this->pendingApproved());
        // ... and the page is now stale for the handoff, so the generated save refuses rather than overwrite it
        self::assertTrue($this->coreSave(42, $markup)['aborted']);
        // editor normalisation of the offered blocks (whitespace around them) is still recognised as the same application
        $this->save(42, $this->approvedBaseline);
        $normalised = "\n" . $markup . "\n";
        self::assertFalse($this->coreSave(42, $normalised)['aborted']);
        self::assertSame($normalised, $this->rt->posts[42]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'a normalised but equal canonical fragment still completes through the guard');
    }

    public function test_no_client_field_participates_the_guard_decides_from_server_state_alone(): void
    {
        [, $markup] = $this->approvedOffer();
        $_POST = $_REQUEST = $_GET = [];
        $this->save(42, $this->approvedBaseline . '<!-- human -->');
        self::assertTrue($this->coreSave(42, $markup)['aborted'], 'nothing in the request was needed to trigger the check');
        $_POST = $_REQUEST = ['taipb_receipt' => '', 'taipb_guard' => '0', 'handoff' => null, 'receipt' => null];
        self::assertTrue($this->coreSave(42, $markup)['aborted'], 'nothing a client sends can switch it off');
        $_POST = $_REQUEST = [];
    }

    public function test_content_that_is_not_what_the_guard_checked_or_persisted_gets_no_evidence(): void
    {
        [, $markup] = $this->approvedOffer();
        // the database ends up holding something other than the content core was handed (a later filter, a failed or partial write)
        $this->coreSave(42, $markup, $this->approvedBaseline . $markup . '<!-- appended by something else -->');
        self::assertTrue($this->pendingApproved(), 'a persisted value that is not the intended one is not evidence');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? []);
    }

    public function test_a_write_that_never_reaches_the_after_insert_hook_is_rolled_back_at_shutdown(): void
    {
        [, $markup] = $this->approvedOffer();
        $postarr = ['ID' => 42, 'post_content' => addslashes($markup)];
        self::assertNotTrue(GuardedSave::before_write(false, $postarr));
        self::assertTrue($this->rt->lockHeld);
        GuardedSave::abandon();
        self::assertSame(['lock:42', 'rollback'], $this->rt->lockLog);
        self::assertFalse($this->rt->lockHeld);
    }

    // ---- matrix A: authorization state of the offer at the moment of the save --------------------------------------------------------------------------

    private function replacement(?array $tree = null, string $id = 'build-2'): array
    {
        $this->rt->capture = ['snapshot' => $this->before, 'roots' => $this->world->roots]; // the catalogue as it was when the first handoff was prepared
        $a = $this->prepare($this->gapInput());
        $manifest = $this->developed($a, $tree, $id);
        $ok = $this->assemble(['developer_result' => $manifest], $tree);
        self::assertInstanceOf(\WP_REST_Response::class, $ok, $ok instanceof \WP_Error ? $ok->get_error_message() : '');
        return [$ok->get_data()['markup'], $ok->get_data()['generation']['id']];
    }

    private function otherTree(): array { return ['blocks' => [['block' => 'acf/card', 'data' => ['card_title' => 'Globe Two']]]]; }

    public function test_A4_a_replaced_handoffs_old_offer_is_refused_over_a_human_edit_with_or_without_client_fields(): void
    {
        [, $markup, $old] = $this->approvedOffer();
        $oldHandoff = $this->rt->state[7]['p42']['id'];
        $this->prepare($this->gapInput());
        self::assertNotSame($oldHandoff, $this->rt->state[7]['p42']['id']);
        $human = $this->approvedBaseline . '<!-- written after the replacement was prepared -->';
        $this->save(42, $human);
        foreach ([[], ['taipb_receipt' => '', 'taipb_guard' => '0', 'handoff' => null]] as $client) {
            $_POST = $_REQUEST = $client;
            $result = $this->coreSave(42, $markup);
            self::assertTrue($result['aborted']);
            self::assertSame(GuardedSave::REFUSAL_CODE, $result['refusal']['code']);
            self::assertStringContainsString('no longer the pending one', $result['refusal']['message']);
            self::assertSame($human, $this->rt->posts[42], 'byte-identical human content');
        }
        $_POST = $_REQUEST = [];
        self::assertSame([], $this->rt->lockLog, 'refused without any lock or transaction');
        self::assertNull($this->rt->state[7]['p42']['approval'], 'the replacement handoff is still unapproved and pending');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], 'nothing was enrolled');
        // without any intervening edit the obsolete offer is refused too: it has no approval of its own
        $this->save(42, $this->approvedBaseline);
        self::assertTrue($this->coreSave(42, $markup)['aborted']);
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
    }

    public function test_B_an_obsolete_receipt_cannot_enroll_or_complete_the_replacement_even_when_the_page_holds_its_blocks(): void
    {
        [, $markup, $old] = $this->approvedOffer();
        $this->prepare($this->gapInput());
        $this->save(42, $markup); // the blocks are in the stored page by some route that bypassed the guard
        self::assertFalse(GenerationReceipt::apply(42, $old));
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], 'no enrollment');
        self::assertArrayHasKey('p42', $this->rt->state[7]);
        self::assertNull($this->rt->state[7]['p42']['approval']);
        // approving the replacement does not retroactively authorise the old receipt either: its acknowledgement still enrolls nothing
        $this->save(42, $this->approvedBaseline);
        [, $newReceipt] = $this->replacement($this->otherTree());
        $this->save(42, $markup);
        self::assertFalse(GenerationReceipt::apply(42, $old));
        self::assertArrayHasKey('p42', $this->rt->state[7]);
        self::assertNotNull($this->rt->state[7]['p42']['approval'], 'still pending and approved for its own markup, not completed by the obsolete receipt');
        self::assertNotSame('', $newReceipt);
    }

    public function test_C_after_a_replacement_fresh_approval_and_offer_save_and_complete_the_new_handoff(): void
    {
        [, $oldMarkup, $old] = $this->approvedOffer();
        [$newMarkup, $new] = $this->replacement($this->otherTree());
        self::assertNotSame($oldMarkup, $newMarkup);
        self::assertTrue($this->coreSave(42, $oldMarkup)['aborted'], 'the obsolete offer still has no authority next to a live one for different blocks');
        $result = $this->coreSave(42, $newMarkup);
        self::assertFalse($result['aborted']);
        self::assertSame($newMarkup, $this->rt->posts[42]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'the replacement handoff completed');
        self::assertSame($new, $this->meta[42][GenerationReceipt::STATE]['receipt']);
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog);
    }

    public function test_D_identical_markup_in_old_and_new_offers_follows_the_current_authorization_only(): void
    {
        [, $markup, $old] = $this->approvedOffer();
        // (1) replaced but not yet re-approved: the identical markup has no CURRENT authorization, and the obsolete receipt alone cannot supply it
        $this->prepare($this->gapInput());
        self::assertTrue($this->coreSave(42, $markup)['aborted']);
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
        // (2) re-approved and re-offered with the SAME markup: the live receipt governs, the obsolete one is ignored (never enrolled, then retired)
        [$sameMarkup, $new] = $this->replacement(null, 'build-1b');
        self::assertSame($markup, $sameMarkup);
        self::assertNotSame($old, $new);
        // (2a) a human edit still wins against the CURRENT authorization (stale check), so the obsolete receipt cannot be used to bypass it
        $human = $this->approvedBaseline . '<!-- human -->';
        $this->save(42, $human);
        self::assertTrue($this->coreSave(42, $markup)['aborted']);
        self::assertSame($human, $this->rt->posts[42]);
        // (2b) on the approved baseline the identical markup saves and completes the NEW handoff only
        $this->save(42, $this->approvedBaseline);
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertSame($markup, $this->rt->posts[42]);
        self::assertSame($new, $this->meta[42][GenerationReceipt::STATE]['receipt'], 'the enrolled receipt is the current one');
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
        self::assertArrayNotHasKey('taipb_generation_' . $old, $this->transients, 'the obsolete receipt was retired, not consumed as an application');
    }

    public function test_A7_a_cancelled_handoffs_old_offer_is_refused_over_a_human_edit(): void
    {
        [, $markup, $old] = $this->approvedOffer();
        $id = $this->rt->state[7]['p42']['id'];
        HandoffWorkflow::current()->cancel(42, 'nonce:7:taipb_handoff_cancel_' . $id);
        self::assertArrayNotHasKey('p42', $this->rt->state[7] ?? []);
        $human = $this->approvedBaseline . '<!-- after the cancel -->';
        $this->save(42, $human);
        self::assertTrue($this->coreSave(42, $markup)['aborted']);
        self::assertSame($human, $this->rt->posts[42]);
        self::assertFalse(GenerationReceipt::apply(42, $old));
        // manual editing after the cancel is unaffected
        self::assertFalse($this->coreSave(42, $human . '<!-- more -->')['aborted']);
    }

    public function test_A8_a_completed_handoffs_unapplied_sibling_receipts_are_retired(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $second = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Sibling"},"mode":"preview"} /-->';
        $sibling = HandoffWorkflow::current()->with_markup_authorised($second, fn() => GenerationReceipt::offer(42, $second, 'targeted-edit'));
        self::assertTrue($this->receiptStillUsable($sibling['id']));
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'completed');
        self::assertFalse($this->receiptStillUsable($sibling['id']), 'the sibling carried no authority after completion and was retired');
        // a later human save that happens to contain the sibling's blocks is an ordinary save
        self::assertFalse($this->coreSave(42, $markup . $second)['aborted']);
        self::assertSame($markup . $second, $this->rt->posts[42]);
    }

    public function test_A9_an_expired_receipt_stays_recognised_while_the_handoff_is_pending_authorises_nothing_and_cannot_complete(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]); // the receipt's hour is up; the durable offer record is not
        $human = $this->approvedBaseline . '<!-- human -->';
        $this->save(42, $human);
        $result = $this->coreSave(42, $markup);
        self::assertTrue($result['aborted'], 'an expired offer is still recognised while development is pending: it has no approval and is not an unchecked manual save');
        self::assertStringContainsString('has expired while development is still pending', $result['refusal']['message']);
        self::assertSame($human, $this->rt->posts[42], 'byte-identical human content');
        self::assertSame([], $this->rt->lockLog, 'refused without any lock');
        self::assertFalse(GenerationReceipt::apply(42, $receipt));
        self::assertTrue($this->pendingApproved(), 'completion is impossible without a live receipt and guarded-save evidence');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? []);
        // manual editing that does not introduce the offered blocks is never refused
        self::assertFalse($this->coreSave(42, $human . '<!-- more -->')['aborted']);
    }

    public function test_A10_a_receipt_offered_before_the_handoff_existed_cannot_be_applied_while_it_is_pending(): void
    {
        $this->memoryWp();
        $this->approvedBaseline = $this->rt->posts[42];
        $markup = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Early"},"mode":"preview"} /-->';
        $early = GenerationReceipt::offer(42, $markup, 'direct'); // no handoff pending: ordinary generation
        $this->prepare($this->gapInput());
        $human = $this->approvedBaseline . '<!-- human -->';
        $this->save(42, $human);
        $result = $this->coreSave(42, $markup);
        self::assertTrue($result['aborted']);
        self::assertSame($human, $this->rt->posts[42]);
        self::assertNotSame('', $early['id']);
    }

    public function test_A13_an_obsolete_offer_whose_blocks_are_already_in_the_page_does_not_block_an_ordinary_edit(): void
    {
        [, $markup] = $this->approvedOffer();
        $this->prepare($this->gapInput());
        $this->save(42, $this->approvedBaseline . $markup); // already stored
        self::assertFalse($this->coreSave(42, $this->approvedBaseline . $markup . '<!-- keep editing -->')['aborted']);
        self::assertSame([], $this->rt->lockLog);
    }

    public function test_A12_manual_edits_unrelated_to_any_offer_are_never_refused_in_any_state(): void
    {
        [, $markup] = $this->approvedOffer();
        $this->prepare($this->gapInput()); // replaced
        self::assertFalse($this->coreSave(42, $this->approvedBaseline . '<!-- one -->')['aborted']);
        self::assertFalse($this->coreSave(42, '<!-- two -->')['aborted']);
        self::assertSame([], $this->rt->lockLog);
    }

    // ---- matrix C: the transaction lifecycle ------------------------------------------------------------------------------------------------------

    public function test_C1_a_successful_commit_including_a_zero_return_yields_evidence_only_from_a_read_after_it(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertNull(GuardedSave::last_failure());
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
        self::assertSame($receipt, $this->meta[42][GenerationReceipt::STATE]['receipt']);
    }

    public function test_C2_a_commit_that_returns_false_is_rolled_back_reconciled_reported_and_completes_nothing_then_a_retry_succeeds_once(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $this->rt->commitReturnsFalse = true;
        $this->coreSave(42, $markup);
        $failure = GuardedSave::last_failure();
        self::assertSame('not-saved', $failure['outcome']);
        self::assertStringContainsString('NOT saved', $failure['message']);
        self::assertSame($this->approvedBaseline, $this->rt->posts[42], 'the rolled-back page is the approved baseline again');
        self::assertTrue($this->pendingApproved(), 'no completion');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], 'no enrollment on an uncommitted write');
        self::assertTrue($this->receiptStillUsable($receipt), 'the only usable receipt was not consumed');
        self::assertSame(1, $this->rt->reconciled, 'caches were reconciled');
        self::assertContains('commit-failed,rollback', $this->rt->lockLog);
        // a REST caller is told the save FAILED whatever core answered
        $mapped = GuardedSave::map_refusal('core says ok');
        self::assertInstanceOf(\WP_Error::class, $mapped);
        self::assertSame(GuardedSave::FAILURE_CODE, $mapped->get_error_code());
        self::assertNull(GuardedSave::last_failure());
        // retry: one application, one completion
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertNull(GuardedSave::last_failure());
        self::assertSame($markup, $this->rt->posts[42]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
        self::assertSame($receipt, $this->meta[42][GenerationReceipt::STATE]['receipt']);
    }

    public function test_C3_an_uncertain_outcome_is_reported_gives_no_evidence_and_is_never_blindly_replayed(): void
    {
        foreach (['commit and rollback both fail' => ['commitReturnsFalse', 'rollbackReturnsFalse'], 'commit applied but the client saw false' => ['commitAppliesButFalse']] as $label => $faults) {
            $this->setUp();
            [, $markup, $receipt] = $this->approvedOffer();
            foreach ($faults as $fault) {
                $this->rt->$fault = true;
            }
            $this->coreSave(42, $markup);
            $failure = GuardedSave::last_failure();
            self::assertSame('uncertain', $failure['outcome'], $label);
            self::assertStringContainsString('UNCERTAIN', $failure['message'], $label);
            self::assertTrue($this->pendingApproved(), "$label: nothing completed");
            self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], $label);
            self::assertSame(1, $this->rt->reconciled, $label);
            // the page may hold the generated content: a retry must not replay it blindly
            $retry = $this->coreSave(42, $markup);
            self::assertTrue($retry['aborted'], "$label: retry against a page that is not the approved baseline refuses as stale");
            self::assertStringContainsString('stale', $retry['refusal']['message']);
            self::assertTrue($this->pendingApproved(), $label);
            $this->tearDown();
        }
    }

    public function test_C3_a_commit_that_reports_success_but_lost_the_write_is_detected_by_the_read_back(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $this->rt->commitSilentlyLost = true;
        $this->coreSave(42, $markup);
        self::assertSame('not-saved', GuardedSave::last_failure()['outcome']);
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
        self::assertTrue($this->pendingApproved());
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? []);
        self::assertTrue($this->receiptStillUsable($receipt));
    }

    public function test_C5_a_release_that_throws_keeps_the_guarded_state_so_cleanup_can_still_roll_back(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $this->rt->commitThrows = true;
        $this->coreSave(42, $markup);
        self::assertSame('uncertain', GuardedSave::last_failure()['outcome']);
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? []);
        self::assertTrue($this->pendingApproved());
        GuardedSave::abandon(); // shutdown
        self::assertContains('rollback', $this->rt->lockLog, 'the rollback was still reachable after the failed finish');
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
        self::assertFalse($this->rt->lockHeld);
        GuardedSave::abandon();
        self::assertSame(1, count(array_keys($this->rt->lockLog, 'rollback', true)), 'cleanup is idempotent');
        self::assertFalse($this->coreSave(42, $markup)['aborted'], 'the receipt still works afterwards');
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
    }

    public function test_C4_a_failed_write_is_rolled_back_by_shutdown_and_the_retry_applies_exactly_once(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        self::assertNotTrue(GuardedSave::before_write(false, ['ID' => 42, 'post_content' => addslashes($markup)]));
        GuardedSave::abandon(); // the UPDATE failed: no after-insert hook ran
        self::assertSame(['lock:42', 'rollback'], $this->rt->lockLog);
        self::assertNull(GuardedSave::last_failure());
        self::assertTrue($this->receiptStillUsable($receipt));
        $this->rt->lockLog = [];
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog);
        self::assertSame($receipt, $this->meta[42][GenerationReceipt::STATE]['receipt']);
    }

    public function test_C6_inside_an_enclosing_transaction_the_guard_never_commits_or_rolls_back_and_a_failed_owner_discards_its_evidence(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        GuardedSave::enter_outer_transaction();
        $postarr = ['ID' => 42, 'post_content' => addslashes($markup)];
        self::assertNotTrue(GuardedSave::before_write(false, $postarr));
        GuardedSave::record_final_content(['post_content' => addslashes($markup)], $postarr);
        $this->rt->posts[42] = $markup;
        GuardedSave::record_evidence(42);
        // the owner's COMMIT failed: it rolls back (here: the content reverts) and tells the guard before anything was applied
        $this->rt->posts[42] = $this->approvedBaseline;
        GuardedSave::outer_transaction_failed();
        GuardedSave::leave_outer_transaction();
        GenerationReceipt::on_save(42);
        self::assertSame(['lock:42', 'reconcile'], $this->rt->lockLog, 'the guard never opened, committed or rolled back a transaction of its own (a lock read and a cache reconcile only)');
        self::assertTrue($this->pendingApproved(), 'no completion from evidence the owner rolled back');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? []);
        self::assertTrue($this->receiptStillUsable($receipt));
        self::assertGreaterThanOrEqual(1, $this->rt->reconciled);
        // and when the owner commits, the same save completes the handoff
        $this->rt->lockLog = [];
        GuardedSave::enter_outer_transaction();
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        GuardedSave::leave_outer_transaction();
        self::assertSame(['lock:42'], $this->rt->lockLog, 'joined: no commit and no rollback by the guard');
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
    }

    // ---- section 2: an obsolete offer cannot ride along with a live one ---------------------------------------------------------------------------

    /** Obsolete offer A (replaced handoff) next to a legitimately approved, live offer B for different blocks. @return array{string,string,string,string} markup A, markup B, receipt A, receipt B */
    private function aAndB(): array
    {
        [, $a, $ra] = $this->approvedOffer();
        [$b, $rb] = $this->replacement($this->otherTree());
        self::assertNotSame($a, $b);
        return [$a, $b, $ra, $rb];
    }

    private function untouched(string $bytes): void
    {
        self::assertSame($bytes, $this->rt->posts[42], 'page bytes are identical');
        self::assertSame([], $this->rt->lockLog, 'refused before any lock, transaction or write');
        self::assertTrue($this->pendingApproved(), 'the replacement handoff is still pending and approved: nothing was completed');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? [], 'nothing was enrolled');
    }

    public function test_S2A_obsolete_A_alone_is_refused(): void
    {
        [$a, , $ra, $rb] = $this->aAndB();
        $result = $this->coreSave(42, $a);
        self::assertTrue($result['aborted']);
        self::assertStringContainsString('no longer the pending one', $result['refusal']['message']);
        $this->untouched($this->approvedBaseline);
        self::assertTrue($this->receiptStillUsable($rb));
        self::assertNotSame($ra, $rb);
    }

    public function test_S2B_live_B_plus_newly_introduced_obsolete_A_is_refused_before_any_write_in_either_order_and_nested_in_blocks(): void
    {
        [$a, $b, , $rb] = $this->aAndB();
        $group = fn(string $inner) => '<!-- wp:group --><div class="wp-block-group">' . $inner . '</div><!-- /wp:group -->';
        foreach ([$this->approvedBaseline . $b . $a, $this->approvedBaseline . $a . $b, $this->approvedBaseline . $group($b . $a), $this->approvedBaseline . $b . $group($a), $this->approvedBaseline . $group($a . $b)] as $content) {
            $result = $this->coreSave(42, $content);
            self::assertTrue($result['aborted'], $content);
            self::assertStringContainsString('no longer the pending one', $result['refusal']['message']);
            $this->untouched($this->approvedBaseline);
            self::assertTrue($this->receiptStillUsable($rb), 'the live receipt is not consumed by the refusal');
        }
        // with the page already off baseline too: still refused as obsolete, human bytes kept
        $human = $this->approvedBaseline . '<!-- human -->';
        $this->save(42, $human);
        self::assertTrue($this->coreSave(42, $human . $b . $a)['aborted']);
        self::assertSame($human, $this->rt->posts[42]);
    }

    public function test_S2D_valid_B_alone_still_saves_and_completes_the_replacement_and_the_replaced_offer_stays_refused(): void
    {
        [$a, $b, $ra, $rb] = $this->aAndB();
        self::assertFalse($this->coreSave(42, $b)['aborted']);
        self::assertSame($b, $this->rt->posts[42]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'the replacement handoff completed');
        self::assertSame($rb, $this->meta[42][GenerationReceipt::STATE]['receipt']);
        self::assertTrue($this->receiptStillUsable($ra), 'the replaced offer is not retired by the replacement completing: it is still recognised');
        // A is NOT authorised by the completion of B: its handoff was replaced, so its blocks stay refused for as long as the offer is recognised (and it is, durably, until no handoff is pending and its receipt is gone)
        self::assertTrue($this->coreSave(42, $b . $a)['aborted']);
        self::assertSame($b, $this->rt->posts[42]);
        self::assertFalse($this->coreSave(42, $b . '<!-- manual -->')['aborted']);
    }

    public function test_S2E_identical_old_and_new_markup_is_covered_by_the_current_authorization_and_may_ride_with_other_manual_content(): void
    {
        [, $markup, $old] = $this->approvedOffer();
        [$same, $new] = $this->replacement(null, 'build-1b');
        self::assertSame($markup, $same);
        // the obsolete receipt (same blocks) rides along with the live one: covered, so only the live authorization governs; a human comment elsewhere is untouched
        $content = $this->approvedBaseline . $markup . '<!-- human note -->';
        self::assertFalse($this->coreSave(42, $content)['aborted']);
        self::assertSame($new, $this->meta[42][GenerationReceipt::STATE]['receipt']);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
        self::assertFalse($this->receiptStillUsable($old));
    }

    public function test_S2_a_live_receipt_covers_only_what_it_was_approved_for_a_longer_obsolete_offer_is_not_covered_by_a_part(): void
    {
        [, $first, $r1] = $this->approvedOffer();
        $extra = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Extra"},"mode":"preview"} /-->';
        HandoffWorkflow::current()->cancel(42, 'nonce:7:taipb_handoff_cancel_' . $this->rt->state[7]['p42']['id']);
        // an ordinary offer made while nothing was pending: the approved markup PLUS a block no handoff ever approved
        $early = GenerationReceipt::offer(42, $first . $extra, 'direct');
        [$same, $live] = $this->replacement(null, 'build-1c'); // a new handoff approved for exactly the first part
        self::assertSame($first, $same);
        $result = $this->coreSave(42, $this->approvedBaseline . $same . $extra);
        self::assertTrue($result['aborted'], 'the live receipt covers its own blocks, not the extra block the early offer carried');
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
        self::assertTrue($this->pendingApproved());
        self::assertTrue($this->receiptStillUsable($live));
        // the part that IS covered saves normally
        self::assertFalse($this->coreSave(42, $same)['aborted']);
        self::assertNotSame('', $early['id']);
        self::assertNotSame($r1, $live);
    }

    public function test_S2F_existing_stored_obsolete_blocks_retained_by_an_ordinary_edit_remain_supported_with_a_live_offer_around(): void
    {
        [$a, $b, , $rb] = $this->aAndB();
        $this->save(42, $this->approvedBaseline . $a); // A is already stored (a route that bypassed the guard)
        $edit = $this->approvedBaseline . $a . '<!-- human edit -->';
        self::assertFalse($this->coreSave(42, $edit)['aborted'], 'retaining stored obsolete blocks in an ordinary edit is not a new application');
        self::assertSame($edit, $this->rt->posts[42]);
        self::assertSame([], $this->rt->lockLog);
        // saving the live offer on top of that page is still governed by the live approval (the page is no longer the approved baseline)
        $result = $this->coreSave(42, $edit . $b);
        self::assertTrue($result['aborted']);
        self::assertSame($edit, $this->rt->posts[42]);
        self::assertTrue($this->receiptStillUsable($rb));
    }

    public function test_S2_no_client_field_changes_the_decision_for_a_mixed_save(): void
    {
        [$a, $b] = $this->aAndB();
        foreach ([[], ['taipb_receipt' => $b, 'taipb_guard' => '0', 'handoff' => null, 'receipt' => '']] as $client) {
            $_POST = $_REQUEST = $client;
            self::assertTrue($this->coreSave(42, $this->approvedBaseline . $b . $a)['aborted']);
        }
        $_POST = $_REQUEST = [];
        $this->untouched($this->approvedBaseline);
    }

    // ---- section 3: nested saves never inherit authority ------------------------------------------------------------------------------------------

    public function test_S3_a_nested_obsolete_save_of_the_same_page_is_refused_with_its_own_check_while_the_outer_save_completes(): void
    {
        [$a, $b, , $rb] = $this->aAndB();
        $nested = null;
        $result = $this->coreSave(42, $b, null, function () use ($a, &$nested): void {
            $nested = $this->coreSave(42, $a);
        });
        self::assertFalse($result['aborted']);
        self::assertTrue($nested['aborted'], 'the nested obsolete save gets its own refusal; an active guarded save is no authority');
        self::assertStringContainsString('no longer the pending one', $nested['refusal']['message']);
        self::assertSame($b, $this->rt->posts[42], 'the outer save is intact and the nested one wrote nothing');
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'the outer application completed the replacement');
        self::assertSame($rb, $this->meta[42][GenerationReceipt::STATE]['receipt']);
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog, 'one transaction, owned and committed once by the outer save');
        self::assertNull(GuardedSave::last_failure());
    }

    public function test_S3_a_nested_obsolete_save_of_a_different_page_is_refused_and_does_not_disturb_the_outer_save(): void
    {
        [, $b, , $rb] = $this->aAndB();
        // page 43 has its own pending handoff and an offer that was made before it existed
        $early = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Page43"},"mode":"preview"} /-->';
        GenerationReceipt::offer(43, $early, 'direct');
        $this->prepare($this->gapInput(43));
        $other = $this->rt->posts[43];
        $nested = null;
        $result = $this->coreSave(42, $b, null, function () use ($early, &$nested): void {
            $nested = $this->coreSave(43, $this->rt->posts[43] . $early);
        });
        self::assertFalse($result['aborted']);
        self::assertTrue($nested['aborted'], 'a different target is judged on its own offers too');
        self::assertSame($other, $this->rt->posts[43]);
        self::assertSame($b, $this->rt->posts[42]);
        self::assertSame($rb, $this->meta[42][GenerationReceipt::STATE]['receipt']);
    }

    public function test_S3_a_nested_generated_application_is_refused_never_opens_a_transaction_and_never_ends_the_owner_s(): void
    {
        [, $b, , $rb] = $this->aAndB();
        $nested = null;
        $result = $this->coreSave(42, $b, null, function () use ($b, &$nested): void {
            $nested = $this->coreSave(42, $b); // a second application of the live offer from inside the first save
        });
        self::assertFalse($result['aborted']);
        self::assertTrue($nested['aborted']);
        self::assertStringContainsString('cannot be saved from inside another guarded save', $nested['refusal']['message']);
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog, 'exactly one lock and one commit: the nested attempt added neither');
        self::assertSame($rb, $this->meta[42][GenerationReceipt::STATE]['receipt']);
    }

    public function test_S3_ordinary_nested_saves_pass_and_never_corrupt_the_outer_operations_tracking(): void
    {
        [, $b, , $rb] = $this->aAndB();
        $nested = [];
        $result = $this->coreSave(42, $b, null, function () use (&$nested): void {
            // another page, and a revision-style write (no ID): ordinary saves that must pass untouched
            $nested[] = $this->coreSave(43, 'Other page edited');
            $postarr = ['ID' => 0, 'post_content' => addslashes('revision copy')];
            $nested[] = GuardedSave::before_write(false, $postarr);
            GuardedSave::record_final_content(['post_content' => addslashes('revision copy')], $postarr);
        });
        self::assertFalse($result['aborted']);
        self::assertFalse($nested[0]['aborted']);
        self::assertNotTrue($nested[1]);
        self::assertSame('Other page edited', $this->rt->posts[43]);
        self::assertSame($b, $this->rt->posts[42]);
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'the outer save still completed from its own intended content');
        self::assertSame($rb, $this->meta[42][GenerationReceipt::STATE]['receipt']);
        self::assertSame(['lock:42', 'commit'], $this->rt->lockLog);
    }

    public function test_S3_an_ordinary_nested_save_of_the_same_page_that_changes_its_content_is_reported_not_treated_as_the_guarded_application(): void
    {
        [, $b, , $rb] = $this->aAndB();
        $result = $this->coreSave(42, $b, null, function (): void {
            $this->coreSave(42, '<!-- replaced by a save_post handler -->');
            $this->rt->lockLog[] = 'later save_post handler write'; // still inside the guarded save: the nested save's hooks must not have ended it
        });
        self::assertFalse($result['aborted']);
        self::assertSame(['lock:42', 'later save_post handler write', 'commit', 'reconcile'], $this->rt->lockLog, 'the transaction ends once, after every hook of the guarded save, never at a nested save\'s after-insert (then the caches are reconciled for the uncertain outcome)');
        $failure = GuardedSave::last_failure();
        self::assertNotNull($failure, 'the page no longer holds what the guarded save wrote: that is reported, never silently accepted');
        self::assertSame('uncertain', $failure['outcome']);
        self::assertTrue($this->pendingApproved(), 'nothing was completed from content that was changed after the write');
        self::assertArrayNotHasKey(GenerationReceipt::STATE, $this->meta[42] ?? []);
        self::assertTrue($this->receiptStillUsable($rb), 'the receipt is not consumed');
    }

    public function test_S3_inside_an_enclosing_transaction_a_nested_obsolete_save_is_refused_and_the_guard_still_never_commits(): void
    {
        [$a, $b] = $this->aAndB();
        GuardedSave::enter_outer_transaction();
        $nested = null;
        $result = $this->coreSave(42, $b, null, function () use ($a, &$nested): void {
            $nested = $this->coreSave(42, $a);
        });
        GuardedSave::leave_outer_transaction();
        self::assertFalse($result['aborted']);
        self::assertTrue($nested['aborted']);
        self::assertSame(['lock:42'], $this->rt->lockLog, 'joined: no commit, no rollback, no second transaction');
        self::assertSame($b, $this->rt->posts[42]);
    }

    public function test_S3_a_nested_write_that_names_no_content_is_tracked_and_never_taken_for_the_guarded_save(): void
    {
        [, $b, , $rb] = $this->aAndB();
        $result = $this->coreSave(42, $b, null, function (): void {
            // e.g. wp_update_post(['ID' => 42, 'post_title' => ...]): the array names no post_content of its own
            self::assertNotTrue(GuardedSave::before_write(false, ['ID' => 42]));
            GuardedSave::record_final_content(['post_content' => addslashes($this->rt->posts[42])], ['ID' => 42]);
            GuardedSave::record_evidence(42, (object) ['post_content' => $this->rt->posts[42]]);
            GenerationReceipt::on_save(42);
            GuardedSave::finish(42);
            $this->rt->lockLog[] = 'later hook';
        });
        self::assertFalse($result['aborted']);
        self::assertSame(['lock:42', 'later hook', 'commit'], $this->rt->lockLog, 'the outer transaction ended once, after the nested write');
        self::assertArrayNotHasKey('p42', $this->rt->state[7], 'the outer application completed from its own evidence');
        self::assertSame($rb, $this->meta[42][GenerationReceipt::STATE]['receipt']);
    }

    // ---- section 4: expiry ------------------------------------------------------------------------------------------------------------------------

    public function test_S4_an_offer_expired_while_a_handoff_is_pending_is_refused_for_the_current_handoff_too_and_a_fresh_offer_works(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]);
        self::assertTrue($this->coreSave(42, $markup)['aborted'], 'even on the approved baseline an expired receipt has no authority');
        self::assertSame($this->approvedBaseline, $this->rt->posts[42]);
        $fresh = $this->assemble(['developer_result' => $this->rt->state[7]['p42']['approval'] ? $this->devManifest() : []]);
        self::assertInstanceOf(\WP_REST_Response::class, $fresh);
        self::assertFalse($this->coreSave(42, $fresh->get_data()['markup'])['aborted']);
        self::assertArrayNotHasKey('p42', $this->rt->state[7]);
    }

    private function devManifest(): array
    {
        return $this->developed($this->prepareKept(), null, 'build-1');
    }

    private function prepareKept(): array
    {
        return $this->rt->state[7]['p42']['analysis'];
    }

    public function test_S4_more_than_ten_offers_do_not_push_the_oldest_out_of_recognition(): void
    {
        $this->memoryWp();
        $this->approvedBaseline = $this->rt->posts[42];
        $first = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Offer 0"},"mode":"preview"} /-->';
        GenerationReceipt::offer(42, $first, 'direct');
        for ($i = 1; $i <= 12; ++$i) {
            GenerationReceipt::offer(42, '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Offer ' . $i . '"},"mode":"preview"} /-->', 'direct');
        }
        $this->prepare($this->gapInput());
        $human = $this->approvedBaseline . '<!-- human -->';
        $this->save(42, $human);
        self::assertTrue($this->coreSave(42, $human . $first)['aborted'], 'the oldest offer is still recognised and has no approval');
        self::assertSame($human, $this->rt->posts[42]);
    }

    public function test_S4_without_a_pending_handoff_an_expired_offer_is_dropped_and_an_ordinary_save_is_unaffected(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        $id = $this->rt->state[7]['p42']['id'];
        unset($this->transients['taipb_generation_' . $receipt]);
        HandoffWorkflow::current()->cancel(42, 'nonce:7:taipb_handoff_cancel_' . $id);
        GenerationReceipt::on_save(42); // prune: nothing is pending, so an expired offer has nothing left to be checked against
        self::assertSame([], (array) ($this->meta[42]['_taipb_generation_ledger'] ?? []));
        self::assertFalse($this->coreSave(42, $this->approvedBaseline . $markup)['aborted'], 'documented boundary: with no handoff pending and the receipt expired this is an ordinary save');
    }

    public function test_S4_the_durable_record_is_retired_with_the_receipt_and_is_bounded_fail_closed(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        self::assertArrayHasKey($receipt, (array) $this->meta[42]['_taipb_generation_ledger']);
        self::assertFalse($this->coreSave(42, $markup)['aborted']);
        self::assertArrayNotHasKey($receipt, (array) ($this->meta[42]['_taipb_generation_ledger'] ?? []), 'a consumed receipt leaves no durable record');
    }

    public function test_S4_a_receipt_consumed_by_apply_leaves_no_durable_record_even_while_a_handoff_is_pending(): void
    {
        $this->memoryWp();
        $this->approvedBaseline = $this->rt->posts[42];
        $markup = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Plain"},"mode":"preview"} /-->';
        $plain = GenerationReceipt::offer(42, $markup, 'direct'); // ordinary generation, no handoff pending yet
        self::assertArrayHasKey($plain['id'], (array) $this->meta[42]['_taipb_generation_ledger']);
        $this->prepare($this->gapInput()); // a handoff is now pending, so no prune may mask the removal below
        $this->save(42, $this->approvedBaseline . $markup); // the page holds the offered blocks by a route that bypassed the guard
        self::assertTrue(GenerationReceipt::apply(42, $plain['id']));
        self::assertArrayNotHasKey($plain['id'], (array) ($this->meta[42]['_taipb_generation_ledger'] ?? []), 'consumed by apply(): the durable record goes with the receipt');
    }

    public function test_S4_the_durable_record_is_bounded_and_fails_closed(): void
    {
        [, , $receipt] = $this->approvedOffer();
        $this->save(42, $this->approvedBaseline);
        for ($i = 0; $i < 198; ++$i) {
            $this->meta[42]['_taipb_generation_ledger'][bin2hex(random_bytes(24))] = ['user_id' => 7, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('a', 64), 'block_count' => 1, 'created' => 1];
        }
        self::assertCount(200 - 1, $this->meta[42]['_taipb_generation_ledger'] + [], 'one real offer and 198 other retained entries; the bound is 200');
        $second = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Fits"},"mode":"preview"} /-->';
        $third = '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"One too many"},"mode":"preview"} /-->';
        HandoffWorkflow::current()->with_markup_authorised($second, fn() => GenerationReceipt::offer(42, $second, 'targeted-edit'));
        self::assertCount(200, $this->meta[42]['_taipb_generation_ledger']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Too many generated offers');
        HandoffWorkflow::current()->with_markup_authorised($third, fn() => GenerationReceipt::offer(42, $third, 'targeted-edit'));
    }

    private function actAs(int $user): void
    {
        $this->rt->user = $user;
        Functions\when('get_current_user_id')->justReturn($user);
    }

    private function ledgerOf(int $post = 42): array
    {
        return (array) ($this->meta[$post]['_taipb_generation_ledger'] ?? []);
    }

    public function test_X7_another_editors_ordinary_save_cannot_remove_the_pending_owners_expired_offer_recognition(): void
    {
        [, $markup, $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]);
        self::assertTrue(GenerationReceipt::outstanding(42)[$receipt]['expired']);
        $human = $this->approvedBaseline . '<!-- colleague work after the offer expired -->';
        $this->actAs(8); // editor B: no pending handoff of their own
        self::assertFalse($this->coreSave(42, $human)['aborted'], 'the other editor\'s ordinary edit stays allowed');
        self::assertArrayHasKey($receipt, $this->ledgerOf(), "A's durable recognition survives B's save while A's handoff is pending");
        $this->actAs(7);
        $result = $this->coreSave(42, $markup);
        self::assertSame($human, $this->rt->posts[42], "B's bytes are preserved");
        self::assertTrue($result['aborted'], "A's stale offered markup is still refused");
        self::assertArrayHasKey($receipt, $this->ledgerOf());
    }

    public function test_X7_pruning_is_per_owner_site_and_target(): void
    {
        [, , $receiptA] = $this->approvedOffer(); // user 7, pending for 42
        $other = bin2hex(random_bytes(24));
        $entry = ['user_id' => 8, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('b', 64), 'block_count' => 1, 'created' => 1];
        $this->meta[42]['_taipb_generation_ledger'][$other] = $entry; // B's expired offer, B has NO pending handoff
        $gone = bin2hex(random_bytes(24));
        $this->meta[42]['_taipb_generation_ledger'][$gone] = ['user_id' => 9] + $entry; // owner no longer exists
        $this->rt->missingUsers[9] = true;
        $wrongTarget = bin2hex(random_bytes(24));
        $this->meta[42]['_taipb_generation_ledger'][$wrongTarget] = ['post_id' => 99] + $entry; // ambiguous target
        $noOwner = bin2hex(random_bytes(24));
        $this->meta[42]['_taipb_generation_ledger'][$noOwner] = ['user_id' => null] + $entry; // ambiguous owner
        unset($this->transients['taipb_generation_' . $receiptA]);
        $this->actAs(8);
        GenerationReceipt::on_save(42);
        $left = $this->ledgerOf();
        self::assertArrayHasKey($receiptA, $left, "A's record survives: A's handoff is pending (read for A, not for the saving editor)");
        self::assertArrayNotHasKey($other, $left, "B's own expired record, with nothing pending for B, is pruned");
        self::assertArrayNotHasKey($gone, $left, 'a record of a user that no longer exists carries no protection');
        self::assertArrayHasKey($wrongTarget, $left, 'an entry whose target is ambiguous is kept');
        self::assertArrayHasKey($noOwner, $left, 'an entry whose owner is ambiguous is kept');
    }

    public function test_X7_an_unreadable_owner_state_keeps_the_record(): void
    {
        [, , $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]);
        $this->rt->stateUnreadable = true; // the owner's workflow state cannot be read: absence is NOT proven
        $this->actAs(8);
        GenerationReceipt::on_save(42);
        self::assertArrayHasKey($receipt, $this->ledgerOf(), 'unreadable state never erases protection');
        self::assertSame('unknown', HandoffWorkflow::current()->owner_state(7, 42));
        self::assertSame('unknown', HandoffWorkflow::current()->owner_state(0, 42), 'no owner id: unknown');
        $this->rt->stateUnreadable = false;
        self::assertSame('present', HandoffWorkflow::current()->owner_state(7, 42));
        self::assertSame('absent', HandoffWorkflow::current()->owner_state(8, 42));
    }

    public function test_X8_a_present_but_malformed_owner_record_is_unknown_and_keeps_the_recognition_record_while_another_editor_saves(): void
    {
        [, , $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]); // the offer's transient expired
        $this->rt->state[7]['p42'] = 'malformed persisted handoff row'; // A's record is PRESENT but unusable
        self::assertSame('unknown', HandoffWorkflow::current()->owner_state(7, 42), 'present malformed record: not proven absent');
        $human = $this->approvedBaseline . '<!-- colleague work -->';
        $this->actAs(8);
        self::assertFalse($this->coreSave(42, $human)['aborted'], "B's ordinary edit stays allowed");
        self::assertArrayHasKey($receipt, $this->ledgerOf(), "A's durable recognition record survives B's save: ambiguity never erases protection");
        // the same record, once genuinely gone, is pruned (the existing pruning is unchanged)
        unset($this->rt->state[7]['p42']);
        self::assertSame('absent', HandoffWorkflow::current()->owner_state(7, 42));
        GenerationReceipt::on_save(42);
        self::assertArrayNotHasKey($receipt, $this->ledgerOf(), 'provably absent owner state + expired receipt: pruned');
    }

    public function test_X8_a_malformed_whole_option_and_a_failing_strict_read_are_unknown_through_the_workflow(): void
    {
        [, , $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]);
        $this->rt->rawOption[7] = 'not-an-array'; // the whole stored option is malformed
        self::assertSame('unknown', HandoffWorkflow::current()->owner_state(7, 42));
        $this->actAs(8);
        GenerationReceipt::on_save(42);
        self::assertArrayHasKey($receipt, $this->ledgerOf());
        $this->rt->rawOption[7] = false; // option not stored at all: provable absence
        self::assertSame('absent', HandoffWorkflow::current()->owner_state(7, 42));
        unset($this->rt->rawOption[7]);
        $this->rt->stateUnreadable = true;
        self::assertSame('unknown', HandoffWorkflow::current()->owner_state(7, 42), 'the strict read itself failing');
    }

    public function test_X7_cancelling_the_owners_handoff_lets_only_that_owners_expired_records_go(): void
    {
        [, , $receiptA] = $this->approvedOffer();
        $id = $this->rt->state[7]['p42']['id'];
        $b = bin2hex(random_bytes(24));
        $this->meta[42]['_taipb_generation_ledger'][$b] = ['user_id' => 8, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('b', 64), 'block_count' => 1, 'created' => 1];
        $this->rt->state[8] = ['p42' => ['blog_id' => 1, 'user_id' => 8, 'id' => 'b-handoff']]; // B has their own pending handoff
        unset($this->transients['taipb_generation_' . $receiptA]);
        HandoffWorkflow::current()->cancel(42, 'nonce:7:taipb_handoff_cancel_' . $id);
        GenerationReceipt::on_save(42);
        self::assertArrayNotHasKey($receiptA, $this->ledgerOf(), "A cancelled: A's expired record has nothing left to be checked against");
        self::assertArrayHasKey($b, $this->ledgerOf(), "B still has a pending handoff, so B's record survives A's cancellation and A's prune");
    }

    public function test_X7_an_interleaved_ledger_update_by_another_editor_is_not_discarded(): void
    {
        $this->memoryWp();
        $this->approvedBaseline = $this->rt->posts[42];
        $first = GenerationReceipt::offer(42, '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"First"},"mode":"preview"} /-->', 'direct');
        $theirs = bin2hex(random_bytes(24));
        foreach ([$theirs, 'd' . str_repeat('0', 47), 'e' . str_repeat('0', 47)] as $live) {
            $this->transients['taipb_generation_' . $live] = ['user_id' => 8, 'post_id' => 42]; // their receipts are live: only the re-read matters here
        }
        // Another editor's record is written AFTER this operation read the ledger but before it wrote: the change re-reads inside the lock and carries it over.
        $this->rt->ledgerHookSkip = 1; // lock 1 is offer()'s prune; the hook belongs to the locked ADD
        $this->rt->beforeLedgerRead = function () use ($theirs): void {
            $this->meta[42]['_taipb_generation_ledger'][$theirs] = ['user_id' => 8, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('c', 64), 'block_count' => 1, 'created' => 1];
        };
        $second = GenerationReceipt::offer(42, '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Second"},"mode":"preview"} /-->', 'direct');
        $ledger = $this->ledgerOf();
        self::assertArrayHasKey($theirs, $ledger, "the other editor's concurrently added record survives this editor's add");
        self::assertArrayHasKey($first['id'], $ledger);
        self::assertArrayHasKey($second['id'], $ledger);
        $this->rt->beforeLedgerRead = function () use ($theirs): void {
            $this->meta[42]['_taipb_generation_ledger']['d' . str_repeat('0', 47)] = ['user_id' => 8, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('d', 64), 'block_count' => 1, 'created' => 1];
        };
        $this->prepare($this->gapInput());
        $droppable = bin2hex(random_bytes(24)); // an expired record of an owner with nothing pending: the prune WRITES, so a stale read would show
        $this->meta[42]['_taipb_generation_ledger'][$droppable] = ['user_id' => 8, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('f', 64), 'block_count' => 1, 'created' => 1];
        GenerationReceipt::on_save(42); // prune path
        self::assertArrayNotHasKey($droppable, $this->ledgerOf());
        self::assertArrayHasKey('d' . str_repeat('0', 47), $this->ledgerOf(), 'an interleaved record survives a prune too');
        $this->rt->beforeLedgerRead = function (): void {
            $this->meta[42]['_taipb_generation_ledger']['e' . str_repeat('0', 47)] = ['user_id' => 8, 'post_id' => 42, 'path' => 'direct', 'handoff' => null, 'blocks_sha256' => str_repeat('e', 64), 'block_count' => 1, 'created' => 1];
        };
        $this->coreSave(42, $this->rt->posts[42] . '<!-- x -->');
        $this->rt->beforeLedgerRead = null;
    }

    public function test_X7_when_the_ledger_lock_cannot_be_taken_nothing_is_enrolled_and_nothing_is_pruned(): void
    {
        [, , $receipt] = $this->approvedOffer();
        unset($this->transients['taipb_generation_' . $receipt]);
        HandoffWorkflow::current()->cancel(42, 'nonce:7:taipb_handoff_cancel_' . $this->rt->state[7]['p42']['id']);
        $before = $this->ledgerOf();
        $this->rt->ledgerLockUnavailable = true;
        GenerationReceipt::on_save(42);
        self::assertSame($before, $this->ledgerOf(), 'no lock: the prune changes nothing');
        try {
            GenerationReceipt::offer(42, '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Locked out"},"mode":"preview"} /-->', 'direct');
            self::fail('an offer that cannot be recorded durably must not be enrolled');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not be recorded durably', $e->getMessage());
        }
        self::assertSame($before, $this->ledgerOf());
    }
}
