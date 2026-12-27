<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit\Proof;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Proof\Effect;
use Psalm\Tester\Proof\ProofResult;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Tests\ScriptedProducer;
use Psalm\Tester\Verdict\Verdict;

/**
 * What `prove` concludes from the two runs, with a Psalm that does what the test says.
 */
final class ProverTest extends TestCase
{
    use RunsSuites;
    private const EXPECTS = "<?php\nf(); // error: A\n";
    private const GUARD = "<?php\n// psalm-tester: guard\n";

    #[DataProvider('provideTheEffectOfAFixtureCases')]
    public function testTheEffectOfAFixture(string $source, bool $with, bool $without, Effect $effect, int $exitCode): void
    {
        $result = $this->prove(
            ['A.php' => $source, 'Notices.php' => self::EXPECTS],
            static fn(string $file, bool $hasPlugin): bool => $file === 'A.php' ? ($hasPlugin ? $with : $without) : $hasPlugin,
        );

        self::assertSame(['A.php' => $effect, 'Notices.php' => Effect::Noticed], self::effects($result));
        self::assertSame($exitCode, $result->verdict()->exitCode());
        self::assertFalse($result->suites[0]->isGreenWithout());
        self::assertSame(['Acme\Plugin'], $result->suites[0]->removed);
    }

    /**
     * @return iterable<string, array{string, bool, bool, Effect, int}>
     */
    public static function provideTheEffectOfAFixtureCases(): iterable
    {
        yield 'it notices' => [self::EXPECTS, true, false, Effect::Noticed, 0];
        yield 'it expects nothing' => ["<?php\n", true, true, Effect::NoExpectation, 2];
        yield 'its expectations hold anyway' => [self::EXPECTS, true, true, Effect::HoldsAnyway, 2];
        yield 'a guard' => [self::GUARD, true, true, Effect::Guard, 0];
        yield 'a guard with expectations' => [self::GUARD . 'f(); // error: A', true, true, Effect::Guard, 0];
        yield 'a guard that starts to notice' => [self::GUARD, true, false, Effect::Noticed, 0];
        yield 'it does not pass' => [self::EXPECTS, false, true, Effect::Unknown, 2];
    }

    public function testASuiteThatIsGreenWithoutThePlugin(): void
    {
        self::assertTrue($this->prove(['A.php' => self::EXPECTS], static fn(): bool => true)->suites[0]->isGreenWithout());
    }

    /**
     * @param \Closure(string, bool): (bool|string) $passes
     */
    #[DataProvider('provideRunsThatCannotBeComparedCases')]
    public function testRunsThatCannotBeCompared(\Closure $passes, string $problem, string $plugin = 'Acme\Plugin'): void
    {
        $result = $this->prove(['A.php' => self::EXPECTS], $passes, $plugin);

        self::assertStringContainsString($problem, (string) $result->suites[0]->problem);
        self::assertSame(['A.php' => Effect::Unknown], self::effects($result));
        self::assertSame(Verdict::Unchecked, $result->verdict());
    }

    /**
     * @return iterable<string, array{0: \Closure(string, bool): (bool|string), 1: string, 2?: string}>
     */
    public static function provideRunsThatCannotBeComparedCases(): iterable
    {
        yield 'nothing to leave out' => [static fn(): bool => true, 'psalm.xml names no plugin and no stubs of this project', 'Vendor\Plugin'];
        yield 'a crash without the plugin' => [
            static fn(string $file, bool $hasPlugin): bool|string => $hasPlugin ?: 'Psalm ended with exit code 255 and left no receipt.',
            "The suite needs the plugin to run at all: Psalm crashes without it, so nothing is known about any fixture.\nPsalm ended with exit code 255",
        ];
        yield 'a config that Psalm refuses is no crash' => [
            static fn(string $file, bool $hasPlugin): bool|string => $hasPlugin ?: 'Psalm ended with exit code 1 and left no receipt.',
            "gave no result.\nPsalm ended with exit code 1",
        ];
        yield 'nor is a lack of memory' => [
            static fn(string $file, bool $hasPlugin): bool|string => $hasPlugin ?: "Psalm ended with exit code 255 and left no receipt.\nAllowed memory size of 9 bytes exhausted",
            "gave no result.\nPsalm ended with exit code 255",
        ];
        yield 'a receipt that the exit code contradicts' => [static fn(string $file, bool $hasPlugin): bool|string => $hasPlugin ?: 'contradicts', "gave no result.\nPsalm ended with exit code 1, its receipt says 0"];
        yield 'the plugin is loaded in both runs' => [static fn(): string => 'loads', 'Acme\Plugin was loaded in the run without it too'];
    }

    /**
     * What Psalm did not look at says nothing about the plugin.
     */
    #[TestWith(['omitted'])]
    #[TestWith(['unreached'])]
    public function testAFixtureThatIsNotAnalysedWithoutThePlugin(string $what): void
    {
        $result = $this->prove(['A.php' => self::EXPECTS, 'B.php' => self::EXPECTS], static fn(string $file, bool $hasPlugin): bool|string => $hasPlugin ?: ($file === 'A.php' ? $what : false));

        self::assertSame(['A.php' => Effect::Unknown, 'B.php' => Effect::Noticed], self::effects($result));
        self::assertSame(Verdict::Unchecked, $result->verdict());
    }

    /**
     * With more threads, what a helper keeps in memory would reach other fixtures.
     */
    public function testBothRunsHaveOneThread(): void
    {
        $threads = [];
        $root = $this->projectWith(array_fill_keys(array_map(static fn(int $i): string => $i . '.php', range(100, 199)), self::EXPECTS));
        $tester = new Tester($root, null, new ScriptedProducer($root, static function (string $file, bool $hasPlugin, array $company, int $count) use (&$threads): bool {
            $threads[$hasPlugin ? 'with' : 'without'] = $count;

            return $hasPlugin;
        }));
        $tester->prove(new RunRequest($tester->select(), slots: 4));

        self::assertSame(['with' => 1, 'without' => 1], $threads);
    }

