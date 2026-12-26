<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Evidence;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Suite\FixtureHead;

/**
 * Turns the evidence of a run into verdicts. Psalm has the word on each file (R3); the other rules decide whether the
 * run is about these files and this plugin, and can only make a result worse, except that R2 drops what Psalm says about
 * files the run left out on purpose.
 *
 * R0  no evidence, or evidence that contradicts itself (Reconciliation): unchecked
 * R1  a file of the suite changed during the run: unchecked
 * R2  a file left out was analysed: fail
 * R3  a file: unchecked with an UncheckedTest or without its end, fail with an error, else pass
 * R4  an error in another file: fail, or unchecked for an UncheckedTest; not checked in a scoped run
 * R5  a policy failed the run: fail; not checked in a scoped run
 * R6  the plugin under test was not loaded from the project: unchecked
 * R7  no fixture has an expectation: unchecked
 * R8  something in the source that Psalm would overlook (FixtureHead::$problems): fail
 * R9  a scoped run and a kind of issue that needs the whole suite: a marker is unchecked, an issue is not checked
 * R10 the verdicts and Psalm's exit code differ: part of R0, for every run
 *
 * @psalm-import-type Problem from FixtureHead
 */
final class Verifier
{
    /**
     * @param list<string> $drift how the files of the suite changed during the run
     * @param array<string, list<Problem>> $outside problems in the source of analysed files that are not the suite's
     */
    public static function verify(RunPlan $plan, Evidence $evidence, string $producer, array $drift = [], ?PluginUnderTest $plugin = null, array $outside = []): SuiteResult
    {
        $problems = [];

        foreach ($drift as $change) {
            $problems[] = self::unchecked('changed', $change . ' during the run, so the result is not about these files.');
        }

        foreach (\array_filter($plan->suite->links, $plan->selection->selects(...)) as $link) {
            $problems[] = new Finding('link', Verdict::Unchecked, 'Psalm does not follow this link, so nothing it leads to was checked: link the files one by one, or copy them.', data: ['file' => $link]);
        }

        $receipt = $evidence->receipt;
        $evidenceParts = $receipt === null ? (string) $evidence->failure : Reconciliation::of($evidence, $receipt);

        if ($receipt === null || \is_string($evidenceParts)) {
            $problems[] = self::unchecked('no_evidence', \is_string($evidenceParts) ? $evidenceParts : '');

            return new SuiteResult($plan, $receipt, $producer, self::unproved($plan), $problems, seconds: $evidence->seconds);
        }

        $pluginProblem = $plugin?->problem($receipt);

        if ($pluginProblem !== null) {
            $problems[] = self::unchecked('plugin_not_loaded', $pluginProblem);
        }

        if (!self::hasControl($plan, $evidence) && $plan->control === null) {
            $problems[] = self::unchecked('no_control', 'No fixture that runs here has an `// error:` comment or an assertType() call, so the suite would also pass if the plugin did nothing.');
        }

        $notChecked = [];

        if ($receipt->failedPolicy !== null) {
            if ($plan->isScoped()) {
                $notChecked[] = $receipt->failedPolicy;
            } else {
                $problems[] = new Finding('policy', Verdict::Fail, $receipt->failedPolicy);
            }
        }

        foreach ($outside as $file => $sourceProblems) {
            foreach ($sourceProblems as $problem) {
                $problems[] = new Finding($problem['kind'], Verdict::Fail, $problem['message'], $problem['line'], data: ['file' => $file]);
            }
        }

        [$byFile, $outsideIssues, $issues, $left] = self::route($plan, $evidenceParts, $outside);
        $analyzed = \array_fill_keys($receipt->analyzed, true);
        $touched = $analyzed + $receipt->calls + \array_fill_keys(\array_column($receipt->issues, 'file'), true);

        foreach (\array_keys(\array_intersect_key($plan->skipped + $plan->unselected, $touched)) as $file) {
            // Psalm cannot ignore a linked file, and more files than selected do no harm
            if (isset($plan->unselected[$file]) && !\str_starts_with($file, $plan->suite->directory . '/')) {
                continue;
            }

            $problems[] = new Finding('left_out_yet_analysed', Verdict::Fail, 'This file was left out of the run, yet Psalm analysed it.', data: ['file' => $file]);
        }

        $files = [];

        foreach ($plan->selection->fixtures as $file) {
            $files[] = isset($plan->skipped[$file]) ? self::skipped($plan, $file, $receipt, $byFile[$file] ?? []) : self::file($plan, $receipt, $file, false, $byFile[$file] ?? [], isset($analyzed[$file]));
        }

        foreach ($plan->suite->support as $file) {
            $files[] = self::file($plan, $receipt, $file, true, $byFile[$file] ?? [], isset($analyzed[$file]));
        }

        return new SuiteResult($plan, $receipt, $producer, $files, [...$problems, ...$outsideIssues], [...$notChecked, ...$left], $issues, $evidence->seconds);
    }

