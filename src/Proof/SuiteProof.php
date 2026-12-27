<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Suite\AssertTypeCalls;
use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verdict;

/**
 * What a suite proves: its run compared with the control run, the one without the plugin (or stubs) under test.
 */
final readonly class SuiteProof
{
    public Verdict $verdict;

    /** Of the run with the plugin, without the fixtures that do not count. Errors of the suite itself always do */
    public Verdict $runVerdict;

    /** @var list<FixtureProof> of the fixtures that were not skipped */
    public array $fixtures;

    /**
     * @param SuiteResult $result with the plugin
     * @param ?SuiteResult $control without it
     * @param list<string> $removed what the control run leaves out
     * @param ?string $problem why there is no control run, or why it says nothing
     * @param ?array<string, true> $new the files that count, null for all
     * @param ?IsolationProof $isolation null when nobody asked
     */
    public function __construct(
        public SuiteResult $result,
        public ?SuiteResult $control,
        public array $removed = [],
        public ?string $problem = null,
        ?array $new = null,
        public ?IsolationProof $isolation = null,
    ) {
        $controls = [];

        foreach ($problem === null ? $control->files ?? [] : [] as $file) {
            $controls[$file->file] = $file;
        }

        $fixtures = [];
        $runVerdicts = array_filter(array_column($result->problems, 'verdict'));
        $proofVerdicts = [];

        foreach ($result->files as $file) {
            $counts = $file->isSupport || $new === null || isset($new[$file->file]);

            if ($counts) {
                $runVerdicts[] = $file->verdict;
            }

            if (!$file->isSupport && $file->verdict !== Verdict::Skipped) {
                $other = $controls[$file->file] ?? null;
                $effect = $this->effect($file, $other);
                $fixtures[] = new FixtureProof($file, $other, $effect, $counts);
                $proofVerdicts[] = match (true) {
                    !$counts, $effect === Effect::Noticed, $effect === Effect::Guard => Verdict::Pass,
                    $effect === Effect::Unknown => $file->verdict === Verdict::Pass ? Verdict::Unchecked : $file->verdict,
                    default => Verdict::Fail,
                };
            }
        }

        $this->fixtures = $fixtures;
        $this->runVerdict = Verdict::worst($runVerdicts);
        $this->verdict = Verdict::worst([
            $this->runVerdict,
            ...$proofVerdicts,
            ($isolation->leaks ?? []) === [] ? Verdict::Pass : Verdict::Fail,
            $isolation?->problem === null ? Verdict::Pass : Verdict::Unchecked,
        ]);
    }

    /**
     * Whether `psalm-tester run` would pass without the plugin.
     */
    public function isGreenWithout(): bool
    {
        return $this->problem === null && $this->result->verdict === Verdict::Pass && $this->control?->verdict === Verdict::Pass;
    }

    /**
     * @param ?bool $counts null for all
     * @return list<FixtureProof>
     */
    public function with(Effect $effect, ?bool $counts = null): array
    {
        return array_values(array_filter($this->fixtures, static fn(FixtureProof $fixture): bool => $fixture->effect === $effect && ($counts === null || $fixture->counts === $counts)));
    }

    /**
     * Two verdicts can only be compared when Psalm analysed all of the file in both runs. A pass says so itself. Without
     * the plugin, a mismatch does, unless Psalm left the file out: then every expectation in it is one.
     */
    private function effect(FileResult $file, ?FileResult $control): Effect
    {
        $findings = $control->findings ?? [];
        $isMismatch = \in_array(Verdict::Fail, array_column($findings, 'verdict'), true)
            && array_intersect(['not_analysed', 'nothing_proved'], array_column($findings, 'kind')) === [];

        return match (true) {
            $file->verdict !== Verdict::Pass => Effect::Unknown,
            $isMismatch => Effect::Noticed,
            $control?->verdict !== Verdict::Pass => Effect::Unknown,
            $file->head->guard !== null => Effect::Guard,
            $file->head->hasMarker || AssertTypeCalls::find($this->result->plan->snapshot->contents[$file->file] ?? '') !== [] => Effect::HoldsAnyway,
            default => Effect::NoExpectation,
        };
    }
}