    /**
     * An older fixture that fails is no news, but an error of the whole suite is.
     */
    public function testAnOlderFailure(): void
    {
        $root = $this->projectWith(['Old.php' => self::EXPECTS]);
        self::git($root, 'init', '-q');
        self::git($root, 'add', '--', 'tests');
        self::git($root, 'commit', '-q', '-m', 'old');
        self::write($root . '/tests/psalm/example/fixtures', ['New.php' => self::EXPECTS]);

        self::assertSame(Verdict::Pass, $this->proveIn($root, static fn(string $file, bool $hasPlugin): bool => $hasPlugin && $file !== 'Old.php', 'HEAD')->verdict());
        self::assertSame(Verdict::Fail, $this->proveIn($root, static fn(string $file, bool $hasPlugin): bool => $hasPlugin && $file !== 'New.php', 'HEAD')->verdict());
        self::write($root . '/tests/psalm/example/support', ['functions.php' => self::GUARD]);
        self::assertSame(Verdict::Fail, $this->proveIn($root, static fn(string $file, bool $hasPlugin): bool => $hasPlugin, 'HEAD')->verdict());
    }

    public function testOnlyWhatIsNewCounts(): void
    {
        $root = $this->projectWith(['Old.php' => "<?php\n", 'Changed.php' => "<?php\n", 'Notices.php' => self::EXPECTS]);
        self::git($root, 'init', '-q');
        self::git($root, 'add', '--', 'tests', 'src');
        self::git($root, 'commit', '-q', '-m', 'old');
        self::git($root, 'branch', 'base');
        self::git($root, 'mv', 'src/Hooks.php', 'tests/psalm/example/fixtures/Moved.php');
        self::write($root . '/tests/psalm/example/fixtures', ['Committed.php' => "<?php\n", 'Changed.php' => "<?php // changed\n"]);
        self::git($root, 'add', '--', 'tests');
        self::git($root, 'commit', '-q', '-m', 'new');
        self::write($root . '/tests/psalm/example/fixtures', ['Untracked.php' => "<?php\n"]);
        $passes = static fn(string $file, bool $hasPlugin): bool => $file !== 'Notices.php' || $hasPlugin;

        $counted = [];

        foreach ($this->proveIn($root, $passes, 'base')->suites[0]->fixtures as $fixture) {
            $counted[basename($fixture->result->file)] = $fixture->counts;
        }

        self::assertSame(['Changed.php' => true, 'Committed.php' => true, 'Moved.php' => true, 'Notices.php' => false, 'Old.php' => false, 'Untracked.php' => true], $counted);

        self::git($root, 'add', '--', 'tests');
        self::git($root, 'commit', '-q', '-m', 'all');
        $nothing = $this->proveIn($root, $passes, 'HEAD');
        self::assertSame([[], Verdict::Pass], [$nothing->suites, $nothing->verdict()]);

        $this->expectExceptionMessage('git knows no commit or branch --all. In CI, fetch it first');
        $this->proveIn($root, $passes, '--all');
    }

    public function testBranchesWithoutACommonCommit(): void
    {
        $root = $this->projectWith(['A.php' => self::EXPECTS]);
        self::git($root, 'init', '-q');
        self::git($root, 'commit', '-q', '--allow-empty', '-m', 'one');
        self::git($root, 'branch', 'base');
        self::git($root, 'checkout', '-q', '--orphan', 'other');
        self::git($root, 'commit', '-q', '--allow-empty', '-m', 'two');

        $this->expectExceptionMessage('git finds no common commit of base and HEAD');
        $this->proveIn($root, static fn(): bool => true, 'base');
    }

    public function testAProjectWithoutGit(): void
    {
        $this->expectExceptionMessage('is not in a git repository');
        $this->proveIn($this->projectWith(['A.php' => self::EXPECTS]), static fn(): bool => true, 'main');
    }

    public function testAGuardInSupport(): void
    {
        $root = $this->projectWith(['A.php' => self::EXPECTS]);
        self::write($root . '/tests/psalm/example/support', ['functions.php' => self::GUARD]);
        $tester = new Tester($root, null, new ScriptedProducer($root, static fn(): bool => true));

        self::assertSame(['fail support/functions.php: guard_in_support@2'], self::describe($tester->run(new RunRequest($tester->select()))));
    }

    /**
     * @param array<string, string> $fixtures
     * @param \Closure(string, bool): (bool|string) $passes as ScriptedProducer takes it
     */
    private function prove(array $fixtures, \Closure $passes, string $plugin = 'Acme\Plugin'): ProofResult
    {
        return $this->proveIn($this->projectWith($fixtures, $plugin), $passes, plugin: $plugin);
    }

    /**
     * @param \Closure(string, bool): (bool|string) $passes
     */
    private function proveIn(string $root, \Closure $passes, ?string $since = null, string $plugin = 'Acme\Plugin'): ProofResult
    {
        $tester = new Tester($root, null, new ScriptedProducer($root, $passes, $plugin));

        // a plugin of a package is not the one under test
        if ($plugin !== 'Acme\Plugin') {
            self::write($root, ['composer.json' => '{}']);
        }

        return $tester->prove(new RunRequest($tester->select()), $since);
    }

    /**
     * @return array<string, Effect>
     */
    private static function effects(ProofResult $result): array
    {
        $effects = [];

        foreach ($result->suites[0]->fixtures as $fixture) {
            $effects[basename($fixture->result->file)] = $fixture->effect;
        }

        return $effects;
    }
}
