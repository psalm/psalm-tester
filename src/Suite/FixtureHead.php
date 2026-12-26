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
 * @psalm-type Placeholder = array{first_line: int, line: int, offset: int, length: int, call: ?int}
 */
final readonly class FixtureHead
{
    /** Issues that depend on code outside the analysed files, which a scoped run cannot check */
    public const WHOLE_SUITE_ISSUE = '(?:(?:Possibly)?Unused(?:Class|Method|Property|Constructor|ReturnValue)|PossiblyUnusedParam|ClassMustBeFinal)';

    /**
     * @param list<Requirement> $requirements
     * @param bool $hasMarker it has an `error:` comment
     * @param list<array{line: int, type: string}> $wholeSuiteMarkers markers of kinds WHOLE_SUITE_ISSUE lists, at the line of their comment
     * @param list<Placeholder> $placeholders the `?` of an `error: ?` comment, at the line of code it is about (0: none) with the docblock before it, and the `'?'` of an assertType() call, with the offset of the call
     * @param list<Problem> $problems what is wrong with the source, whether it is analysed or not
     */
    public function __construct(
        public string $title = '',
        public string $description = '',
        public array $requirements = [],
        public bool $hasMarker = false,
        public array $wholeSuiteMarkers = [],
        public array $placeholders = [],
        public array $problems = [],
    ) {}

    public static function parse(string $contents): self
    {
        $title = '';
        $description = [];
        $requirements = [];
        $hasMarker = false;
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

        foreach ($tokens as $token) {
            if ($token->id === \T_OPEN_TAG) {
                $openTagLine ??= $token->line;

                continue;
            }

            if ($token->id === \T_WHITESPACE) {
                continue;
            }

            if ($token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                if ($token->id === \T_DOC_COMMENT) {
                    foreach ($pending as $i => $placeholder) {
                        $pending[$i]['first_line'] = $placeholder['first_line'] === 0 ? $token->line : $placeholder['first_line'];
                    }
                }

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
                    $hasMarker = true;
                    $types = (string) \preg_replace('/"[^"]*"/', '', $match[2]);
                    \preg_match_all('/\b' . self::WHOLE_SUITE_ISSUE . '\b/', $types, $found);

                    foreach ($found[0] as $type) {
                        $wholeSuiteMarkers[] = ['line' => $token->line, 'type' => $type];
                    }

                    if (\trim($match[2]) === '?') {
                        $isAlone = \trim((string) \strrchr("\n" . \substr($contents, 0, $token->pos), "\n")) === '';
                        $line = $isAlone ? 0 : $token->line;
                        $placeholder = ['first_line' => $line, 'line' => $line, 'offset' => $token->pos + (int) \strrpos($token->text, '?'), 'length' => 1, 'call' => null];

                        if ($isAlone) {
                            $pending[] = $placeholder;
                        } else {
                            $placeholders[] = $placeholder;
                        }
                    }
                } elseif ($openTagLine === $token->line && $title === '' && \str_starts_with($token->text, '//')) {
                    $title = \trim(\substr($token->text, 2));
                } elseif ($isOpen && \str_starts_with($token->text, '//')) {
                    $description[] = \trim(\substr($token->text, 2));
                }

                continue;
            }

            if ($token->id !== \T_INLINE_HTML) {
                foreach ($pending as $placeholder) {
                    $firstLine = $placeholder['first_line'] === 0 ? $token->line : $placeholder['first_line'];
                    $placeholders[] = ['first_line' => $firstLine, 'line' => $token->line] + $placeholder;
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

                if ($string === AssertTypeCalls::FUNCTION) {
                    $problems[] = [
                        'kind' => 'assert_type_in_string',
                        'line' => $token->line,
                        'message' => 'Psalm may miss a call through a string that names Psalm\Testing\assertType: call it by its name',
                    ];
                }
            }
        }

        $placeholders = [...$placeholders, ...$pending];

        // most fixtures have none, and need no parser
        foreach (\preg_match('/[\'"]\?[\'"]/', $contents) === 1 ? AssertTypeCalls::find($contents) : [] as ['line' => $line, 'offset' => $call, 'placeholder' => $placeholder]) {
            if ($placeholder !== null) {
                $placeholders[] = $placeholder + ['first_line' => $line, 'line' => $line, 'call' => $call];
            }
        }

        \usort($placeholders, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return new self($title, \implode("\n", $description), $requirements, $hasMarker, $wholeSuiteMarkers, $placeholders, $problems);
    }
}
