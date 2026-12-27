<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Evidence;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteConfig;
use Psalm\Tester\Verdict\PluginUnderTest;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verdict;
use Psalm\Tester\Verdict\Verifier;

/**
 * The rules that no run of a healthy Psalm shows. RecordedRunTest has the others.
 */
final class VerifierTest extends TestCase
{
    private const A = '/s/fixtures/A.php';
    private const B = '/s/fixtures/B.php';

    /**
     * R0: evidence that contradicts itself is none.
     *
     * @param list<Issue> $raw
     * @param list<Issue> $final
     */
    #[DataProvider('provideEvidenceThatContradictsItselfProvesNothingCases')]
    public function testEvidenceThatContradictsItselfProvesNothing(int $exitCode, int $receiptExitCode, array $raw, array $final, string $why, ?string $policy = null): void
    {
        $result = self::verify(self::plan(), Evidence::of(self::receipt($receiptExitCode, $raw, policy: $policy), $final, $exitCode));

        self::assertSame(Verdict::Unchecked, $result->verdict);
        self::assertStringContainsString($why, $result->problems[0]->message);
        self::assertSame([Verdict::Unchecked, Verdict::Unchecked], array_column($result->files, 'verdict'));
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: list<Issue>, 3: list<Issue>, 4: string, 5?: string}>
     */
    public static function provideEvidenceThatContradictsItselfProvesNothingCases(): iterable
    {
        $error = self::issue('A');
        $info = self::issue('A', isError: false);

        yield 'the process ended otherwise' => [0, 2, [$error], [$error], 'Psalm ended with exit code 0, its receipt says 2'];
        yield 'an error in a run that passed' => [0, 0, [$error], [$error], 'its report amounts to 2'];
        yield 'no error in a run that failed' => [2, 2, [], [], 'its report amounts to 0'];
        yield 'an unchecked test in a run that failed' => [2, 2, [], [self::issue(Issue::UNCHECKED)], 'its report amounts to 255'];
        yield 'a failed policy in a run that passed' => [0, 0, [], [], 'its report amounts to 2', 'Type coverage 1%'];
        yield 'an error the report lost' => [0, 0, [$error], [], 'The receipt has A in ' . self::A . ':2, which Psalm does not report'];
        yield 'one of two equal errors the report lost' => [0, 0, [$error, $error], [$info], 'The receipt has A'];
        yield 'an info that became an error' => [2, 2, [$info], [$error], 'Psalm reports A in ' . self::A . ':2, which its receipt does not have'];
        yield 'an error only the report has' => [2, 2, [], [$error], 'which its receipt does not have'];
        yield 'an info the report lost' => [0, 0, [$info], [], 'The receipt has A'];
        yield 'an error with another message' => [2, 2, [$error], [self::issue('A', message: 'other')], 'which its receipt does not have'];
        yield 'an error in another place' => [2, 2, [$error], [self::issue('A', from: 10)], 'which its receipt does not have'];
        yield 'an info only the report has' => [0, 0, [], [self::issue(Issue::MISMATCHED_COMMENT, isError: false)], 'which its receipt does not have'];
    }

    public function testAMissingReceiptProvesNothing(): void
    {
        $result = self::verify(self::plan(), Evidence::missing('Psalm crashed'));

        self::assertSame('Psalm crashed', $result->problems[0]->message);
        self::assertSame(Verdict::Unchecked, $result->verdict);
    }

    /** R1 */
    public function testAFileThatChangedMakesTheRunUnchecked(): void
    {
        $result = Verifier::verify(self::plan(), self::passed(), 'native', [self::A . ' changed']);

        self::assertSame(Verdict::Unchecked, $result->verdict);
        self::assertSame(self::A . ' changed during the run, so the result is not about these files.', $result->problems[0]->message);
    }

    /**
     * R2: what Psalm says about a file left out is dropped, unless it analysed the file.
     */
    #[DataProvider('provideASkippedFixtureThatLeavesATraceFailsTheRunCases')]
    public function testASkippedFixtureThatLeavesATraceFailsTheRun(Receipt $receipt, ?string $expected): void
    {
        $lines = [self::issue(Issue::UNCHECKED, self::B, 0), self::issue(Issue::MISMATCHED_COMMENT, self::B, message: 'Line 2 has no (other) error: A')];
        $evidence = Evidence::of($receipt, [...($receipt->issues === [] ? [] : [self::issue('X', self::B, isError: false)]), ...$lines], 255);
        $result = self::verify(self::plan(skipped: [self::B => ['reason' => 'no B', 'line' => 2]]), $evidence);

        self::assertSame($expected === null ? [] : [$expected], array_column($result->problems, 'kind'));
        self::assertSame($expected === null ? Verdict::Pass : Verdict::Fail, $result->verdict);
        self::assertSame([Verdict::Pass, Verdict::Skipped], array_column($result->files, 'verdict'));
    }