    /**
     * Whether Psalm checked an expectation in a fixture of this run: it analysed an assertType() call, a marker took an
     * error, or it says that an expectation is not met.
     */
    public static function hasControl(RunPlan $plan, Evidence $evidence): bool
    {
        $fixtures = \array_fill_keys($plan->fixtures, true);

        if ($evidence->receipt === null || \array_intersect_key($evidence->receipt->calls, $fixtures) !== []) {
            return true;
        }

        $report = Reconciliation::of($evidence, $evidence->receipt);
        $witnesses = \is_string($report) ? [] : [...$report->expected, ...$report->findings];

        return \is_string($report) || \array_filter($witnesses, static fn(Issue $issue): bool => isset($fixtures[$issue->file])) !== [];
    }

    /**
     * Gives each issue of the report to a file, to the run, or to what a scoped run does not check.
     *
     * @param array<string, list<Problem>> $sourceProblems of files that are not the suite's
     * @return array{array<string, list<Issue>>, list<Finding>, list<ReportedIssue>, list<string>}
     */
    private static function route(RunPlan $plan, Reconciliation $report, array $sourceProblems): array
    {
        $inventory = \array_fill_keys([...$plan->fixtures, ...$plan->suite->support], true);
        $byFile = [];
        $problems = [];
        $issues = [];
        /** @var array<string, int> $outsideScope */
        $outsideScope = [];
        /** @var array<string, int> $wholeSuite */
        $wholeSuite = [];

        foreach ($report->findings as $issue) {
            if (isset($inventory[$issue->file])) {
                $byFile[$issue->file][] = $issue;
            } elseif (isset($plan->skipped[$issue->file]) && self::isMalformedMarker($issue)) {
                $byFile[$issue->file][] = $issue;
            } elseif (!$plan->excludes($issue->file)) {
                if ($plan->isScoped()) {
                    $outsideScope[$issue->type] = ($outsideScope[$issue->type] ?? 0) + 1;
                } elseif (!self::isNearMiss($issue, $sourceProblems[$issue->file] ?? [])) {
                    $problems[] = self::outside($issue);
                }
            }
        }

        foreach ($report->expected as $issue) {
            $issues[] = new ReportedIssue($issue, true, 'marker');
        }

        foreach ($report->open as $issue) {
            $match = 'unexpected';

            if ($plan->excludes($issue->file)) {
                // R2 fails the run for it, unless it is a linked file
                $match = isset($plan->unselected[$issue->file]) ? 'not_checked' : $match;
            } elseif ($plan->isScoped() && \preg_match('/^' . FixtureHead::WHOLE_SUITE_ISSUE . '$/', $issue->type) === 1) {
                $match = 'not_checked';
                $wholeSuite[$issue->type] = ($wholeSuite[$issue->type] ?? 0) + 1;
            } elseif (isset($inventory[$issue->file])) {
                $byFile[$issue->file][] = $issue;
            } elseif ($plan->isScoped()) {
                $match = 'not_checked';
                $outsideScope[$issue->type] = ($outsideScope[$issue->type] ?? 0) + ($issue->isError ? 1 : 0);
            } else {
                $match = 'outside';

                if ($issue->isError) {
                    $problems[] = self::outside($issue);
                }
            }

            $issues[] = new ReportedIssue($issue, $issue->isError, $match);
        }

        \usort($issues, static fn(ReportedIssue $a, ReportedIssue $b): int => self::order($a->issue) <=> self::order($b->issue));

        return [
            $byFile,
            $problems,
            $issues,
            [...self::count($outsideScope, 'outside the selected fixtures'), ...self::count($wholeSuite, 'of a kind that needs the whole suite')],
        ];
    }

