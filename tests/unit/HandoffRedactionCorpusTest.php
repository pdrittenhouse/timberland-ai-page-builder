<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\HandoffExport;

/** R8: HandoffExport::sanitize must produce exactly what the browser sanitizer produces for the shared synthetic corpus. */
final class HandoffRedactionCorpusTest extends TestCase
{
    /** @return array<string,array{0:string,1:string,2:list<string>}> */
    public static function cases(): array
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/handoff-redaction-corpus.json'), true, 512, JSON_THROW_ON_ERROR)['cases'];
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = [$row['input'], $row['expected'], $row['secrets']];
        }
        return $out;
    }

    /** @dataProvider cases */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_corpus_case_matches_exactly(string $input, string $expected, array $secrets): void
    {
        $out = HandoffExport::sanitize($input);
        self::assertSame($expected, $out);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $out);
        }
        self::assertSame($out, HandoffExport::sanitize($out), 'sanitising is idempotent');
    }

    public function test_the_corpus_is_the_one_the_javascript_suite_reads(): void
    {
        self::assertGreaterThanOrEqual(25, count(self::cases()));
        $js = (string) file_get_contents(__DIR__ . '/../js/handoff-redaction-corpus.test.mjs');
        self::assertStringContainsString('handoff-redaction-corpus.json', $js);
    }
}
