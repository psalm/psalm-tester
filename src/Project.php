<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Composer\Autoload\ClassLoader;
use Psalm\Tester\Suite\Suite;

/**
 * The package under test: the directory with the composer.json that Psalm runs in.
 */
final readonly class Project
{
    private const STUBS = ['stubs', 'stub'];

    private array $composer;

    /**
     * @param string $root real path
     */
    public function __construct(public string $root)
    {
        // the file itself: COMPOSER may name another one for the plugin's own use
        /** @var mixed $composer */
        $composer = \json_decode((string) @\file_get_contents($root . '/composer.json'), true);
        $this->composer = \is_array($composer) ? $composer : [];
    }

    /**
     * The Psalm plugin this package is: extra.psalm.pluginClass
     */
    public function pluginClass(): ?string
    {
        /** @var mixed $class */
        $class = $this->section('extra', 'psalm')['pluginClass'] ?? null;

        return \is_string($class) ? \ltrim($class, '\\') : null;
    }

    /**
     * What Composer calls the kind of the package, such as `library` or `psalm-plugin`.
     */
    public function type(): ?string
    {
        /** @var mixed $type */
        $type = $this->composer['type'] ?? null;

        return \is_string($type) ? $type : null;
    }

    /**
     * Where Psalm looks for the packages of the project (CliUtils::getVendorDir()).
     */
    public function vendorDirectory(): string
    {
        $directory = Machine::variable('COMPOSER_VENDOR_DIR');

        if ($directory === null) {
            $file = $this->root . '/' . \basename(\trim(Machine::variable('COMPOSER') ?? 'composer.json'));
            /** @var mixed $composer */
            $composer = \json_decode((string) @\file_get_contents($file), true);
            /** @var mixed $directory */
            $directory = \is_array($composer) && \is_array($composer['config'] ?? null) ? $composer['config']['vendor-dir'] ?? null : null;
            $directory = \is_string($directory) ? $directory : 'vendor';
        }

        return \str_starts_with($directory, '/') ? $directory : $this->root . '/' . $directory;
    }

    /**
     * The real path of the file that composer.json maps a class to with its prefixes. A classmap names no classes.
     */
    public function fileOf(string $class): ?string
    {
        $loader = new ClassLoader();

        foreach (['autoload', 'autoload-dev'] as $section) {
            foreach (['psr-4' => $loader->addPsr4(...), 'psr-0' => $loader->add(...)] as $kind => $add) {
                /** @var mixed $paths */
                foreach ($this->section($section, $kind) as $prefix => $paths) {
                    $add((string) $prefix, \array_map(fn(string $path): string => $this->root . '/' . $path, \array_values(\array_filter((array) $paths, 'is_string'))));
                }
            }
        }

        $file = $loader->findFile($class);
        $real = $file === false ? false : \realpath($file);

        return $real === false ? null : $real;
    }

    /**
     * The code and the stubs of the package itself: what its autoload sections name, stubs/ and stub/. The fixtures of
     * its suites are left out, Psalm keys its cache on them.
     *
     * @return list<string> sorted
     */
    public function ownFiles(): array
    {
        $files = [];

        foreach (['composer.json', ...self::STUBS, ...$this->autoloaded('autoload'), ...$this->autoloaded('autoload-dev')] as $path) {
            $path = $this->root . '/' . $path;

            if (\is_file($path)) {
                $files[$path] = true;
            } elseif (\is_dir($path)) {
                $files += self::filesIn(\rtrim($path, '/'));
            }
        }

        \ksort($files, \SORT_STRING);

        return \array_keys($files);
    }

    /**
     * The directories and files with the code and the stubs of the package, those that exist.
     *
     * @return list<string> relative to the root, '' for the root itself
     */
    public function sources(): array
    {
        return \array_values(\array_filter(
            \array_unique([...$this->autoloaded('autoload'), ...self::STUBS]),
            fn(string $path): bool => \file_exists($this->root . '/' . $path),
        ));
    }

    /**
     * The constraint on PHP in composer.json.
     */
    public function phpConstraint(): ?string
    {
        /** @var mixed $constraint */
        $constraint = $this->section('require')['php'] ?? null;

        return \is_string($constraint) ? $constraint : null;
    }

    /**
     * @param 'autoload'|'autoload-dev' $section
     * @return list<string> the paths it names, relative to the root
     */
    private function autoloaded(string $section): array
    {
        $paths = [];

        foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $kind) {
            /** @var mixed $path */
            foreach (self::flatten($this->section($section, $kind)) as $path) {
                if (\is_string($path)) {
                    $paths[] = \trim($path, '/');
                }
            }
        }

        return $paths;
    }

    /**
     * @return array<string, true>
     */
    private static function filesIn(string $directory): array
    {
        $filter = static function (mixed $file): bool {
            \assert($file instanceof \SplFileInfo);
            $name = $file->getFilename();

            return !$file->isDir()
                || ($name[0] !== '.' && $name !== 'vendor' && $name !== 'node_modules'
                    && !(($name === 'fixtures' || $name === 'support') && Suite::isSuite($file->getPath())));
        };
        $files = [];
        /** @var iterable<\SplFileInfo> $entries */
        $entries = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            $filter,
        ));

        foreach ($entries as $file) {
            // a copy of a psalm.xml that a run beside this one wrote
            if ($file->isFile() && !\str_starts_with($file->getFilename(), '.psalm-tester-')) {
                $files[$file->getPathname()] = true;
            }
        }

        return $files;
    }

    private static function flatten(array $values): array
    {
        $flat = [];
        \array_walk_recursive($values, static function (mixed $value) use (&$flat): void {
            /** @psalm-suppress MixedAssignment */
            $flat[] = $value;
        });

        return $flat;
    }

    private function section(string ...$names): array
    {
        $section = $this->composer;

        foreach ($names as $name) {
            /** @var mixed $section */
            $section = $section[$name] ?? null;

            if (!\is_array($section)) {
                return [];
            }
        }

        return $section;
    }
}
