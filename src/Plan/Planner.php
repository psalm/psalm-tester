<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Requirement\Requirement;
use Psalm\Tester\Requirement\RequirementProbe;
use Psalm\Tester\Suite\AssertTypeCalls;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;

/**
 * Decides which fixtures each run analyses and with how many threads.
 *
 * @psalm-import-type Skip from RunPlan
 */
final readonly class Planner
{
    /** Below this many fixtures per thread, starting a worker costs more than it saves */
    private const FIXTURES_PER_THREAD = 48;
    private const MAX_THREADS = 8;

    /**
     * @param positive-int $slots how many Psalm processes and worker threads run at once
     * @param ?positive-int $threads per suite, at most $slots; null to share the slots
     */
    public function __construct(
        private int $slots,
        private bool $canFork,
        private ?int $threads = null,
    ) {}

    /**
     * @param non-empty-list<Selection> $selections
     * @param non-empty-list<Snapshot> $snapshots of the suite of each selection
     * @return non-empty-list<RunPlan> in the order of $selections
     */
    public function plan(array $selections, array $snapshots, RequirementProbe $probe): array
    {
        $heads = array_map(static fn(Snapshot $snapshot): array => array_map(FixtureHead::parse(...), $snapshot->contents), $snapshots);
        [$answers, $problem] = self::answer($selections, $heads, $probe);
        $plans = [];

        foreach ($selections as $i => $selection) {
            $plans[] = self::planOne($selection, $snapshots[$i], $heads[$i], $answers, $problem);
        }

        $threads = $this->threads(array_map(static fn(RunPlan $plan): int => $plan->obstacle === null ? \count($plan->fixtures) : 0, $plans));

        return array_map(
            static fn(RunPlan $plan, int $count): RunPlan => new RunPlan($plan->selection, $plan->snapshot, $plan->heads, $plan->fixtures, $plan->skipped, $plan->unselected, $plan->control, $plan->obstacle, $count),
            $plans,
            $threads,
        );
    }

    /**
     * Each suite gets a slot first; what is left goes to the suites with the most fixtures per thread.
     *
     * @param non-empty-list<int<0, max>> $sizes
     * @return non-empty-list<positive-int>
     */
    public function threads(array $sizes): array
    {
        $threads = array_fill(0, \count($sizes), 1);

        if (!$this->canFork) {
            return $threads;
        }

        if ($this->threads !== null) {
            return array_fill(0, \count($sizes), min($this->threads, $this->slots));
        }

        for ($spare = $this->slots - \count($sizes); $spare > 0; --$spare) {
            $next = null;

            foreach ($sizes as $i => $size) {
                if ($threads[$i] < min(self::MAX_THREADS, intdiv($size, self::FIXTURES_PER_THREAD))
                    && ($next === null || $size / $threads[$i] > $sizes[$next] / $threads[$next])
                ) {
                    $next = $i;
                }
            }

            if ($next === null) {
                break;
            }

            ++$threads[$next];
        }

        return $threads;
    }

    /**
     * @param array<string, FixtureHead> $heads
     * @param array<string, null|string|Requirement> $answers
     */
    private static function planOne(Selection $selection, Snapshot $snapshot, array $heads, array $answers, ?string $problem): RunPlan
    {
        $fixtures = [];
        $skipped = [];
        $isAnswered = true;

        foreach ($selection->fixtures as $fixture) {
            $requirements = ($heads[$fixture] ?? new FixtureHead())->requirements;
            $isAnswered = $isAnswered && ($requirements === [] || $problem === null);
            $skip = self::skip($requirements, $answers);

            // a mistake in the fixture: a skip would hide it
            foreach ($requirements as $requirement) {
                $right = $answers[$requirement->key()] ?? null;

                if ($right instanceof Requirement) {
                    $heads[$fixture] = $heads[$fixture]->withProblem([
                        'kind' => 'malformed_directive',
                        'line' => $requirement->line,
                        'message' => \sprintf('Malformed directive: %s is declared as `%s` here, not as `%s`: write `requires %2$s %1$s`', $right->name, $right->kind, $requirement->kind),
                    ]);
                }
            }

            if ($skip === null) {
                $fixtures[] = $fixture;
            } else {
                $skipped[$fixture] = $skip;
            }
        }

        $unselected = array_diff_key(array_fill_keys($selection->suite->fixtures, true), array_flip($selection->fixtures));

        return new RunPlan(
            $selection,
            $snapshot,
            $heads,
            $fixtures,
            $skipped,
            $unselected,
            self::control(array_keys($unselected), $snapshot, $heads, $answers),
            match (true) {
                !$isAnswered => $problem,
                $fixtures === [] && $skipped !== [] => $selection->scope === null
                    ? 'Every fixture of the suite is skipped, so nothing was analysed.'
                    : 'Every selected fixture is skipped, so nothing was analysed.',
                default => null,
            },
        );
    }

    /**
     * The first fixture that would run and has an expectation. What a run analyses is judged by its receipt instead.
     *
     * @param list<string> $fixtures
     * @param array<string, FixtureHead> $heads
     * @param array<string, null|string|Requirement> $answers
     */
    private static function control(array $fixtures, Snapshot $snapshot, array $heads, array $answers): ?string
    {
        foreach ($fixtures as $fixture) {
            $head = $heads[$fixture] ?? new FixtureHead();

            $unanswered = array_filter($head->requirements, static fn(Requirement $requirement): bool => !\array_key_exists($requirement->key(), $answers));

            if ($unanswered === [] && self::skip($head->requirements, $answers) === null
                && ($head->hasMarker || AssertTypeCalls::find($snapshot->contents[$fixture] ?? '') !== [])
            ) {
                return $fixture;
            }
        }

        return null;
    }

    /**
     * Asks once for everything: the requirements of the selected fixtures, and those that decide whether a fixture
     * left out is a positive control.
     *
     * @param list<Selection> $selections
     * @param list<array<string, FixtureHead>> $heads
     * @return array{array<string, null|string|Requirement>, ?string} the answers by Requirement::key(), and why there are none
     */
    private static function answer(array $selections, array $heads, RequirementProbe $probe): array
    {
        /** @var array<string, Requirement> $requirements */
        $requirements = [];
        /** @var array<string, Requirement> $selected */
        $selected = [];

        foreach ($selections as $i => $selection) {
            foreach ($heads[$i] ?? [] as $file => $head) {
                foreach ($head->requirements as $requirement) {
                    if (\in_array($file, $selection->fixtures, true)) {
                        $selected[$requirement->key()] = $requirement;
                    }

                    if ($selection->scope !== null || isset($selected[$requirement->key()])) {
                        $requirements[$requirement->key()] = $requirement;
                    }
                }
            }
        }

        $result = self::ask($requirements, $probe);

        // one question of a fixture left out can leave all of them without an answer
        return $result[1] !== null && \count($selected) < \count($requirements) ? self::ask($selected, $probe) : $result;
    }

    /**
     * @param array<string, Requirement> $requirements
     * @return array{array<string, null|string|Requirement>, ?string}
     */
    private static function ask(array $requirements, RequirementProbe $probe): array
    {
        if ($requirements === []) {
            return [[], null];
        }

        try {
            return [$probe->answer($requirements), null];
        } catch (\RuntimeException $e) {
            return [[], $e->getMessage()];
        }
    }

    /**
     * @param list<Requirement> $requirements
     * @param array<string, null|string|Requirement> $answers
     * @return ?Skip the first requirement that does not hold
     */
    private static function skip(array $requirements, array $answers): ?array
    {
        foreach ($requirements as $requirement) {
            $reason = $answers[$requirement->key()] ?? null;

            if (\is_string($reason)) {
                return ['reason' => $reason, 'line' => $requirement->line];
            }
        }

        return null;
    }
}
