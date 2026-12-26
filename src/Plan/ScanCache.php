<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Files;
use Psalm\Tester\FileTree;
use Psalm\Tester\Installation;
use Psalm\Tester\Machine;
use Psalm\Tester\Project;
use Symfony\Component\Filesystem\Path;

/**
 * Where Psalm keeps its scan cache between runs.
 *
 * What a plugin adds while Psalm scans is in that cache, and Psalm does not know every file it came from. So a directory
 * is only used again in the same world: the same Psalm and PHP, installed packages, files of the project, config with
 * what it names, and selection of fixtures. When the tester cannot look at all of that, the run is cold.
 * Each suite has its own directories, so that suites that run beside each other share nothing a plugin writes there.
 *
 * Filling a cache makes a run slower, by more than a small suite can ever win back: a suite has a cache only when its
 * last cold run took a while. The first run in a world is cold too and only leaves a mark, and the second one fills the
 * cache: nobody pays for a cache that the next edit of the plugin, or the end of a CI job, makes useless.
 */
final class ScanCache
{
    /** A cold run of Psalm that a cache can shorten noticeably. The README names it */
    private const WORTH_SECONDS = 3;

    /** Directories kept per suite, of 50 MB and more each: the last worlds and selections */
    private const KEPT = 2;

    /** An older directory that no run can still be using */
    private const IDLE_SECONDS = 600;

    /** The mark of a world that a run was in */
    private const SEEN = '.seen';

    /** The seconds that Psalm took for a suite or a selection in the last cold run */
    private const COLD = '.cold';

    /** A suite that is gone, or that nobody runs */
    private const FORGOTTEN_SECONDS = 30 * 24 * 3600;

    /** @var array<string, true> why there is no cache */
    private array $notes = [];

    /** @var array{FileTree, string}|string|null the files of the project and the hash of the world, or why there is none */
    private array|string|null $world = null;

    /** @var array<string, RunPlan> the directories of this run and what they are for */
    private array $used = [];

    /**
     * @param list<string> $autoloadFiles those Psalm loads
     * @param list<string> $written files of the project that the caller writes after the run
     */
    public function __construct(
        private readonly Project $project,
        private readonly Capabilities $psalm,
        private readonly array $autoloadFiles,
        private readonly string $base,
        private readonly array $written = [],
    ) {}

    public static function defaultBase(): string
    {
        $home = Machine::variable('HOME');

        return (Machine::variable('XDG_CACHE_HOME') ?? ($home === null ? \sys_get_temp_dir() : $home . '/.cache')) . '/psalm-tester';
    }

    /**
     * @return ?string null for a cold run
     */
    public function directory(RunPlan $plan): ?string
    {
        // the config would send the cache elsewhere, out of its world
        if ($plan->suite->config->setsCacheDirectory) {
            return null;
        }

        $seconds = @\file_get_contents($this->selection($plan) . self::COLD);

        if ($seconds !== false && (float) $seconds < self::WORTH_SECONDS) {
            return null;
        }

        try {
            $directory = $this->selection($plan) . '-' . $this->key($plan);
        } catch (\UnexpectedValueException $e) {
            $this->notes[\sprintf('Without a scan cache: %s.', $e->getMessage())] = true;

            return null;
        }

        if (!\is_dir($directory)) {
            if ($seconds === false || !\is_file($directory . self::SEEN)) {
                @\mkdir(\dirname($directory), 0777, true);
                @\touch($directory . self::SEEN);

                return null;
            }

            if (!@\mkdir($directory) && !\is_dir($directory)) {
                return null;
            }

            @\unlink($directory . self::SEEN);
        }

        // the time of the last use
        @\touch($directory);
        @\touch(\dirname($directory));
        $this->used[$directory] = $plan;

        return $directory;
    }

    /**
     * Notes how long Psalm took, when it ran cold.
     */
    public function measured(RunPlan $plan, float $seconds): void
    {
        if ($plan->cacheDirectory === null) {
            $file = $this->selection($plan) . self::COLD;
            @\mkdir(\dirname($file), 0777, true);
            @\file_put_contents($file, \sprintf('%.1F', $seconds));
        }
    }

