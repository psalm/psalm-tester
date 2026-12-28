<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use Psalm\Tester\Requirement\Requirement;

/**
 * What the source of a fixture says to the tester, apart from what `psalm --test` reads in it.
 *
 * The title is the `//` comment on the line of the first `<?php`. More `//` lines before the first statement are the
 * description, and `// psalm-tester: requires ...` lines there are the requirements; `declare(...);` may come first.
 * `// psalm-tester: guard` says that the fixture passes without the plugin too, on purpose (see `psalm-tester prove`).
 *
 * @psalm-type Guard = array{reason: string, line: int}
 * @psalm-type Problem = array{kind: non-empty-string, line: int, message: string}
 * @psalm-type Placeholder = array{first_line: int, line: int, offset: int, length: int, call: ?int}
 */
final readonly class FixtureHead
{
    /**
     * @param list<Requirement> $requirements
     * @param bool $hasMarker it has an `error:` comment
     * @param list<Placeholder> $placeholders the `?` of an `error: ?` comment, at the line of code it is about (0: none) with the docblock before it, and the `'?'` of an assertType() call, with the offset of the call
     * @param list<Problem> $problems what is wrong with the source, whether it is analysed or not
     * @param ?Guard $guard
     */
    public function __construct(
        public string $title = '',
        public string $description = '',
        public array $requirements = [],
        public bool $hasMarker = false,
        public array $placeholders = [],
        public array $problems = [],
        public ?array $guard = null,
    ) {}

    public static function parse(string $contents): self
    {
        $title = '';
        $description = [];
        $requirements = [];
        $guard = null;
        $hasMarker = false;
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
            if ($token->id === T_OPEN_TAG) {
                $openTagLine ??= $token->line;

                continue;
            }

            if ($token->id === T_WHITESPACE) {
                continue;
            }

            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                if ($token->id === T_DOC_COMMENT) {
                    foreach ($pending as $i => $placeholder) {
                        $pending[$i]['first_line'] = $placeholder['first_line'] === 0 ? $token->line : $placeholder['first_line'];
                    }
                }

                $isLine = !str_starts_with($token->text, '/*');

                if (preg_match('~^(?://|#|/\*+)\s*psalm-tester(:|\s+:|\s+requires\b)(.*)$~s', $token->text, $match) === 1) {
                    $requirement = match (true) {
                        $match[1] !== ':' => 'it starts with `psalm-tester:`, without a space before the colon',
                        !$isLine => 'a directive is a `//` or `#` comment line, not a block comment',
                        !$isOpen || $isDeclare => 'a directive goes before the first statement (after `declare(...);` if there is one)',
                        preg_match('/^guard(?:\s+(.+))?$/', trim($match[2]), $words) === 1 => $guard === null
                            ? ['reason' => $words[1] ?? '', 'line' => $token->line]
                            : 'the fixture is a guard already, on line ' . $guard['line'],
                        default => Requirement::parse(trim($match[2]), $token->line),
                    };

                    if ($requirement instanceof Requirement) {
                        $requirements[] = $requirement;
                    } elseif (\is_array($requirement)) {
                        $guard = $requirement;
                    } else {
                        $problems[] = ['kind' => 'malformed_directive', 'line' => $token->line, 'message' => 'Malformed directive: ' . $requirement];
                    }
                } elseif ($isLine && preg_match('~^(//|#)\s*error:(.*)$~s', $token->text, $match) === 1) {
                    $hasMarker = true;

                    if (trim($match[2]) === '?') {
                        $isAlone = trim((string) strrchr("\n" . substr($contents, 0, $token->pos), "\n")) === '';
                        $line = $isAlone ? 0 : $token->line;
                        $placeholder = ['first_line' => $line, 'line' => $line, 'offset' => $token->pos + (int) strrpos($token->text, '?'), 'length' => 1, 'call' => null];

                        if ($isAlone) {
                            $pending[] = $placeholder;
                        } else {
                            $placeholders[] = $placeholder;
                        }
                    }
                } elseif ($openTagLine === $token->line && $title === '' && str_starts_with($token->text, '//')) {
                    $title = trim(substr($token->text, 2));
                } elseif ($isOpen && str_starts_with($token->text, '//')) {
                    $description[] = trim(substr($token->text, 2));
                }

                continue;
            }

            if ($token->id !== T_INLINE_HTML) {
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
            } elseif ($token->id === T_DECLARE && $isOpen) {
                $isDeclare = true;
            } else {
                $isOpen = false;
            }

            if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                // 'x', "x" or b'x'
                $string = strtolower(ltrim(str_replace('\\\\', '\\', substr(ltrim($token->text, 'bB'), 1, -1)), '\\'));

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
        foreach (preg_match('/[\'"]\?[\'"]/', $contents) === 1 ? AssertTypeCalls::find($contents) : [] as ['line' => $line, 'offset' => $call, 'placeholder' => $placeholder]) {
            if ($placeholder !== null) {
                $placeholders[] = $placeholder + ['first_line' => $line, 'line' => $line, 'call' => $call];
            }
        }

        usort($placeholders, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return new self($title, implode("\n", $description), $requirements, $hasMarker, $placeholders, $problems, $guard);
    }
}
