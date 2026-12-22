<?php
namespace TimberlandAIPageBuilder\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\GenerationReceipt;
use TimberlandAIPageBuilder\HandoffRuntime;
use TimberlandAIPageBuilder\HandoffWorkflow;

/**
 * The PRODUCTION reader (HandoffRuntime::pending_state_strict + HandoffWorkflow::owner_state) against WordPress-function stubs, then the real GenerationReceipt ledger
 * pruning over it. Nothing here injects an exception to prove that exceptions are caught: each case is a stored VALUE (or a failing WordPress function) that the real
 * code classifies. 'absent' is provable absence only; a present-but-malformed record, a malformed whole option, a read failure and a wrong identity are 'unknown'.
 */
final class OwnerStateProductionReaderTest extends TestCase
{
    private const RECEIPT = 'abcdef0123456789abcdef0123456789abcdef0123456789';
    /** @var array<int,mixed> user id => the value get_user_option() hands back */
    private array $options = [];
    private array $meta = [];
    private array $existing = [7 => true, 8 => true];
    private int $current = 8;
    private int $blog = 1;
    private HandoffRuntime $runtime;

    protected function setUp(): void
    {
        Monkey\setUp();
        $this->runtime = new HandoffRuntime();
        Functions\when('get_current_user_id')->alias(fn() => $this->current);
        Functions\when('get_current_blog_id')->alias(fn() => $this->blog);
        Functions\when('get_userdata')->alias(fn($id) => ($this->existing[$id] ?? false) ? (object) ['ID' => $id] : false);
        Functions\when('get_user_option')->alias(function ($option, $user) {
            self::assertSame('taipb_handoff_pending', $option);
            if (!array_key_exists($user, $this->options)) {
                return false;
            }
            if ($this->options[$user] instanceof \Throwable) {
                throw $this->options[$user];
            }
            return $this->options[$user];
        });
        Functions\expect('wp_set_current_user')->never(); // another owner's state is read explicitly, never by switching the current user
        Functions\when('get_transient')->justReturn(false); // every receipt has expired
        Functions\when('get_option')->justReturn(false); // the conversation receipt table is not installed in this suite
        Functions\when('get_post_meta')->alias(fn($id, $key) => $this->meta[$id][$key] ?? '');
        Functions\when('update_post_meta')->alias(function ($id, $key, $value) { $this->meta[$id][$key] = $value; return true; });
        Functions\when('wp_cache_delete')->justReturn(true);
        $GLOBALS['wpdb'] = new class { public function prepare($q, ...$a) { return $q; } public function get_var($q) { return '1'; } };
        HandoffWorkflow::use(new HandoffWorkflow($this->runtime));
    }

    protected function tearDown(): void
    {
        HandoffWorkflow::use(null);
        unset($GLOBALS['wpdb']);
        Monkey\tearDown();
    }

    private function record(int $user = 7, int $blog = 1): array
    {
        return ['id' => 'h1', 'blog_id' => $blog, 'user_id' => $user, 'post_id' => 42];
    }

    private function state(int $owner, int $post = 42): string
    {
        return HandoffWorkflow::current()->owner_state($owner, $post);
    }

    private function ledgerFor(int $owner): void
    {
        $this->meta[42]['_taipb_generation_ledger'] = [self::RECEIPT => ['user_id' => $owner, 'post_id' => 42, 'path' => 'p', 'handoff' => 'h1', 'blocks_sha256' => 'x', 'block_count' => 1, 'created' => 1]];
    }

    private function prune(): array
    {
        $method = new \ReflectionMethod(GenerationReceipt::class, 'ledger_prune');
        $method->setAccessible(true);
        $method->invoke(null, 42);
        return (array) ($this->meta[42]['_taipb_generation_ledger'] ?? []);
    }

    // ---- the strict reader itself
    public function test_the_strict_reader_distinguishes_nothing_stored_from_a_stored_array_from_a_malformed_value(): void
    {
        self::assertNull($this->runtime->pending_state_strict(7), 'no option stored: null, not []');
        $this->options[7] = [];
        self::assertSame([], $this->runtime->pending_state_strict(7), 'a stored empty array is a readable, empty state');
        $this->options[7] = ['p42' => $this->record()];
        self::assertSame(['p42' => $this->record()], $this->runtime->pending_state_strict(7));
        foreach (['garbage', 5, true, null, 'a:0:{}'] as $malformed) {
            $this->options[7] = $malformed;
            try {
                $this->runtime->pending_state_strict(7);
                self::fail('a present non-array option must not be normalised: ' . var_export($malformed, true));
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('not an array', $e->getMessage());
            }
            self::assertSame([], $this->runtime->pending_state(7), 'the established reader still normalises, for its established callers');
        }
    }

