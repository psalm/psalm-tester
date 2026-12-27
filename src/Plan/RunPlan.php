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
     * @param ?string $control a fixture that a scoped run leaves out and that has an expectation, by its source
     * @param ?string $obstacle why Psalm is not started at all
     * @param positive-int $threads
     * @param ?string $cacheDirectory where Psalm keeps its scan cache between runs, null for a cold run
     * @param ?string $config the XML that Psalm reads in place of the suite's psalm.xml
     */
    public function __construct(
        public Selection $selection,
        public Snapshot $snapshot,
        public array $heads,
        public array $fixtures,
        public array $skipped = [],
        public array $unselected = [],
        public ?string $control = null,
        public ?string $obstacle = null,
        public int $threads = 1,
        public ?string $cacheDirectory = null,
        public ?string $config = null,
    ) {
        $this->suite = $selection->suite;
    }

    public function withCacheDirectory(?string $directory): self
    {
        return new self($this->selection, $this->snapshot, $this->heads, $this->fixtures, $this->skipped, $this->unselected, $this->control, $this->obstacle, $this->threads, $directory, $this->config);
    }

    public function withConfig(?string $config): self
    {
        return new self($this->selection, $this->snapshot, $this->heads, $this->fixtures, $this->skipped, $this->unselected, $this->control, $this->obstacle, $this->threads, $this->cacheDirectory, $config);
    }

    public function isScoped(): bool
    {
        return $this->selection->scope !== null;
    }

    /**
     * What `psalm --test` is asked to check, none for the whole suite.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        return $this->skipped === [] || !$this->isScoped() ? $this->selection->scope ?? [] : $this->fixtures;
    }
}
