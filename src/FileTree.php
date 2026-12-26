<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Psalm\Tester\Suite\Suite;

/**
 * The files of directories, as input of a hash: a file that cannot be read or found is no reason to leave it out, but
 * to have no hash at all.
 */
final class FileTree
{
    /** Too many or too large to look at before and after each run */
    private const MAX_FILES = 20_000;
    private const MAX_BYTES = 256 << 20;

    /** @var array<string, string> the hash of each file and the target of each link to a directory, by its path */
    private array $files = [];

    private int $bytes = 0;

    /** @var array<string, true> directories that were read, by real path */
    private array $seen = [];

    /**
     * @param list<string> $except files and directories to leave out, real paths
     */
    public function __construct(private readonly array $except = []) {}

    /**
     * Adds a file, or a directory with all it holds but what $except, Git, npm and the tester keep there. Of a suite in
     * it the PHP files of fixtures/ are left out too, or no cache would outlive an edit: Psalm scans a changed one again,
     * and what a plugin takes from one fixture for another is the plugin's to declare.
     *
     * @throws \UnexpectedValueException why not all of it can be read
     */
    public function add(string $path): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new \UnexpectedValueException(\sprintf('%s leads nowhere', $path));
        }

        if (\in_array($real, $this->except, true) || isset($this->files[$path])) {
            return;
        }

        if (is_file($real)) {
            $this->bytes += (int) @filesize($real);
            $hash = \count($this->files) < self::MAX_FILES && $this->bytes < self::MAX_BYTES
                ? @hash_file('xxh128', $real)
                : throw new \UnexpectedValueException('the project has too many files outside of vendor/');
            $this->files[$path] = $hash === false ? throw new \UnexpectedValueException(\sprintf('%s cannot be read', $path)) : $hash;

            return;
        }

        if (is_link($path)) {
            // the directory can be here already, by another path
            $this->files[$path] = $real;
        }

        if (isset($this->seen[$real])) {
            return;
        }

        $this->seen[$real] = true;
        $names = @scandir($real);

        if ($names === false) {
            throw new \UnexpectedValueException(\sprintf('%s cannot be read', $path));
        }

        $isOfFixtures = preg_match('~^(.*)/fixtures(?:/|$)~', $real, $match) === 1 && Suite::isSuite($match[1]);

        foreach ($names as $name) {
            if (!\in_array($name, ['.', '..', '.git', 'node_modules'], true)
                && !str_starts_with($name, '.psalm-tester-')
                && !($isOfFixtures && str_ends_with($name, '.php') && !is_link($real . '/' . $name))
            ) {
                $this->add($path . '/' . $name);
            }
        }
    }

    public function has(string $file): bool
    {
        return isset($this->files[$file]);
    }

    public function hash(): string
    {
        ksort($this->files, SORT_STRING);

        return hash('xxh128', serialize($this->files));
    }
}
