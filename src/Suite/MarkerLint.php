<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * Finds comments that look like an `// error: IssueType` marker and that `psalm --test` ignores without a word. An
 * expectation that vanishes so is a false pass once Psalm stops reporting the error. The comments Psalm itself calls
 * malformed (`// Error: X`, `// error: A B`, a block comment that starts with `error:`) are not found here.
 */
final class MarkerLint
{
    /** What a marker lists: issue types, each with an optional text */
    private const ITEMS = '[A-Z]\w*(?:\s+"[^\r\n]*")?(?:\s*,\s*[A-Z]\w*(?:\s+"[^\r\n]*")?)*';

    /** An issue type of two words at least (UndefinedFunction) or one with a text: not the start of a sentence */
    private const CLEAR_ITEM = '[A-Z]\w*(?:[a-z][A-Z]|\s+")';

    /**
     * @param string $comment the whole comment token
     * @return ?int the line in the comment, from 0, of the first near miss
     */
    public static function find(string $comment): ?int
    {
        if (\preg_match('~^(?://|#|/\*+)\s*error:~i', $comment) === 1) {
            return null;
        }

        foreach (\explode("\n", $comment) as $i => $line) {
            $text = \trim((string) \preg_replace(['~^\s*(?:/{2,}|#+|/?\*+(?!/))\s*~', '~\s*\*+/\s*$~'], '', $line));

            if ($text !== '' && self::isNearMiss($text)) {
                return $i;
            }
        }

        return null;
    }

    private static function isNearMiss(string $text): bool
    {
        // `error:` on a later line of a block comment, where it may be prose
        if (\preg_match('~^error:~i', $text) === 1) {
            return \preg_match('~^error:\s*' . self::ITEMS . '$~i', $text) === 1;
        }

        // error@-2: X, error(info): X, errors: X, error : X
        if (\preg_match('~^errors?\s*(?:[@(\[{+\d][^:]*)?:~i', $text) === 1) {
            return true;
        }

        // error UndefinedFunction, error => Foo "text"
        if (\preg_match('~^(?i:errors?)\b\s*[^\w\s:]{0,2}\s*(?=' . self::CLEAR_ITEM . ')' . self::ITEMS . '$~', $text) === 1) {
            return true;
        }

        // eror: X, @error: X, info: X
        if (\preg_match('~^@?(\w+)\s*:\s*' . self::ITEMS . '$~', $text, $match) !== 1) {
            return false;
        }

        $word = \strtolower($match[1]);

        return $word === 'info' || $word === 'warning' || ($word[0] === 'e' && \levenshtein($word, 'error') <= 2);
    }
}