    // ---- A-F through the real classification
    public function test_A_a_valid_pending_owner_is_present_and_the_record_is_retained(): void
    {
        $this->options[7] = ['p42' => $this->record()];
        self::assertSame('present', $this->state(7));
        $this->ledgerFor(7);
        self::assertArrayHasKey(self::RECEIPT, $this->prune());
    }

    public function test_B_provably_absent_state_is_absent_and_the_existing_pruning_still_applies(): void
    {
        foreach ([[], ['p99' => $this->record(7)], ['p42x' => 'junk']] as $readableWithoutThisPage) {
            $this->options[7] = $readableWithoutThisPage;
            self::assertSame('absent', $this->state(7), 'a well-formed option with no record for THIS page');
        }
        unset($this->options[7]);
        self::assertSame('absent', $this->state(7), 'no option stored at all');
        $this->existing[7] = false;
        $this->options[7] = ['p42' => 'malformed but the owner no longer exists'];
        self::assertSame('absent', $this->state(7), 'a user that no longer exists carries no workflow');
        $this->existing[7] = true;
        unset($this->options[7]);
        $this->ledgerFor(7);
        self::assertSame([], $this->prune(), 'absent owner + expired receipt: the record is pruned as before');
    }

    public function test_C_a_present_malformed_target_record_is_unknown_and_the_record_is_retained(): void
    {
        foreach (['garbage', 5, true, null, []] as $malformedRecord) {
            $this->options[7] = ['p42' => $malformedRecord];
            // an EMPTY ARRAY is an array, but is not a record naming this site and user: still unknown
            self::assertSame('unknown', $this->state(7), 'present malformed record: ' . var_export($malformedRecord, true));
            $this->ledgerFor(7);
            self::assertArrayHasKey(self::RECEIPT, $this->prune(), 'retained for ' . var_export($malformedRecord, true));
        }
    }

    public function test_D_a_malformed_whole_stored_option_is_unknown_and_the_record_is_retained(): void
    {
        foreach (['garbage', 5, true, null, 'a:1:{s:3:"p42";s:1:"x";}'] as $malformedOption) {
            $this->options[7] = $malformedOption;
            self::assertSame('unknown', $this->state(7), 'malformed option: ' . var_export($malformedOption, true));
            $this->ledgerFor(7);
            self::assertArrayHasKey(self::RECEIPT, $this->prune());
        }
    }

    public function test_E_a_failing_read_is_unknown_and_the_record_is_retained(): void
    {
        $this->options[7] = new \RuntimeException('database went away');
        self::assertSame('unknown', $this->state(7), 'get_user_option() raising');
        $this->ledgerFor(7);
        self::assertArrayHasKey(self::RECEIPT, $this->prune());
        $this->options[7] = ['p42' => $this->record()];
        Functions\when('get_userdata')->alias(function () { throw new \RuntimeException('user lookup failed'); });
        self::assertSame('unknown', $this->state(7), 'user lookup raising');
        self::assertArrayHasKey(self::RECEIPT, $this->prune());
    }

    public function test_F_a_record_for_another_site_or_user_and_an_unidentified_owner_are_unknown_and_retained(): void
    {
        $this->options[7] = ['p42' => $this->record(7, 2)]; // another blog
        self::assertSame('unknown', $this->state(7));
        $this->options[7] = ['p42' => $this->record(8, 1)]; // another user's record in this user's option
        self::assertSame('unknown', $this->state(7));
        $this->ledgerFor(7);
        self::assertArrayHasKey(self::RECEIPT, $this->prune());
        self::assertSame('unknown', $this->state(0), 'no owner id');
        self::assertSame('unknown', $this->state(-3), 'a negative owner id');
        $this->ledgerFor(0);
        $this->meta[42]['_taipb_generation_ledger'][self::RECEIPT]['user_id'] = '7'; // an owner that is not an int is ambiguous
        self::assertArrayHasKey(self::RECEIPT, $this->prune());
        $this->ledgerFor(7);
        $this->meta[42]['_taipb_generation_ledger'][self::RECEIPT]['post_id'] = 43; // a target that is not this page is ambiguous
        $this->options[7] = [];
        self::assertArrayHasKey(self::RECEIPT, $this->prune());
    }

    public function test_the_owner_is_read_without_changing_the_current_user_and_a_malformed_record_of_the_owner_is_not_read_as_the_current_users(): void
    {
        $this->current = 8;
        $this->options[7] = ['p42' => $this->record()];
        $this->options[8] = 'garbage';
        self::assertSame('present', $this->state(7), "A's state is A's, whatever B's stored option looks like");
        self::assertSame('unknown', $this->state(8));
        self::assertSame(8, $this->current);
    }
}
