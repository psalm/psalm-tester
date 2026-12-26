<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use Symfony\Component\Filesystem\Path;

/**
 * Finds the suites and fixtures that paths select.
 */
final readonly class SuiteLocator
{
    /**
     * @param string $root the project directory, real path
     */
    public function __construct(private string $root) {}

    /**
     * A path is a suite directory, its psalm.xml, a fixture or a directory inside fixtures/; no path selects
     * every tests/psalm/<suite>/psalm.xml.
     *
     * @param list<string> $paths absolute or relative to the project directory
     * @param bool $wholeSuite analyse the whole suite of each path and only narrow what is printed
     * @return non-empty-list<Selection> sorted by suite directory
     * @throws \InvalidArgumentException
     */
    public function locate(array $paths, bool $wholeSuite = false): array
    {
        /** @var array<string, Suite> $suites by directory */
        $suites = [];
        /** @var array<string, list<string>> $selected the paths inside fixtures/, by suite directory */
        $selected = [];
        /** @var array<string, true> $whole the suites a path selects as a whole */
        $whole = [];

        foreach ($paths === [] ? $this->defaultSuites() : $paths as $path) {
            $path = \str_starts_with($path, '/') ? $path : $this->root . '/' . $path;

            if (\basename($path) === 'psalm.xml' && Suite::isSuite(\dirname($path))) {
                $path = \dirname($path);
            }

            $real = \realpath($path);

            if ($real === false) {
                throw new \InvalidArgumentException(\sprintf('%s does not exist.', $path));
            }

            // the suite of the path as it is given: a linked fixture is one of the suite with the link
            $given = Path::canonicalize($path);
            $directory = (\realpath($given) === $real ? self::suiteDirectory($given) : null) ?? self::suiteDirectory($real)
                ?? throw new \InvalidArgumentException(\sprintf('%s is not inside a suite (a directory with psalm.xml and fixtures/).', $path));
            $suites[$directory] ??= Suite::load($directory);

            if ($real === $directory) {
                $whole[$directory] = true;
            } elseif (Selection::scoped($suites[$directory], [$real])->fixtures === []) {
                throw new \InvalidArgumentException(\sprintf('%s selects no fixture of the suite %s.', $path, $directory));
            } else {
                $selected[$directory][] = $real;
            }
        }

        if ($suites === []) {
            throw new \InvalidArgumentException('No suite found: there is no tests/psalm/*/psalm.xml under the current directory.');
        }

        \ksort($suites, \SORT_STRING);
        $selections = [];

        foreach ($suites as $directory => $suite) {
            $inside = isset($whole[$directory]) ? [] : $selected[$directory] ?? [];
            $selections[] = match (true) {
                $inside === [] => Selection::whole($suite),
                $wholeSuite => Selection::whole($suite, $inside),
                default => Selection::scoped($suite, $inside),
            };
        }

        return $selections;
    }

    /**
     * @return list<string>
     */
    private function defaultSuites(): array
    {
        $configs = \glob($this->root . '/tests/psalm/*/psalm.xml');

        return $configs === false ? [] : $configs;
    }

    /**
     * @return ?string real path
     */
    private static function suiteDirectory(string $path): ?string
    {
        for ($directory = $path; ; $directory = \dirname($directory)) {
            if (Suite::isSuite($directory)) {
                return (string) \realpath($directory);
            }

            if (\dirname($directory) === $directory) {
                return null;
            }
        }
    }
}
