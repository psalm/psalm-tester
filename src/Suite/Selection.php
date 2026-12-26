<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * The part of a suite a run is about.
 */
final readonly class Selection
{
    /**
     * @param list<string> $fixtures real paths of the fixtures to analyse
     * @param ?list<string> $scope the selected files and directories (real paths) of a scoped run, which
     *     analyses nothing else but support/; null for the whole suite
     * @param ?list<string> $displayed the files and directories whose fixtures to print, null for all
     */
    private function __construct(
        public Suite $suite,
        public array $fixtures,
        public ?array $scope,
        public ?array $displayed,
    ) {}

    /**
     * @param ?list<string> $displayed
     */
    public static function whole(Suite $suite, ?array $displayed = null): self
    {
        return new self($suite, $suite->fixtures, null, $displayed);
    }

    /**
     * A selection of every fixture is the whole suite.
     *
     * @param list<string> $paths
     */
    public static function scoped(Suite $suite, array $paths): self
    {
        $fixtures = \array_values(\array_filter($suite->fixtures, static fn(string $fixture): bool => self::covers($paths, $fixture)));

        return new self($suite, $fixtures, $fixtures === $suite->fixtures ? null : $paths, null);
    }

    /**
     * Whether a file of the suite, there or not, belongs to this selection.
     */
    public function selects(string $file): bool
    {
        $scope = $this->scope;

        return $scope === null || !\str_starts_with($file, $this->suite->directory . '/fixtures/') || self::covers($scope, $file);
    }

    public function displays(string $file): bool
    {
        return $this->displayed === null || self::covers($this->displayed, $file);
    }

    /**
     * @param list<string> $paths
     */
    private static function covers(array $paths, string $file): bool
    {
        foreach ($paths as $path) {
            if ($file === $path || \str_starts_with($file, $path . '/')) {
                return true;
            }
        }

        return false;
    }
}