    /**
     * @return iterable<string, array{Receipt, ?string}>
     */
    public static function provideASkippedFixtureThatLeavesATraceFailsTheRunCases(): iterable
    {
        $call = ['line' => 2, 'expected' => '1', 'actual' => '1', 'mismatch' => null, 'suggested_type' => '1'];

        yield 'none' => [self::receipt(255, [], [self::A]), null];
        yield 'its analysis' => [self::receipt(255, [], [self::A, self::B]), 'left_out_yet_analysed'];
        yield 'a call' => [self::receipt(255, [], [self::A], [self::B => [9 => [$call]]]), 'left_out_yet_analysed'];
        yield 'an issue' => [self::receipt(255, [self::issue('X', self::B)], [self::A]), 'left_out_yet_analysed'];
    }

    /**
     * R2: a fixture that nobody selected counts as one that is skipped.
     */
    public function testAnUnselectedFixtureThatWasAnalysedFailsTheRun(): void
    {
        $result = self::verify(self::plan(scope: [self::A]), Evidence::of(self::receipt(0, [], [self::A, self::B]), [], 0));

        self::assertSame(['left_out_yet_analysed'], array_column($result->problems, 'kind'));
        self::assertSame(Verdict::Fail, $result->verdict);
    }

    /**
     * R8: the source of other project files, and stubs.
     */
    #[TestWith(['malformed_directive'])]
    #[TestWith(['stub_syntax'])]
    public function testAProblemInTheSourceOfAnotherFileCounts(string $kind): void
    {
        $result = Verifier::verify(self::plan(), self::passed(), 'native', outside: ['/s/Extra.php' => [['kind' => $kind, 'line' => 3, 'message' => 'why']]]);

        self::assertSame([$kind, 3, '/s/Extra.php'], [$result->problems[0]->kind, $result->problems[0]->line, $result->problems[0]->text('file')]);
        self::assertSame(Verdict::Fail, $result->verdict);
    }

    /**
     * R8: a skip excuses nothing that is wrong with the source.
     */
    public function testAProblemInTheSourceOfASkippedFixtureCounts(): void
    {
        $head = new FixtureHead(problems: [['kind' => 'malformed_directive', 'line' => 3, 'message' => 'why']]);
        $result = self::verify(self::plan(skipped: [self::B => ['reason' => 'no B', 'line' => 2]], heads: [self::B => $head]), Evidence::of(self::receipt(0, [], [self::A]), [], 0));

        self::assertSame(Verdict::Fail, $result->files[1]->verdict);
        self::assertSame(['skipped', 'malformed_directive'], array_column($result->files[1]->findings, 'kind'));
    }

    /**
     * R2: an unchecked test of a file that is not left out counts, whatever else the 255 is explained by.
     */
    public function testAnOmittedFileDoesNotHideAnUncheckedOne(): void
    {
        $evidence = Evidence::of(self::receipt(255, [], [self::A]), [self::issue(Issue::UNCHECKED, self::B, 0), self::issue(Issue::UNCHECKED, self::A, 40)], 255);
        $result = self::verify(self::plan(skipped: [self::B => ['reason' => 'no B', 'line' => 2]]), $evidence);

        self::assertSame([Verdict::Unchecked, Verdict::Skipped], array_column($result->files, 'verdict'));
    }

    /**
     * R3: Psalm looks for fixtures next to the config it reads; the tester does not rely on that.
     */
    public function testAFixtureTheReceiptDoesNotListIsUnchecked(): void
    {
        $result = self::verify(self::plan(), Evidence::of(self::receipt(0, [], [self::A]), [], 0));

        self::assertSame([Verdict::Pass, Verdict::Unchecked], array_column($result->files, 'verdict'));
    }

    #[TestWith(['', 'Psalm reported InvalidArgument as info on line 2, and a marker takes errors only'])]
    #[TestWith([' "mess"', 'Psalm reported InvalidArgument as info on line 2, and a marker takes errors only'])]
    #[TestWith([' "else"', 'Psalm reported no InvalidArgument "else" on line 2'])]
    public function testAMissingErrorThatIsAnInfo(string $text, string $expected): void
    {
        $info = self::issue('InvalidArgument', isError: false);
        $missing = new Issue(true, Issue::MISMATCHED_COMMENT, 'Line 2 has no (other) error: InvalidArgument' . $text, self::A, 2, 30, 40, 60);
        $result = self::verify(self::plan(), Evidence::of(self::receipt(2, [$info]), [$info, $missing], 2));

        self::assertSame($expected, $result->files[0]->findings[1]->message);
    }

