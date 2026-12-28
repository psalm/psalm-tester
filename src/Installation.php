<?php

declare(strict_types=1);

namespace Psalm\Tester;

/**
 * A Composer vendor directory, read as data: the tester does not load the classes of the project it tests.
 *
 * @psalm-type Package = array{pretty_version?: string, version?: string, aliases?: list<string>, replaced?: list<string>, provided?: list<string>, reference?: ?string, install_path?: ?string}
 */
final readonly class Installation
{
    /**
     * @param string $vendor real path
     * @param array<string, Package> $packages
     */
    private function __construct(
        public string $vendor,
        public array $packages,
    ) {}

    /**
     * @return ?self null when $vendor is not a Composer vendor directory
     */
    public static function at(string $vendor): ?self
    {
        $vendor = realpath($vendor);

        if ($vendor === false || !is_file($vendor . '/autoload.php') || !is_file($vendor . '/composer/installed.php')) {
            return null;
        }

        /** @var array{versions: array<string, Package>} $installed */
        $installed = self::load($vendor . '/composer/installed.php');

        return new self($vendor, $installed['versions']);
    }

    /**
     * The vendor directory of vendor/bin/psalm or vendor/vimeo/psalm/psalm, as given and as its real path.
     *
     * @return ?self null when it is in none, or when the two paths lie in different ones (bin/psalm linked to
     *     another installation), which leaves it undecided
     */
    public static function ofBinary(string $binary): ?self
    {
        $found = null;

        foreach ([$binary, (string) realpath($binary)] as $path) {
            $directory = \dirname($path);
            $installation = self::at(basename($directory) === 'bin' ? \dirname($directory) : \dirname($directory, 2));

            if ($found !== null && $installation !== null && $installation->vendor !== $found->vendor) {
                return null;
            }

            $found ??= $installation;
        }

        return $found;
    }

    private static function load(string $file): array
    {
        /** @var mixed $data */
        $data = is_file($file) ? require $file : [];

        return \is_array($data) ? $data : [];
    }
}
