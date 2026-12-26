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

    public function name(): ?string
    {
        /** @var mixed $name */
        $name = $this->composer['name'] ?? null;

        return \is_string($name) ? $name : null;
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
            $file = $this->root . '/' . basename(trim(Machine::variable('COMPOSER') ?? 'composer.json'));
            /** @var mixed $composer */
            $composer = json_decode((string) @file_get_contents($file), true);
            /** @var mixed $directory */
            $directory = \is_array($composer) && \is_array($composer['config'] ?? null) ? $composer['config']['vendor-dir'] ?? null : null;
            $directory = \is_string($directory) ? $directory : 'vendor';
        }

        return str_starts_with($directory, '/') ? $directory : $this->root . '/' . $directory;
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
