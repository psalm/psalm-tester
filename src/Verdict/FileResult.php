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

    /**
     * The findings that count, one per mistake: an error with another message than its marker expects is one, not a
     * missing and an unexpected error. Without `nothing_proved`, which is about the run of the suite.
     *
     * @return list<Finding>
     */
    public function mistakes(): array
    {
        $mistakes = \array_filter($this->findings, static fn(Finding $finding): bool => $finding->kind !== 'nothing_proved'
            && ($finding->verdict === Verdict::Fail || $finding->verdict === Verdict::Unchecked));

        foreach ($mistakes as $i => $missing) {
            if ($missing->kind !== 'missing_issue' || $missing->text('text') === '') {
                continue;
            }

            foreach ($mistakes as $j => $unexpected) {
                if ($unexpected->kind === 'unexpected_issue' && $unexpected->line === ($missing->data['expected_line'] ?? null) && $unexpected->text('type') === $missing->text('type')) {
                    $mistakes[$i] = new Finding($missing->kind, $missing->verdict, \sprintf(
                        'the message differs: expected a part "%s", Psalm reported "%s"',
                        $missing->text('text'),
                        $unexpected->text('issue_message'),
                    ), $missing->line, $missing->column);
                    unset($mistakes[$j]);

                    break;
                }
            }
        }

        return \array_values($mistakes);
    }
}
