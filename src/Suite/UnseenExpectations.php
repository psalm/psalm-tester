<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use PhpParser\Node\Name;

/**
 * Expectations in a fixture that Psalm takes for something else and says nothing about: text outside of PHP, and calls
 * of the functions that PHPStan has for this.
 *
 * @psalm-import-type Problem from FixtureHead
 */
final class UnseenExpectations
{
    /** A call with an argument, but no method and nothing in an HTML tag, or a marker with an issue type */
    private const IN_TEXT = '~(?<![\w>:$.])assertType\(\s*[^\s)]|(?://|#)\s*error:\s*[A-Z]\w*\s*(?:[",]|$)~m';

    /**
     * @return array<int, Problem> by offset
     */
    public static function find(string $contents): array
    {
        $problems = [];

        foreach (\PhpToken::tokenize($contents) as $token) {
            if ($token->id === T_INLINE_HTML && preg_match(self::IN_TEXT, $token->text, $match, PREG_OFFSET_CAPTURE) === 1) {
                $problems[$token->pos + $match[0][1]] = [
                    'kind' => 'expectation_in_text',
                    'line' => $token->line + substr_count($token->text, "\n", 0, $match[0][1]),
                    'message' => 'Psalm reads no expectation here, since this is text and not PHP: there is no `<?php` before it, or it comes after `?>` or `__halt_compiler();`',
                ];
            }
        }

        foreach (stripos($contents, 'PHPStan') === false ? [] : AssertTypeCalls::functionCalls($contents) as $call) {
            /** @var ?Name $name of a function that is imported or written with its namespace */
            $name = $call->name->getAttribute('resolvedName');

            if ($name !== null && str_starts_with($name->toLowerString(), 'phpstan\testing\\')) {
                $problems[$call->getStartFilePos()] = [
                    'kind' => 'phpstan_call',
                    'line' => $call->getStartLine(),
                    'message' => \sprintf(
                        strtolower($name->getLast()) === 'asserttype'
                            ? 'Psalm does not check %s(): replace this name with `Psalm\Testing\assertType`, here or in the import'
                            : 'Psalm does not check %s(), and has only `Psalm\Testing\assertType()`: use that one, or remove the call',
                        $name->toString(),
                    ),
                ];
            }
        }

        return $problems;
    }
}
