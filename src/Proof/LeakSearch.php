<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Verdict\SuiteResult;

/**
 * Runs groups of the fixtures of a suite, and finds those whose verdict is another one than in the reference: a run of
 * all of them. Then finds the others that cause it.
 *
 * All of these are scoped runs with one thread and without a cache. So what needs the whole suite, such as unused code,
 * is left out of both sides and is no difference, and nothing hides an influence.
 *
 * @internal
 * @psalm-type Unit = non-empty-list<string>
 * @psalm-type Suspect = array{unit: Unit, together: Outcome, apart: Outcome, company: list<Unit>}
 */
final class LeakSearch
{
    /** For more leaks of a suite than this nobody looks for the causes: each takes a run per halving */
    private const SEARCHED = 5;

    /** Runs of a suite spent on groups that Psalm did not finish */
    private const RETRIES = 64;

    /** @var list<Unit> */
    private readonly array $units;

    /** @var array<string, Outcome>|string what becomes of each fixture beside all others, or why that is not known */
    private readonly array|string $reference;

    /** @var list<array{list<Unit>, array<string, Outcome>|string}> the groups and what their runs say */
    private array $groups = [];

    /** @var list<Leak> */
    private array $leaks = [];

    private ?string $problem = null;

    private bool $hasChanged = false;

    private int $runs = 1;

    private int $retries = 0;

    /**
     * @param SuiteResult $all the reference
     * @param array<string, true> $asked the fixtures that must not depend on others
     * @param bool $areNew the other fixtures must not depend on these either
     */
    public function __construct(
        private readonly SuiteResult $all,
        private readonly array $asked,
        private readonly Isolation $isolation,
        private readonly bool $areNew,
    ) {
        $this->units = Units::of($all->plan->fixtures, $all->plan->snapshot->contents, $all->plan->suite->directory . '/fixtures');
        $this->reference = self::outcomes($all);
    }

    /**
     * Searches the suites beside each other.
     *
     * @param list<self> $searches
     * @param \Closure(non-empty-list<Selection>): list<SuiteResult> $run in the same order
     */
    public static function search(array $searches, \Closure $run): void
    {
        $asked = [];

        foreach ($searches as $search) {
            foreach ($search->questions() as $group) {
                $asked[] = [$search, $group];
            }
        }

        // the halves of groups that Psalm did not finish come next
        while ($asked !== []) {
            foreach (self::ask($asked, $run) as $i => $outcomes) {
                [$search, $group] = $asked[$i];
                $search->groups[] = [$group, $outcomes];
            }

            $asked = [];

            foreach ($searches as $search) {
                foreach ($search->split() as $group) {
                    $asked[] = [$search, $group];
                }
            }
        }

        /** @var list<array{self, Suspect}> $jobs */
        $jobs = [];

        foreach ($searches as $search) {
            foreach ($search->suspects() as $suspect) {
                $jobs[] = [$search, $suspect];
            }
        }

        $halving = [];
        $isAlone = [];

        foreach (self::ask(array_map(static fn(array $job): array => [$job[0], [$job[1]['unit']]], $jobs), $run) as $i => $outcomes) {
            [$search, $suspect] = $jobs[$i];
            $alone = self::outcome($suspect['unit'][0], $outcomes);
            $isAlone[$i] = $alone->verdict !== $suspect['together']->verdict;
            $jobs[$i][1]['apart'] = $isAlone[$i] ? $alone : $suspect['apart'];

            // the company, and the verdict that it is known to give, which is not the one that the fixture has alone
            if (\count(array_filter($halving, static fn(array $other): bool => $other[0] === $search)) < self::SEARCHED) {
                $company = $isAlone[$i] ? $search->units : $suspect['company'];
                $halving[$i] = [$search, $suspect['unit'], $isAlone[$i] ? $suspect['together'] : $suspect['apart'], array_values(array_filter($company, static fn(array $unit): bool => !\in_array($suspect['unit'][0], $unit, true)))];
            }
        }

        $causes = self::halve($halving, $run);

        foreach ($jobs as $i => [$search, $suspect]) {
            $search->leaks[] = new Leak($suspect['unit'][0], $suspect['together'], $suspect['apart'], $isAlone[$i], array_merge(...$causes[$i] ?? []));
        }
    }

    public function proof(): IsolationProof
    {
        $leaks = $this->hasChanged ? [] : $this->leaks;
        usort($leaks, static fn(Leak $a, Leak $b): int => $a->file <=> $b->file);

        return new IsolationProof($leaks, $this->problem, array_values(array_filter($this->units, static fn(array $unit): bool => \count($unit) > 1)), $this->runs);
    }

    /**
     * @return list<list<Unit>> the groups to run
     */
    private function questions(): array
    {
        if (\is_string($this->reference)) {
            $this->problem = "The isolation is not known, since the run of all fixtures in one process left no result:\n" . $this->reference;

            return [];
        }

        // one test has no company
        if (\count($this->units) < 2) {
            return [];
        }

        $isAsked = fn(array $unit): bool => array_intersect_key(array_flip($unit), $this->asked) !== [];
        $asked = array_values(array_filter($this->units, $isAsked));
        $others = array_values(array_filter($this->units, static fn(array $unit): bool => !$isAsked($unit)));

        return [
            // what the new ones do to all others
            ...($this->areNew && $others !== [] ? [$others] : []),
            ...($this->isolation === Isolation::Alone ? array_map(static fn(array $unit): array => [$unit], $asked) : Groups::of($asked)),
        ];
    }

