<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Composer\Autoload\ClassLoader;
use Symfony\Component\Filesystem\Path;

/**
 * The package under test: the directory with the composer.json that Psalm runs in.
 */
final readonly class Project
{
    private const STUBS = ['stubs', 'stub'];

    private array $composer;

    /**
     * @param string $root real path
     * @throws \InvalidArgumentException when composer.json cannot be read, which would leave the plugin unknown
     */
    public function __construct(public string $root)
    {
        // the file itself: COMPOSER may name another one for the plugin's own use
        $file = $root . '/composer.json';
        /** @var mixed $composer */
        $composer = file_exists($file) ? json_decode((string) @file_get_contents($file), true) : [];

        if (!\is_array($composer)) {
            throw new \InvalidArgumentException(\sprintf('%s is not a JSON object, or cannot be read.', $file));
        }

        $this->composer = $composer;
    }

    /**
     * The Psalm plugin this package is: extra.psalm.pluginClass.
     */
    public function pluginClass(): ?string
    {
        /** @var mixed $class */
        $class = $this->section('extra', 'psalm')['pluginClass'] ?? null;

        return \is_string($class) ? ltrim($class, '\\') : null;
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
     * Where the packages of the project are, for Composer and for Psalm 7 (CliUtils::getVendorDir()).
     */
    public function vendorDirectory(): string
    {
        $directory = Machine::variable('COMPOSER_VENDOR_DIR') ?? $this->configuredVendorDirectory();

        return str_starts_with($directory, '/') ? $directory : $this->root . '/' . $directory;
    }

    /**
     * The vendor directory as composer.json has it, relative or absolute.
     */
    public function configuredVendorDirectory(): string
    {
        $file = $this->root . '/' . basename(trim(Machine::variable('COMPOSER') ?? 'composer.json'));
        /** @var mixed $composer */
        $composer = json_decode((string) @file_get_contents($file), true);
        /** @var mixed $directory */
        $directory = \is_array($composer) && \is_array($composer['config'] ?? null) ? $composer['config']['vendor-dir'] ?? null : null;

        return \is_string($directory) ? $directory : 'vendor';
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
                    $add((string) $prefix, array_map(fn(string $path): string => $this->root . '/' . $path, array_values(array_filter((array) $paths, 'is_string'))));
                }
            }
        }

        $file = $loader->findFile($class);
        $real = $file === false ? false : realpath($file);

        return $real === false ? null : $real;
    }

    /**
     * What composer.json has the autoloader load from outside of the project. A name with a wildcard stays one.
     *
     * @return list<string> absolute paths
     */
    public function outsideSources(): array
    {
        $paths = array_map(fn(string $path): string => Path::makeAbsolute($path, $this->root), [...$this->autoloaded('autoload'), ...$this->autoloaded('autoload-dev')]);

        return array_values(array_filter($paths, fn(string $path): bool => (file_exists($path) || str_contains($path, '*')) && !str_starts_with($path . '/', $this->root . '/')));
    }

    /**
     * The directories and files with the code and the stubs of the package, those that exist.
     *
     * @return list<string> relative to the root, '' for the root itself
     */
    public function sources(): array
    {
        return array_values(array_filter(
            array_unique([...$this->autoloaded('autoload'), ...self::STUBS]),
            fn(string $path): bool => file_exists($this->root . '/' . $path),
        ));
    }

    public function name(): ?string
    {
        /** @var mixed $name */
        $name = $this->composer['name'] ?? null;

        return \is_string($name) ? $name : null;
    }

    /**
     * What composer.json requires of a package, or of `php`, also for development.
     */
    public function constraint(string $package): ?string
    {
        /** @var mixed $constraint */
        $constraint = $this->section('require')[$package] ?? $this->section('require-dev')[$package] ?? null;

        return \is_string($constraint) ? $constraint : null;
    }

    /**
     * The versions of a package, or of `php`, that composer.json does not allow beside this one.
     */
    public function conflict(string $package): ?string
    {
        /** @var mixed $constraint */
        $constraint = $this->section('conflict')[$package] ?? null;

        return \is_string($constraint) ? $constraint : null;
    }

    /**
     * @return list<string> the names of the packages that composer.json requires, also for development
     */
    public function dependencies(): array
    {
        $names = array_map('strval', array_keys($this->section('require') + $this->section('require-dev')));

        return array_values(array_filter($names, static fn(string $name): bool => str_contains($name, '/')));
    }

    /**
     * The libraries that the package is about, as far as composer.json tells: it requires them for its own development,
     * and binds its users to a version of them with `conflict`.
     *
     * @return list<string>
     */
    public function libraries(): array
    {
        return array_values(array_intersect($this->dependencies(), array_map('strval', array_keys($this->section('conflict')))));
    }

    /**
     * @return list<string> what extra.branch-alias calls the branches, such as `4.x-dev`
     */
    public function branchAliases(): array
    {
        return array_values(array_filter($this->section('extra', 'branch-alias'), 'is_string'));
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
                    $paths[] = rtrim($path, '/');
                }
            }
        }

        return $paths;
    }

    private static function flatten(array $values): array
    {
        $flat = [];
        array_walk_recursive($values, static function (mixed $value) use (&$flat): void {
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
