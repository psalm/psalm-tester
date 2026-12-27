<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Installation;
use Psalm\Tester\Project;

/**
 * What the Psalm that analyses can do.
 */
final readonly class Capabilities
{
    /**
     * @param string $version as Composer or Psalm gives it
     * @param string $source the directory of the package
     * @param bool $canFork Psalm can analyse with worker processes here
     * @param bool $isPsalm6 it looks for autoloaders without COMPOSER_VENDOR_DIR, and `--test` uses no cache
     */
    public function __construct(
        public string $binary,
        public string $version,
        public string $source,
        public bool $canFork,
        public bool $isPsalm6,
    ) {}

    /**
     * @throws \InvalidArgumentException when this Psalm cannot run suites
     */
    public static function of(string $binary): self
    {
        if (!is_file($binary)) {
            throw new \InvalidArgumentException(\sprintf('Psalm not found at %s: pass --psalm=PATH.', $binary));
        }

        $installation = Installation::ofBinary($binary);
        $package = $installation === null ? null : $installation->packages['vimeo/psalm'] ?? null;
        $real = (string) realpath($binary);
        $source = $package['install_path'] ?? \dirname($real);
        $version = $package['pretty_version'] ?? self::askVersion($real);

        $major = self::major([$package['version'] ?? $version, ...$package['aliases'] ?? [], ...self::branchAlias($source, $version)]);
        $testRun = (string) @file_get_contents($source . '/src/Psalm/Internal/Testing/TestRun.php');

        // it takes paths since 6.23 and 7.54, and tells which code it skipped after an error since 6.23.1
        if (!str_contains($testRun, "'selection'") || ($major === 6 && !str_contains($testRun, 'Witness::SKIPPED'))) {
            throw new \InvalidArgumentException(\sprintf('%s is Psalm %s, which psalm-tester cannot read: it needs Psalm 6.23.1 or later, or 7.54 or later.', $binary, $version));
        }

        if ($major === null) {
            throw new \InvalidArgumentException(\sprintf('%s is Psalm %s, which may be Psalm 6 or 7: pass --psalm=PATH with Psalm 6.23.1 or later, or 7.54 or later, or with a branch that has such an alias.', $binary, $version));
        }

        return new self($binary, $version, (string) realpath($source), \function_exists('pcntl_fork'), $major === 6);
    }

    /**
     * @param list<string> $arguments
     * @return non-empty-list<string>
     */
    public function command(array $arguments): array
    {
        // a PHP script runs with this PHP, whatever its shebang says
        $head = (string) @file_get_contents($this->binary, length: 128);

        return preg_match('~^(?:#![^\n]*php|<\?php)~', $head) === 1
            ? [PHP_BINARY, $this->binary, ...$arguments]
            : [$this->binary, ...$arguments];
    }

    /**
     * The autoloaders this Psalm loads in a project, in its order (CliUtils::requireAutoloaders()): the one of the
     * project, then its own. Psalm 6 puts each root before the vendor directory of composer.json, even an absolute one.
     *
     * @return list<string>
     */
    public function autoloadFiles(Project $project): array
    {
        $files = [];
        $configured = '/' . $project->configuredVendorDirectory();
        $vendors = $this->isPsalm6
            ? [$project->root => $project->root . $configured, $this->source => $this->source . $configured]
            : [$project->root => $project->vendorDirectory(), $this->source => $this->source . '/vendor'];

        foreach ($vendors as $root => $vendor) {
            foreach ([$vendor . '/autoload.php', \dirname($root, 2) . '/autoload.php'] as $file) {
                if (is_file($file)) {
                    $files[$file] = true;

                    break;
                }
            }
        }

        return array_keys($files);
    }

    /**
     * @param non-empty-list<string> $versions of a release or a branch such as 6.x-dev, or the name of another branch and its aliases
     * @return ?int null when they do not tell, as `dev-fix` or the 1.0.0 that Composer gives a package without a version
     */
    private static function major(array $versions): ?int
    {
        foreach ($versions as $version) {
            if (preg_match('/^v?(\d+)\./', $version, $match) === 1 && (int) $match[1] >= 6) {
                return (int) $match[1];
            }
        }

        return null;
    }

    /**
     * What Psalm's own composer.json calls a branch: in a checkout of Psalm nothing else has the alias.
     *
     * @return list<string> one, or none
     */
    private static function branchAlias(string $source, string $branch): array
    {
        /** @var array{extra?: array{'branch-alias'?: array<string, string>}}|null $composer */
        $composer = json_decode((string) @file_get_contents($source . '/composer.json'), true);
        $alias = $composer['extra']['branch-alias'][$branch] ?? null;

        return $alias === null ? [] : [$alias];
    }

    private static function askVersion(string $binary): string
    {
        /** @psalm-suppress ForbiddenCode the Psalm binary the developer chose */
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binary) . ' --version 2>/dev/null');

        return preg_match('/^Psalm (\S+)/m', $output, $match) === 1 ? explode('@', $match[1])[0] : 'of an unknown version';
    }
}
