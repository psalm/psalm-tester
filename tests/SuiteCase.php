<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests;

/**
 * The example suite with some files changed, and the result its run has to give.
 */
final readonly class SuiteCase
{
    /**
     * @param array<string, string> $files written over a copy of tests/Suites/example, by path in the suite
     * @param list<string> $expected what is not a plain pass, one line each: `verdict: kind` for the run,
     *     `verdict path: kind@line, ...` for a file, `not checked: ...`
     * @param list<string> $paths in the suite; none for the whole suite
     * @param ?array{int, list<string>} $onPsalm6 the exit code and what is expected there, when they differ
     */
    public function __construct(
        public array $files,
        public int $exitCode,
        public array $expected = [],
        public array $paths = [],
        public bool $wholeSuite = false,
        public ?array $onPsalm6 = null,
    ) {}
}
