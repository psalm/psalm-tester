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

    /** The notes on what nothing read that are printed */
    private const UNREAD = 10;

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
        $out = self::header($result) . "\n" . self::libraries($result) . "\n";

        if ($this->isVerbose && $result->notes !== []) {
            $out .= implode("\n", $result->notes) . "\n\n";
        }

        foreach ($result->suites as $suite) {
            $out .= $this->problems($suite, $result->root);

            foreach ($suite->files as $file) {
                $out .= $this->file($suite, $file, $result->root);
            }
        }

        return self::printable($out . $this->suites($result) . "\n" . self::unread($result) . $this->summary($result));
    }

    /**
     * A text for a terminal: control characters of a fixture or of Psalm are shown, so that they cannot hide a part of it.
     */
    public static function printable(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0B-\x1F\x7F]|\xC2([\x80-\x9F])'
                // the bytes 80 to 9F are control characters too where they are no part of a UTF-8 character
                . '|(?:[\xC2-\xDF]|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]|\xED[\x80-\x9F]|\xF0[\x90-\xBF][\x80-\xBF]|[\xF1-\xF3][\x80-\xBF]{2}|\xF4[\x80-\x8F][\x80-\xBF])[\x80-\xBF](*SKIP)(*FAIL)'
                . '|[\x80-\x9F]/',
            static fn(array $match): string => \sprintf(isset($match[1]) ? '\u{%X}' : '\x%02X', \ord($match[1] ?? $match[0])),
            $text,
        );
    }

    private static function header(RunResult $result): string
    {
        $scoped = array_filter($result->suites, static fn(SuiteResult $suite): bool => $suite->plan->isScoped());
        $versions = \sprintf('psalm-tester %s, Psalm %s', InstalledVersions::getPrettyVersion('psalm/tester') ?? 'dev', $result->versions->packages['vimeo/psalm'] ?? $result->psalm)
            . ($result->versions === null ? '' : ', PHP ' . $result->versions->php);

        if ($scoped !== []) {
            return $versions . ', scoped: ' . implode(', ', array_map(
                static fn(SuiteResult $suite): string => \sprintf('%d of %d fixtures of %s', \count($suite->plan->selection->fixtures), \count($suite->plan->suite->fixtures), Files::relative($suite->plan->suite->directory, $result->root)),
                $scoped,
            ));
        }

        return \sprintf(
            '%s, %s, %s',
            $versions,
            self::count(\count($result->suites), 'suite'),
            self::count(array_sum(array_map(static fn(SuiteResult $suite): int => \count($suite->plan->selection->fixtures), $result->suites)), 'fixture'),
        );
    }

    /**
     * A line with what the results depend on beside Psalm and PHP, packages of one vendor and version together.
     */
    private static function libraries(RunResult $result): string
    {
        $groups = [];

        foreach ($result->versions->named ?? [] as $name) {
            [$vendor, $package] = explode('/', $name, 2) + [1 => ''];
            $groups[$vendor . ' ' . ($result->versions->packages[$name] ?? '')][] = $package;
        }

        $texts = [];

        foreach ($groups as $group => $packages) {
            [$vendor, $version] = explode(' ', $group, 2) + [1 => ''];
            $texts[] = $vendor . '/' . (\count($packages) === 1 ? $packages[0] : '{' . implode(', ', $packages) . '}') . ' ' . $version;
        }

        return $texts === [] ? '' : 'With ' . implode(', ', $texts) . "\n";
    }

    private static function unread(RunResult $result): string
    {
        if ($result->unread === []) {
            return '';
        }

        $places = [];

        foreach (\array_slice($result->unread, 0, self::UNREAD) as $note) {
            $places[$note->message][] = '  ' . Files::relative($note->text('file'), $result->root) . ($note->line === null ? '' : ':' . $note->line);
        }

        $lines = [];

        foreach ($places as $message => $of) {
            $lines = [...$lines, $message . ':', ...$of];
        }

        if (\count($result->unread) > self::UNREAD) {
            $lines[] = \sprintf('... and %d more: see --format=json', \count($result->unread) - self::UNREAD);
        }

        return self::title(null, 'These look like expectations, and nothing checked them. The exit code does not count them.') . self::indent(implode("\n", $lines)) . "\n";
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

        uasort($groups, static fn(array $a, array $b): int => \count($b) <=> \count($a));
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
            $lines[] = \sprintf('... and %d more: see --format=json', array_sum(array_map('count', \array_slice($groups, self::GROUPS))));
        }

        return $out . self::title(Verdict::worst(array_filter(array_column($outside, 'verdict'))), Files::relative($suite->plan->suite->directory, $root))
            . self::indent("Errors outside the files of the suite:\n" . implode("\n", $lines)) . "\n";
    }

    private function file(SuiteResult $suite, FileResult $file, string $root): string
    {
        $mistakes = $file->mistakes();
        $isProblem = $file->verdict->exitCode() !== 0;

        // what is wrong with the whole run is said once
        if (($isProblem && $mistakes === []) || (!$isProblem && !$this->isVerbose) || !$suite->displays($file)) {
            return '';
        }

        $others = $this->isVerbose ? array_filter($file->findings, static fn(Finding $finding): bool => $finding->verdict === null || $finding->verdict === Verdict::Skipped) : [];

        $path = Files::relative($file->file, $root);
        $out = self::title($file->verdict, $path) . ($file->head->title === '' ? '' : '      ' . $file->head->title . "\n");
        $lines = explode("\n", $suite->plan->snapshot->contents[$file->file] ?? '');

        foreach ([...$mistakes, ...$others] as $finding) {
            $out .= $finding->line === null
                ? self::indent($finding->message)
                : self::excerpt($path, $finding->line, $finding->column, $lines[$finding->line - 1] ?? '', $finding->message);
        }

        return $out . "\n";
    }

    private static function excerpt(string $path, int $line, ?int $column, string $source, string $message): string
    {
        $source = rtrim($source, "\r");
        $gutter = str_repeat(' ', \strlen((string) $line) + 4);
        // tabs stay tabs, so that the mark is under its column
        $before = self::printable(substr($source, 0, max(0, ($column ?? 1) - 1)));
        // by the byte where it is no UTF-8
        $before = preg_replace('/[^\t]/u', ' ', $before) ?? (string) preg_replace('/[^\t]/', ' ', $before);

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
            str_replace("\n", "\n" . $gutter . ' | ' . $before . '  ', $message),
        );
    }

    private function suites(RunResult $result): string
    {
        $isPassed = static fn(SuiteResult $suite): bool => $suite->verdict === Verdict::Pass;
        $passed = \count(array_filter($result->suites, $isPassed));
        $areCollapsed = !$this->isVerbose && $result->verdict() !== Verdict::Pass && $passed > self::PASSED_SUITES;
        $names = array_map(static fn(SuiteResult $suite): string => Files::relative($suite->plan->suite->directory, $result->root), $result->suites);
        $width = max(array_map('strlen', $names));
        $out = '';

        foreach ($result->suites as $i => $suite) {
            if ($areCollapsed && $isPassed($suite)) {
                continue;
            }

            $out .= \sprintf("%s  %s  %.1f s\n", str_pad($names[$i], $width), self::counts([$suite]), $suite->seconds);
            $reasons = array_count_values(array_column($suite->plan->skipped, 'reason'));
            ksort($reasons);

            foreach ($reasons as $reason => $count) {
                $out .= \sprintf("  %d skipped: %s\n", $count, $reason);
            }

            $hidden = \count(array_filter($suite->files, static fn(FileResult $file): bool => $file->verdict->exitCode() !== 0 && !$suite->displays($file)));

            if ($hidden > 0) {
                $out .= \sprintf("  %s that did not pass not shown: run without the path\n", self::count($hidden, 'fixture'));
            }
        }

        return $out . ($areCollapsed ? \sprintf("(%d more suites passed)\n", $passed) : '');
    }

    private function summary(RunResult $result): string
    {
        $verdict = $result->verdict();
        $scoped = array_values(array_filter($result->suites, static fn(SuiteResult $suite): bool => $suite->plan->isScoped()));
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
            $left = array_sum(array_map(static fn(SuiteResult $suite): int => \count($suite->plan->unselected), $scoped));
            $out .= \sprintf(
                " %s not analysed: run `%s run %s` before pushing.\n",
                self::count($left, 'fixture') . ($left === 1 ? ' was' : ' were'),
                $this->program,
                implode(' ', array_map(static fn(SuiteResult $suite): string => Files::relative($suite->plan->suite->directory, $result->root), $scoped)),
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
            $count = array_sum(array_map(static fn(SuiteResult $suite): int => $suite->count($verdict), $suites));

            if ($count > 0 || $name === 'passed') {
                $counts[] = $count . ' ' . $name;
            }
        }

        return implode(', ', $counts);
    }

    private static function title(?Verdict $verdict, string $name): string
    {
        return str_pad(strtoupper($verdict === null ? 'note' : $verdict->value), 4) . '  ' . $name . "\n";
    }

    private static function indent(string $text): string
    {
        return '  ' . str_replace("\n", "\n  ", rtrim($text)) . "\n";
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
        $parts = explode('/', $path);

        return match (true) {
            str_starts_with($path, '/') => \dirname($path),
            $parts[0] === 'vendor' && \count($parts) > 3 => implode('/', \array_slice($parts, 0, 3)),
            default => $parts[0],
        };
    }
}
