<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Plan\RunPlan;

final readonly class SuiteResult
{
    public Verdict $verdict;

    /**
     * @param ?string $psalm the version that analysed the suite, null when the run left no evidence
     * @param list<FileResult> $files fixtures, then support files, both sorted; without those a scoped run leaves out
     * @param list<Finding> $problems of the run as a whole
     * @param list<string> $notChecked what a scoped run leaves to the whole suite
     * @param list<ReportedIssue> $issues every issue Psalm found, sorted
     */
    public function __construct(
        public RunPlan $plan,
        public ?string $psalm,
        public string $producer,
        public array $files,
        public array $problems,
        public array $notChecked = [],
        public array $issues = [],
        public float $seconds = 0.0,
    ) {
        $this->verdict = Verdict::worst([
            ...\array_column($files, 'verdict'),
            ...\array_filter(\array_column($problems, 'verdict')),
        ]);
    }

    /**
     * How many fixtures got a verdict.
     */
    public function count(Verdict $verdict): int
    {
        return \count(\array_filter($this->files, static fn(FileResult $file): bool => !$file->isSupport && $file->verdict === $verdict));
    }
}
