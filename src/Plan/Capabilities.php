<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Installation;

/**
 * What the Psalm that analyses can do.
 */
final readonly class Capabilities
{
    /**
     * @param string $binary
     * @param string $version as Composer or Psalm gives it
     * @param bool $canFork Psalm can analyse with worker processes here
     * @param ?Installation $installation the Composer vendor directory Psalm is in
     */
    public function __construct(
        public string $binary,
        public string $version,
        public bool $canFork,
        public ?Installation $installation = null,
    ) {}

    /**
     * @throws \InvalidArgumentException when this Psalm cannot run suites
     */
    public static function of(string $binary): self
    {
        if (!\is_file($binary)) {
            throw new \InvalidArgumentException(\sprintf('Psalm not found at %s: pass --psalm=PATH.', $binary));
        }

        $installation = Installation::ofBinary($binary);
        $package = $installation === null ? null : $installation->packages['vimeo/psalm'] ?? null;
        $real = (string) \realpath($binary);
        $source = $package['install_path'] ?? \dirname($real);
        $version = $package['pretty_version'] ?? self::askVersion($real);

        if (!\is_file($source . '/src/Psalm/Internal/Testing/TestRun.php')) {
            throw new \InvalidArgumentException(\sprintf('%s is Psalm %s, which has no --test: psalm-tester needs Psalm 7.51 or later.', $binary, $version));
        }

        return new self($binary, $version, \function_exists('pcntl_fork') && \extension_loaded('posix'), $installation);
    }

    /**
     * @param list<string> $arguments
     * @return non-empty-list<string>
     */
    public function command(array $arguments): array
    {
        // a PHP script runs with this PHP, whatever its shebang says
        $head = (string) @\file_get_contents($this->binary, length: 128);

        return \preg_match('~^(?:#![^\n]*php|<\?php)~', $head) === 1
            ? [\PHP_BINARY, $this->binary, ...$arguments]
            : [$this->binary, ...$arguments];
    }

    private static function askVersion(string $binary): string
    {
        /** @psalm-suppress ForbiddenCode the Psalm binary the developer chose */
        $output = (string) \shell_exec(\escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg($binary) . ' --version 2>/dev/null');

        return \preg_match('/^Psalm (\S+)/m', $output, $match) === 1 ? \explode('@', $match[1])[0] : 'of an unknown version';
    }
}
