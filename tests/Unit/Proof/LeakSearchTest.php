<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit\Proof;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Proof\Isolation;
use Psalm\Tester\Proof\IsolationProof;
use Psalm\Tester\Proof\Leak;
use Psalm\Tester\Proof\SuiteProof;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Tests\ScriptedProducer;
use Psalm\Tester\Verdict\Verdict;

/**
 * What the isolation concludes from its runs, with a Psalm whose verdicts depend on the fixtures of the run.
 */
final class LeakSearchTest extends TestCase
{
    use RunsSuites;
    private const EXPECTS = "<?php\nf(); // error: A\n";

    /**
     * @param list<string> $influences each of them is enough
     */
    #[TestWith([true, false, ['F31.php'], Isolation::Groups])]
    #[TestWith([false, true, ['F31.php'], Isolation::Groups])]
    #[TestWith([true, false, ['F03.php', 'F31.php'], Isolation::Groups])]
    #[TestWith([true, false, ['F31.php'], Isolation::Alone])]
    public function testALeakAndItsCause(bool $together, bool $alone, array $influences, Isolation $isolation): void
    {
        $suite = $this->prove(self::fixtures(40), static fn(string $file, bool $hasPlugin, array $company): bool => match (true) {
            !$hasPlugin => false,
            $file === 'F17.php' => array_intersect($influences, $company) !== [] ? $together : $alone,
            default => true,
        }, $isolation);

        self::assertSame([['F17.php', $together ? Verdict::Pass : Verdict::Fail, $alone ? Verdict::Pass : Verdict::Fail, true, [$influences[0]]]], self::leaks($suite));
        self::assertSame(2, $suite->verdict->exitCode());
        $isolation === Isolation::Alone ? self::assertGreaterThan(40, $suite->isolation?->runs) : self::assertLessThan(24, $suite->isolation?->runs);
    }

    public function testNoLeaks(): void
    {
        $suite = $this->prove(self::fixtures(40), static fn(string $file, bool $hasPlugin): bool => $hasPlugin);

        self::assertEquals(new IsolationProof([], null, [], 12), $suite->isolation);
        self::assertSame(0, $suite->verdict->exitCode());
    }

    public function testALeakThatTakesTwoOthers(): void
    {
        $suite = $this->prove(
            array_fill_keys(['A.php', 'B.php', 'C.php', 'D.php', 'E.php'], self::EXPECTS),
            static fn(string $file, bool $hasPlugin, array $company): bool => $hasPlugin && ($file !== 'A.php' || array_diff(['B.php', 'E.php'], $company) === []),
        );

        self::assertSame([['A.php', Verdict::Pass, Verdict::Fail, true, ['B.php', 'C.php', 'D.php', 'E.php']]], self::leaks($suite));
    }

    /**
     * B gives A another verdict than it has alone too, but not the one that it has beside all.
     */
    public function testTheCauseGivesTheVerdict(): void
    {
        $suite = $this->prove(array_fill_keys(['A.php', 'B.php', 'C.php'], self::EXPECTS), static fn(string $file, bool $hasPlugin, array $company): bool|string => match (true) {
            !$hasPlugin || $file !== 'A.php' || \in_array('C.php', $company, true) => $hasPlugin,
            default => \in_array('B.php', $company, true) ? 'omitted' : false,
        });

        self::assertSame([['A.php', Verdict::Pass, Verdict::Fail, true, ['C.php']]], self::leaks($suite));
    }

    /**
     * A plugin can crash on a fixture that lacks another one. The others of its group are asked again.
     */
    public function testAGroupThatPsalmDoesNotFinish(): void
    {
        $suite = $this->prove(self::fixtures(20), static fn(string $file, bool $hasPlugin, array $company): bool|string => match (true) {
            !$hasPlugin => false,
            $file === 'F05.php' && !\in_array('F16.php', $company, true) => 'Psalm crashed',
            $file === 'F06.php' => \in_array('F07.php', $company, true),
            default => true,
        });

        self::assertSame([['F05.php', Verdict::Unchecked], ['F06.php', Verdict::Fail]], array_map(static fn(array $leak): array => [$leak[0], $leak[2]], self::leaks($suite)));
        self::assertSame(['F16.php'], self::leaks($suite)[0][4]);
        self::assertNull($suite->isolation?->problem);
    }

