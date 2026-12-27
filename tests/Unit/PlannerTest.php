<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\Planner;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Requirement\FixedProbe;
use Psalm\Tester\Requirement\RequirementProbe;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteConfig;

final class PlannerTest extends TestCase
{
    private const NEEDS_X = "<?php\n// psalm-tester: requires acme/x\n";
    private const NEEDS_Y = "<?php\n// psalm-tester: requires acme/y\n";
    private const EXPECTS = 'f(); // error: A';

    /**
     * @param array<string, string> $fixtures by name
     * @param array<string, ?string> $answers
     * @param ?list<string> $scope
     * @param list<string> $analysed
     * @param array<string, string> $skipped name => reason
     */
    #[DataProvider('providePlanCases')]
    public function testPlan(array $fixtures, array $answers, ?array $scope, array $analysed, array $skipped, ?string $control, ?string $obstacle): void
    {
        $plan = self::plan($fixtures, $answers, $scope);

        self::assertSame($analysed, array_map('basename', $plan->fixtures));
        self::assertSame($skipped, array_combine(array_map('basename', array_keys($plan->skipped)), array_column($plan->skipped, 'reason')));
        self::assertSame($control, $plan->control === null ? null : basename($plan->control));
        $obstacle === null ? self::assertNull($plan->obstacle) : self::assertStringContainsString($obstacle, (string) $plan->obstacle);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, ?string>, ?list<string>, list<string>, array<string, string>, ?string, ?string}>
     */
    public static function providePlanCases(): iterable
    {
        $x = ['package acme/x ' => 'no x'];
        $both = $x + ['package acme/y ' => null];

        yield 'nothing to ask' => [['A' => "<?php\n" . self::EXPECTS], [], null, ['A'], [], null, null];
        yield 'a skip, and one that holds' => [['A' => self::NEEDS_X, 'B' => self::NEEDS_Y . self::EXPECTS], $both, null, ['B'], ['A' => 'no x'], null, null];
        yield 'a skipped control is none' => [['A' => self::NEEDS_X . self::EXPECTS, 'B' => '<?php'], $x, null, ['B'], ['A' => 'no x'], null, null];
        yield 'all skipped' => [['A' => self::NEEDS_X . self::EXPECTS], $x, null, [], ['A' => 'no x'], null, 'Every fixture of the suite is skipped'];
        yield 'no answer' => [['A' => self::NEEDS_X, 'B' => "<?php\n" . self::EXPECTS], [], null, ['A', 'B'], [], null, 'There is no answer'];
        yield 'a scope, the control left out' => [['A' => '<?php', 'B' => self::NEEDS_Y . self::EXPECTS], $both, ['A'], ['A'], [], 'B', null];
        yield 'a scope, a skipped control left out' => [['A' => '<?php', 'B' => self::NEEDS_X . self::EXPECTS], $x, ['A'], ['A'], [], null, null];
        yield 'a scope, only an import left out' => [['A' => '<?php', 'B' => "<?php\nuse function Psalm\\Testing\\assertType;\n"], [], ['A'], ['A'], [], null, null];
        yield 'a scope that is skipped' => [['A' => self::NEEDS_X, 'B' => "<?php\n" . self::EXPECTS], $x, ['A'], [], ['A' => 'no x'], 'B', 'Every selected fixture is skipped'];
        yield 'a scope that needs no answer' => [['A' => "<?php\n" . self::EXPECTS, 'B' => self::NEEDS_X], [], ['A'], ['A'], [], null, null];
    }

    /**
     * Such as an autoloader that throws when it is asked for a class of the fixture left out.
     */
    public function testAQuestionOfAFixtureLeftOutDoesNotBlockTheSelected(): void
    {
        $probe = new class implements RequirementProbe {
            #[\Override]
            public function answer(array $requirements): array
            {
                return isset($requirements['class Broken '])
                    ? throw new \RuntimeException('no answer')
                    : array_map(static fn(): ?string => null, $requirements);
            }
        };
        $broken = "<?php\n// psalm-tester: requires class Broken\n" . self::EXPECTS;

        $plan = self::plan(['A' => self::NEEDS_Y, 'B' => $broken], $probe, ['A']);
        self::assertSame([['/s/fixtures/A'], null], [$plan->fixtures, $plan->obstacle]);
        // it may be skipped here, so it is no control
        self::assertNull($plan->control);

        self::assertSame('no answer', self::plan(['A' => self::NEEDS_Y, 'B' => $broken], $probe, null)->obstacle);
    }

