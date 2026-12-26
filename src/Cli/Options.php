<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

/**
 * The arguments of a command.
 *
 * @internal
 */
final readonly class Options
{
    /**
     * @param array<string, string> $values by option name, '' for a flag
     * @param list<string> $paths
     */
    private function __construct(
        private array $values,
        public array $paths,
    ) {}

    /**
     * @param list<string> $arguments
     * @param list<string> $options that take a value, as --name=value or --name value
     * @param array<string, string> $flags each spelling => name
     * @throws \InvalidArgumentException
     */
    public static function parse(array $arguments, array $options, array $flags): self
    {
        $values = [];
        $paths = [];

        for ($i = 0; $i < \count($arguments); ++$i) {
            $argument = $arguments[$i];

            if ($argument === '--') {
                return new self($values, [...$paths, ...\array_slice($arguments, $i + 1)]);
            }

            if (!\str_starts_with($argument, '-')) {
                $paths[] = $argument;

                continue;
            }

            [$name, $value] = \explode('=', $argument, 2) + [1 => null];

            if (isset($flags[$name]) && $value === null) {
                $values[$flags[$name]] = '';
            } elseif (\in_array($name, $options, true)) {
                $value ??= $arguments[++$i] ?? '-';

                if ($value === '' || $value[0] === '-') {
                    throw new \InvalidArgumentException($name . ' needs a value.');
                }

                $values[$name] = $value;
            } else {
                throw new \InvalidArgumentException(\sprintf('Unknown option %s.', $argument));
            }
        }

        return new self($values, $paths);
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]);
    }

    public function get(string $name): ?string
    {
        return $this->values[$name] ?? null;
    }

    /**
     * @return ?positive-int
     * @throws \InvalidArgumentException
     */
    public function positive(string $name): ?int
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return null;
        }

        $number = \preg_match('/^[1-9]\d{0,8}$/', $value) === 1 ? (int) $value : 0;

        if ($number < 1) {
            throw new \InvalidArgumentException(\sprintf('%s takes a whole number from 1 up, not %s.', $name, $value));
        }

        return $number;
    }
}
