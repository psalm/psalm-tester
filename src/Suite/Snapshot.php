<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * The bytes of a suite's files at one moment: what a run is about.
 */
final readonly class Snapshot
{
    /**
     * @param array<string, string> $contents by real path: fixtures/ and support/
     * @param string $config psalm.xml with its XIncludes expanded
     */
    public function __construct(
        public array $contents,
        public string $config,
    ) {}

    /**
     * @throws \RuntimeException
     */
    public static function take(Suite $suite): self
    {
        $contents = [];

        foreach ([...$suite->fixtures, ...$suite->support] as $file) {
            $bytes = @\file_get_contents($file);

            if ($bytes === false) {
                throw new \RuntimeException(\sprintf('Failed to read %s.', $file));
            }

            $contents[$file] = $bytes;
        }

        return new self($contents, $suite->config->contents);
    }

    /**
     * How the selected files on disk differ from this snapshot by now.
     *
     * @return list<string> such as "/path/A.php changed"
     */
    public function drift(Selection $selection): array
    {
        try {
            $now = self::take(Suite::load($selection->suite->directory));
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return [$e->getMessage()];
        }

        $drift = $now->config === $this->config ? [] : [$selection->suite->config->path . ' changed'];

        foreach ($this->contents + $now->contents as $file => $_) {
            $change = match (true) {
                !$selection->selects($file) => null,
                !isset($now->contents[$file]) => 'was removed',
                !isset($this->contents[$file]) => 'appeared',
                $now->contents[$file] !== $this->contents[$file] => 'changed',
                default => null,
            };

            if ($change !== null) {
                $drift[] = $file . ' ' . $change;
            }
        }

        return $drift;
    }
}
