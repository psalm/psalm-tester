<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * Comments that look like an `// error:` marker to a reader and are prose to Psalm. Nobody can be sure what a comment
 * means, so this is for notes, not for verdicts. Those that Psalm itself calls malformed are not here.
 */
final class UnreadComments
{
    /** Issue types with their texts, and nothing after them */
    private const ITEMS = '\\\?(?:\w+\\\)*([A-Z]\w*[a-z]\w*[A-Z]\w*)(?:\s+"[^"]*")?(?:\s*,\s*[A-Z]\w*(?:\s+"[^"]*")?)*\s*(?:\*/|-->)?\s*$';

    /** What Psalm reads, or says is malformed (TestRun::isAttempt()) */
    private const READ = '~^(?://+|#+|/\*[*\s]*)\s*@?(?:(?i:error)\s*:|(?i:errors)\s*:?\s*' . self::ITEMS . ')~';

    /** `// a string, error: InvalidArgument` */
    private const AFTER_TEXT = '~^(.*?)(?<!\w)errors?\s*(?::|：)\s*' . self::ITEMS . '~';

    /** `// expect: InvalidArgument`, `// @psalm-expect InvalidArgument`, `// error => InvalidArgument` */
    private const OTHER_WORDS = '~^[^\w@]*(?:'
        . '@?(?i:psalm[-:]\s*)?(?i:(?:expect(?:s|ed)?|issue|warning)(?:[- ](?:errors?|issues?))?)\s*(?::|：)'
        . '|@?(?i:psalm-(?:expect(?:-error)?|error|issue)|expect-error)\s'
        . '|(?i:errors?)\s*(?:[-=]>|-|→|–|—)'
        . ')\s*' . self::ITEMS . '~';

    /**
     * @return list<int> their lines
     */
    public static function lines(string $contents): array
    {
        if (preg_match('/error|expect|issue|warning/i', $contents) !== 1) {
            return [];
        }

        $lines = [];
        $openTagLine = 0;

        foreach (\PhpToken::tokenize($contents) as $token) {
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO]) && $openTagLine === 0) {
                $openTagLine = $token->line;
            }

            // the title says what the fixture is about in any words
            $isTitle = $token->line === $openTagLine && str_starts_with($token->text, '//');

            if ($isTitle || !$token->is([T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML]) || ($token->id !== T_INLINE_HTML && preg_match(self::READ, $token->text) === 1)) {
                continue;
            }

            foreach (explode("\n", $token->text) as $i => $line) {
                if ($token->id === T_INLINE_HTML ? preg_match('~(?://|#|<!--)\s*error:\s*' . self::ITEMS . '~', $line) === 1 : self::isMeant($line)) {
                    $lines[] = $token->line + $i;
                }
            }
        }

        return $lines;
    }

    private static function isMeant(string $line): bool
    {
        if (preg_match(self::OTHER_WORDS, $line, $match) === 1) {
            return self::isIssue($match[1]);
        }

        if (preg_match(self::AFTER_TEXT, $line, $match) !== 1) {
            return false;
        }

        [, $text, $type] = $match;

        return match (true) {
            // a line of code that somebody turned off, with its marker
            preg_match('~[;{}(),]\s*(?://|#)\s*$~', $text) === 1 => false,
            // `no error: InvalidArgument`
            preg_match('/\b(?:no|not|never|without|nor)\b[^.,;]*$/i', $text) === 1 => false,
            // `fatal error: TypeError` is about PHP; a plugin has issues that Psalm does not know
            default => self::isIssue($type) || preg_match('/(?:Error|Exception)$/', $type) !== 1,
        };
    }

    private static function isIssue(string $type): bool
    {
        return class_exists('Psalm\Issue\\' . $type);
    }
}
