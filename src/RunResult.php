<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verdict;

/**
 * @api
 */
final readonly class RunResult
{
    /**
     * @param string $root the project directory, real path
     * @param string $psalm the version of the installed Psalm
     * @param non-empty-list<SuiteResult> $suites
     * @param list<string> $notes how the run went, nothing that touches a verdict
     * @param list<Finding> $unread what looks like an expectation and is none to Psalm, with the `file` in the data: no verdict either
     */
    public function __construct(
        public string $root,
        public string $psalm,
        public array $suites,
        public array $notes = [],
        public array $unread = [],
    ) {}

    public function verdict(): Verdict
    {
        return Verdict::worst(array_column($this->suites, 'verdict'));
    }

    /**
     * The result of one fixture or support file, by its real path.
     */
    public function file(string $path): ?FileResult
    {
        foreach ($this->suites as $suite) {
            foreach ($suite->files as $file) {
                if ($file->file === $path) {
                    return $file;
                }
            }
        }

        return null;
    }
}
