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
            return 'expected `psalm-tester: requires vendor/package [constraint]`, `requires php <constraint>`, `requires ext-<name> [constraint]`, `requires class|interface|trait|enum Name` or `guard [reason]`';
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

        return match (true) {
            $name === 'php' => new self('php', $name, $constraint, $line),
            str_contains($name, '/') => new self('package', $name, $constraint, $line),
            default => new self('extension', substr($name, 4), $constraint, $line),
        };
    }

    /**
     * The same for two directives that ask the same.
     */
    public function key(): string
    {
        return $this->kind . ' ' . $this->name . ' ' . (string) $this->constraint;
    }
}