    /**
     * An error on another line is a mistake of its own, and the missing one says where it is.
     */
    #[TestWith(['InvalidArgument', 'Psalm reported no InvalidArgument on line 2, but one on line 3 that no comment expects'])]
    #[TestWith(['InvalidArgument "else"', 'Psalm reported no InvalidArgument "else" on line 2'])]
    #[TestWith(['NullReference', 'Psalm reported no NullReference on line 2'])]
    #[TestWith(['ParseError', 'A ParseError cannot be expected: Psalm may have missed other code of the file'])]
    public function testAMissingErrorThatIsOnAnotherLine(string $item, string $expected): void
    {
        $error = new Issue(true, 'InvalidArgument', 'message', self::A, 3, 1, 70, 75);
        $missing = new Issue(true, Issue::MISMATCHED_COMMENT, 'Line 2 has no (other) error: ' . $item, self::A, 2, 30, 40, 60);
        $result = self::verify(self::plan(), Evidence::of(self::receipt(2, [$error]), [$error, $missing], 2));

        self::assertSame([$expected, 'unexpected InvalidArgument: message'], array_column($result->files[0]->mistakes(), 'message'));
    }

    /**
     * Both types read the same, since the expected one is a name in the namespace of the fixture.
     */
    public function testAWrongTypeWithTheNameOfTheRightOne(): void
    {
        $calls = [self::A => [9 => [['line' => 2, 'expected' => 'A\X', 'actual' => 'A\X', 'mismatch' => 'Expected A\X, actual A\X', 'suggested_type' => 'X']]]];
        $mismatch = self::issue(Issue::MISMATCHED_TYPE, message: 'Expected A\X, actual A\X');
        $result = self::verify(self::plan(), Evidence::of(self::receipt(2, calls: $calls), [$mismatch], 2));

        self::assertSame('expected A\X, Psalm inferred A\X. A name without a leading `\` is relative to the namespace here: write X', $result->files[0]->findings[0]->message);
    }

    /**
     * R7: the receipt tells what was checked, and the source only counts where a scoped run left it out.
     *
     * @param list<Issue> $raw
     * @param list<Issue> $final
     */
    #[DataProvider('provideThePositiveControlCases')]
    public function testThePositiveControl(array $raw, array $final, int $exitCode, ?string $control, bool $expected, array $calls = []): void
    {
        $receipt = new Receipt('7.54.0', $exitCode, [], [self::A, self::B], $calls, $raw, null);
        $result = self::verify(self::plan(scope: $control === null ? null : [self::A], control: $control), Evidence::of($receipt, $final, $exitCode));

        self::assertSame($expected, !\in_array('no_control', array_column($result->problems, 'kind'), true));
    }

    /**
     * @return iterable<string, array{0: list<Issue>, 1: list<Issue>, 2: int, 3: ?string, 4: bool, 5?: array<string, array>}>
     */
    public static function provideThePositiveControlCases(): iterable
    {
        yield 'nothing' => [[], [], 0, null, false];
        yield 'an error a marker took' => [[self::issue('X')], [self::issue('X', isError: false)], 0, null, true];
        yield 'an info' => [[self::issue('X', isError: false)], [self::issue('X', isError: false)], 0, null, false];
        yield 'a call in another file' => [[], [], 0, null, false, ['/s/Extra.php' => [9 => [['line' => 2, 'expected' => '1', 'actual' => '1', 'mismatch' => null, 'suggested_type' => '1']]]]];
        yield 'an error a marker took in another file' => [[self::issue('X', '/s/Extra.php')], [self::issue('X', '/s/Extra.php', isError: false)], 0, null, false];
        yield 'a marker without an error' => [[], [self::issue(Issue::MISMATCHED_COMMENT, message: 'Line 2 has no (other) error: X')], 2, null, true];
        yield 'a fixture left out' => [[], [], 0, self::B, true];
    }

    /**
     * R4 and R5, whatever part of the suite runs.
     *
     * @param ?list<string> $scope
     */
    #[TestWith([null])]
    #[TestWith([[self::A]])]
    public function testWhatIsNotAboutAFixtureCounts(?array $scope): void
    {
        $plan = self::plan(scope: $scope);
        $analyzed = $plan->fixtures;

        self::assertSame(Verdict::Unchecked, self::verify($plan, Evidence::of(self::receipt(255, analyzed: $analyzed), [self::issue(Issue::UNCHECKED, '/s/Extra.php')], 255))->verdict);
        self::assertSame(Verdict::Fail, self::verify($plan, Evidence::of(self::receipt(2, analyzed: $analyzed, policy: 'Type coverage 1%'), [], 2))->verdict);
    }

