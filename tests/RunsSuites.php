<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests;

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\Attributes\After;
use Psalm\Tester\Files;
use Psalm\Tester\RunResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\Verdict;

/**
 * Copies of the example suite in a temporary directory, and results in the form of SuiteCase::$expected.
 */
trait RunsSuites
{
    private const ROOT = __DIR__ . '/..';
    private const PLUGIN = 'Psalm\Tester\Tests\Plugin\Plugin';

    /** @var list<string> */
    private array $directories = [];

    #[After]
    protected function removeDirectories(): void
    {
        array_map(Files::remove(...), $this->directories);
        $this->directories = [];
    }

    private function directory(): string
    {
        $directory = sys_get_temp_dir() . '/psalm-tester-tests-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $directory = (string) realpath($directory);
        $this->directories[] = $directory;

        return $directory;
    }

    private static function isPsalm6(): bool
    {
        // also a branch with the alias 6.x-dev
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '^6.0');
    }

    /**
     * @param array<string, string> $files
     * @return string the suite directory
     */
    private function suite(array $files = [], string $name = 'example'): string
    {
        $suite = $this->directory() . '/' . $name;
        self::write($suite, [
            ...array_map(
                static fn(string $file): string => (string) file_get_contents(__DIR__ . '/Suites/example/' . $file),
                array_combine($names = ['psalm.xml', 'support/functions.php', 'fixtures/Answer.php', 'fixtures/Forbidden.php', 'fixtures/Nested/Scope.php'], $names),
            ),
            ...$files,
        ]);

        return $suite;
    }

    /**
     * A project of its own with the example plugin as Acme\Plugin, whose vendor/ uses the packages of this one.
     *
     * @param string $directory where the plugin lies
     */
    private function pluginProject(string $directory): string
    {
        $root = $this->directory();
        $vendor = (string) realpath(self::ROOT . '/vendor');
        $rename = static fn(string $file): string => str_replace('Psalm\Tester\Tests\Plugin', 'Acme', (string) file_get_contents($file));
        $files = [];

        foreach (['Plugin', 'Hooks', 'ExampleForbiddenCall'] as $class) {
            $files[$directory . '/' . $class . '.php'] = $rename(self::ROOT . '/tests/Plugin/' . $class . '.php');
        }

        foreach (['support/functions.php', 'fixtures/Answer.php', 'fixtures/Forbidden.php', 'fixtures/Nested/Scope.php', 'psalm.xml'] as $file) {
            $files['tests/psalm/example/' . $file] = $rename(self::ROOT . '/tests/Suites/example/' . $file);
        }

        self::write($root, $files + [
            'composer.json' => '{"autoload": {"psr-4": {"Acme\\\": "src"}}, "extra": {"psalm": {"pluginClass": "Acme\\\Plugin"}}}',
            'vendor/autoload.php' => \sprintf('<?php $loader = require %s; $loader->addPsr4("Acme\\\", %s); return $loader;', var_export($vendor . '/autoload.php', true), var_export($root . '/' . $directory, true)),
            'vendor/bin/psalm' => \sprintf('<?php require %s;', var_export($vendor . '/vimeo/psalm/psalm', true)),
            // without the tester, whose repository is not a part of the project
            'vendor/composer/installed.php' => \sprintf('<?php $installed = require %s; unset($installed["versions"]["psalm/tester"]); return $installed;', var_export($vendor . '/composer/installed.php', true)),
        ]);

        return $root;
    }

    /**
     * A pluginProject() with other fixtures.
     *
     * @param array<string, string> $fixtures
     */
    private function projectWith(array $fixtures, string $plugin = 'Acme\Plugin'): string
    {
        $root = $this->pluginProject('src');
        $suite = $root . '/tests/psalm/example';
        Files::remove($suite . '/fixtures');
        self::write($suite . '/fixtures', $fixtures);
        self::write($suite, ['psalm.xml' => str_replace('Acme\Plugin', $plugin, (string) file_get_contents($suite . '/psalm.xml'))]);

        return $root;
    }

    private static function git(string $root, string ...$arguments): void
    {
        $process = proc_open(['git', '-C', $root, '-c', 'user.name=T', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', ...$arguments], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
    }

    /**
     * @param array<string, string> $files
     */
    private static function write(string $directory, array $files): void
    {
        foreach ($files as $file => $contents) {
            $path = $directory . '/' . $file;
            @mkdir(\dirname($path), 0o777, true);
            file_put_contents($path, $contents);
        }
    }

    /**
     * @return list<string>
     */
    private static function describe(RunResult $result): array
    {
        $lines = [];

        foreach ($result->suites as $suite) {
            foreach ($suite->problems as $problem) {
                $lines[] = ($problem->verdict->value ?? 'note') . ': ' . $problem->kind;
            }

            foreach ($suite->files as $file) {
                if ($file->verdict !== Verdict::Pass) {
                    $lines[] = \sprintf(
                        '%s %s: %s',
                        $file->verdict->value,
                        Files::relative($file->file, $suite->plan->suite->directory),
                        implode(', ', array_map(static fn(Finding $finding): string => $finding->kind . ($finding->line === null ? '' : '@' . $finding->line), $file->findings)),
                    );
                }
            }
        }

        return $lines;
    }
}
