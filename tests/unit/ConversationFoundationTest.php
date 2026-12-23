<?php

namespace TimberlandAIPageBuilder\Tests\Unit;

use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TimberlandAIPageBuilder\{ClaudeClient,OpenAIClient,ConversationRuntime,ConversationValidator};

final class ConversationFoundationTest extends TestCase
{
    public function test_retention_is_bounded_and_calendar_based(): void
    {
        foreach ([0, -1, '1.2', [], '121', true] as $invalid) {
            self::assertSame(12, ConversationRuntime::months($invalid));
        }
        self::assertSame(3, ConversationRuntime::months('3'));
        self::assertSame(6, ConversationRuntime::months('', 6));
        self::assertSame('2024-02-28', gmdate('Y-m-d', ConversationRuntime::cutoff(strtotime('2025-02-28 UTC'), 12)));
        self::assertSame('2024-02-29', gmdate('Y-m-d', ConversationRuntime::cutoff(strtotime('2025-02-28 23:59:59 UTC'), 12)));
        self::assertSame('2025-02-28', gmdate('Y-m-d', ConversationRuntime::cutoff(strtotime('2025-03-31 UTC'), 1)));
    }

    public function test_no_undeclared_tool_is_called(): void
    {
        $dispatch = ConversationValidator::dispatcher([['name'=>'lookup']], fn() => self::fail('Unexpected dispatch'));
        $this->expectException(\RuntimeException::class);
        $dispatch('publish', []);
    }

    public function test_oversized_tool_result_is_returned_as_actionable_text_not_an_exception(): void
    {
        $dispatch = ConversationValidator::dispatcher([['name' => 'lookup']], fn() => str_repeat('x', ConversationValidator::MAX_TOOL_RESULT_BYTES + 1));
        $result = $dispatch('lookup', []);
        self::assertStringStartsWith('UNAVAILABLE:', $result);
        self::assertStringContainsString('fewer blocks', $result);
        $ok = ConversationValidator::dispatcher([['name' => 'lookup']], fn() => str_repeat('x', ConversationValidator::MAX_TOOL_RESULT_BYTES));
        self::assertSame(ConversationValidator::MAX_TOOL_RESULT_BYTES, strlen($ok('lookup', [])));
        $over = ConversationValidator::dispatcher([['name' => 'lookup']], fn() => str_repeat('x', ConversationValidator::MAX_TOOL_RESULT_BYTES + 1));
        self::assertStringStartsWith('UNAVAILABLE:', $over('lookup', []));
        $bad = ConversationValidator::dispatcher([['name' => 'lookup']], fn() => 5);
        $this->expectException(\LengthException::class);
        $bad('lookup', []);
    }

    public function test_byte_bound_in_addition_to_character_limit(): void
    {
        $this->expectException(\LengthException::class);
        $text = str_repeat('菊', 18000);
        ConversationValidator::messages([
            ['role'=>'user','content'=>$text], ['role'=>'assistant','content'=>$text], ['role'=>'user','content'=>$text],
        ], ConversationValidator::DEFAULT_LIMITS);
    }

    /** @dataProvider providers */
    public function test_sdk_round_trip_with_offline_transport(bool $claude): void
    {
        $transport = new class($claude) implements ClientInterface {
            public array $requests = [];
            public function __construct(private bool $claude) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $first = count($this->requests) === 1;
                $body = $this->claude ? [
                    'id'=>'msg_1','type'=>'message','role'=>'assistant','model'=>'fixture',
                    'stop_reason'=>$first ? 'tool_use' : 'end_turn', 'stop_sequence'=>null,
                    'usage'=>['input_tokens'=>10,'output_tokens'=>4],
                    'content'=>[$first ? ['type'=>'tool_use','id'=>'call1','name'=>'lookup','input'=>['id'=>3]]
                        : ['type'=>'text','text'=>'done']],
                ] : [
                    'id'=>'chatcmpl-1','object'=>'chat.completion','created'=>1234,'model'=>'fixture',
                    'choices'=>[['index'=>0,'finish_reason'=>$first ? 'tool_calls' : 'stop',
                        'message'=>['role'=>'assistant','content'=>$first ? null : 'done','tool_calls'=>$first ? [[
                            'id'=>'call1','type'=>'function','function'=>['name'=>'lookup','arguments'=>'{"id":3}'],
                        ]] : []]]],
                    'usage'=>['prompt_tokens'=>10,'completion_tokens'=>4,'total_tokens'=>14],
                ];
                return new Response(200, ['Content-Type'=>'application/json'], json_encode($body));
            }
        };
        if ($claude) {
            $sdk = new \Anthropic\Client(apiKey: 'fixture', authToken: '', baseUrl: 'https://fixture.invalid');
            (new \ReflectionProperty($sdk, 'transporter'))->setValue($sdk, $transport);
        } else {
            $sdk = \OpenAI::factory()->withApiKey('fixture')->withHttpClient($transport)->make();
        }
        $client = (new \ReflectionClass($claude ? ClaudeClient::class : OpenAIClient::class))->newInstanceWithoutConstructor();
        foreach (['client'=>$sdk, 'model'=>'fixture', 'max_tokens'=>256] as $name=>$value) {
            (new \ReflectionProperty($client, $name))->setValue($client, $value);
        }
        $history = [['role'=>'user','content'=>'first'],['role'=>'assistant','content'=>'reply'],['role'=>'user','content'=>'second']];
        $result = $client->converse('rules', $history, [[
            'name'=>'lookup','read_only'=>true,'description'=>'test','input_schema'=>['type'=>'object','properties'=>['id'=>['type'=>'integer']]],
        ]], static function ($name, $args) {
            self::assertSame('lookup', $name);
            self::assertSame(['id'=>3], $args);
            return 'context';
        }, null, ['max_tool_turns'=>1]);
        self::assertSame('done', $result['content']);
        self::assertSame([10,10], array_column($result['calls'], 'input_tokens'));
        self::assertCount(2, $transport->requests);
        self::assertEquals($history, array_slice($transport->requests[0]['messages'], $claude ? 0 : 1));
        if ($claude) {
            self::assertSame('none', $transport->requests[1]['tool_choice']['type']);
        }
        $legacy = $client->generate_with_tools('rules', 'text', [], fn()=> '');
        self::assertArrayNotHasKey('calls', $legacy);
        self::assertSame('done', $legacy['content']);
        $image = $client->generate_with_image('rules', 'brief', 'aW1hZ2U=', 'image/png');
        self::assertSame('done', $image['content']);
        $wire = json_encode($transport->requests[3]);
        self::assertStringContainsString('aW1hZ2U=', $wire);
        self::assertStringContainsString('brief', $wire);
        $plain = $client->generate('rules', 'single turn');
        self::assertSame('done', $plain['content']);
        $this->expectException(\TimberlandAIPageBuilder\ConversationCancelledException::class);
        try {
            $client->converse('rules', $history, [], null, static fn() => true);
        } finally {
            self::assertCount(5, $transport->requests);
        }
    }

    public static function providers(): array
    {
        return [[true],[false]];
    }
}