    /**
     * Ends the run: drops what was written while the world changed, and the oldest directories.
     *
     * @return list<string> why suites ran without a cache
     */
    public function close(): array
    {
        $this->world = null;

        foreach ($this->used as $directory => $plan) {
            try {
                $isSameWorld = $directory === $this->selection($plan) . '-' . $this->key($plan);
            } catch (\UnexpectedValueException) {
                $isSameWorld = false;
            }

            if (!$isSameWorld) {
                Files::remove($directory);
            }

            $suite = \dirname($directory);

            foreach (\array_slice(self::ages(\glob($suite . '/*', \GLOB_ONLYDIR)), self::KEPT) as $old => $age) {
                if ($age > self::IDLE_SECONDS) {
                    Files::remove($old);
                }
            }

            foreach (self::ages(\glob($suite . '/*' . self::SEEN)) + self::ages(\glob($suite . '/*' . self::COLD)) as $mark => $age) {
                if ($age > self::FORGOTTEN_SECONDS) {
                    @\unlink($mark);
                }
            }
        }

        foreach ($this->used === [] ? [] : self::ages(\glob($this->base . '/*', \GLOB_ONLYDIR)) as $suite => $age) {
            if ($age > self::FORGOTTEN_SECONDS) {
                Files::remove($suite);
            }
        }

        $this->used = [];

        return \array_keys($this->notes);
    }

    /**
     * The start of the paths that belong to a selection of fixtures of a suite.
     */
    private function selection(RunPlan $plan): string
    {
        return $this->base . '/' . \hash('xxh128', $plan->suite->directory) . '/' . \hash('xxh3', \implode("\0", $plan->excludesFiles() ? $plan->fixtures : []));
    }

    /**
     * @param false|list<string> $paths
     * @return array<string, int> the seconds since the last use of each path, the last used first
     */
    private static function ages(array|false $paths): array
    {
        $ages = [];

        foreach ($paths === false ? [] : $paths as $path) {
            $ages[$path] = \time() - (int) @\filemtime($path);
        }

        \asort($ages);

        return $ages;
    }

    /**
     * @throws \UnexpectedValueException why it is not known what the run depends on
     */
    private function key(RunPlan $plan): string
    {
        try {
            $this->world ??= $this->world();
        } catch (\UnexpectedValueException $e) {
            $this->world = $e->getMessage();
        }

        if (\is_string($this->world)) {
            throw new \UnexpectedValueException($this->world);
        }

        [$files, $world] = $this->world;
        $config = $plan->suite->config;
        $named = new FileTree();

        foreach ([...$config->code, ...$config->stubs] as $path) {
            $absolute = \realpath(Path::makeAbsolute($path, $config->base($this->project->root)));

            if ($absolute === false) {
                throw new \UnexpectedValueException(\sprintf('%s names %s, which is not there', $config->path, $path));
            }

            if ($files->has($absolute)) {
                continue;
            }

            $named->add($absolute);

            // it can include any other file
            if (\in_array($path, $config->code, true) && \array_filter($this->vendors(), static fn(string $vendor): bool => \str_starts_with($absolute, $vendor . '/')) === []) {
                throw new \UnexpectedValueException(\sprintf('%s has Psalm run %s, which is not a file of the project', $config->path, $path));
            }
        }

        return \hash('xxh128', \implode("\0", [$world, $config->contents, $named->hash()]));
    }

    /**
     * @return array{FileTree, string}
     * @throws \UnexpectedValueException
     */
    private function world(): array
    {
        $files = new FileTree([
            ...$this->vendors(),
            ...\array_filter(\array_map('realpath', [$this->base, ...$this->written])),
        ]);
        $files->add($this->project->root);
        \array_map($files->add(...), $this->project->outsideSources());
        $packages = [];

        foreach ($this->vendors() as $vendor) {
            $installation = Installation::at($vendor) ?? throw new \UnexpectedValueException(\sprintf('%s is not a vendor directory of Composer', $vendor));

            foreach ($installation->packages as $name => $package) {
                // a metapackage has none
                $path = isset($package['install_path']) ? \realpath($package['install_path']) : false;

                // The reference of the root package is another one after each commit, and its files are looked at. So are
                // those of a package that Composer linked from elsewhere, which changes without a trace here.
                if ($path !== false && \str_starts_with($vendor, $path . '/')) {
                    continue;
                }

                $packages[$vendor . ' ' . $name] = $package;

                if ($path !== false && \array_filter([...$this->vendors(), $this->project->root], static fn(string $known): bool => \str_starts_with($path, $known . '/')) === []) {
                    $linked = new FileTree([$path . '/vendor']);
                    $linked->add($path);
                    $packages[$vendor . ' ' . $name . ' files'] = $linked->hash();
                }
            }
        }

        return [$files, \hash('xxh128', \serialize([$this->psalm->version, \PHP_VERSION, Machine::variable('COMPOSER'), $packages, $files->hash()]))];
    }

    /**
     * @return list<string> real paths
     */
    private function vendors(): array
    {
        return \array_values(\array_unique(\array_map(static fn(string $file): string => (string) \realpath(\dirname($file)), $this->autoloadFiles)));
    }
}
