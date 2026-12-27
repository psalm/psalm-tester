<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Evidence;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Suite\AssertTypeCalls;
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
 * R4  an error in another file: fail, or unchecked for an UncheckedTest
 * R5  a policy failed the run: fail
 * R6  the plugin under test was not loaded from the project: unchecked
 * R7  no fixture has an expectation: unchecked
 * R8  something in the source that Psalm would overlook (FixtureHead::$problems): fail
 * R9  an expectation that needs the whole suite in a scoped run: unchecked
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

        if ($receipt->failedPolicy !== null) {
            $problems[] = new Finding('policy', Verdict::Fail, $receipt->failedPolicy);
        }

        foreach ($outside as $file => $sourceProblems) {
            foreach ($sourceProblems as $problem) {
                $problems[] = new Finding($problem['kind'], Verdict::Fail, $problem['message'], $problem['line'], data: ['file' => $file]);
            }
        }

        [$byFile, $outsideIssues, $issues] = self::route($plan, $evidenceParts);
        $analyzed = array_fill_keys($receipt->analyzed, true);
        $touched = $analyzed + $receipt->calls + array_fill_keys(array_column($receipt->issues, 'file'), true);

        foreach (array_keys(array_intersect_key($plan->skipped + $plan->unselected, $touched)) as $file) {
            $problems[] = new Finding('left_out_yet_analysed', Verdict::Fail, 'This file was left out of the run, yet Psalm analysed it. Psalm cannot ignore a file that <projectFiles> names, or a linked one: name its directory, or copy it.', data: ['file' => $file]);
        }

        $files = [];

        foreach ($plan->selection->fixtures as $file) {
            $files[] = isset($plan->skipped[$file]) ? self::skipped($plan, $file, $receipt, $byFile[$file] ?? []) : self::file($plan, $receipt, $file, false, $byFile[$file] ?? [], isset($analyzed[$file]));
        }

        foreach ($plan->suite->support as $file) {
            $files[] = self::file($plan, $receipt, $file, true, $byFile[$file] ?? [], isset($analyzed[$file]));
        }

        return new SuiteResult($plan, $receipt, $producer, $files, [...$problems, ...$outsideIssues], $issues, $evidence->seconds);
    }

    /**
     * Whether Psalm checked an expectation in a fixture of this run: it analysed an assertType() call, a marker took an
     * error, or it says that an expectation is not met.
     */
    public static function hasControl(RunPlan $plan, Evidence $evidence): bool
    {
        $fixtures = array_fill_keys($plan->fixtures, true);

        if ($evidence->receipt === null || array_intersect_key($evidence->receipt->calls, $fixtures) !== []) {
            return true;
        }

        $report = Reconciliation::of($evidence, $evidence->receipt);
        $witnesses = \is_string($report) ? [] : [...$report->expected, ...$report->findings];

        return \is_string($report) || array_filter($witnesses, static fn(Issue $issue): bool => isset($fixtures[$issue->file])) !== [];
    }

    /**
     * Gives each issue of the report to a file or to the run.
     *
     * @return array{array<string, list<Issue>>, list<Finding>, list<ReportedIssue>}
     */
    private static function route(RunPlan $plan, Reconciliation $report): array
    {
        $inventory = array_fill_keys([...$plan->fixtures, ...$plan->suite->support], true);
        $byFile = [];
        $problems = [];
        $issues = [];

        foreach ($report->findings as $issue) {
            if (isset($inventory[$issue->file])) {
                $byFile[$issue->file][] = $issue;
            } elseif (!isset($plan->skipped[$issue->file]) || $plan->isScoped()) {
                $problems[] = self::outside($plan, $issue);
            } elseif (self::isMalformedMarker($issue)) {
                $byFile[$issue->file][] = $issue;
            }
        }

        foreach ($report->expected as $issue) {
            $issues[] = new ReportedIssue($issue, true, 'marker');
        }

        foreach ($report->open as $issue) {
            $match = 'unexpected';

            if (isset($inventory[$issue->file])) {
                $byFile[$issue->file][] = $issue;
            } elseif (!isset($plan->skipped[$issue->file])) {
                $match = 'outside';

                if ($issue->isError) {
                    $problems[] = self::outside($plan, $issue);
                }
            }

            $issues[] = new ReportedIssue($issue, $issue->isError, $match);
        }

        usort($issues, static fn(ReportedIssue $a, ReportedIssue $b): int => self::order($a->issue) <=> self::order($b->issue));

        return [$byFile, $problems, $issues];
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
        $isUnchecked = false;
        usort($issues, static fn(Issue $a, Issue $b): int => self::order($a) <=> self::order($b));

        foreach ($issues as $issue) {
            $finding = self::finding($plan, $issue, $receipt, $head, $issues);
            $isUnchecked = $isUnchecked || $finding->kind === 'not_analysed';
            $findings[] = $finding;
        }

        // Psalm says so itself of the files in fixtures/ and support/ next to the config it read
        if (!$isAnalyzed && !$isUnchecked) {
            $findings[] = self::unchecked('not_analysed', 'Psalm did not analyse this file');
        }

        // another extension can have a scanner of its own, for templates
        if (!$isSupport && !$head->hasCode && strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php') {
            $findings[] = new Finding('no_code', Verdict::Fail, 'The file has no `<?php`, so all of it is text and nothing in it is checked. Start it with `<?php`, or move it out of fixtures/ if it is no test');
        }

        foreach ($isSupport ? [] : AssertTypeCalls::others($plan->snapshot->contents[$file] ?? '') as $line => $name) {
            $findings[] = new Finding('other_assert_type', Verdict::Fail, \sprintf('This calls %s(), which checks nothing here: add `use function Psalm\Testing\assertType;`. If you mean the other function, import it under another name', $name), $line);
        }

        foreach ($isSupport ? $head->requirements : [] as $requirement) {
            $findings[] = new Finding('requires_in_support', Verdict::Fail, 'A `requires` directive works in fixtures only: a support file is always analysed', $requirement->line);
        }

        return new FileResult($file, $isSupport, $head, self::inOrder([...$findings, ...self::sourceProblems($head)]));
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
            $finding = $receipt === null ? null : self::finding($plan, $issue, $receipt, $head);

            if ($finding !== null && $finding->kind !== 'placeholder_marker') {
                $findings[] = $finding;
            }
        }

        foreach ($head->placeholders as ['offset' => $offset, 'call' => $call]) {
            $findings[] = new Finding(
                $call === null ? 'placeholder_marker' : 'placeholder_assert_type',
                Verdict::Fail,
                '`?` is a placeholder, and `psalm-tester bless` fills it only where the fixture is not skipped',
                1 + substr_count($plan->snapshot->contents[$file] ?? '', "\n", 0, $offset),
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
        return $issue->isError && $issue->type === Issue::MISMATCHED_COMMENT && !str_starts_with($issue->message, 'Line ');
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
        usort($findings, static fn(Finding $a, Finding $b): int => [$a->line, $a->column] <=> [$b->line, $b->column]);

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    private static function sourceProblems(FixtureHead $head): array
    {
        return array_map(static fn(array $problem): Finding => new Finding($problem['kind'], Verdict::Fail, $problem['message'], $problem['line']), $head->problems);
    }

    /**
     * @param list<Issue> $others all issues of the file that no marker took
     */
    private static function finding(RunPlan $plan, Issue $issue, Receipt $receipt, FixtureHead $head, array $others = []): Finding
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

        if ($issue->type === Issue::UNCHECKED && str_starts_with($issue->message, 'Only a run of --test without paths ')) {
            return new Finding('whole_suite_marker', Verdict::Unchecked, $issue->message . "\nRun it with --whole-suite.", $issue->line, $issue->column);
        }

        if ($issue->type === Issue::UNCHECKED) {
            // the end of the file is missing, one call, or on Psalm 6 the code after an error. Its start is 1 there, where no call can be
            $isFile = $issue->from <= 1;

            $kind = match (true) {
                $isFile => 'not_analysed',
                str_contains($issue->message, 'assertType()') => 'assert_type_not_analysed',
                default => 'code_not_analysed',
            };

            return new Finding($kind, Verdict::Unchecked, $issue->message, $isFile ? null : $issue->line, $isFile ? null : $issue->column);
        }

        if ($issue->type === Issue::MISMATCHED_TYPE) {
            if (\count($calls) !== 1) {
                return new Finding('assert_type_conflict', Verdict::Fail, $issue->message, $issue->line, $issue->column, ['actual' => array_column($calls, 'actual')]);
            }

            ['expected' => $expected, 'actual' => $actual, 'suggested_type' => $suggested] = $calls[0];
            $kind = 'assert_type';
            $verdict = 'invalid';
            $message = $issue->message;

            if ($expected === '?') {
                $kind = 'placeholder_assert_type';
                $verdict = 'placeholder';
                $message = '`?` is a placeholder for `psalm-tester bless`: Psalm inferred ' . ($suggested ?? (string) $actual);
            } elseif ($expected !== null && $actual !== null && str_starts_with($issue->message, 'Expected ')) {
                $verdict = 'different';
                $message = 'expected ' . $expected . ', Psalm inferred ' . $actual;

                // both would read the same
                if ($expected === $actual && $suggested !== null) {
                    $message .= '. A name without a leading `\` is relative to the namespace here: write ' . $suggested;
                }
            }

            return new Finding($kind, Verdict::Fail, $message, $issue->line, $issue->column, ['verdict' => $verdict, 'expected' => $expected, 'actual' => $actual]);
        }

        if (preg_match('/^Line (\d+) has no \(other\) error: (\w+)(?: "(.*)")?$/s', $issue->message, $match) === 1) {
            $same = array_filter($receipt->issues, static fn(Issue $other): bool => $other->file === $issue->file && $other->line === (int) $match[1] && $other->type === $match[2]);
            $infos = array_filter($same, static fn(Issue $other): bool => !$other->isError && str_contains($other->message, $match[3] ?? ''));
            $message = \sprintf('Psalm reported no %s%s%s on line %d', \in_array(true, array_column($same, 'isError'), true) ? 'other ' : '', $match[2], isset($match[3]) ? ' "' . $match[3] . '"' : '', (int) $match[1]);

            // the marker may be on the wrong line of a statement
            $elsewhere = array_filter($others, static fn(Issue $other): bool => $other->isError && $other->line !== (int) $match[1] && $other->type === $match[2] && str_contains($other->message, $match[3] ?? ''));

            return new Finding(
                'missing_issue',
                Verdict::Fail,
                match (true) {
                    $match[2] === 'ParseError' => 'A ParseError cannot be expected: Psalm may have missed other code of the file',
                    $infos !== [] => \sprintf('Psalm reported %s as info on line %d, and a marker takes errors only', $match[2], (int) $match[1]),
                    $elsewhere !== [] => \sprintf('%s, but one on line %s that no comment expects', $message, implode(' and ', array_unique(array_column($elsewhere, 'line')))),
                    default => $message . self::hint($plan, $issue),
                },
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

    /**
     * A marker outside of the selected fixtures can be about an error that one left out causes.
     */
    private static function hint(RunPlan $plan, Issue $issue): string
    {
        return $plan->isScoped() && $issue->type === Issue::MISMATCHED_COMMENT && !\in_array($issue->file, $plan->selection->fixtures, true) && !self::isMalformedMarker($issue)
            ? ' (if a fixture that is not selected causes it, run with --whole-suite)'
            : '';
    }

    private static function outside(RunPlan $plan, Issue $issue): Finding
    {
        return new Finding(
            $issue->type === Issue::UNCHECKED ? 'unchecked_outside' : 'issue_outside',
            $issue->type === Issue::UNCHECKED ? Verdict::Unchecked : Verdict::Fail,
            $issue->type . ': ' . $issue->message . self::hint($plan, $issue),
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
     * @return array{string, int, int, string, string}
     */
    private static function order(Issue $issue): array
    {
        return [$issue->file, $issue->line, $issue->column, $issue->type, $issue->message];
    }
}
