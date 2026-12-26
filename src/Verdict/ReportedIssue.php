<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Produce\Issue;

/**
 * An issue Psalm found, and what became of it.
 */
final readonly class ReportedIssue
{
    /**
     * @param bool $isError as Psalm found it: a marker makes an error an info
     * @param 'marker'|'unexpected'|'outside' $match `marker`: a marker takes it; `outside`: in no file of the suite
     */
    public function __construct(
        public Issue $issue,
        public bool $isError,
        public string $match,
    ) {}
}
