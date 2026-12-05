<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use OpenAI\Contracts\TransporterContract;
use OpenAI\ValueObjects\Transporter\Response;
use TimberlandAIPageBuilder\OpenAIClient;
final class OpenAIAccountingTest extends TestCase {
 private function client(array $wire): OpenAIClient {
  $transport=$this->createMock(TransporterContract::class);$transport->expects(self::exactly(count($wire)))->method('requestObject')->willReturnOnConsecutiveCalls(...array_map(static fn($data)=>Response::from($data,[]),$wire));
  $reflection=new \ReflectionClass(OpenAIClient::class);$client=$reflection->newInstanceWithoutConstructor();foreach(['client'=>new \OpenAI\Client($transport),'model'=>'fixture-model','max_tokens'=>100]as $key=>$value)$reflection->getProperty($key)->setValue($client,$value);return $client;
 }
 private function wire(string $reason,int $cached=0,array $calls=[]):array{return ['id'=>'fixture-response','object'=>'chat.completion','created'=>1,'model'=>'fixture-model','choices'=>[['index'=>0,'message'=>['role'=>'assistant','content'=>$calls?null:'result','tool_calls'=>$calls],'finish_reason'=>$reason]],'usage'=>['prompt_tokens'=>100,'completion_tokens'=>10,'total_tokens'=>110,'prompt_tokens_details'=>['cached_tokens'=>$cached]]];}
 public function test_image_stop_reason_is_normalized_from_sdk_wire_response():void {foreach(['stop'=>'end_turn','length'=>'max_tokens','content_filter'=>'content_filter']as $raw=>$normalized){$result=$this->client([$this->wire($raw)])->generate_with_image('system','user','aW1hZ2U=','image/png');self::assertSame($normalized,$result['stop_reason']);self::assertSame(100,$result['input_tokens']);}}
 public function test_tool_rounds_accumulate_actual_wire_cache_tokens():void {$call=['id'=>'fixture-tool','type'=>'function','function'=>['name'=>'lookup','arguments'=>'{}']];$dispatched=[];$result=$this->client([$this->wire('tool_calls',30,[$call]),$this->wire('stop',40)])->generate_with_tools('system','user',[['name'=>'lookup','input_schema'=>['type'=>'object','properties'=>[]]]],static function($name,$args)use(&$dispatched){$dispatched[]=[$name,$args];return 'fixture tool result';});self::assertSame([['lookup',[]]],$dispatched);self::assertSame(70,$result['cache_read_tokens']);self::assertSame(200,$result['input_tokens']);self::assertSame(20,$result['output_tokens']);self::assertSame('end_turn',$result['stop_reason']);}
 public function test_unreported_usage_details_remain_zero_without_a_paid_request():void {$wire=$this->wire('stop');$wire['usage']['completion_tokens']=null;unset($wire['usage']['prompt_tokens_details']);$result=$this->client([$wire])->generate_with_tools('system','user',[],static fn()=>'unused');self::assertSame(0,$result['output_tokens']);self::assertSame(0,$result['cache_read_tokens']);self::assertSame('end_turn',$result['stop_reason']);}
}
