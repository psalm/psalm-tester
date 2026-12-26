<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * Finds comments that are meant as an `// error: IssueType` marker and that Psalm up to 7.53 ignores without a word. An
 * expectation that vanishes so is a false pass once Psalm stops reporting the error.
 *
 * The rules are those of later versions, which report such a comment themselves (vimeo/psalm#18592, #18593 and #18594,
 * `TestRun::isAttempt()`), so that a fixture means the same with each.
 */
final class MarkerLint
{
    /** An item with a type that starts with a capital letter, as those of all issues do */
    private const ITEM = '\s*[A-Z]\w*(?:\s+"(?:(?!"\s*(?:,|\*/|$)).)+")?\s*';

    /** A word, maybe a position or a condition (`@-2`, `+1`, `(PHP 8)`), maybe a separator, and nothing but items */
    private const ATTEMPT = '~^(?://+|#+|/\*[*\s]*)\s*@?(\w++)\s*(?:[@+][^\s:]*|-?\d+|\([^)]*\)|\[[^]]*\])?'
        . '\s*([:;=]?)(' . self::ITEM . '(?:,' . self::ITEM . ')*)(?:\*/)?$~s';

    /**
     * @param string $comment the whole comment token
     */
    public static function isNearMiss(string $comment): bool
    {
        // every version reads these, or calls them malformed
        if (\preg_match('~^(?://|#|/\*+)\s*error:~i', $comment) === 1 || \preg_match(self::ATTEMPT, $comment, $attempt) !== 1) {
            return false;
        }

        [, $word, $separator, $items] = $attempt;
        $lower = \strtolower($word);

        // `Error Handling` is a heading, `Error InvalidArgument` and `Error Trace, InvalidArgument` are not
        if ($separator === '' && $word !== $lower && \preg_match('/^\s*(?![A-Z]\w*[a-z]\w*[A-Z])\w+\s*$/', $items) === 1) {
            return false;
        }

        // `err = ENOENT` assigns a constant, `err = InvalidArgument` doesn't
        if (($separator === '=' || $separator === ';') && $lower !== 'error' && \preg_match('/^[^"]*[A-Z]\w*[a-z]\w*[A-Z]/', $items) !== 1) {
            return false;
        }

        $typos = \levenshtein($lower, 'error');

        // other words are two letters off too: `errno`, `mirror`, `arrow`, `prior`
        return $typos <= 1 || ($typos === 2 && $lower !== 'errno' && ($lower[0] === 'e' || $lower[0] === 'r'));
    }
}
