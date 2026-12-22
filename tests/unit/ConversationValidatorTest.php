<?php

namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\ConversationCancelledException;
use TimberlandAIPageBuilder\ConversationValidator as V;

final class ConversationValidatorTest extends TestCase
{
    private function limits(array $o = []): array
    {
        return V::limits($o);
    }

    private function msgs(string ...$texts): array
    {
        $out = [];
        foreach ($texts as $i => $text) {
            $out[] = ['role' => $i % 2 === 0 ? 'user' : 'assistant', 'content' => $text];
        }

        return $out;
    }

    public function test_accepts_alternating_history_ending_with_user(): void
    {
        $m = $this->msgs('a', 'b', 'c');

        $this->assertSame($m, V::messages($m, $this->limits()));
    }

    /** @dataProvider malformedHistories */
    public function test_rejects_malformed_history(array $messages): void
    {
        $this->expectException(\InvalidArgumentException::class);
        V::messages($messages, $this->limits());
    }

    public static function malformedHistories(): array
    {
        return [
            'empty' => [[]],
            'ends with assistant' => [[['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b']]],
            'starts with assistant' => [[['role' => 'assistant', 'content' => 'a']]],
            'repeated role' => [[['role' => 'user', 'content' => 'a'], ['role' => 'user', 'content' => 'b'], ['role' => 'user', 'content' => 'c']]],
            'blank content' => [[['role' => 'user', 'content' => '  ']]],
            'non-text content' => [[['role' => 'user', 'content' => [['type' => 'text']]]]],
            'keyed' => [['x' => ['role' => 'user', 'content' => 'a']]],
        ];
    }

    public function test_message_count_overflow(): void
    {
        $this->expectException(\LengthException::class);
        V::messages($this->msgs('a', 'b', 'c'), $this->limits(['max_messages' => 2]));
    }

    public function test_message_length_is_counted_in_characters_and_bounded(): void
    {
        $limits = $this->limits(['max_message_chars' => 3]);

        $this->assertCount(1, V::messages($this->msgs('ééé'), $limits));

        $this->expectException(\LengthException::class);
        V::messages($this->msgs('éééé'), $limits);
    }

    public function test_total_length_overflow(): void
    {
        $this->expectException(\LengthException::class);
        V::messages($this->msgs('12345678', '12345678', '1'), $this->limits(['max_total_chars' => 15]));
    }

    public function test_tools_require_dispatch_and_read_only_and_are_bounded(): void
    {
        $tool = ['name' => 't', 'description' => 'd', 'input_schema' => [], 'read_only' => true];
        $limits = $this->limits(['max_tools' => 1]);

        $this->assertSame([], V::tools([], null, $limits));
        $this->assertSame([$tool], V::tools([$tool], fn() => '', $limits));

        foreach ([
            [\InvalidArgumentException::class, [$tool], null],
            [\InvalidArgumentException::class, [['name' => 't'] + ['read_only' => false]], fn() => ''],
            [\LengthException::class, [$tool, $tool], fn() => ''],
        ] as [$class, $tools, $dispatch]) {
            try {
                V::tools($tools, $dispatch, $limits);
                $this->fail("Expected {$class}");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e);
            }
        }
    }

    public function test_limits_reject_unknown_and_non_positive_values(): void
    {
        foreach ([['bogus' => 1], ['max_messages' => 0], ['max_tools' => '3']] as $bad) {
            try {
                V::limits($bad);
                $this->fail('Expected rejection');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(40, $this->limits()['max_messages']);
    }

    public function test_cancellation_callback_is_honoured(): void
    {
        V::assert_not_cancelled(null);
        V::assert_not_cancelled(fn() => false);

        $this->expectException(ConversationCancelledException::class);
        V::assert_not_cancelled(fn() => true);
    }
}
