<?php
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\HandoffRuntime;

/**
 * The REAL HandoffRuntime::release_write_lock() against a scripted $wpdb: what a guarded save's transaction did is derived from the results of COMMIT and ROLLBACK,
 * never assumed. (The other unit tests use a fake runtime; this one pins the production implementation itself.)
 */
final class HandoffRuntimeTransactionTest extends TestCase
{
    private $previous;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['wpdb'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previous;
    }

    /** @return array{string,array<int,string>} */
    private function release(bool $commit, bool $owns, array $answers): array
    {
        $GLOBALS['wpdb'] = new class($answers) {
            public array $queries = [];
            public function __construct(public array $answers) {}
            public function query($sql)
            {
                $this->queries[] = $sql;
                return array_shift($this->answers);
            }
        };
        $outcome = (new HandoffRuntime())->release_write_lock($commit, $owns);
        return [$outcome, $GLOBALS['wpdb']->queries];
    }

    public function test_a_commit_that_returns_zero_is_a_success_and_nothing_else_runs(): void
    {
        self::assertSame([HandoffRuntime::TX_COMMITTED, ['COMMIT']], $this->release(true, true, [0]));
        self::assertSame([HandoffRuntime::TX_COMMITTED, ['COMMIT']], $this->release(true, true, [true]));
    }

    public function test_a_commit_that_returns_false_is_rolled_back_explicitly_and_reported_as_failed(): void
    {
        self::assertSame([HandoffRuntime::TX_COMMIT_FAILED, ['COMMIT', 'ROLLBACK']], $this->release(true, true, [false, 0]));
    }

    public function test_a_commit_failure_followed_by_a_rollback_failure_is_reported_never_swallowed(): void
    {
        self::assertSame([HandoffRuntime::TX_ROLLBACK_FAILED, ['COMMIT', 'ROLLBACK']], $this->release(true, true, [false, false]));
    }

    public function test_an_abandoned_save_is_rolled_back_and_a_failed_rollback_is_reported(): void
    {
        self::assertSame([HandoffRuntime::TX_ROLLED_BACK, ['ROLLBACK']], $this->release(false, true, [0]));
        self::assertSame([HandoffRuntime::TX_ROLLBACK_FAILED, ['ROLLBACK']], $this->release(false, true, [false]));
    }

    public function test_a_transaction_the_caller_does_not_own_is_never_committed_or_rolled_back(): void
    {
        self::assertSame([HandoffRuntime::TX_JOINED, []], $this->release(true, false, []));
        self::assertSame([HandoffRuntime::TX_JOINED, []], $this->release(false, false, []));
    }
}
