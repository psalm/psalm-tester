<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;

/**
 * One Psalm run of one suite, decided before Psalm starts.
 *
 * @psalm-type Skip = array{reason: string, line: int}
 */
final readonly class RunPlan
{
    public Suite $suite;

    /**
     * @param Snapshot $snapshot of the suite: the bytes the plan and the reports are about
     * @param array<string, FixtureHead> $heads of every fixture and support file, by path
     * @param list<string> $fixtures the fixtures Psalm analyses
     * @param array<string, Skip> $skipped selected fixtures left out because a requirement does not hold, by path
     * @param array<string, true> $unselected fixtures a scoped run leaves out, by path
     * @param bool $hasControl a fixture of the suite that is not skipped has an expectation
     * @param ?string $control the fixture that makes $hasControl true, when the run leaves it out
     * @param ?string $obstacle why Psalm is not started at all
     * @param positive-int $threads
     * @param ?string $cacheDirectory where Psalm keeps its scan cache between runs, null for a cold run
     */
    public function __construct(
        public Selection $selection,
        public Snapshot $snapshot,
        public array $heads,
        public array $fixtures,
        public array $skipped = [],
        public array $unselected = [],
        public bool $hasControl = true,
        public ?string $control = null,
        public ?string $obstacle = null,
        public int $threads = 1,
        public ?string $cacheDirectory = null,
    ) {
        $this->suite = $selection->suite;
    }

    public function withCacheDirectory(?string $directory): self
    {
        return new self($this->selection, $this->snapshot, $this->heads, $this->fixtures, $this->skipped, $this->unselected, $this->hasControl, $this->control, $this->obstacle, $this->threads, $directory);
    }

    public function isScoped(): bool
    {
        return $this->selection->scope !== null;
    }

    /**
     * Whether Psalm has to read another config than the suite's psalm.xml to leave files out.
     */
    public function excludesFiles(): bool
    {
        return $this->skipped !== [] || $this->unselected !== [];
    }

    /**
     * Whether $file is a fixture that this run leaves out on purpose.
     */
    public function excludes(string $file): bool
    {
        return isset($this->skipped[$file]) || isset($this->unselected[$file]);
    }
}
