<?php
declare(strict_types=1);

namespace TimberlandAIPageBuilder\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use OpenAI\Contracts\TransporterContract;
use OpenAI\ValueObjects\Transporter\Response;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\ConversationCancelledException;
use TimberlandAIPageBuilder\ConversationRuntime;
use TimberlandAIPageBuilder\ConversationStore;
use TimberlandAIPageBuilder\ConversationTurn;
use TimberlandAIPageBuilder\ConversationValidator;
use TimberlandAIPageBuilder\DraftProposal;
use TimberlandAIPageBuilder\OpenAIClient;

/** Follow-up to the first independent review: cases that were deferred as minor or untested. */
final class ReviewFollowUpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @dataProvider cutoffs */
    public function test_retention_cutoff_at_month_ends(string $now, int $months, string $expected): void
    {
        self::assertSame($expected, gmdate('Y-m-d H:i:s', ConversationRuntime::cutoff(strtotime($now . ' UTC'), $months)));
    }

    public static function cutoffs(): array
    {
        return [
            'month with 31 days to 30' => ['2025-05-31 12:00:00', 1, '2025-04-30 23:59:59'],
            'to a short February' => ['2025-08-31 12:00:00', 6, '2025-02-28 23:59:59'],
            'to a leap February' => ['2024-08-31 12:00:00', 6, '2024-02-29 23:59:59'],
            'ordinary day' => ['2025-03-15 00:00:00', 1, '2025-02-15 00:00:00'],
            'year boundary' => ['2025-01-31 08:00:00', 2, '2024-11-30 23:59:59'],
            'a whole year, same day' => ['2025-06-10 00:00:00', 12, '2024-06-10 00:00:00'],
        ];
    }

    public function test_the_dispatch_budget_is_enforced(): void
    {
        $calls = 0;
        $dispatch = ConversationValidator::dispatcher([['name' => 'lookup']], static function () use (&$calls): string {
            ++$calls;
            return 'ok';
        });
        for ($i = 0; $i < 32; ++$i) {
            self::assertSame('ok', $dispatch('lookup', []));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('budget exhausted');
        try {
            $dispatch('lookup', []);
        } finally {
            self::assertSame(32, $calls, 'the 33rd call never reached the tool');
        }
    }

    /** @dataProvider voidTags */
    public function test_void_tag_normalisation_ignores_only_order_and_the_slash(string $a, string $b, bool $same): void
    {
        $normalise = new \ReflectionMethod(DraftProposal::class, 'normalizeVoidTags');
        self::assertSame($same, $normalise->invoke(null, $a) === $normalise->invoke(null, $b));
    }

    public static function voidTags(): array
    {
        return [
            'attribute order' => ['<img src="a.jpg" alt="x"/>', '<img alt="x" src="a.jpg">', true],
            'optional slash' => ['<hr class="a"/>', '<hr class="a">', true],
            'br without attributes' => ['<br/>', '<br>', true],
            'a removed attribute' => ['<img src="a.jpg" onerror="bad()"/>', '<img src="a.jpg"/>', false],
            'a changed value' => ['<img src="a.jpg"/>', '<img src="b.jpg"/>', false],
            'a different element' => ['<br/>', '<hr/>', false],
            'text around is kept' => ['<p>a<br/>b</p>', '<p>a<br>b</p>', true],
        ];
    }

    /** @dataProvider replies */
    public function test_reply_cleanup(string $reply, string $expected): void
    {
        self::assertSame($expected, ConversationTurn::markupFromReply($reply));
    }

    public static function replies(): array
    {
        $block = '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->';
        return [
            'plain' => [$block, $block],
            'fence with language' => ["```html\n$block\n```", $block],
            'bare fence' => ["```\n$block\n```", $block],
            'prose before and after' => ["Here you go:\n$block\nHope that helps.", $block],
            'windows line endings' => ["```html\r\n$block\r\n```", $block],
            'no block comments' => ['just words', 'just words'],
            'text inside a block is kept' => ['<!-- wp:paragraph --><p>```not a fence```</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>```not a fence```</p><!-- /wp:paragraph -->'],
        ];
    }

    /** @dataProvider shortcodeText */
    public function test_shortcode_shaped_text_is_refused_unless_it_is_the_literal_form(string $text, bool $refused): void
    {
        $check = new \ReflectionMethod(DraftProposal::class, 'looksLikeShortcode');
        self::assertSame($refused, $check->invoke(null, $text));
    }

    public static function shortcodeText(): array
    {
        return [
            'plain tag' => ['[gallery]', true],
            'with attributes' => ['[gallery ids="1,2"]', true],
            'closing tag' => ['[/caption]', true],
            'self closing' => ['[foo/]', true],
            'dotted and underscored names' => ['[_x] [foo.bar]', true],
            'literal form' => ['[[gallery]]', false],
            'literal form with attributes' => ['[[gallery ids="1"]]', false],
            'one-sided right' => ['[foo]]', true],
            'one-sided left' => ['[[foo]', true],
            'literal beside a real one' => ['[[a]] [b]', true],
            'numeric and odd tag names core accepts' => ['[2024] [my:tag] [café] [$x]', true],
            'attribute containing a bracket' => ['[later a="[x"]', true],
            'a space is not a tag' => ['[ ] [  x]', false],
            'equals sign after the name' => ['[foo=bar]', true],
            'slash inside' => ['[foo/bar]', true],
            'ampersand after the name' => ['[foo&x]', true],
            'tag after the name' => ['[foo<b>]', true],
            'control character after the name' => ["[foo\x01]", true],
            'literal form with a non-space separator' => ['[[foo=bar]]', false],
            'literal form inside a shortcode attribute' => ['[later [[b]]', true],
            'literal form inside a shortcode attribute, two literals' => ['[later [[b]] [[c]]', true],
            'literal form inside a shortcode in a paragraph' => ['<p>[later [[b]] x</p>', true],
            'triple opening and closing' => ['[[[a]]]', false],
            'literal followed by a stray bracket' => ['[[a]]]', false],
            'literal preceded by a stray bracket' => ['[[[a]]', false],
            'literal beside text and a closing bracket' => ['[[[a]]b]', false],
            'enclosing form that core runs despite the literal opener' => ['[[b]]foo[/b]', true],
            'literal form swallowing a real shortcode' => ['[[x [b]]', true],
            'literal form with a bracket and no space' => ['[[x[b]]', true],
            'literal form with a bracket in an attribute' => ['[[a x="[y"]]', true],
            'ordinary text' => ['Prices from $5 [see terms]', true],
            'no brackets' => ['plain text', false],
        ];
    }

    public function test_a_comment_opener_inside_an_html_attribute_cannot_hide_shortcode_text(): void
    {
        $scan = new \ReflectionMethod(DraftProposal::class, 'hasShortcodeText');
        $fake = '<!-- wp:paragraph --><p><a title="<!--">[later]</a><a title="-->">x</a></p><!-- /wp:paragraph -->';
        self::assertTrue($scan->invoke(null, $fake, [['blockName' => 'core/paragraph', 'attrs' => [], 'innerBlocks' => []]]));
        $real = '<!-- wp:paragraph {"align":"center"} --><p>plain</p><!-- /wp:paragraph -->';
        self::assertFalse($scan->invoke(null, $real, [['blockName' => 'core/paragraph', 'attrs' => ['align' => 'center'], 'innerBlocks' => []]]));
        self::assertTrue($scan->invoke(null, $real, [['blockName' => 'core/paragraph', 'attrs' => ['x' => ['y' => '[later]']], 'innerBlocks' => []]]), 'attribute strings are scanned');
        self::assertFalse($scan->invoke(null, $real, [['blockName' => 'core/paragraph', 'attrs' => null, 'innerBlocks' => []]]), 'null attrs are tolerated');
    }

    public function test_cancellation_carries_the_calls_already_billed(): void
    {
        $e = new ConversationCancelledException('x', [['input_tokens' => 5]]);
        self::assertSame([['input_tokens' => 5]], $e->calls);
        self::assertSame([], (new ConversationCancelledException())->calls);
    }

    private function openai(array $wire): OpenAIClient
    {
        $transport = $this->createMock(TransporterContract::class);
        $transport->expects(self::exactly(count($wire)))->method('requestObject')
            ->willReturnOnConsecutiveCalls(...array_map(static fn($data) => Response::from($data, []), $wire));
        $reflection = new \ReflectionClass(OpenAIClient::class);
        $client = $reflection->newInstanceWithoutConstructor();
        foreach (['client' => new \OpenAI\Client($transport), 'model' => 'fixture-model', 'max_tokens' => 100] as $key => $value) {
            $reflection->getProperty($key)->setValue($client, $value);
        }
        return $client;
    }

    private function wire(string $reason, array $toolCalls = []): array
    {
        return ['id' => 'r', 'object' => 'chat.completion', 'created' => 1, 'model' => 'fixture-model',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $toolCalls ? null : 'done', 'tool_calls' => $toolCalls], 'finish_reason' => $reason]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10, 'total_tokens' => 110]];
    }

    private function toolCall(string $id): array
    {
        return ['id' => $id, 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{}']];
    }

    private function lookupTool(): array
    {
        return [['name' => 'lookup', 'description' => 'x', 'input_schema' => ['type' => 'object', 'properties' => []], 'read_only' => true]];
    }

    public function test_openai_refuses_a_tool_call_after_the_turn_limit(): void
    {
        $client = $this->openai([$this->wire('tool_calls', [$this->toolCall('a')]), $this->wire('tool_calls', [$this->toolCall('b')])]);
        $dispatched = 0;
        try {
            $client->converse('system', [['role' => 'user', 'content' => 'hi']], $this->lookupTool(), static function () use (&$dispatched): string {
                ++$dispatched;
                return 'result';
            }, null, ['max_tool_turns' => 1]);
            self::fail('Expected the provider tool call after the limit to be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Unexpected provider tool call', $e->getMessage());
        }
        self::assertSame(1, $dispatched, 'only the call within the limit ran');
    }

    public function test_openai_cancellation_reports_the_provider_calls_already_made(): void
    {
        $client = $this->openai([$this->wire('tool_calls', [$this->toolCall('a')])]);
        $polls = 0;
        try {
            // Polled before the provider call (allowed) and before the tool dispatch (cancelled).
            $client->converse('system', [['role' => 'user', 'content' => 'hi']], $this->lookupTool(), static fn(): string => 'never', static function () use (&$polls): bool {
                return ++$polls >= 2;
            });
            self::fail('Expected cancellation.');
        } catch (ConversationCancelledException $e) {
            self::assertCount(1, $e->calls);
            self::assertSame(100, $e->calls[0]['input_tokens']);
            self::assertSame(10, $e->calls[0]['output_tokens']);
        }
    }

    public function test_cancellation_before_any_provider_call_has_no_usage(): void
    {
        $client = $this->openai([]);
        try {
            $client->converse('system', [['role' => 'user', 'content' => 'hi']], [], null, static fn(): bool => true);
            self::fail('Expected cancellation.');
        } catch (ConversationCancelledException $e) {
            self::assertSame([], $e->calls);
        }
    }

    public function test_erasure_covers_every_site_and_reports_failures_without_throwing(): void
    {
        global $wpdb;
        $current = 1;
        $erased = [];
        $wpdb = new class($erased) {
            public string $prefix = 'wp_';
            public function __construct(private array &$erased) {}
            public function delete(string $table, array $where)
            {
                $this->erased[] = $table;
                return str_contains($table, 'wp_2_') ? false : 4; // site 2's database refuses
            }
        };
        $store = $wpdb;
        Functions\when('is_multisite')->justReturn(true);
        Functions\when('get_current_blog_id')->alias(static function () use (&$current): int {
            return $current;
        });
        Functions\when('get_sites')->justReturn([1, 2, 3]);
        Functions\when('switch_to_blog')->alias(static function (int $id) use (&$current, $store): bool {
            $current = $id;
            $store->prefix = $id === 1 ? 'wp_' : 'wp_' . $id . '_';
            return true;
        });
        Functions\when('restore_current_blog')->alias(static function () use (&$current, $store): bool {
            $current = 1;
            $store->prefix = 'wp_';
            return true;
        });
        Functions\when('get_option')->justReturn('2');
        $log = tempnam(sys_get_temp_dir(), 'taipb');
        $previous = ini_set('error_log', $log);
        try {
            $result = ConversationStore::eraseEverywhere(7);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }
        self::assertSame(['removed' => 8, 'failed' => [2]], $result, 'sites 1 and 3 erased, site 2 failed, nothing thrown');
        self::assertSame(1, $current, 'the original site is restored');
        self::assertCount(3, $erased);
    }

    public function test_the_settings_page_reads_storage_readiness_from_the_store_not_a_schema_literal(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin-settings.php');
        self::assertStringContainsString('ConversationStore::ready()', $template);
        self::assertStringNotContainsString("taipb_conversation_schema') !==", $template, 'a literal schema version here drifts from ConversationStore::DB_VERSION');
    }

    /** @dataProvider storedSettings */
    public function test_the_setting_enables_conversations_when_no_constant_is_defined($stored, bool $expected): void
    {
        self::assertFalse(defined('TAIPB_CONVERSATIONS'), 'this test needs a process without the constant');
        Functions\when('get_option')->justReturn($stored);
        self::assertSame($expected, ConversationRuntime::configured());
        self::assertFalse(ConversationRuntime::controlled_by_constant());
    }

    public static function storedSettings(): array
    {
        return [
            'nothing stored' => [false, false],
            'empty settings' => [[], false],
            'explicit off' => [['conversations_enabled' => false], false],
            'a truthy string is not enough' => [['conversations_enabled' => '1'], false],
            'explicit on' => [['conversations_enabled' => true], true],
        ];
    }

    /** @runInSeparateProcess @preserveGlobalState disabled */
    public function test_a_constant_decides_alone_even_when_the_setting_says_otherwise(): void
    {
        define('TAIPB_CONVERSATIONS', false);
        Functions\when('get_option')->justReturn(['conversations_enabled' => true]);
        self::assertFalse(ConversationRuntime::configured(), 'a false constant locks the feature off');
        self::assertTrue(ConversationRuntime::controlled_by_constant());
    }

    /** @runInSeparateProcess @preserveGlobalState disabled */
    public function test_a_non_boolean_constant_locks_the_feature_off(): void
    {
        define('TAIPB_CONVERSATIONS', 1);
        Functions\when('get_option')->justReturn(['conversations_enabled' => true]);
        self::assertFalse(ConversationRuntime::configured(), 'only an exact true enables');
        self::assertTrue(ConversationRuntime::controlled_by_constant());
    }

    /** @runInSeparateProcess @preserveGlobalState disabled */
    public function test_a_true_constant_enables_without_the_setting(): void
    {
        define('TAIPB_CONVERSATIONS', true);
        Functions\when('get_option')->justReturn([]);
        self::assertTrue(ConversationRuntime::configured());
    }

    /** @dataProvider submittedSwitch */
    public function test_saving_the_settings_form_sets_the_switch_explicitly(array $input, $stored, bool $expected): void
    {
        Functions\when('get_option')->justReturn($stored);
        foreach (['sanitize_text_field', 'wp_kses_post'] as $fn) {
            Functions\when($fn)->returnArg();
        }
        Functions\when('absint')->alias(static fn($v) => abs((int) $v));
        Functions\when('add_settings_error')->justReturn(null);
        $result = \TimberlandAIPageBuilder\Plugin::sanitize_settings($input);
        self::assertSame($expected, $result['conversations_enabled']);
    }

    public static function submittedSwitch(): array
    {
        return [
            'checkbox ticked' => [['conversations_enabled' => '1'], [], true],
            'unticked (hidden zero)' => [['conversations_enabled' => '0'], ['conversations_enabled' => true], false],
            'anything but 1 is off' => [['conversations_enabled' => 'yes'], ['conversations_enabled' => true], false],
            'a save that omits the key keeps it on' => [[], ['conversations_enabled' => true], true],
            'a save that omits the key keeps it off' => [[], [], false],
        ];
    }

    public function test_the_settings_page_offers_the_switch_and_a_hidden_off_value(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin-settings.php');
        self::assertStringContainsString('name="taipb_settings[conversations_enabled]" value="0"', $template);
        self::assertStringContainsString('name="taipb_settings[conversations_enabled]" value="1"', $template);
        self::assertStringContainsString('controlled_by_constant()', $template);
    }
}
