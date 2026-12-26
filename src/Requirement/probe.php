<?php

declare(strict_types=1);

/*
 * The child process of ComposerRuntimeProbe: php probe.php NONCE < [autoload files, questions].json
 * Prints a JSON list between two nonces: a reason per requirement (null: it holds), the file of a plugin class. When anything throws it prints
 * none: a probe that throws says nothing about the requirement.
 */

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;

(static function (string $nonce): void {
    /**
     * The parent process passes the autoloaders of the project under test and of its Psalm.
     *
     * @psalm-taint-escape include
     * @psalm-taint-escape callable
     * @var array{list<string>, list<array{string, string, ?string}>} $input
     */
    $input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    [$autoloadFiles, $questions] = $input;
    $loaders = [];

    foreach ($autoloadFiles as $file) {
        /**
         * @psalm-suppress UnresolvableInclude
         * @var mixed $loader
         */
        $loader = require_once $file;

        if ($loader instanceof ClassLoader) {
            $loaders[] = $loader;
        }
    }

    // as Composer reads the version of a platform package: 8.2.7-1+deb12u1 is 8.2.7
    $satisfies = static function (string $version, string $constraint): bool {
        try {
            (new VersionParser())->normalize($version);
        } catch (UnexpectedValueException) {
            $version = (string) preg_replace('#^([^~+-]+).*$#', '$1', $version);
        }

        return Semver::satisfies($version, $constraint);
    };
    $answers = [];

    foreach ($questions as [$kind, $name, $constraint]) {
        $what = trim(($kind === 'extension' ? 'ext-' . $name : $name) . ' ' . (string) $constraint);

        if ($kind === 'php') {
            $answers[] = $satisfies(PHP_VERSION, (string) $constraint) ? null : sprintf('requires %s, running %s', $what, PHP_VERSION);
        } elseif ($kind === 'extension') {
            $loaded = null;

            foreach (get_loaded_extensions() as $extension) {
                // Composer's name of an extension: zend-opcache is Zend OPcache
                if (strtolower(str_replace(' ', '-', $extension)) === strtolower($name)) {
                    $loaded = $extension;
                }
            }

            $version = $loaded === null ? false : phpversion($loaded);
            $answers[] = match (true) {
                $loaded === null => sprintf('requires %s, which is not loaded', $what),
                $constraint !== null && ($version === false || !$satisfies($version, $constraint)) => sprintf('requires %s, loaded %s', $what, $version === false ? 'without a version' : $version),
                default => null,
            };
        } elseif ($kind === 'package') {
            $answers[] = match (true) {
                !InstalledVersions::isInstalled($name) => sprintf('requires %s, which is not installed', $what),
                $constraint !== null && !InstalledVersions::satisfies(new VersionParser(), $name, $constraint) => sprintf('requires %s, installed %s', $what, (string) InstalledVersions::getPrettyVersion($name)),
                default => null,
            };
        } elseif ($kind === 'plugin') {
            // as Psalm\Config::loadPlugin() does: the first autoloader that knows it, then any
            foreach ($loaders as $loader) {
                $file = $loader->findFile($name);

                if ($file !== false) {
                    /** @psalm-suppress UnresolvableInclude */
                    require_once $file;

                    break;
                }
            }

            $file = class_exists($name) ? (new ReflectionClass($name))->getFileName() : false;
            $answers[] = $file === false ? null : $file;
        } else {
            $exists = match ($kind) {
                'interface' => interface_exists($name),
                'trait' => trait_exists($name),
                'enum' => enum_exists($name),
                default => class_exists($name),
            };
            $answers[] = $exists ? null : sprintf('requires %s %s, which does not exist here', $kind, $name);
        }
    }

    fwrite(STDOUT, "\n" . $nonce . json_encode($answers, JSON_THROW_ON_ERROR) . $nonce . "\n");
})($argv[1] ?? '');
