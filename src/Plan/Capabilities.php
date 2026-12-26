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
        public bool $isPsalm6 = false,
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

        // it takes paths since 6.23 and 7.54, and its receipt names them and the files of the plugins
        if (!str_contains((string) @file_get_contents($source . '/src/Psalm/Internal/Testing/TestRun.php'), "'selection'")) {
            throw new \InvalidArgumentException(\sprintf('%s is Psalm %s, which psalm-tester cannot read: it needs Psalm 6.23 or later, or 7.54 or later.', $binary, $version));
        }

        return new self($binary, $version, (string) realpath($source), \function_exists('pcntl_fork'), !str_contains((string) @file_get_contents($source . '/src/Psalm/Internal/Composer.php'), 'COMPOSER_VENDOR_DIR'));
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

    private static function askVersion(string $binary): string
    {
        /** @psalm-suppress ForbiddenCode the Psalm binary the developer chose */
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binary) . ' --version 2>/dev/null');

        return preg_match('/^Psalm (\S+)/m', $output, $match) === 1 ? explode('@', $match[1])[0] : 'of an unknown version';
    }
}
