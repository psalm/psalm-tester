<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Produce\Evidence;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Receipt;

/**
 * The receipt and the report of one run, which have to tell one story: the report holds the issues of the receipt, where
 * an error can have become an info (a marker took it), and what `psalm --test` adds; and the exit code follows from it.
 */
final readonly class Reconciliation
{
    /**
     * @param list<Issue> $findings what `psalm --test` added
     * @param list<Issue> $expected the errors a marker took
     * @param list<Issue> $open all others
     */
    private function __construct(
        public array $findings,
        public array $expected,
        public array $open,
    ) {}

    /**
     * @return self|string the parts, or how the files contradict each other
     */
    public static function of(Evidence $evidence, Receipt $receipt): self|string
    {
        $exitCode = Receipt::exitCodeOf($evidence->final, $receipt->failedPolicy);

        if ($evidence->exitCode !== $receipt->exitCode || $exitCode !== $receipt->exitCode) {
            return \sprintf('Psalm ended with exit code %d, its receipt says %d and its report amounts to %d.', $evidence->exitCode, $receipt->exitCode, $exitCode);
        }

        /** @var array<string, int> $errors how many errors of each key the receipt has */
        $errors = [];
        /** @var array<string, int> $infos */
        $infos = [];

        foreach ($receipt->issues as $issue) {
            $key = $issue->key();

            if ($issue->isError) {
                $errors[$key] = ($errors[$key] ?? 0) + 1;
            } else {
                $infos[$key] = ($infos[$key] ?? 0) + 1;
            }
        }

        $findings = [];
        $expected = [];
        $open = [];

        foreach ($evidence->final as $issue) {
            $key = $issue->key();

            if (!$issue->isError && ($infos[$key] ?? 0) > 0) {
                --$infos[$key];
                $open[] = $issue;
            } elseif (($errors[$key] ?? 0) > 0) {
                --$errors[$key];
                $issue->isError ? $open[] = $issue : $expected[] = $issue;
            } elseif ($issue->isError && $issue->isFinding()) {
                $findings[] = $issue;
            } else {
                return \sprintf('Psalm reports %s in %s:%d, which its receipt does not have.', $issue->type, $issue->file, $issue->line);
            }
        }

        foreach ([...\array_keys(\array_filter($errors)), ...\array_keys(\array_filter($infos))] as $key) {
            [$file, , , $line, $type] = \explode("\0", $key);

            return \sprintf('The receipt has %s in %s:%s, which Psalm does not report.', $type, $file, $line);
        }

        return new self($findings, $expected, $open);
    }
}
