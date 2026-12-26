<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Suite\FixtureHead;

/**
 * The verdict on one fixture or support file.
 */
final readonly class FileResult
{
    public Verdict $verdict;

    /**
     * @param string $file absolute path
     * @param list<Finding> $findings
     */
    public function __construct(
        public string $file,
        public bool $isSupport,
        public FixtureHead $head,
        public array $findings,
    ) {
        $verdicts = \array_column($findings, 'verdict');
        $worst = Verdict::worst(\array_filter($verdicts));
        $this->verdict = $worst === Verdict::Pass && \in_array(Verdict::Skipped, $verdicts, true) ? Verdict::Skipped : $worst;
    }
}
