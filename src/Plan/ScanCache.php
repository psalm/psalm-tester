<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Files;
use Psalm\Tester\Installation;
use Psalm\Tester\Machine;
use Psalm\Tester\Project;

/**
 * Where Psalm keeps its scan cache between runs.
 *
 * What a plugin adds while Psalm scans is in that cache, and Psalm does not know every file it came from. So a directory
 * is only used again in the same world: the same Psalm and PHP, installed packages, contents of the plugin's own code
 * and stubs, config and selection of fixtures. Each suite has its own directories, so that suites that run beside each
 * other share nothing a plugin writes there.
 *
 * Filling a cache makes a run slower (by half for many small suites), so the first run in a world is cold and only
 * leaves a mark, and the second one fills the cache: nobody pays for a cache that the next edit of the plugin, or the
 * end of a CI job, makes useless.
 */
final class ScanCache
{
    /** Directories kept per suite, of 50 MB and more each: the last worlds and selections */
    private const KEPT = 2;

    /** An older directory that no run can still be using */
    private const IDLE_SECONDS = 600;

    /** The mark of a world that a run was in */
    private const SEEN = '.seen';

    /** A suite that is gone, or that nobody runs */
    private const FORGOTTEN_SECONDS = 30 * 24 * 3600;

    private ?string $world = null;

    /** @var array<string, string> the directories of this run => the one with all of their suite */
    private array $used = [];

    public function __construct(
        private readonly Project $project,
        private readonly Capabilities $psalm,
        private readonly string $base,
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

        $this->world ??= $this->world();
        $suite = $this->base . '/' . \hash('xxh128', $plan->suite->directory);
        $directory = $suite . '/' . \hash('xxh128', \implode("\0", [
            $this->world,
            $plan->suite->config->contents,
            $this->runtime($plan),
            ...($plan->excludesFiles() ? $plan->fixtures : []),
        ]));

        if (!\is_dir($directory)) {
            if (!\is_file($directory . self::SEEN)) {
                @\mkdir($suite, 0777, true);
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
        @\touch($suite);
        $this->used[$directory] = $suite;

        return $directory;
    }

    /**
     * Ends the run: drops what was written while the world changed, and the oldest directories.
     */
    public function close(): void
    {
        if ($this->used === []) {
            return;
        }

        $isSameWorld = $this->world() === $this->world;

        foreach ($this->used as $directory => $suite) {
            if (!$isSameWorld) {
                Files::remove($directory);
            }

            foreach (\array_slice(self::ages(\glob($suite . '/*', \GLOB_ONLYDIR)), self::KEPT) as $old => $age) {
                if ($age > self::IDLE_SECONDS) {
                    Files::remove($old);
                }
            }

            foreach (self::ages(\glob($suite . '/*' . self::SEEN)) as $mark => $age) {
                if ($age > self::FORGOTTEN_SECONDS) {
                    @\unlink($mark);
                }
            }
        }

        foreach (self::ages(\glob($this->base . '/*', \GLOB_ONLYDIR)) as $suite => $age) {
            if ($age > self::FORGOTTEN_SECONDS) {
                Files::remove($suite);
            }
        }

        $this->used = [];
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

    private function world(): string
    {
        $hash = \hash_init('xxh128');
        \hash_update($hash, $this->psalm->version . "\0" . \PHP_VERSION . "\0");

        if ($this->psalm->installation !== null) {
            self::add($hash, [$this->psalm->installation->vendor . '/composer/installed.php']);
            self::add($hash, self::linkedPackages($this->psalm->installation));
        }

        self::add($hash, $this->project->ownFiles());

        return \hash_final($hash);
    }

    /**
     * The code of packages Composer linked from elsewhere: it changes without a trace in installed.php.
     *
     * @return list<string>
     */
    private static function linkedPackages(Installation $installation): array
    {
        $files = [];

        foreach ($installation->packages as $package) {
            $path = \realpath($package['install_path'] ?? '');

            // the root package holds vendor/
            if ($path !== false && !\str_starts_with($path, $installation->vendor . '/') && !\str_starts_with($installation->vendor, $path . '/')) {
                $project = new Project($path);
                $files = [...$files, ...$project->ownFiles()];
            }
        }

        return $files;
    }

    /**
     * The autoloader and the stubs the config names, and the files beside them, which they may include.
     */
    private function runtime(RunPlan $plan): string
    {
        $hash = \hash_init('xxh128');
        $config = $plan->suite->config->path;
        $source = \realpath($config);
        $directories = [];

        foreach ($plan->suite->config->runtimeFiles as $file) {
            // relative to the config, or to the project with resolveFromConfigFile="false"
            foreach ([\dirname($source === false ? $config : $source) . '/', $this->project->root . '/', ''] as $base) {
                $real = \realpath($base . $file);

                if ($real !== false) {
                    $directories[\dirname($real)] = true;
                }
            }
        }

        foreach (\array_keys($directories) as $directory) {
            $files = \glob($directory . '/*');
            self::add($hash, \array_filter($files === false ? [] : $files, 'is_file'));
        }

        return \hash_final($hash);
    }

    /**
     * @param array<string> $files
     */
    private static function add(\HashContext $hash, array $files): void
    {
        foreach ($files as $file) {
            \hash_update($hash, $file . "\0" . (string) @\hash_file('xxh128', $file) . "\0");
        }
    }
}