    public function testAScopeLeavesTheOthersOut(): void
    {
        $plan = self::plan(['A' => '<?php', 'B' => '<?php'], [], ['A']);

        self::assertTrue($plan->isScoped());
        self::assertSame(['/s/fixtures/B' => true], $plan->unselected);
        self::assertSame(['/s/fixtures/A'], $plan->paths());
    }

    /**
     * Psalm would analyse a skipped fixture of a directory it is given.
     */
    public function testAScopeWithASkippedFixtureNamesTheOthers(): void
    {
        $fixtures = ['Sub/A' => '<?php', 'Sub/B' => self::NEEDS_X, 'C' => '<?php'];

        self::assertSame(['/s/fixtures/Sub/A'], self::plan($fixtures, ['package acme/x ' => 'no x'], ['Sub'])->paths());
        self::assertSame(['/s/fixtures/Sub'], self::plan($fixtures, ['package acme/x ' => null], ['Sub'])->paths());
        self::assertSame([], self::plan($fixtures, ['package acme/x ' => 'no x'], null)->paths());
    }

    public function testASelectionOfEveryFixtureIsTheWholeSuite(): void
    {
        self::assertFalse(self::plan(['A' => '<?php', 'B' => '<?php'], [], ['A', 'B'])->isScoped());
    }

    /**
     * @param positive-int $slots
     * @param non-empty-list<int<0, max>> $sizes
     * @param list<int> $expected
     * @param ?positive-int $threads
     */
    #[DataProvider('provideThreadsCases')]
    public function testThreads(int $slots, array $sizes, array $expected, ?int $threads = null, bool $canFork = true): void
    {
        self::assertSame($expected, (new Planner($slots, $canFork, $threads))->threads($sizes));
    }

    /**
     * @return iterable<string, array{0: positive-int, 1: non-empty-list<int<0, max>>, 2: list<int>, 3?: ?positive-int, 4?: bool}>
     */
    public static function provideThreadsCases(): iterable
    {
        yield 'more than the slots' => [2, [500, 1], [2, 2], 8];
        yield 'no spare slot' => [2, [500, 500, 10], [1, 1, 1]];
        yield 'small suites take one' => [16, [40, 95, 0], [1, 1, 1]];
        yield 'the large suite takes what is spare' => [6, [344, 46, 9], [4, 1, 1]];
        yield 'two large suites share' => [16, [562, 499, 26, 7, 5], [7, 6, 1, 1, 1]];
        yield 'at most eight' => [64, [5_000], [8]];
        yield 'as asked' => [6, [500, 10], [4, 4], 4];
        yield 'Psalm cannot fork' => [16, [500, 10], [1, 1], 4, false];
    }

    /**
     * @param array<string, string> $fixtures
     * @param array<string, ?string>|RequirementProbe $answers
     * @param ?list<string> $scope
     */
    private static function plan(array $fixtures, array|RequirementProbe $answers, ?array $scope): RunPlan
    {
        $path = static fn(string $name): string => '/s/fixtures/' . $name;
        $suite = new Suite('/s', new SuiteConfig('/s/psalm.xml', ''), array_map($path, array_keys($fixtures)), []);
        $selection = $scope === null ? Selection::whole($suite) : Selection::scoped($suite, array_map($path, $scope));

        return (new Planner(1, true))->plan(
            [$selection],
            [new Snapshot(array_combine($suite->fixtures, $fixtures), '')],
            \is_array($answers) ? new FixedProbe($answers) : $answers,
        )[0];
    }
}
