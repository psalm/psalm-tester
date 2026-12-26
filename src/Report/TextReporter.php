<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Composer\InstalledVersions;
use Psalm\Tester\Files;
use Psalm\Tester\RunResult;
use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verdict;

/**
 * What a developer reads: everything that is not a pass, then a line per suite.
 */
final readonly class TextReporter implements Reporter
{
    /** The (issue type, place) groups of errors outside the suite that are printed */
    private const GROUPS = 10;

    /** More passed suites than this are counted when another one did not pass */
    private const PASSED_SUITES = 3;

    /**
     * @param bool $isVerbose also what passed, and the infos
     * @param string $program how the developer called psalm-tester
     */
    public function __construct(
        private bool $isVerbose = false,
        private string $program = 'vendor/bin/psalm-tester',
    ) {}

    #[\Override]
    public function render(RunResult $result): string
    {
        $out = self::header($result) . "\n\n";

        foreach ($result->suites as $suite) {
            $out .= $this->problems($suite, $result->root);

            foreach ($suite->files as $file) {
                $out .= $this->file($suite, $file, $result->root);
            }
        }

        return $out . $this->suites($result) . "\n" . $this->summary($result);
    }

    private static function header(RunResult $result): string
    {
        $scoped = \array_filter($result->suites, static fn(SuiteResult $suite): bool => $suite->plan->isScoped());
        $versions = \sprintf('psalm-tester %s, Psalm %s', InstalledVersions::getPrettyVersion('psalm/tester') ?? 'dev', $result->psalm);

        if ($scoped !== []) {
            return $versions . ', scoped: ' . \implode(', ', \array_map(
                static fn(SuiteResult $suite): string => \sprintf('%d of %d fixtures of %s', \count($suite->plan->selection->fixtures), \count($suite->plan->suite->fixtures), Files::relative($suite->plan->suite->directory, $result->root)),
                $scoped,
            ));
        }

        return \sprintf(
            '%s, %s, %s',
            $versions,
            self::count(\count($result->suites), 'suite'),
            self::count(\array_sum(\array_map(static fn(SuiteResult $suite): int => \count($suite->plan->selection->fixtures), $result->suites)), 'fixture'),
        );
    }

    private function problems(SuiteResult $suite, string $root): string
    {
        $out = '';
        $outside = [];

        foreach ($suite->problems as $problem) {
            if ($problem->kind === 'issue_outside' || $problem->kind === 'unchecked_outside') {
                $outside[] = $problem;
            } else {
                $file = $problem->text('file');
                $place = $file === '' ? '' : Files::relative($file, $root) . ($problem->line === null ? '' : ':' . $problem->line) . ': ';
                $out .= self::title($problem->verdict, Files::relative($suite->plan->suite->directory, $root)) . self::indent($place . Files::relative($problem->message, $root)) . "\n";
            }
        }

        if ($outside === []) {
            return $out;
        }

        $groups = [];

        foreach ($outside as $problem) {
            $groups[$problem->text('type') . ' ' . self::place(Files::relative($problem->text('file'), $root))][] = $problem;
        }

        \uasort($groups, static fn(array $a, array $b): int => \count($b) <=> \count($a));
        $lines = [];

        foreach (\array_slice($groups, 0, self::GROUPS) as $group) {
            $lines[] = \sprintf(
                '%s:%d: %s%s',
                Files::relative($group[0]->text('file'), $root),
                (int) $group[0]->line,
                $group[0]->message,
                \count($group) === 1 ? '' : \sprintf(' (and %d more of this type in %s)', \count($group) - 1, self::place(Files::relative($group[0]->text('file'), $root))),
            );
        }

        if (\count($groups) > self::GROUPS) {
            $lines[] = \sprintf('... and %d more: see --format=json', \array_sum(\array_map('count', \array_slice($groups, self::GROUPS))));
        }

        return $out . self::title(Verdict::worst(\array_filter(\array_column($outside, 'verdict'))), Files::relative($suite->plan->suite->directory, $root))
            . self::indent("Errors outside the files of the suite:\n" . \implode("\n", $lines)) . "\n";
    }

    private function file(SuiteResult $suite, FileResult $file, string $root): string
    {
        $isProblem = $file->verdict === Verdict::Fail || $file->verdict === Verdict::Unchecked;
        $findings = \array_filter($file->findings, fn(Finding $finding): bool => $finding->kind !== 'nothing_proved'
            && ($finding->verdict === Verdict::Fail || $finding->verdict === Verdict::Unchecked || $this->isVerbose));

        // what is wrong with the whole run is said once
        if (($isProblem && $findings === []) || (!$isProblem && !$this->isVerbose) || (!$file->isSupport && !$suite->plan->selection->displays($file->file))) {
            return '';
        }

        $path = Files::relative($file->file, $root);
        $out = self::title($file->verdict, $path) . ($file->head->title === '' ? '' : '      ' . $file->head->title . "\n");
        $lines = \explode("\n", $suite->plan->snapshot->contents[$file->file] ?? '');

        foreach (self::merge(\array_values($findings)) as $finding) {
            $out .= $finding->line === null
                ? self::indent($finding->message)
                : self::excerpt($path, $finding->line, $finding->column, $lines[$finding->line - 1] ?? '', $finding->message);
        }

        return $out . "\n";
    }

    /**
     * An error with another message than its marker expects is one mistake, not a missing and an unexpected error.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function merge(array $findings): array
    {
        foreach ($findings as $i => $missing) {
            if ($missing->kind !== 'missing_issue' || $missing->text('text') === '') {
                continue;
            }

            foreach ($findings as $j => $unexpected) {
                if ($unexpected->kind === 'unexpected_issue' && $unexpected->line === ($missing->data['expected_line'] ?? null) && $unexpected->text('type') === $missing->text('type')) {
                    $findings[$i] = new Finding($missing->kind, $missing->verdict, \sprintf(
                        'the message differs: expected a part "%s", Psalm reported "%s"',
                        $missing->text('text'),
                        $unexpected->text('issue_message'),
                    ), $missing->line, $missing->column);
                    unset($findings[$j]);

                    break;
                }
            }
        }

        return \array_values($findings);
    }

    private static function excerpt(string $path, int $line, ?int $column, string $source, string $message): string
    {
        $source = \rtrim($source, "\r");
        $gutter = \str_repeat(' ', \strlen((string) $line) + 4);
        // tabs stay tabs, so that the mark is under its column
        $before = (string) \preg_replace('/[^\t]/u', ' ', \substr($source, 0, \max(0, ($column ?? 1) - 1)));

        return \sprintf(
            "  %s:%d%s\n    %d | %s\n%s | %s%s%s\n",
            $path,
            $line,
            $column === null ? '' : ':' . $column,
            $line,
            $source,
            $gutter,
            $before,
            $column === null ? '' : '^ ',
            \str_replace("\n", "\n" . $gutter . ' | ' . $before . '  ', $message),
        );
    }

    private function suites(RunResult $result): string
    {
        $isPassed = static fn(SuiteResult $suite): bool => $suite->verdict === Verdict::Pass && $suite->notChecked === [];
        $passed = \count(\array_filter($result->suites, $isPassed));
        $areCollapsed = !$this->isVerbose && $result->verdict() !== Verdict::Pass && $passed > self::PASSED_SUITES;
        $names = \array_map(static fn(SuiteResult $suite): string => Files::relative($suite->plan->suite->directory, $result->root), $result->suites);
        $width = \max(\array_map('strlen', $names));
        $out = '';

        foreach ($result->suites as $i => $suite) {
            if ($areCollapsed && $isPassed($suite)) {
                continue;
            }

            $out .= \sprintf("%s  %s  %.1f s\n", \str_pad($names[$i], $width), self::counts([$suite]), $suite->seconds);
            $reasons = \array_count_values(\array_column($suite->plan->skipped, 'reason'));
            \ksort($reasons);

            foreach ($reasons as $reason => $count) {
                $out .= \sprintf("  %d skipped: %s\n", $count, $reason);
            }

            foreach ($suite->notChecked as $what) {
                $out .= '  not checked in a scoped run: ' . $what . "\n";
            }

            $hidden = \count(\array_filter($suite->files, static fn(FileResult $file): bool => $file->verdict->exitCode() !== 0 && !$file->isSupport && !$suite->plan->selection->displays($file->file)));

            if ($hidden > 0) {
                $out .= \sprintf("  %s that did not pass not shown: run without the path\n", self::count($hidden, 'fixture'));
            }
        }

        return $out . ($areCollapsed ? \sprintf("(%d more suites passed)\n", $passed) : '');
    }

    private function summary(RunResult $result): string
    {
        $verdict = $result->verdict();
        $scoped = \array_values(\array_filter($result->suites, static fn(SuiteResult $suite): bool => $suite->plan->isScoped()));
        $out = \sprintf(
            '%s%s: %s.',
            match ($verdict) {
                Verdict::Fail => 'FAILED',
                Verdict::Unchecked => 'NOT CHECKED',
                default => 'OK',
            },
            $scoped === [] ? '' : ' (scoped)',
            self::counts($result->suites),
        );

        if ($scoped !== []) {
            $left = \array_sum(\array_map(static fn(SuiteResult $suite): int => \count($suite->plan->unselected), $scoped));
            $out .= \sprintf(
                " %s not analysed: run `%s run %s` before pushing.\n",
                self::count($left, 'fixture') . ($left === 1 ? ' was' : ' were'),
                $this->program,
                \implode(' ', \array_map(static fn(SuiteResult $suite): string => Files::relative($suite->plan->suite->directory, $result->root), $scoped)),
            );
        } else {
            $out .= ' ';
        }

        return $out . \sprintf("Exit code %d%s\n", $verdict->exitCode(), $verdict === Verdict::Unchecked ? ': what was not checked is not known to pass.' : '.');
    }

    /**
     * @param array<SuiteResult> $suites
     */
    private static function counts(array $suites): string
    {
        $counts = [];

        foreach (['passed' => Verdict::Pass, 'failed' => Verdict::Fail, 'unchecked' => Verdict::Unchecked, 'skipped' => Verdict::Skipped] as $name => $verdict) {
            $count = \array_sum(\array_map(static fn(SuiteResult $suite): int => $suite->count($verdict), $suites));

            if ($count > 0 || $name === 'passed') {
                $counts[] = $count . ' ' . $name;
            }
        }

        return \implode(', ', $counts);
    }

    private static function title(?Verdict $verdict, string $name): string
    {
        return \str_pad(\strtoupper($verdict === null ? 'note' : $verdict->value), 4) . '  ' . $name . "\n";
    }

    private static function indent(string $text): string
    {
        return '  ' . \str_replace("\n", "\n  ", \rtrim($text)) . "\n";
    }

    private static function count(int $count, string $what): string
    {
        return $count . ' ' . $what . ($count === 1 ? '' : 's');
    }

    /**
     * The Composer package or the top-level directory of a path.
     */
    private static function place(string $path): string
    {
        $parts = \explode('/', $path);

        return match (true) {
            \str_starts_with($path, '/') => \dirname($path),
            $parts[0] === 'vendor' && \count($parts) > 3 => \implode('/', \array_slice($parts, 0, 3)),
            default => $parts[0],
        };
    }
}
