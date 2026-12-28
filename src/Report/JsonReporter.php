<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Psalm\Tester\Files;
use Psalm\Tester\RunResult;
use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\ReportedIssue;
use Psalm\Tester\Verdict\SuiteResult;

/**
 * Everything, for programs. The same run gives the same bytes, however many processes it took: no times.
 */
final readonly class JsonReporter implements Reporter
{
    /** Raised by a change that breaks a reader */
    public const VERSION = 1;

    #[\Override]
    public function render(RunResult $result): string
    {
        return json_encode([
            'version' => self::VERSION,
            'exit' => $result->verdict()->exitCode(),
            'versions' => $result->versions === null ? null : ['php' => $result->versions->php, 'packages' => (object) $result->versions->packages],
            'suites' => array_map(static fn(SuiteResult $suite): array => self::suite($suite, $result->root), $result->suites),
            'unread' => array_map(static fn(Finding $note): array => [
                'kind' => $note->kind,
                'file' => Files::relative($note->text('file'), $result->root),
                'line' => $note->line,
                'message' => $note->message,
            ], $result->unread),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    private static function suite(SuiteResult $suite, string $root): array
    {
        $relative = static fn(string $path): string => Files::relative($path, $root);
        $isInfoOutside = static fn(ReportedIssue $issue): bool => !$issue->isError && $issue->match === 'outside';

        return [
            'suite' => $relative($suite->plan->suite->directory),
            'psalm' => $suite->receipt?->psalm,
            'producer' => $suite->producer,
            'verdict' => $suite->verdict->value,
            'exit' => $suite->verdict->exitCode(),
            'scope' => $suite->plan->isScoped() ? [
                'fixtures' => \count($suite->plan->selection->fixtures),
                'analysed' => \count($suite->plan->fixtures),
                'total' => \count($suite->plan->suite->fixtures),
            ] : null,
            'problems' => array_map(static fn(Finding $problem): array => [
                'verdict' => $problem->verdict?->value,
                'kind' => $problem->kind,
                'file' => $problem->text('file') === '' ? null : $relative($problem->text('file')),
                'line' => $problem->line,
                'message' => $relative($problem->message),
            ], $suite->problems),
            'issues' => array_map(static fn(ReportedIssue $reported): array => [
                'file' => $relative($reported->issue->file),
                'line' => $reported->issue->line,
                'column' => $reported->issue->column,
                'severity' => $reported->isError ? 'error' : 'info',
                'type' => $reported->issue->type,
                'message' => $reported->issue->message,
                'match' => $reported->match,
            ], $suite->issues),
            'notes' => array_map(
                static fn(ReportedIssue $note): string => \sprintf('Info outside the suite\'s files: %s:%d: %s: %s', $relative($note->issue->file), $note->issue->line, $note->issue->type, $note->issue->message),
                array_values(array_filter($suite->issues, $isInfoOutside)),
            ),
            'files' => array_map(static fn(FileResult $file): array => self::file($file, $relative($file->file), $suite->displays($file)), $suite->files),
        ];
    }

    private static function file(FileResult $file, string $path, bool $isDisplayed): array
    {
        $line = static fn(Finding $finding): string => $path . ($finding->line === null ? '' : ':' . $finding->line) . ': ' . $finding->message;

        return [
            'file' => $path,
            'kind' => $file->isSupport ? 'support' : 'fixture',
            'title' => $file->head->title,
            'description' => $file->head->description,
            'verdict' => $file->verdict->value,
            'displayed' => $isDisplayed,
            'reasons' => array_map($line, array_values(array_filter($file->findings, static fn(Finding $finding): bool => $finding->verdict !== null))),
            'notes' => array_map($line, array_values(array_filter($file->findings, static fn(Finding $finding): bool => $finding->verdict === null))),
            'details' => array_map(static fn(Finding $finding): array => [
                'file' => $path,
                'kind' => $finding->kind,
                'line' => $finding->line,
                'column' => $finding->column,
                'message' => $finding->message,
            ] + $finding->data, $file->findings),
        ];
    }
}