    /**
     * Halves the company until one unit is left that gives the verdict of all of it. Only the first half runs: when it does not, the
     * other one is taken to do so, and a last run checks that. If it takes several units, that run fails, and the
     * smallest company that was seen to do it is what is known.
     *
     * @param array<int, array{self, Unit, Outcome, list<Unit>}> $halving
     * @param \Closure(non-empty-list<Selection>): list<SuiteResult> $run
     * @return array<int, list<Unit>>
     */
    private static function halve(array $halving, \Closure $run): array
    {
        $causes = array_map(static fn(array $search): array => $search[3], $halving);
        // one is enough where it is all there is
        $halving = array_filter($halving, static fn(array $search): bool => \count($search[3]) > 1);

        while ($halving !== []) {
            $questions = [];
            $asked = [];

            foreach ($halving as $i => [$search, $unit, , $left]) {
                $company = \array_slice($left, 0, max(1, intdiv(\count($left), 2)));
                $questions[] = [$search, [$unit, ...$company]];
                $asked[] = [$i, $company];
            }

            foreach (self::ask($questions, $run) as $question => $outcomes) {
                [$i, $company] = $asked[$question];
                [, $unit, $sought, $left] = $halving[$i];

                if (\is_array($outcomes) && self::outcome($unit[0], $outcomes)->verdict === $sought->verdict) {
                    $causes[$i] = $halving[$i][3] = $company;

                    if (\count($company) === 1) {
                        unset($halving[$i]);
                    }
                } elseif (\count($left) > 1) {
                    $halving[$i][3] = \array_slice($left, \count($company));
                } else {
                    unset($halving[$i]);
                }
            }
        }

        return $causes;
    }

    /**
     * @param list<array{self, list<Unit>}> $questions
     * @param \Closure(non-empty-list<Selection>): list<SuiteResult> $run
     * @return list<array<string, Outcome>|string> what becomes of the fixtures, or why Psalm did not finish
     */
    private static function ask(array $questions, \Closure $run): array
    {
        if ($questions === []) {
            return [];
        }

        $answers = [];

        foreach ($run(array_map(static fn(array $question): Selection => Selection::only($question[0]->all->plan->suite, array_merge(...$question[1])), $questions)) as $i => $result) {
            $search = $questions[$i][0];
            ++$search->runs;
            $answers[] = self::outcomes($result);

            if ($result->plan->snapshot->contents !== $search->all->plan->snapshot->contents || \in_array('changed', array_column($result->problems, 'kind'), true)) {
                $search->hasChanged = true;
                $search->problem = 'A file of the suite changed while prove ran, so the isolation is not known: run it again.';
            }
        }

        return $answers;
    }

    /**
     * Takes back the groups that Psalm did not finish.
     *
     * @return list<list<Unit>> their halves
     */
    private function split(): array
    {
        $halves = [];
        $kept = [];

        foreach ($this->groups as [$group, $outcomes]) {
            if (\is_string($outcomes) && \count($group) > 1 && $this->problem === null && $this->retries < self::RETRIES) {
                $this->retries += 2;
                array_push($halves, ...array_chunk($group, intdiv(\count($group) + 1, 2)));
            } else {
                $kept[] = [$group, $outcomes];
            }
        }

        $this->groups = $kept;

        return $halves;
    }

    /**
     * @return array<string, Suspect> by fixture, the one with the least company
     */
    private function suspects(): array
    {
        if (\is_string($this->reference) || $this->problem !== null) {
            return [];
        }

        $suspects = [];

        foreach ($this->groups as [$group, $outcomes]) {
            if (\is_string($outcomes) && \count($group) > 1) {
                $this->problem = "Not all is known about the isolation, since Psalm does not finish with only some of the fixtures:\n" . $outcomes;

                continue;
            }

            foreach ($group as $unit) {
                foreach ($unit as $file) {
                    $together = $this->reference[$file] ?? null;
                    $apart = self::outcome($file, $outcomes);

                    if ($together !== null && $apart->verdict !== $together->verdict && ($this->areNew || isset($this->asked[$file]))
                        && \count($suspects[$file]['company'] ?? $this->units) >= \count($group)
                    ) {
                        $suspects[$file] = [
                            // the file itself first
                            'unit' => [$file, ...array_values(array_diff($unit, [$file]))],
                            'together' => $together,
                            'apart' => $apart,
                            'company' => array_values(array_filter($group, static fn(array $other): bool => $other !== $unit)),
                        ];
                    }
                }
            }
        }

        return $suspects;
    }

    /**
     * @return array<string, Outcome>|string by fixture, or why the run says nothing
     */
    private static function outcomes(SuiteResult $run): array|string
    {
        foreach ($run->problems as $problem) {
            if ($problem->kind === 'no_evidence' || $problem->kind === 'changed') {
                return $problem->message;
            }
        }

        $outcomes = [];

        foreach ($run->files as $file) {
            if (!$file->isSupport) {
                $outcomes[$file->file] = Outcome::of($file);
            }
        }

        return $outcomes;
    }

    /**
     * @param array<string, Outcome>|string $outcomes
     */
    private static function outcome(string $file, array|string $outcomes): Outcome
    {
        return \is_string($outcomes) ? Outcome::crash($outcomes) : $outcomes[$file] ?? Outcome::crash('Psalm left it out');
    }
}