    /**
     * R3, R8 and R9 for one file.
     *
     * @param list<Issue> $issues
     */
    private static function file(RunPlan $plan, Receipt $receipt, string $file, bool $isSupport, array $issues, bool $isAnalyzed): FileResult
    {
        $head = $plan->heads[$file] ?? new FixtureHead();
        $findings = [];
        $needsWholeSuite = [];

        foreach ($plan->isScoped() ? $head->wholeSuiteMarkers : [] as ['line' => $line, 'type' => $type]) {
            $needsWholeSuite[$line . ' ' . $type] = true;
            $findings[] = new Finding('whole_suite_marker', Verdict::Unchecked, $type . ' depends on the whole suite: run it with --whole-suite', $line, data: ['type' => $type]);
        }

        $isUnchecked = false;
        \usort($issues, static fn(Issue $a, Issue $b): int => self::order($a) <=> self::order($b));

        foreach ($issues as $issue) {
            if (self::isNearMiss($issue, $head->problems)) {
                continue;
            }

            $finding = self::finding($issue, $receipt, $head);
            $isUnchecked = $isUnchecked || $finding->kind === 'not_analysed';

            if ($finding->kind !== 'missing_issue' || !isset($needsWholeSuite[$issue->line . ' ' . $finding->text('type')])) {
                $findings[] = $finding;
            }
        }

        // Psalm says so itself of the files in fixtures/ and support/ next to the config it read
        if (!$isAnalyzed && !$isUnchecked) {
            $findings[] = self::unchecked('not_analysed', 'Psalm did not analyse this file');
        }

        foreach ($isSupport ? $head->requirements : [] as $requirement) {
            $findings[] = new Finding('requires_in_support', Verdict::Fail, 'A `requires` directive works in fixtures only: a support file is always analysed', $requirement->line);
        }

        return new FileResult($file, $isSupport, $head, self::inOrder([...$findings, ...self::sourceProblems($head)]));
    }

