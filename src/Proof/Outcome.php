<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\Verdict;

/**
 * What one run says about a fixture, without the expectations that only a run of the whole suite checks.
 */
final readonly class Outcome
{
    /**
     * @param string $reason the first mistake that gives the verdict
     */
    private function __construct(
        public Verdict $verdict,
        public string $reason,
    ) {}

    public static function of(FileResult $file): self
    {
        $findings = array_values(array_filter($file->findings, static fn(Finding $finding): bool => $finding->kind !== 'whole_suite_marker'));
        $counted = new FileResult($file->file, $file->isSupport, $file->head, $findings);
        $mistake = array_values(array_filter($counted->mistakes(), static fn(Finding $finding): bool => $finding->verdict === $counted->verdict))[0] ?? null;

        return new self($counted->verdict, $mistake === null ? '' : ($mistake->line === null ? '' : 'line ' . $mistake->line . ': ') . $mistake->message);
    }

    /**
     * @param string $why Psalm did not finish the run
     */
    public static function crash(string $why): self
    {
        return new self(Verdict::Unchecked, $why);
    }

    /**
     * How the verdict reads after "it".
     */
    public function verb(): string
    {
        return match ($this->verdict) {
            Verdict::Pass => 'passes',
            Verdict::Fail => 'fails',
            Verdict::Unchecked, Verdict::Skipped => 'is not checked',
        };
    }
}
