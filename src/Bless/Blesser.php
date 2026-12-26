<?php

declare(strict_types=1);

namespace Psalm\Tester\Bless;

use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\ReportedIssue;
use Psalm\Tester\Verdict\SuiteResult;

/**
 * Fills the placeholders of a fixture with what Psalm found: `assertType('?', $x)` with the type of `$x`, `// error: ?`
 * with the errors of its line that no other marker takes.
 *
 * @psalm-import-type Placeholder from FixtureHead
 */
final class Blesser
{
    /** An item of a marker as Psalm reads it (TestRun::ITEM) */
    private const ITEM = '\s*([A-Za-z_]\w*)(?:\s+"((?:(?!"\s*(?:,|$)).)+)")?\s*';

    public static function bless(SuiteResult $suite, FileResult $file): Blessing
    {
        $edits = [];
        $problems = [];
        $lines = \array_count_values(\array_column(\array_filter($file->head->placeholders, static fn(array $placeholder): bool => $placeholder['call'] === null), 'line'));

        foreach ($file->head->placeholders as $placeholder) {
            ['first_line' => $firstLine, 'line' => $line, 'call' => $call] = $placeholder;

            if ($call === null && ($lines[$line] ?? 0) > 1) {
                $problems[$line] = 'several `error: ?` comments are about this line, which cannot tell their errors apart: leave one';

                continue;
            }

            try {
                $edits[] = new Edit(
                    $placeholder['offset'],
                    $placeholder['length'],
                    $call === null ? self::items($suite, $file->file, $firstLine, $line) : self::type($suite, $file->file, $call),
                );
            } catch (\DomainException $e) {
                $problems[$line] = $e->getMessage();
            }
        }

        return new Blessing($edits, $problems);
    }

    /**
     * @throws \DomainException why there is no type to write
     */
    private static function type(SuiteResult $suite, string $file, int $call): string
    {
        $seen = $suite->receipt->calls[$file][$call] ?? [];

        if ($seen === []) {
            throw new \DomainException('Psalm did not analyse this assertType() call');
        }

        if (\count($seen) > 1) {
            throw new \DomainException('Psalm analysed this assertType() call with different types: ' . \implode(', ', \array_column($seen, 'actual')));
        }

        ['actual' => $actual, 'suggested_type' => $type] = $seen[0];

        if ($type === null) {
            throw new \DomainException('the type cannot be written in this scope: ' . ($actual ?? 'Psalm inferred none'));
        }

        // in single quotes: a backslash only counts before another one, a quote or the end
        return "'" . (string) \preg_replace("/\\\\(?=\\\\|'|$)|'/", '\\\\$0', $type) . "'";
    }

    /**
     * @throws \DomainException why there are no items to write
     */
    private static function items(SuiteResult $suite, string $file, int $firstLine, int $line): string
    {
        $errors = \array_filter($suite->issues, static fn(ReportedIssue $reported): bool => $reported->match === 'unexpected' && $reported->isError
            && $reported->issue->file === $file && $reported->issue->line >= $firstLine && $reported->issue->line <= $line);

        if ($errors === []) {
            throw new \DomainException('Psalm reports no error for this `error: ?` comment');
        }

        $items = [];

        foreach ($errors as $reported) {
            $issue = $reported->issue;

            if ($issue->type === 'ParseError') {
                throw new \DomainException('a ParseError cannot be expected');
            }

            $items[] = self::item($issue);
        }

        return \implode(', ', $items);
    }

    private static function item(Issue $issue): string
    {
        // what a line comment can hold; CR and LF only, since a byte of \R can be a part of a UTF-8 character
        $parts = \preg_split('/\r\n|\r|\n|\?>/', $issue->message);
        $text = '';

        foreach ($parts === false ? [] : $parts as $part) {
            $text = \strlen(\trim($part)) > \strlen($text) ? \trim($part) : $text;
        }

        $item = $issue->type . ($text === '' ? '' : ' "' . $text . '"');

        // a text with `",` ends there for Psalm
        return \preg_match('/^' . self::ITEM . '$/s', $item, $match) === 1 && ($match[2] ?? '') === $text ? $item : $issue->type;
    }
}
