<?php

declare(strict_types=1);

namespace Psalm\Tester\Requirement;

use Composer\Semver\VersionParser;

/**
 * What a `// psalm-tester: requires ...` directive asks of the project.
 *
 * @psalm-type Kind = 'php'|'extension'|'package'|'class'|'interface'|'trait'|'enum'
 */
final readonly class Requirement
{
    /** A Composer package name, as Composer validates it */
    private const PACKAGE = '[a-z0-9](?:[_.-]?[a-z0-9]+)*/[a-z0-9](?:(?:[_.]|-{1,2})?[a-z0-9]+)*';
    private const NAME = '[A-Za-z_\x80-\xff][\w\x80-\xff]*';

    /**
     * @param Kind $kind
     * @param int $line of the directive
     */
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $constraint = null,
        public int $line = 0,
    ) {}

    /**
     * @param string $directive the text after `psalm-tester:`
     * @return self|string the requirement, or what is wrong with the directive
     */
    public static function parse(string $directive, int $line): self|string
    {
        if (preg_match('//u', $directive) !== 1) {
            return 'it is not valid UTF-8';
        }

        if (preg_match('/^requires\s+(class|interface|trait|enum)\s+\\\?(' . self::NAME . '(?:\\\\' . self::NAME . ')*)$/', $directive, $match) === 1) {
            /** @var 'class'|'interface'|'trait'|'enum' $kind */
            $kind = $match[1];

            return new self($kind, $match[2], null, $line);
        }

        if (preg_match('~^requires\s+(php|ext-[A-Za-z0-9_]+(?:-[A-Za-z0-9_]+)*|' . self::PACKAGE . ')(?:\s+(.+))?$~', $directive, $match) !== 1) {
            return 'expected `psalm-tester: requires vendor/package [constraint]`, `requires php <constraint>`, `requires ext-<name> [constraint]` or `requires class|interface|trait|enum Name`';
        }

        $name = $match[1];
        $constraint = isset($match[2]) ? trim($match[2]) : null;

        if ($name === 'php' && $constraint === null) {
            return 'expected `psalm-tester: requires php <constraint>`';
        }

        try {
            $constraint === null || (new VersionParser())->parseConstraints($constraint);
        } catch (\UnexpectedValueException $e) {
            return 'not a Composer version constraint: ' . $e->getMessage();
        }

        $problem = $constraint === null ? null : self::shortVersion($constraint);

        if ($problem !== null) {
            return $problem;
        }

        return match (true) {
            $name === 'php' => new self('php', $name, $constraint, $line),
            str_contains($name, '/') => new self('package', $name, $constraint, $line),
            default => new self('extension', substr($name, 4), $constraint, $line),
        };
    }

    /**
     * Composer reads 8.3 as 8.3.0. So `8.3` and `<=8.3` do not hold on 8.3.1, where the fixture would be skipped and
     * nobody would notice. In a range `8.2 - 8.3` it means all of 8.3, and Composer does not use the alias in
     * `>=8.3 as 8.4`.
     */
    private static function shortVersion(string $constraint): ?string
    {
        $constraint = (string) preg_replace(['/\s+as\s+\S+/', '/\S+\s+-\s+\S+/', '/([<>=!^~])\s+/'], ['', '', '$1'], $constraint);

        if (preg_match('/(?<![^\s,|])(==?|<=)?v?(\d+)(?:\.(\d+))?(@\w+|-dev|)(?![^\s,|])/', $constraint, $match) !== 1) {
            return null;
        }

        [$written, $operator, $major, $minor, $stability] = $match;
        $exact = $major . '.' . ($minor === '' ? '0' : $minor) . '.0';
        $full = ($operator === '<=' ? '<=' : '') . $exact . $stability;
        $next = $minor === '' ? (string) ((int) $major + 1) : $major . '.' . ((int) $minor + 1);

        return \sprintf(
            'Composer reads `%s` as `%s`, which does not hold on the versions after %s: write `%s`, or `%s` if you mean that version',
            $written,
            $full,
            $exact,
            $operator === '<=' ? '<' . $next : $major . '.' . ($minor === '' ? '' : $minor . '.') . '*',
            $full,
        );
    }

    /**
     * The same for two directives that ask the same.
     */
    public function key(): string
    {
        return $this->kind . ' ' . $this->name . ' ' . (string) $this->constraint;
    }
}