    /**
     * Whether this is what later versions of Psalm say about a comment that MarkerLint found: once is enough.
     *
     * @param list<Problem> $problems in the source of the file
     */
    private static function isNearMiss(Issue $issue, array $problems): bool
    {
        foreach ($problems as $problem) {
            if ($problem['kind'] === 'near_miss_marker' && $problem['line'] === $issue->line && self::isMalformedMarker($issue)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A skip excuses what follows from leaving the file out: what Psalm could not find in it. It has to be right about
     * its own comments anyway, since nobody may ever see it run.
     *
     * @param list<Issue> $issues malformed markers
     */
    private static function skipped(RunPlan $plan, string $file, ?Receipt $receipt = null, array $issues = []): FileResult
    {
        $head = $plan->heads[$file] ?? new FixtureHead();
        $skip = $plan->skipped[$file];
        $findings = [new Finding('skipped', Verdict::Skipped, $skip['reason'], $skip['line'])];

        foreach ($issues as $issue) {
            $finding = $receipt === null ? null : self::finding($issue, $receipt, $head);

            if ($finding !== null && $finding->kind !== 'placeholder_marker' && !self::isNearMiss($issue, $head->problems)) {
                $findings[] = $finding;
            }
        }

        foreach ($head->placeholders as ['offset' => $offset, 'call' => $call]) {
            $findings[] = new Finding(
                $call === null ? 'placeholder_marker' : 'placeholder_assert_type',
                Verdict::Fail,
                '`?` is a placeholder, and `psalm-tester bless` fills it only where the fixture is not skipped',
                1 + \substr_count($plan->snapshot->contents[$file] ?? '', "\n", 0, $offset),
                data: $call === null ? [] : ['verdict' => 'placeholder', 'expected' => '?', 'actual' => null],
            );
        }

        return new FileResult($file, false, $head, self::inOrder([...$findings, ...self::sourceProblems($head)]));
    }

    /**
     * What Psalm says about a comment that no error could make right.
     */
    private static function isMalformedMarker(Issue $issue): bool
    {
        return $issue->isError && $issue->type === Issue::MISMATCHED_COMMENT && !\str_starts_with($issue->message, 'Line ');
    }

    /**
     * The files of a run without evidence.
     *
     * @return list<FileResult>
     */
    private static function unproved(RunPlan $plan): array
    {
        $files = [];

        foreach ([...$plan->selection->fixtures, ...$plan->suite->support] as $file) {
            if (isset($plan->skipped[$file])) {
                $files[] = self::skipped($plan, $file);
            } else {
                $head = $plan->heads[$file] ?? new FixtureHead();
                $files[] = new FileResult($file, \in_array($file, $plan->suite->support, true), $head, [
                    self::unchecked('nothing_proved', 'The run of the suite proved nothing'),
                    ...self::sourceProblems($head),
                ]);
            }
        }

        return $files;
    }

    /**
     * As they stand in the file, what is about the whole file first.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function inOrder(array $findings): array
    {
        \usort($findings, static fn(Finding $a, Finding $b): int => [$a->line, $a->column] <=> [$b->line, $b->column]);

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    private static function sourceProblems(FixtureHead $head): array
    {
        return \array_map(static fn(array $problem): Finding => new Finding($problem['kind'], Verdict::Fail, $problem['message'], $problem['line']), $head->problems);
    }

    private static function finding(Issue $issue, Receipt $receipt, FixtureHead $head): Finding
    {
        $calls = $receipt->calls[$issue->file][$issue->from] ?? [];

        if (!$issue->isFinding() || !$issue->isError) {
            return new Finding(
                $issue->isError ? 'unexpected_issue' : 'unexpected_info',
                $issue->isError ? Verdict::Fail : null,
                ($issue->isError ? 'unexpected ' : 'info: ') . $issue->type . ': ' . $issue->message,
                $issue->line,
                $issue->column,
                ['type' => $issue->type, 'issue_message' => $issue->message],
            );
        }

        if ($issue->type === Issue::UNCHECKED) {
            // the end of the file is missing, or one call
            $isFile = $issue->from === 0;

            return new Finding($isFile ? 'not_analysed' : 'assert_type_not_analysed', Verdict::Unchecked, $issue->message, $isFile ? null : $issue->line, $isFile ? null : $issue->column);
        }

        if ($issue->type === Issue::MISMATCHED_TYPE) {
            if (\count($calls) !== 1) {
                return new Finding('assert_type_conflict', Verdict::Fail, $issue->message, $issue->line, $issue->column, ['actual' => \array_column($calls, 'actual')]);
            }

            ['expected' => $expected, 'actual' => $actual, 'suggested_type' => $suggested] = $calls[0];
            $kind = 'assert_type';
            $verdict = 'invalid';
            $message = $issue->message;

            if ($expected === '?') {
                $kind = 'placeholder_assert_type';
                $verdict = 'placeholder';
                $message = '`?` is a placeholder for `psalm-tester bless`: Psalm inferred ' . ($suggested ?? (string) $actual);
            } elseif ($expected !== null && $actual !== null && \str_starts_with($issue->message, 'Expected ')) {
                $verdict = 'different';
                $message = 'expected ' . $expected . ', Psalm inferred ' . $actual;
            }

            return new Finding($kind, Verdict::Fail, $message, $issue->line, $issue->column, ['verdict' => $verdict, 'expected' => $expected, 'actual' => $actual]);
        }

        if (\preg_match('/^Line (\d+) has no \(other\) error: (\w+)(?: "(.*)")?$/s', $issue->message, $match) === 1) {
            $same = \array_filter($receipt->issues, static fn(Issue $other): bool => $other->file === $issue->file && $other->line === (int) $match[1] && $other->type === $match[2]);
            $infos = \array_filter($same, static fn(Issue $other): bool => !$other->isError && \str_contains($other->message, $match[3] ?? ''));
            $message = \sprintf('Psalm reported no %s%s%s on line %d', \in_array(true, \array_column($same, 'isError'), true) ? 'other ' : '', $match[2], isset($match[3]) ? ' "' . $match[3] . '"' : '', (int) $match[1]);

            return new Finding(
                'missing_issue',
                Verdict::Fail,
                $infos === [] ? $message : \sprintf('Psalm reported %s as info on line %d, and a marker takes errors only', $match[2], (int) $match[1]),
                $issue->line,
                $issue->column,
                ['type' => $match[2], 'text' => $match[3] ?? null, 'expected_line' => (int) $match[1]],
            );
        }

        foreach ($head->placeholders as $placeholder) {
            if ($placeholder['offset'] >= $issue->from && $placeholder['offset'] <= $issue->to) {
                return new Finding('placeholder_marker', Verdict::Fail, '`?` is a placeholder for `psalm-tester bless`: the comment has to name the issue type', $issue->line, $issue->column);
            }
        }

        return new Finding('malformed_marker', Verdict::Fail, $issue->message, $issue->line, $issue->column);
    }

    private static function outside(Issue $issue): Finding
    {
        return new Finding(
            $issue->type === Issue::UNCHECKED ? 'unchecked_outside' : 'issue_outside',
            $issue->type === Issue::UNCHECKED ? Verdict::Unchecked : Verdict::Fail,
            $issue->type . ': ' . $issue->message,
            $issue->line,
            $issue->column,
            ['file' => $issue->file, 'type' => $issue->type],
        );
    }

    /**
     * @param non-empty-string $kind
     */
    private static function unchecked(string $kind, string $message): Finding
    {
        return new Finding($kind, Verdict::Unchecked, $message);
    }

    /**
     * @param array<string, int> $types
     * @return list<string>
     */
    private static function count(array $types, string $where): array
    {
        $types = \array_filter($types);

        if ($types === []) {
            return [];
        }

        \ksort($types);
        $counts = \array_map(static fn(string $type, int $count): string => $type . ' ' . $count, \array_keys($types), $types);

        return [\sprintf('%d %s %s (%s)', \array_sum($types), \array_sum($types) === 1 ? 'issue' : 'issues', $where, \implode(', ', $counts))];
    }

    /**
     * @return array{string, int, int, string, string}
     */
    private static function order(Issue $issue): array
    {
        return [$issue->file, $issue->line, $issue->column, $issue->type, $issue->message];
    }
}
