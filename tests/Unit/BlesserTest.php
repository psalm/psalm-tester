<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Bless\Blesser;
use Psalm\Tester\Bless\Edit;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteConfig;
use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\ReportedIssue;
use Psalm\Tester\Verdict\SuiteResult;

final class BlesserTest extends TestCase
{
    private const FILE = '/s/fixtures/A.php';

    #[DataProvider('provideAMessageAsTheTextOfAMarkerCases')]
    public function testAMessageAsTheTextOfAMarker(string $message, string $expected): void
    {
        self::assertSame(
            ["<?php\nf(); # error: " . $expected . "\n", []],
            self::bless("<?php\nf(); # error: ?\n", issues: [self::error('A', 2, $message)]),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAMessageAsTheTextOfAMarkerCases(): iterable
    {
        yield 'plain' => ['f() is $wrong', 'A "f() is $wrong"'];
        yield 'zero' => ['0', 'A "0"'];
        yield 'empty' => ['', 'A'];
        yield 'quotes' => ['"a" is not "b"', 'A ""a" is not "b""'];
        yield 'a quote and a comma end the text' => ['array{"a", int}', 'A'];
        yield 'several lines' => ["one\r\n the longest \nlast", 'A "the longest"'];
        yield 'a close tag ends the comment' => ['f ?> of the page', 'A "of the page"'];
        yield 'bytes of a character that are a line break elsewhere' => ["\u{0405}\u{2026}", "A \"\u{0405}\u{2026}\""];
    }

    #[TestWith(['int', "'int'"])]
    #[TestWith(["'a'|\"b\"", "'\\'a\\'|\"b\"'"])]
    #[TestWith(['A\B', "'A\\B'"])]
    #[TestWith(["'A\\\\B\\'", "'\\'A\\\\\\B\\\\\\''"])]
    public function testATypeAsAString(string $type, string $expected): void
    {
        [$contents, $problems] = self::bless("<?php\n\\Psalm\\Testing\\assertType('?', 1);", [6 => [self::call($type)]]);

        self::assertSame(["<?php\n\\Psalm\\Testing\\assertType(" . $expected . ', 1);', []], [$contents, $problems]);
        /** @var string $literal */
        $literal = eval('return ' . $expected . ';');
        self::assertSame($type, $literal);
    }

    public function testTheDocblockBelowACommentIsItsToo(): void
    {
        $contents = "<?php\n/** @var X */\n// error: ?\n/**\n * @return B\n */\n/** @see C */\nfunction f() {}\n";
        $issues = [self::error('A', 2, 'a'), self::error('B', 5, 'b'), self::error('C', 7, 'c'), self::error('D', 8, 'd')];

        self::assertSame(
            [str_replace('?' . "\n/**", 'B "b", C "c", D "d"' . "\n/**", $contents), []],
            self::bless($contents, issues: $issues),
        );
    }

    public function testOnlyTheErrorsNoMarkerTakes(): void
    {
        $contents = "<?php\n// error: ?\nf(); // error: B\n";
        $issues = [
            self::error('A', 3, 'a'),
            self::error('B', 3, 'b', 'marker'),
            self::error('C', 3, 'c'),
            new ReportedIssue(new Issue(false, 'I', 'i', self::FILE, 3, 1, 0, 0), false, 'unexpected'),
            self::error('D', 2, 'd'),
            self::error('E', 3, 'e', file: '/s/fixtures/B.php'),
        ];

        self::assertSame(["<?php\n// error: A \"a\", C \"c\"\nf(); // error: B\n", []], self::bless($contents, issues: $issues));
    }

    /**
     * @param array<int, non-empty-list<array{line: int, expected: string, actual: ?string, mismatch: ?string, suggested_type: ?string}>> $calls
     * @param list<ReportedIssue> $issues
     */
    #[DataProvider('provideWhatCannotBeFilledCases')]
    public function testWhatCannotBeFilled(string $contents, array $calls, array $issues, string $problem, int $line = 2): void
    {
        self::assertSame([$contents, [$line => $problem]], self::bless($contents, $calls, $issues));
    }

    /**
     * @return iterable<string, array{string, array<int, non-empty-list<array{line: int, expected: string, actual: ?string, mismatch: ?string, suggested_type: ?string}>>, list<ReportedIssue>, string, 4?: int}>
     */
    public static function provideWhatCannotBeFilledCases(): iterable
    {
        $call = "<?php\n\\Psalm\\Testing\\assertType('?', \$x);";
        yield 'a call that Psalm did not analyse' => [$call, [], [], 'Psalm did not analyse this assertType() call'];
        yield 'a call with several types' => [$call, [6 => [self::call('int'), self::call('string')]], [], 'Psalm analysed this assertType() call with different types: int, string'];
        yield 'a type of another scope' => [$call, [6 => [self::call(null, 'T:f as mixed')]], [], 'the type cannot be written in this scope: T:f as mixed'];
        yield 'a line without an error' => ["<?php\nf(); // error: ?\n", [], [self::error('A', 3, 'a')], 'Psalm reports no error for this `error: ?` comment'];
        yield 'an error no marker takes' => ["<?php\nf( // error: ?\n", [], [self::error('ParseError', 2, 'a')], 'a ParseError cannot be expected'];
        yield 'two comments for a line' => ["<?php\n// error: ?\nf(); // error: ?\n", [], [self::error('A', 3, 'a')], 'several `error: ?` comments are about this line, which cannot tell their errors apart: leave one', 3];
    }

    /**
     * @return array{line: int, expected: string, actual: ?string, mismatch: ?string, suggested_type: ?string}
     */
    private static function call(?string $suggested, ?string $actual = null): array
    {
        return ['line' => 2, 'expected' => '?', 'actual' => $actual ?? $suggested, 'mismatch' => 'invalid', 'suggested_type' => $suggested];
    }

    /**
     * @param 'marker'|'unexpected' $match
     */
    private static function error(string $type, int $line, string $message, string $match = 'unexpected', string $file = self::FILE): ReportedIssue
    {
        return new ReportedIssue(new Issue(true, $type, $message, $file, $line, 1, 0, 0), true, $match);
    }

    /**
     * @param array<int, non-empty-list<array{line: int, expected: string, actual: ?string, mismatch: ?string, suggested_type: ?string}>> $calls
     * @param list<ReportedIssue> $issues
     * @return array{string, array<int, string>} the new contents and the problems
     */
    private static function bless(string $contents, array $calls = [], array $issues = []): array
    {
        $head = FixtureHead::parse($contents);
        $file = new FileResult(self::FILE, false, $head, []);
        $suite = new Suite('/s', new SuiteConfig('/s/psalm.xml', ''), [self::FILE], []);
        $plan = new RunPlan(Selection::whole($suite), new Snapshot([self::FILE => $contents], ''), [self::FILE => $head], [self::FILE]);
        $receipt = new Receipt('7.54.0@1', 0, [], [], $calls === [] ? [] : [self::FILE => $calls], [], null);
        $blessing = Blesser::bless(new SuiteResult($plan, $receipt, 'native', [$file], [], $issues), $file);

        return [Edit::apply($blessing->edits, $contents), $blessing->problems];
    }
}
