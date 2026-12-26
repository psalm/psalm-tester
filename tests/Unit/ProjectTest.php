<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use Amp\NullCancellation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Files;
use Psalm\Tester\Requirement\ComposerRuntimeProbe;
use Psalm\Tester\Plan\Capabilities;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Plan\ScanCache;
use Psalm\Tester\Project;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Verdict\PluginUnderTest;

/**
 * What the tester reads in the project under test: its plugin, its Psalm and what the scan cache depends on.
 */
final class ProjectTest extends TestCase
{
    use RunsSuites;

    /** VENDOR: where Acme\\ lies, from the vendor directory */
    private const AUTOLOAD = '<?php require_once \'' . __DIR__ . '/../../vendor/composer/ClassLoader.php\'; $loader = new Composer\Autoload\ClassLoader(); $loader->addPsr4("Acme\\\\", __DIR__ . "VENDOR"); $loader->addPsr4("Lib\\\\", __DIR__ . "/lib"); $loader->register(); return $loader;';

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('providePlugins')]
    public function testThePluginOfTheProject(array $files, ?string $class, string $environment, ?string $expected): void
    {
        $root = $this->project($files);
        \putenv($environment === '' ? 'COMPOSER_VENDOR_DIR' : 'COMPOSER_VENDOR_DIR=' . $root . '/' . $environment);

        try {
            $project = new Project($root);
            $autoloadFiles = Capabilities::of($root . '/vendor/bin/psalm')->autoloadFiles($project);
            $plugin = PluginUnderTest::of($project, $class, $autoloadFiles, new ComposerRuntimeProbe($autoloadFiles, $root, new NullCancellation()));
        } finally {
            \putenv('COMPOSER_VENDOR_DIR');
        }

        self::assertSame($expected, $plugin === null ? null : \sprintf('%s %s %s%s', $plugin->class, Files::relative((string) $plugin->file, $root), $plugin->isInProject ? 'own' : 'foreign', $plugin->failure === null ? '' : ' failed'));
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string, string, ?string}>
     */
    public static function providePlugins(): iterable
    {
        $autoload = static fn(string $directory): string => \str_replace('VENDOR', $directory, self::AUTOLOAD);

        yield 'the working copy' => [[], null, '', 'Acme\Plugin src/Plugin.php own'];
        yield 'a package' => [[], '\Lib\Plugin', '', 'Lib\Plugin vendor/lib/Plugin.php foreign'];
        yield 'none' => [[], 'Acme\Missing', '', 'Acme\Missing  foreign'];
        yield 'stubs or a config' => [['composer.json' => '{"autoload": {"psr-4": {"Acme\\\\": "src"}}}'], null, '', null];
        yield 'a plugin that does not say its class' => [['composer.json' => '{"type": "psalm-plugin"}'], null, '', '  foreign'];
        yield 'the vendor directory of the environment' => [
            ['other/autoload.php' => $autoload('/copy'), 'other/copy/Plugin.php' => '<?php namespace Acme; class Plugin {}'],
            null,
            'other',
            'Acme\Plugin other/copy/Plugin.php foreign',
        ];
        yield 'another copy in the project' => [
            ['other/autoload.php' => $autoload('/../copy'), 'copy/Plugin.php' => '<?php namespace Acme; class Plugin {}'],
            null,
            'other',
            'Acme\Plugin copy/Plugin.php foreign',
        ];
        yield 'an autoloader that fails' => [['vendor/autoload.php' => '<?php throw new Exception();'], null, '', 'Acme\Plugin  foreign failed'];
    }

    public function testWhatPsalmCanDo(): void
    {
        $root = $this->project();
        $binary = $root . '/vendor/bin/psalm';
        $capabilities = Capabilities::of($binary);

        self::assertSame(['7.51.0', $root . '/vendor'], [$capabilities->version, $capabilities->installation?->vendor]);
        self::assertSame([\PHP_BINARY, $binary, '--test'], $capabilities->command(['--test']));

        // as in Psalm 7.50 and 6
        \unlink($root . '/vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('which has no --test: psalm-tester needs Psalm 7.51 or later');

        Capabilities::of($binary);
    }

    /**
     * Each of these can change what Psalm keeps from a scan without Psalm noticing.
     */
    public function testTheScanCacheIsOnlyUsedAgainInTheSameWorld(): void
    {
        $root = $this->project();
        $suite = $root . '/tests/psalm/a';
        self::assertNull($this->cacheDirectory($root), 'the first run in a world is cold');
        $first = $this->cacheDirectory($root);
        self::assertNotNull($first);
        self::assertSame($first, $this->cacheDirectory($root), 'nothing changed');

        // what Psalm does see
        self::write($suite, ['fixtures/A.php' => '<?php f();', 'fixtures/New.php' => '<?php']);
        self::assertSame($first, $this->cacheDirectory($root), 'a fixture');
        self::write($root, ['README.md' => 'new']);
        self::assertSame($first, $this->cacheDirectory($root), 'another file');

        $seen = [$first => true];

        foreach ([
            'src/Plugin.php' => '<?php /* new */',
            'src/Hooks/New.php' => '<?php',
            'stubs/a.phpstub' => '<?php // new',
            'helpers.php' => '<?php // new',
            'vendor/composer/installed.php' => '<?php return ["versions" => ["new/package" => [], "vimeo/psalm" => ["pretty_version" => "7.51.0", "install_path" => __DIR__ . "/../vimeo/psalm"]]];',
            'tests/psalm/a/psalm.xml' => '<psalm autoloader="../boot/autoload.php" errorLevel="2"/>',
            'tests/psalm/boot/autoload.php' => '<?php // new',
            'tests/psalm/boot/beside.php' => '<?php // new',
        ] as $file => $contents) {
            self::write($root, [$file => $contents]);
            self::assertNull($this->cacheDirectory($root), $file);
            $directory = (string) $this->cacheDirectory($root);
            self::assertArrayNotHasKey($directory, $seen, $file);
            $seen[$directory] = true;
        }
    }

    public function testACommitOfTheProjectIsNoNewWorld(): void
    {
        $installed = static fn(string $root, string $psalm): array => ['vendor/composer/installed.php' => '<?php return ["versions" => ["acme/plugin" => ["reference" => "' . $root . '", "install_path" => __DIR__ . "/../.."], "vimeo/psalm" => ["pretty_version" => "7.51.0", "reference" => "' . $psalm . '", "install_path" => __DIR__ . "/../vimeo/psalm"]]];'];
        $root = $this->project($installed('one', 'a'));

        self::assertNull($this->cacheDirectory($root));
        self::write($root, $installed('two', 'a'));
        self::assertNotNull($this->cacheDirectory($root));
        self::write($root, $installed('two', 'b'));
        self::assertNull($this->cacheDirectory($root));
    }

    public function testAConfigThatSetsACacheDirectoryRunsCold(): void
    {
        $root = $this->project(['tests/psalm/a/psalm.xml' => '<psalm cacheDirectory="cache"/>']);

        self::assertNull($this->cacheDirectory($root));
        self::assertNull($this->cacheDirectory($root));
    }

    public function testAWorldThatChangesDuringTheRunLeavesNoCache(): void
    {
        $root = $this->project();
        $cache = new ScanCache(new Project($root), Capabilities::of($root . '/vendor/bin/psalm'), $root . '/cache');
        $cache->directory(self::plan($root));
        $directory = (string) $cache->directory(self::plan($root));
        $cache->close();
        self::assertDirectoryExists($directory);

        $cache->directory(self::plan($root));
        self::write($root, ['src/Plugin.php' => '<?php /* changed by the developer while Psalm runs */']);
        $cache->close();
        self::assertDirectoryDoesNotExist($directory);
    }

    private function cacheDirectory(string $root): ?string
    {
        return (new ScanCache(new Project($root), Capabilities::of($root . '/vendor/bin/psalm'), $root . '/cache'))->directory(self::plan($root));
    }

    private static function plan(string $root): RunPlan
    {
        $selection = Selection::whole(Suite::load($root . '/tests/psalm/a'));

        return new RunPlan($selection, new Snapshot([], ''), [], $selection->fixtures);
    }

    /**
     * @param array<string, string> $files
     */
    private function project(array $files = []): string
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => '{"autoload": {"psr-4": {"Acme\\\\": "src/"}, "files": ["helpers.php"]}, "extra": {"psalm": {"pluginClass": "Acme\\\\Plugin"}}}',
            'helpers.php' => '<?php',
            'src/Plugin.php' => '<?php namespace Acme; class Plugin {}',
            'stubs/a.phpstub' => '<?php',
            'tests/psalm/a/psalm.xml' => '<psalm autoloader="../boot/autoload.php"/>',
            'tests/psalm/a/fixtures/A.php' => '<?php',
            'tests/psalm/boot/autoload.php' => '<?php require __DIR__ . "/beside.php";',
            'tests/psalm/boot/beside.php' => '<?php',
            'vendor/autoload.php' => \str_replace('VENDOR', '/../src', self::AUTOLOAD),
            'vendor/bin/psalm' => "#!/usr/bin/env php\n<?php",
            'vendor/lib/Plugin.php' => '<?php namespace Lib; class Plugin {}',
            'vendor/composer/installed.php' => '<?php return ["versions" => ["vimeo/psalm" => ["pretty_version" => "7.51.0", "install_path" => __DIR__ . "/../vimeo/psalm"]]];',
            'vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => '<?php',
            ...$files,
        ]);

        return $root;
    }
}
