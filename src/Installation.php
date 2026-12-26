<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Composer\Autoload\ClassLoader;

/**
 * A Composer vendor directory, read as data: the tester does not load the classes of the project it tests.
 *
 * @psalm-type Package = array{pretty_version?: string, reference?: ?string, install_path?: ?string}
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
        $vendor = \realpath($vendor);

        if ($vendor === false || !\is_file($vendor . '/autoload.php') || !\is_file($vendor . '/composer/installed.php')) {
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

        foreach ([$binary, (string) \realpath($binary)] as $path) {
            $directory = \dirname($path);
            $installation = self::at(\basename($directory) === 'bin' ? \dirname($directory) : \dirname($directory, 2));

            if ($found !== null && $installation !== null && $installation->vendor !== $found->vendor) {
                return null;
            }

            $found ??= $installation;
        }

        return $found;
    }

    /**
     * The real path of the file the autoloader maps $class to.
     */
    public function fileOf(string $class): ?string
    {
        $loader = new ClassLoader();
        $composer = $this->vendor . '/composer/';

        /** @var array<string, list<string>|string> $paths */
        $paths = self::load($composer . 'autoload_psr4.php');

        foreach ($paths as $prefix => $directories) {
            $loader->setPsr4($prefix, $directories);
        }

        /** @var array<string, list<string>|string> $paths */
        $paths = self::load($composer . 'autoload_namespaces.php');

        foreach ($paths as $prefix => $directories) {
            $loader->set($prefix, $directories);
        }

        /** @var array<string, string> $classMap */
        $classMap = self::load($composer . 'autoload_classmap.php');
        $loader->addClassMap($classMap);
        $file = $loader->findFile(\ltrim($class, '\\'));
        $real = $file === false ? false : \realpath($file);

        return $real === false ? null : $real;
    }

    private static function load(string $file): array
    {
        /** @var mixed $data */
        $data = \is_file($file) ? require $file : [];

        return \is_array($data) ? $data : [];
    }
}