    public function testFilesOfOneTestStayTogether(): void
    {
        $suite = $this->prove(
            ['X/a.php' => "<?php\nnew \\T\\Helper(); // error: A\n", 'X/tests/Helper.php' => "<?php\nnamespace T;\nclass Helper {} // error: A\n", 'B.php' => self::EXPECTS],
            static fn(string $file, bool $hasPlugin, array $company): bool => $hasPlugin && ($file !== 'a.php' || \in_array('Helper.php', $company, true)),
        );

        self::assertSame([], self::leaks($suite));
        self::assertCount(1, $suite->isolation->units ?? []);
    }

    public function testWithoutAReferenceNothingIsKnown(): void
    {
        $suite = $this->prove(self::fixtures(3), static fn(): string => 'Psalm crashed');

        self::assertStringContainsString("the run of all fixtures in one process left no result:\nPsalm crashed", (string) $suite->isolation?->problem);
        self::assertSame(Verdict::Unchecked, $suite->verdict);
    }

    public function testAFileThatChangesMeanwhileIsNoLeak(): void
    {
        $suite = $this->prove(self::fixtures(3), function (string $file, bool $hasPlugin, array $company): bool {
            if (\count($company) === 1) {
                file_put_contents($this->directories[0] . '/tests/psalm/example/support/New.php', "<?php\n");
            }

            return $hasPlugin;
        });

        self::assertStringContainsString('changed', (string) $suite->isolation?->problem);
        self::assertSame([], self::leaks($suite));
    }

    /**
     * An older fixture that depends on a new one is a leak of the new one.
     */
    public function testWhatIsNewMustNotInfluenceOthers(): void
    {
        $root = $this->projectWith(['Old.php' => self::EXPECTS, 'Victim.php' => self::EXPECTS, 'Leaks.php' => self::EXPECTS]);
        self::git($root, 'init', '-q');
        self::git($root, 'add', '--', 'tests');
        self::git($root, 'commit', '-q', '-m', 'old');
        self::write($root . '/tests/psalm/example/fixtures', ['New.php' => self::EXPECTS]);

        $suite = $this->proveIn($root, static fn(string $file, bool $hasPlugin, array $company): bool => $hasPlugin && match ($file) {
            'Victim.php' => \in_array('New.php', $company, true),
            // an old one that depends on an old one does not count
            'Leaks.php' => \in_array('Old.php', $company, true),
            default => true,
        }, since: 'HEAD');

        self::assertSame([['Victim.php', ['New.php']]], array_map(static fn(array $leak): array => [$leak[0], $leak[4]], self::leaks($suite)));
    }

    /**
     * @return array<string, string>
     */
    private static function fixtures(int $count): array
    {
        return array_fill_keys(array_map(static fn(int $i): string => \sprintf('F%02d.php', $i), range(0, $count - 1)), self::EXPECTS);
    }

    /**
     * @param array<string, string> $fixtures
     * @param \Closure(string, bool, list<string>): (bool|string) $passes as ScriptedProducer takes it
     */
    private function prove(array $fixtures, \Closure $passes, Isolation $isolation = Isolation::Groups): SuiteProof
    {
        return $this->proveIn($this->projectWith($fixtures), $passes, $isolation);
    }

    /**
     * @param \Closure(string, bool, list<string>): (bool|string) $passes
     */
    private function proveIn(string $root, \Closure $passes, Isolation $isolation = Isolation::Groups, ?string $since = null): SuiteProof
    {
        $tester = new Tester($root, null, new ScriptedProducer($root, $passes));

        return $tester->prove(new RunRequest($tester->select(), slots: 4), $since, $isolation)->suites[0];
    }

    /**
     * @return list<array{string, Verdict, Verdict, bool, list<string>}>
     */
    private static function leaks(SuiteProof $suite): array
    {
        return array_map(
            static fn(Leak $leak): array => [basename($leak->file), $leak->together->verdict, $leak->apart->verdict, $leak->isAlone, array_map('basename', $leak->causes)],
            $suite->isolation->leaks ?? [],
        );
    }
}
