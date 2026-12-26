<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use Psalm\Tester\Requirement\Requirement;

/**
 * What the source of a fixture says to the tester, apart from what `psalm --test` reads in it.
 *
 * The title is the `//` comment on the line of the first `<?php`. More `//` lines before the first statement are the
 * description, and `// psalm-tester: requires ...` lines there are the requirements; `declare(...);` may come first.
 *
 * @psalm-type Problem = array{kind: non-empty-string, line: int, message: string}
 * @psalm-type Placeholder = array{line: int, offset: int, length: int, call: ?int}
 */
final readonly class FixtureHead
{
    /** Issues that depend on code outside the analysed files, which a scoped run cannot check */
    public const WHOLE_SUITE_ISSUE = '(?:(?:Possibly)?Unused(?:Class|Method|Property|Constructor|ReturnValue)|PossiblyUnusedParam|ClassMustBeFinal)';

    private const ASSERT_TYPE = 'psalm\testing\asserttype';

    /**
     * @param list<Requirement> $requirements
     * @param bool $hasExpectation it has an `error:` comment or names assertType
     * @param list<array{line: int, type: string}> $wholeSuiteMarkers markers of kinds WHOLE_SUITE_ISSUE lists, at the line of their comment
     * @param list<Placeholder> $placeholders the `?` of an `error: ?` comment, at the line of code it is about (0: none), and the `'?'` of an assertType() call, with the offset of the call
     * @param list<Problem> $problems what is wrong with the source, whether it is analysed or not
     */
    public function __construct(
        public string $title = '',
        public string $description = '',
        public array $requirements = [],
        public bool $hasExpectation = false,
        public array $wholeSuiteMarkers = [],
        public array $placeholders = [],
        public array $problems = [],
    ) {}

    public static function parse(string $contents): self
    {
        $title = '';
        $description = [];
        $requirements = [];
        $hasExpectation = false;
        $wholeSuiteMarkers = [];
        $placeholders = [];
        $problems = [];
        $openTagLine = null;
        /** @var list<Placeholder> $pending those in comments above the next line of code */
        $pending = [];
        // the directives' window: closed by the first statement but `declare(...);`
        $isOpen = true;
        $isDeclare = false;
        $tokens = \PhpToken::tokenize($contents);
        /** @var array<string, true> $names what assertType is called here */
        $names = ['asserttype' => true];

        foreach ($tokens as $i => $token) {
            if ($token->id === \T_OPEN_TAG) {
                $openTagLine ??= $token->line;

                continue;
            }

            if ($token->id === \T_WHITESPACE) {
                continue;
            }

            if ($token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $isLine = !\str_starts_with($token->text, '/*');

                if (\preg_match('~^(?://|#|/\*+)\s*psalm-tester:(.*)$~s', $token->text, $match) === 1) {
                    $requirement = match (true) {
                        !$isLine => 'a directive is a `//` or `#` comment line, not a block comment',
                        !$isOpen || $isDeclare => 'a directive goes before the first statement (after `declare(...);` if there is one)',
                        default => Requirement::parse(\trim($match[1]), $token->line),
                    };

                    if ($requirement instanceof Requirement) {
                        $requirements[] = $requirement;
                    } else {
                        $problems[] = ['kind' => 'malformed_directive', 'line' => $token->line, 'message' => 'Malformed directive: ' . $requirement];
                    }
                } elseif ($isLine && \preg_match('~^(//|#)\s*error:(.*)$~s', $token->text, $match) === 1) {
                    $hasExpectation = true;
                    $types = (string) \preg_replace('/"[^"]*"/', '', $match[2]);
                    \preg_match_all('/\b' . self::WHOLE_SUITE_ISSUE . '\b/', $types, $found);

                    foreach ($found[0] as $type) {
                        $wholeSuiteMarkers[] = ['line' => $token->line, 'type' => $type];
                    }

                    if (\trim($match[2]) === '?') {
                        $isAlone = \trim((string) \strrchr("\n" . \substr($contents, 0, $token->pos), "\n")) === '';
                        $placeholder = ['line' => $isAlone ? 0 : $token->line, 'offset' => $token->pos + (int) \strrpos($token->text, '?'), 'length' => 1, 'call' => null];

                        if ($isAlone) {
                            $pending[] = $placeholder;
                        } else {
                            $placeholders[] = $placeholder;
                        }
                    }
                } elseif (MarkerLint::isNearMiss($token->text)) {
                    $problems[] = [
                        'kind' => 'near_miss_marker',
                        'line' => $token->line,
                        'message' => 'This looks like an expected error, but Psalm does not read it as one: write `// error: IssueType "text"`, or reword it',
                    ];
                } elseif ($openTagLine === $token->line && $title === '' && \str_starts_with($token->text, '//')) {
                    $title = \trim(\substr($token->text, 2));
                } elseif ($isOpen && \str_starts_with($token->text, '//')) {
                    $description[] = \trim(\substr($token->text, 2));
                }

                continue;
            }

            if ($token->id !== \T_INLINE_HTML) {
                foreach ($pending as $placeholder) {
                    $placeholders[] = ['line' => $token->line] + $placeholder;
                }

                $pending = [];
            }

            if ($isDeclare) {
                // `declare(...) {` starts the code
                $isDeclare = $token->text !== ';' && $token->text !== '{' && $token->text !== ':';
                $isOpen = $token->text !== '{' && $token->text !== ':';
            } elseif ($token->id === \T_DECLARE && $isOpen) {
                $isDeclare = true;
            } else {
                $isOpen = false;
            }

            if ($token->id === \T_CONSTANT_ENCAPSED_STRING) {
                $string = \strtolower(\ltrim(\str_replace('\\\\', '\\', \substr($token->text, 1, -1)), '\\'));

                if ($string === self::ASSERT_TYPE) {
                    $problems[] = [
                        'kind' => 'assert_type_in_string',
                        'line' => $token->line,
                        'message' => 'Psalm may miss a call through a string that names Psalm\Testing\assertType: call it by its name',
                    ];
                }

                continue;
            }

            if (!$token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE])) {
                continue;
            }

            $name = \strtolower(\substr((string) \strrchr('\\' . $token->text, '\\'), 1));

            if (!isset($names[$name])) {
                continue;
            }

            $hasExpectation = true;
            $next = self::next($tokens, $i);

            if ($next !== null && $tokens[$next]->id === \T_AS) {
                $alias = self::next($tokens, $next);
                $names[\strtolower($tokens[$alias ?? $next]->text)] = true;
            } elseif ($next !== null && $tokens[$next]->text === '(' && ($placeholder = self::placeholder($tokens, $next)) !== null) {
                $placeholders[] = ['line' => $token->line, 'offset' => $placeholder->pos, 'length' => \strlen($placeholder->text), 'call' => $token->pos];
            }
        }

        return new self($title, \implode("\n", $description), $requirements, $hasExpectation, $wholeSuiteMarkers, [...$placeholders, ...$pending], $problems);
    }

    /**
     * The literal `'?'` given as the first or the `expected:` argument of a call.
     *
     * @param array<int, \PhpToken> $tokens
     */
    private static function placeholder(array $tokens, int $open): ?\PhpToken
    {
        $depth = 0;
        $isExpected = true;

        for ($i = $open; $i !== null; $i = self::next($tokens, $i)) {
            $text = $tokens[$i]->text;

            if ($isExpected && $depth === 1 && ($text === "'?'" || $text === '"?"')) {
                $end = self::next($tokens, $i);

                return $end !== null && ($tokens[$end]->text === ',' || $tokens[$end]->text === ')') ? $tokens[$i] : null;
            }

            $depth += match (true) {
                \in_array($text, ['(', '[', '{', '#[', '${'], true) => 1,
                \in_array($text, [')', ']', '}'], true) => -1,
                default => 0,
            };

            if ($depth === 0) {
                return null;
            }

            $isExpected = $i === $open || $text === 'expected' || ($isExpected && $text === ':');
        }

        return null;
    }

    /**
     * The next token that is neither whitespace nor a comment.
     *
     * @param array<int, \PhpToken> $tokens
     */
    private static function next(array $tokens, int $i): ?int
    {
        while (isset($tokens[++$i])) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }
}
