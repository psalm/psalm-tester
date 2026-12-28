<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use Psalm\Tester\Files;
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
     * @param list<string> $filters of what the paths select, only the fixtures that one of these regular expressions finds
     * @return non-empty-list<Selection> sorted by suite directory
     * @throws \InvalidArgumentException
     * @throws \RuntimeException when a file of a suite cannot be read, or a directory in tests/psalm not entered
     */
    public function locate(array $paths, bool $wholeSuite = false, array $filters = []): array
    {
        /** @var array<string, Suite> $suites by directory */
        $suites = [];
        /** @var array<string, list<string>> $selected the paths inside fixtures/, by suite directory */
        $selected = [];
        /** @var array<string, true> $whole the suites a path selects as a whole */
        $whole = [];

        foreach ($paths === [] ? $this->defaultSuites() : $paths as $path) {
            $path = str_starts_with($path, '/') ? $path : $this->root . '/' . $path;

            if (basename($path) === 'psalm.xml' && Suite::isSuite(\dirname($path))) {
                $path = \dirname($path);
            }

            $real = realpath($path);

            if ($real === false) {
                throw new \InvalidArgumentException(\sprintf('%s does not exist.', $path));
            }

            // the suite of the path as it is given: a linked fixture is one of the suite with the link
            $given = Path::canonicalize($path);
            $directory = (realpath($given) === $real ? self::suiteDirectory($given) : null) ?? self::suiteDirectory($real)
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

        ksort($suites, SORT_STRING);
        $selections = [];

        foreach ($suites as $directory => $suite) {
            $inside = isset($whole[$directory]) ? [] : $selected[$directory] ?? [];
            $selections[] = match (true) {
                $inside === [] => Selection::whole($suite),
                $wholeSuite => Selection::whole($suite, $inside),
                default => Selection::scoped($suite, $inside),
            };
        }

        return $filters === [] ? $selections : self::filter($selections, $wholeSuite, $filters);
    }

    /**
     * @param list<Selection> $selections
     * @param non-empty-list<string> $filters
     * @return non-empty-list<Selection>
     */
    private static function filter(array $selections, bool $wholeSuite, array $filters): array
    {
        foreach ($filters as $filter) {
            // also one that no text would get to
            self::isFound($filter, '');
        }

        $filtered = [];
        /** @var array<string, true> $used */
        $used = [];

        foreach ($selections as $selection) {
            $suite = $selection->suite;
            $contents = Snapshot::take($suite)->contents;
            $links = array_flip($suite->linked);
            $found = [];

            foreach ($selection->fixtures as $fixture) {
                if (!$selection->displays($fixture)) {
                    continue;
                }

                $name = Files::relative($links[$fixture] ?? $fixture, $suite->directory . '/fixtures');
                $title = null;
                $matching = array_filter($filters, static function (string $filter) use ($name, $contents, $fixture, &$title): bool {
                    return self::isFound($filter, $name) || self::isFound($filter, $title ??= FixtureHead::parse($contents[$fixture])->title);
                });

                if ($matching !== []) {
                    $found[] = $fixture;
                    $used += array_fill_keys($matching, true);
                }
            }

            if ($found !== []) {
                $filtered[] = $wholeSuite ? Selection::whole($suite, $found) : Selection::scoped($suite, $found);
            }
        }

        $unused = array_filter($filters, static fn(string $filter): bool => !isset($used[$filter]));

        return $filtered === [] || $unused !== [] ? throw new \InvalidArgumentException(\sprintf('No fixture has a path or title that matches %s.', implode(' or ', $unused))) : $filtered;
    }

    private static function isFound(string $filter, string $text): bool
    {
        // a delimiter that nobody types
        $found = @preg_match("\x01" . $filter . "\x01i", $text);

        if ($found === false) {
            throw new \InvalidArgumentException(\sprintf('The filter %s is not a valid regular expression: %s.', $filter, error_get_last()['message'] ?? preg_last_error_msg()));
        }

        return $found === 1;
    }

    /**
     * @return list<string>
     * @throws \RuntimeException
     */
    private function defaultSuites(): array
    {
        return array_values(array_filter(Files::in($this->root . '/tests/psalm'), static function (string $directory): bool {
            if (is_dir($directory) && !is_executable($directory)) {
                throw new \RuntimeException(\sprintf('%s cannot be entered, so there is no telling whether it is a suite: check its permissions.', $directory));
            }

            return is_file($directory . '/psalm.xml');
        }));
    }

    /**
     * @return ?string real path
     */
    private static function suiteDirectory(string $path): ?string
    {
        for ($directory = $path;; $directory = \dirname($directory)) {
            if (Suite::isSuite($directory)) {
                return (string) realpath($directory);
            }

            if (\dirname($directory) === $directory) {
                return null;
            }
        }
    }
}
