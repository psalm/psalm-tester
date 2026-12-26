<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Receipt;

final class ReceiptTest extends TestCase
{
    private const CALL = ['line' => 3, 'expected' => 'int', 'actual' => 'int', 'mismatch' => null, 'suggested_type' => 'int'];
    private const ISSUE = ['severity' => 'error', 'line_from' => 2, 'type' => 'A', 'message' => 'b', 'file_path' => '/a.php', 'from' => 6, 'to' => 9, 'column_from' => 1];
    private const RECEIPT = [
        'version' => 1,
        'psalm' => '7.53.0',
        'exit_code' => 0,
        'plugins' => ['P'],
        'analyzed' => ['/a.php'],
        'calls' => ['/a.php' => [12 => [self::CALL]]],
        'issues' => [self::ISSUE],
        'failed_policy' => null,
    ];

    public function testANewKeyIsNoNewVersion(): void
    {
        $receipt = Receipt::fromJson((string) \json_encode(self::RECEIPT + ['new' => 1]));

        self::assertSame(['/a.php' => [12 => [self::CALL]]], $receipt->calls);
        self::assertEquals([new Issue(true, 'A', 'b', '/a.php', 2, 1, 6, 9)], $receipt->issues);
    }

    public function testTheFilesOfPluginsAreOptional(): void
    {
        self::assertNull(Receipt::fromJson((string) \json_encode(self::RECEIPT))->pluginFiles);
        self::assertSame([], Receipt::fromJson((string) \json_encode(self::RECEIPT + ['plugin_files' => new \stdClass()]))->pluginFiles);
        self::assertSame(['A\P' => '/P.php'], Receipt::fromJson((string) \json_encode(self::RECEIPT + ['plugin_files' => ['A\P' => '/P.php']]))->pluginFiles);
    }

    #[DataProvider('provideDamagedReceipts')]
    public function testAReceiptItCannotReadIsNoEvidence(string $json, string $why): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($why);

        Receipt::fromJson($json);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDamagedReceipts(): iterable
    {
        yield 'cut off' => [\substr((string) \json_encode(self::RECEIPT), 0, -5), 'not a JSON object'];

        foreach (\array_keys(self::RECEIPT) as $key) {
            $receipt = self::RECEIPT;
            unset($receipt[$key]);

            yield 'no ' . $key => [(string) \json_encode($receipt), $key];
        }

        foreach ([
            'another version' => ['version', 2, 'its version is 2'],
            'a version as text' => ['version', '1', 'its version is "1"'],
            'an unknown exit code' => ['exit_code', 1, 'exit_code'],
            'a plugin that is no name' => ['plugins', [1], 'plugins'],
            'analyzed as a map' => ['analyzed', ['/a.php' => true], 'analyzed'],
            'calls by name' => ['calls', ['/a.php' => ['x' => [self::CALL]]], 'by byte offset'],
            'a call seen by no analysis' => ['calls', ['/a.php' => [12 => []]], 'by byte offset'],
            'a call without its verdict' => ['calls', ['/a.php' => [12 => [\array_diff_key(self::CALL, ['mismatch' => 0])]]], 'at offset 12 is malformed'],
            'a call that matches without a type' => ['calls', ['/a.php' => [12 => [['actual' => null] + self::CALL]]], 'at offset 12 is malformed'],
            'an issue of another severity' => ['issues', [['severity' => 'warning'] + self::ISSUE], 'an issue lacks a field'],
            'an issue without a line' => ['issues', [\array_diff_key(self::ISSUE, ['line_from' => 0])], 'an issue lacks a field'],
            'files of plugins as a list' => ['plugin_files', ['/a.php'], 'plugin_files'],
            'a file of a plugin that is no path' => ['plugin_files', ['P' => null], 'plugin_files'],
            'a policy that is no text' => ['failed_policy', true, 'failed_policy'],
        ] as $name => [$key, $value, $why]) {
            yield $name => [(string) \json_encode([$key => $value] + self::RECEIPT), $why];
        }
    }
}
