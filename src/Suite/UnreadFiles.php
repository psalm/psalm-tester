<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * PHP files with expectations that no suite reads: beside fixtures/, with another extension, or in a directory that is
 * no suite. A project can have reasons for each of them, so this is for notes, not for verdicts.
 */
final class UnreadFiles
{
    /**
     * @param list<string> $suites directories
     * @param ?string $parent tests/psalm, when the run is of all suites in it
     * @param array<string, true> $read the files that the run is about, real paths
     * @return array<string, string> why nobody reads it, by file: one for all fixtures of a directory that is no suite of the run
     */
    public static function find(array $suites, ?string $parent, array $read): array
    {
        $why = [];

        foreach ($parent === null ? $suites : [...$suites, $parent] as $directory) {
            $isSuite = $directory !== $parent;

            foreach (self::files($directory, $isSuite, $read) as $file) {
                for ($place = \dirname($file); $place !== $directory && !Suite::isSuite($place);) {
                    $place = \dirname($place);
                }

                $fixtures = strpos($file, '/fixtures/', \strlen($directory));

                if (!$isSuite && Suite::isSuite($place) && !isset($read[(string) realpath($place . '/psalm.xml')])) {
                    $why[$place . '/psalm.xml'] ??= 'A run without paths does not find this suite. Move it to tests/psalm/NAME/, or run it with its path';
                } elseif (!Suite::isSuite($place) && $fixtures !== false) {
                    $first = substr($file, 0, $fixtures + 9);
                    $why[$first] ??= 'No suite has these fixtures: there is no psalm.xml beside the directory';
                } else {
                    $why[$file] = 'Nothing reads the expectations in this file. A fixture lies in fixtures/ of a suite and has an extension that its psalm.xml analyses, .php by default';
                }
            }
        }

        ksort($why, SORT_STRING);

        return $why;
    }

    /**
     * @param array<string, true> $read
     * @return list<string> sorted
     */
    private static function files(string $directory, bool $isSuite, array $read): array
    {
        $entries = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo|string $entry): bool => $entry instanceof \SplFileInfo && ($entry->isDir()
                // a suite inside of this one is run by its own path
                ? !\in_array($entry->getFilename(), ['vendor', 'node_modules', '.git'], true) && !($isSuite && Suite::isSuite($entry->getPathname()))
                : preg_match('/\.(?:php\d?|phtml|phpt|inc)$/i', $entry->getFilename()) === 1),
        );
        $files = [];
        /** @var iterable<\SplFileInfo> $found links to directories are not followed, and what cannot be read is Psalm's to report */
        $found = new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

        foreach ($found as $file) {
            if ($file->isFile() && !isset($read[(string) $file->getRealPath()]) && self::hasExpectation((string) @file_get_contents($file->getPathname()))) {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Real ones: a call of the function, or a marker on a line of code. Text about them, in a string for example, is none.
     */
    private static function hasExpectation(string $contents): bool
    {
        return AssertTypeCalls::find($contents) !== [] || (str_contains($contents, 'error:') && FixtureHead::parse($contents)->hasMarker);
    }
}