    /**
     * R4: Psalm says so of a file that a selected fixture uses.
     *
     * @param array<string, array{reason: string, line: int}> $skipped
     */
    #[TestWith([[]])]
    #[TestWith([[self::B => ['reason' => 'no B', 'line' => 2]]])]
    public function testAnUncheckedTestInAFixtureLeftOutOfAScopedRunCounts(array $skipped): void
    {
        $plan = self::plan(skipped: $skipped, scope: $skipped === [] ? [self::A] : [self::A, self::B], fixtures: [self::A, self::B, '/s/fixtures/C.php']);
        $result = self::verify($plan, Evidence::of(self::receipt(255, analyzed: $plan->fixtures), [self::issue(Issue::UNCHECKED, self::B, 0)], 255));

        self::assertSame(['unchecked_outside'], array_column($result->problems, 'kind'));
    }

    /** R6 */
    #[DataProvider('provideThePluginUnderTestHasToComeFromTheProjectCases')]
    public function testThePluginUnderTestHasToComeFromTheProject(PluginUnderTest $plugin, string $file, ?string $why): void
    {
        $result = Verifier::verify(self::plan(), Evidence::of(self::receipt(0, pluginFile: $file), [], 0), 'native', plugin: $plugin);

        self::assertSame($why === null ? Verdict::Pass : Verdict::Unchecked, $result->verdict);
        self::assertStringContainsString((string) $why, $result->problems[0]->message ?? '');
    }

    /**
     * @return iterable<string, array{PluginUnderTest, string, ?string}>
     */
    public static function provideThePluginUnderTestHasToComeFromTheProjectCases(): iterable
    {
        $plugin = static fn(string $class, ?string $file): PluginUnderTest => new PluginUnderTest($class, $file, '/p', ['/p/vendor', '/other/vendor']);
        $own = '/p/src/Plugin.php';

        yield 'the working copy, in another case' => [$plugin('acme\plugin', $own), $own, null];
        yield 'a file composer.json does not map' => [$plugin('Acme\Plugin', null), '/p/lib/any.php', null];
        yield 'not loaded' => [$plugin('Acme\Other', $own), $own, 'was not loaded'];
        yield 'a package' => [$plugin('Acme\Plugin', null), '/p/vendor/acme/Plugin.php', 'was loaded from /p/vendor/acme/Plugin.php, which is not the code of this project'];
        yield 'composer.json maps into a package' => [$plugin('Acme\Plugin', '/p/vendor/acme/Plugin.php'), '/p/vendor/acme/Plugin.php', 'not the code of this project'];
        yield 'another copy in the project' => [$plugin('Acme\Plugin', $own), '/p/copy/Plugin.php', 'was loaded from /p/copy/Plugin.php'];
        yield 'elsewhere' => [$plugin('Acme\Plugin', null), '/elsewhere/Plugin.php', 'was loaded from /elsewhere/Plugin.php'];
        yield 'without a name' => [$plugin('', null), $own, 'no extra.psalm.pluginClass'];
    }

    private static function verify(RunPlan $plan, Evidence $evidence): SuiteResult
    {
        return Verifier::verify($plan, $evidence, 'native');
    }

    private static function passed(): Evidence
    {
        return Evidence::of(self::receipt(0), [], 0);
    }

    /**
     * @param array<string, array{reason: string, line: int}> $skipped
     * @param ?list<string> $scope
     * @param array<string, FixtureHead> $heads
     * @param list<string> $fixtures
     */
    private static function plan(array $skipped = [], ?array $scope = null, array $heads = [], ?string $control = null, array $fixtures = [self::A, self::B]): RunPlan
    {
        $suite = new Suite('/s', new SuiteConfig('/s/psalm.xml', ''), $fixtures, []);
        $selection = $scope === null ? Selection::whole($suite) : Selection::scoped($suite, $scope);

        return new RunPlan(
            $selection,
            new Snapshot([], ''),
            $heads,
            array_values(array_diff($selection->fixtures, array_keys($skipped))),
            $skipped,
            array_fill_keys(array_diff($suite->fixtures, $selection->fixtures), true),
            $control,
        );
    }

    /**
     * @param list<Issue> $issues
     * @param list<string> $analyzed
     * @param array<string, array<int, non-empty-list<array{line: int, expected: ?string, actual: ?string, mismatch: ?string, suggested_type: ?string}>>> $calls
     */
    private static function receipt(int $exitCode, array $issues = [], array $analyzed = [self::A, self::B], array $calls = [], ?string $policy = null, string $pluginFile = '/p/src/Plugin.php'): Receipt
    {
        // an expectation that is met
        $calls += [self::A => [900 => [['line' => 30, 'expected' => '1', 'actual' => '1', 'mismatch' => null, 'suggested_type' => '1']]]];

        return new Receipt('7.54.0', $exitCode, ['Acme\Plugin' => $pluginFile], $analyzed, $calls, $issues, $policy);
    }

    private static function issue(string $type, string $file = self::A, int $from = 9, bool $isError = true, string $message = 'message'): Issue
    {
        return new Issue($isError, $type, $message, $file, 2, 1, $from, $from + 5);
    }
}
