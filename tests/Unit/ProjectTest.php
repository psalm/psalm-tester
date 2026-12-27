<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Files;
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

    /** @var list<string> of the last run */
    private array $notes = [];

    #[TestWith(['{"autoload": {"psr-4": {"Acme\\\": "src"}}, "extra": {"psalm": {"pluginClass": "\\\Acme\\\Plugin"}}}', null, 'Acme\Plugin src/Plugin.php'])]
    #[TestWith(['{"autoload-dev": {"psr-0": {"Lib_": "vendor/x", "": "src"}}}', 'Plugin', 'Plugin src/Plugin.php'])]
    #[TestWith(['{"autoload": {"classmap": ["src"]}}', 'Acme\Plugin', 'Acme\Plugin '])]
    #[TestWith(['{"type": "psalm-plugin"}', null, ' '])]
    // stubs or a config
    #[TestWith(['{"type": "library"}', null, null])]
    public function testThePluginOfTheProject(string $composer, ?string $class, ?string $expected): void
    {
        $root = $this->project(['composer.json' => $composer]);
        $plugin = PluginUnderTest::of(new Project($root), $class, []);

        self::assertSame($expected, $plugin === null ? null : $plugin->class . ' ' . Files::relative((string) $plugin->file, $root));
    }

    /**
     * It hides errors: those in the code after another error, and all but Tainted* in a taint analysis.
     */
    public function testPsalm6230IsRefused(): void
    {
        $root = $this->project([
            ...self::installedPsalm('"pretty_version" => "6.23.0", "version" => "6.23.0.0"'),
            'vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => "<?php 'selection'",
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is Psalm 6.23.0, which psalm-tester cannot read: it needs Psalm 6.23.1 or later');

        Capabilities::of($root . '/vendor/bin/psalm');
    }

    public function testWhatPsalmCanDo(): void
    {
        $root = $this->project();
        $binary = $root . '/vendor/bin/psalm';
        $capabilities = Capabilities::of($binary);

        self::assertSame(['7.54.0', $root . '/vendor/vimeo/psalm'], [$capabilities->version, $capabilities->source]);
        self::assertSame([PHP_BINARY, $binary, '--test'], $capabilities->command(['--test']));

        // as in Psalm 7.53
        self::write($root, ['vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => '<?php']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('which psalm-tester cannot read: it needs Psalm 6.23.1 or later, or 7.54 or later');

        Capabilities::of($binary);
    }

    /**
     * The `requires` directives are about the packages that Psalm finds.
     */
    #[TestWith(['"pretty_version" => "7.54.0", "version" => "7.54.0.0"', 'elsewhere/vendor'])]
    #[TestWith(['"pretty_version" => "dev-master", "version" => "dev-master", "aliases" => ["7.x-dev"]', 'elsewhere/vendor'])]
    #[TestWith(['"pretty_version" => "6.23.1", "version" => "6.23.1.0"', 'project/vendor'])]
    #[TestWith(['"pretty_version" => "6.x-dev", "version" => "6.9999999.9999999.9999999-dev"', 'project/vendor'])]
    #[TestWith(['"pretty_version" => "dev-fix", "version" => "dev-fix", "aliases" => ["6.x-dev"]', 'project/vendor'])]
    public function testOnlyPsalm7LooksForPackagesWhereTheEnvironmentSays(string $package, string $expected): void
    {
        $root = $this->project([...self::installedPsalm($package), '../elsewhere/vendor/autoload.php' => '<?php']);
        $before = getenv('COMPOSER_VENDOR_DIR');
        putenv('COMPOSER_VENDOR_DIR=' . \dirname($root) . '/elsewhere/vendor');

        try {
            $files = Capabilities::of($root . '/vendor/bin/psalm')->autoloadFiles(new Project($root));
        } finally {
            putenv('COMPOSER_VENDOR_DIR' . ($before === false ? '' : '=' . $before));
        }

        self::assertSame(\dirname($root) . '/' . $expected . '/autoload.php', $files[0]);
    }

    /**
     * It would be a guess what such a Psalm does.
     */
    #[TestWith(['"pretty_version" => "dev-fix", "version" => "dev-fix", "aliases" => []', 'dev-fix'])]
    // the alias that Composer gives to a default branch without one
    #[TestWith(['"pretty_version" => "dev-7.x", "version" => "dev-7.x", "aliases" => ["9999999-dev"]', 'dev-7.x'])]
    #[TestWith(['"pretty_version" => "1.0.0+no-version-set", "version" => "1.0.0.0"', '1.0.0+no-version-set'])]
    public function testAPsalmOfAnUnknownMajorVersionIsRefused(string $package, string $version): void
    {
        $root = $this->project(self::installedPsalm($package));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is Psalm ' . $version . ', which may be Psalm 6 or 7: pass --psalm=PATH with Psalm 6.23.1 or later, or 7.54 or later');

        Capabilities::of($root . '/vendor/bin/psalm');
    }

    /**
     * `psalm --version` names the branch, and only the composer.json of Psalm knows its alias.
     */
    #[TestWith(['dev-master@86bca4c', false])]
    #[TestWith(['dev-next@86bca4c', true])]
    #[TestWith(['6.x-dev@1ddf8fd', true])]
    // as COMPOSER_ROOT_VERSION can have it
    #[TestWith(['v7.54.0@86bca4c', false])]
    #[TestWith(['v6.23.1@1ddf8fd', true])]
    #[TestWith(['dev-fix@1ddf8fd', null])]
    public function testACheckoutOfPsalm(string $version, ?bool $isPsalm6): void
    {
        $checkout = $this->directory();
        self::write($checkout, [
            'composer.json' => '{"extra": {"branch-alias": {"dev-master": "7.x-dev", "dev-next": "6.x-dev"}}}',
            'psalm' => "#!/usr/bin/env php\n<?php exit('Psalm {$version}');",
            'src/Psalm/Internal/Testing/TestRun.php' => "<?php 'selection'; Witness::SKIPPED;",
        ]);

        if ($isPsalm6 === null) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('is Psalm dev-fix, which may be Psalm 6 or 7');
        }

        self::assertSame($isPsalm6, Capabilities::of($checkout . '/psalm')->isPsalm6);
    }

    /**
     * Psalm 6 puts each root before the vendor directory of composer.json, also when that is absolute.
     */
    #[TestWith(['7.54.0@86bca4c', ['tools/vendor/autoload.php']])]
    #[TestWith(['6.23.1@1ddf8fd', ['app/vendor/autoload.php', 'tools/vendor/autoload.php']])]
    public function testAnAbsoluteVendorDirectory(string $version, array $expected): void
    {
        $base = $this->directory();
        self::write($base, [
            'app/vendor/acme/pkg/composer.json' => '{"config": {"vendor-dir": "' . $base . '/tools/vendor"}}',
            'app/vendor/autoload.php' => '<?php',
            'tools/vendor/autoload.php' => '<?php',
            'tools/vendor/vimeo/psalm/psalm' => "#!/usr/bin/env php\n<?php exit('Psalm {$version}');",
            'tools/vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => "<?php 'selection'; Witness::SKIPPED;",
        ]);

        $files = Capabilities::of($base . '/tools/vendor/vimeo/psalm/psalm')->autoloadFiles(new Project($base . '/app/vendor/acme/pkg'));

        self::assertSame($expected, array_map(static fn(string $file): string => Files::relative($file, $base), $files));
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

        // what Psalm does see, and what nothing reads
        self::write($suite, ['fixtures/A.php' => '<?php f();', 'fixtures/New.php' => '<?php', '.psalm-tester-1.xml' => '']);
        self::write($root, ['.git/index' => '', 'node_modules/a.js' => '', 'vendor/lib/Plugin.php' => '<?php // new', 'cache/new' => '', 'junit.xml' => 'new']);
        self::assertSame($first, $this->cacheDirectory($root), 'a fixture');

        $seen = [$first => true];

        foreach ([
            'src/Plugin.php' => '<?php /* new */',
            'src/Hooks/New.php' => '<?php',
            'stubs/a.phpstub' => '<?php // new',
            'helpers.php' => '<?php // new',
            'README.md' => 'any file: a plugin can read it',
            'resources/rules.json' => '[]',
            'tests/psalm/a/support/New.php' => '<?php',
            'tests/psalm/a/fixtures/data.json' => '[]',
            'vendor/composer/installed.php' => '<?php return ["versions" => ["new/package" => [], "vimeo/psalm" => ["pretty_version" => "7.54.0", "install_path" => __DIR__ . "/../vimeo/psalm"]]];',
            'tests/psalm/a/psalm.xml' => '<psalm autoloader="../boot/autoload.php" errorLevel="2"/>',
            'tests/psalm/boot/autoload.php' => '<?php // new',
            'tests/psalm/boot/beside.php' => '<?php // new',
            '../outside/Class.php' => '<?php // new',
            '../stubs/deep/a.phpstub' => '<?php // new',
        ] as $file => $contents) {
            if ($file === '../stubs/deep/a.phpstub') {
                self::write($root, ['tests/psalm/a/psalm.xml' => '<psalm><stubs><directory name="../../../../stubs"/></stubs></psalm>']);
                $this->cacheDirectory($root);
            }

            self::write($root, [$file => $contents]);
            self::assertNull($this->cacheDirectory($root), $file);
            $directory = $this->cacheDirectory($root);
            self::assertNotNull($directory, $file . implode(', ', $this->notes));
            self::assertArrayNotHasKey($directory, $seen, $file);
            $seen[$directory] = true;
        }
    }

    public function testAScopedRunUsesTheCacheOfTheSuite(): void
    {
        $root = $this->project(['tests/psalm/a/fixtures/B.php' => '<?php']);
        $suite = Suite::load($root . '/tests/psalm/a');
        $selection = Selection::scoped($suite, [$suite->directory . '/fixtures/B.php']);
        $scoped = new RunPlan($selection, new Snapshot([], ''), [], $selection->fixtures);
        $this->cacheDirectory($root);
        $directory = $this->cacheDirectory($root);

        self::assertNotNull($directory);
        self::assertSame($directory, $this->cache($root)->directory($scoped));
    }

    /**
     * What the run depends on is not known, so a cache could hide a change.
     *
     * @param array<string, string> $links
     */
    #[TestWith(['<psalm autoloader="../../../../boot.php"/>', 'has Psalm run ../../../../boot.php, which is not a file of the project'])]
    #[TestWith(['<psalm><plugins><plugin filename="../../../../boot.php"/></plugins></psalm>', 'has Psalm run ../../../../boot.php'])]
    #[TestWith(['<psalm><fileExtensions><extension name=".x" scanner="../../../../boot.php"/></fileExtensions></psalm>', 'has Psalm run ../../../../boot.php'])]
    #[TestWith(['<psalm><stubs><file name="missing.phpstub"/></stubs></psalm>', 'names missing.phpstub, which is not there'])]
    #[TestWith(['<psalm/>', 'resources/data leads nowhere', ['resources/data' => '/nonexistent']])]
    #[TestWith(['<psalm/>', '/shared/*/src leads nowhere', [], '{"autoload": {"classmap": ["../shared/*/src"]}}'])]
    public function testARunThatDependsOnTheUnknownIsCold(string $config, string $why, array $links = [], string $composer = '{}'): void
    {
        $root = $this->project(['composer.json' => $composer, 'tests/psalm/a/psalm.xml' => $config, '../boot.php' => '<?php', 'resources/a' => '']);

        foreach ($links as $link => $target) {
            symlink($target, $root . '/' . $link);
        }

        self::assertNull($this->cacheDirectory($root));
        self::assertNull($this->cacheDirectory($root));
        self::assertStringContainsString($why, implode("\n", $this->notes));
    }

    public function testALinkedDirectoryOfTheProjectIsLookedAt(): void
    {
        $root = $this->project(['../elsewhere/rules.json' => '1']);
        symlink($root . '/../elsewhere', $root . '/rules');
        symlink($root, $root . '/loop');
        $this->cacheDirectory($root);
        self::assertNotNull($this->cacheDirectory($root));
        self::write($root, ['../elsewhere/rules.json' => '2']);

        self::assertNull($this->cacheDirectory($root));
    }

    public function testALinkThatLeadsToAnotherDirectoryOfTheProject(): void
    {
        $root = $this->project(['rules/one/a' => '1', 'rules/two/a' => '2']);
        symlink('one', $root . '/rules/zz');
        $this->cacheDirectory($root);
        self::assertNotNull($this->cacheDirectory($root));
        unlink($root . '/rules/zz');
        symlink('two', $root . '/rules/zz');

        self::assertNull($this->cacheDirectory($root));
    }

    public function testOldCachesGo(): void
    {
        $root = $this->project([], 'project [1]');
        $this->cacheDirectory($root);
        $suite = \dirname((string) $this->cacheDirectory($root));
        self::write($root . '/cache/gone', ['world/a' => '']);

        foreach (['recent', 'one', 'two'] as $i => $world) {
            self::write($suite, [$world . '/a' => '']);
            touch($suite . '/' . $world, time() - 1_000 * $i);
        }

        touch($root . '/cache/gone', time() - 31 * 24 * 3_600);
        self::assertNotNull($this->cacheDirectory($root));

        // another run may still use it
        self::assertDirectoryExists($suite . '/recent');
        self::assertDirectoryDoesNotExist($suite . '/one');
        self::assertDirectoryDoesNotExist($suite . '/two');
        self::assertDirectoryDoesNotExist($root . '/cache/gone');
    }

    #[TestWith(['{"extra": {"psalm": {"pluginClass": "Acme\\\Plugin"}},}'])]
    #[TestWith([''])]
    #[TestWith(['"text"'])]
    public function testAnInvalidComposerJsonIsAnError(string $composer): void
    {
        $root = $this->project(['composer.json' => $composer]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($root . '/composer.json is not a JSON object');

        new Project($root);
    }

    public function testACommitOfTheProjectIsNoNewWorld(): void
    {
        $installed = static fn(string $root, string $psalm): array => ['vendor/composer/installed.php' => '<?php return ["versions" => ["acme/plugin" => ["reference" => "' . $root . '", "install_path" => __DIR__ . "/../.."], "vimeo/psalm" => ["pretty_version" => "7.54.0", "reference" => "' . $psalm . '", "install_path" => __DIR__ . "/../vimeo/psalm"]]];'];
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

    #[TestWith(['src/Plugin.php'])]
    #[TestWith(['../stubs/a.phpstub'])]
    public function testAWorldThatChangesDuringTheRunLeavesNoCache(string $file): void
    {
        $root = $this->project(['tests/psalm/a/psalm.xml' => '<psalm><stubs><file name="../../../../stubs/a.phpstub"/></stubs></psalm>', '../stubs/a.phpstub' => '<?php']);
        $this->cacheDirectory($root);
        $directory = (string) $this->cacheDirectory($root);
        self::assertDirectoryExists($directory);

        $cache = $this->cache($root);
        self::assertSame($directory, $cache->directory(self::plan($root)));
        self::write($root, [$file => '<?php /* changed by the developer while Psalm runs */']);
        $cache->close();
        self::assertDirectoryDoesNotExist($directory);
    }

    /**
     * What a run gets.
     */
    private function cacheDirectory(string $root): ?string
    {
        $cache = $this->cache($root);
        $directory = $cache->directory(self::plan($root));
        $this->notes = $cache->close();

        return $directory;
    }

    private function cache(string $root): ScanCache
    {
        $project = new Project($root);
        $psalm = Capabilities::of($root . '/vendor/bin/psalm');

        return new ScanCache($project, $psalm, $psalm->autoloadFiles($project), $root . '/cache', [$root . '/junit.xml']);
    }

    /**
     * @param string $package what Composer writes about it
     * @return array<string, string>
     */
    private static function installedPsalm(string $package): array
    {
        return ['vendor/composer/installed.php' => '<?php return ["versions" => ["vimeo/psalm" => [' . $package . ', "install_path" => __DIR__ . "/../vimeo/psalm"]]];'];
    }

    private static function plan(string $root): RunPlan
    {
        $selection = Selection::whole(Suite::load($root . '/tests/psalm/a'));

        return new RunPlan($selection, new Snapshot([], ''), [], $selection->fixtures);
    }

    /**
     * @param array<string, string> $files
     */
    private function project(array $files = [], string $name = 'project'): string
    {
        $root = $this->directory() . '/' . $name;
        self::write($root, [
            'composer.json' => '{"autoload": {"psr-4": {"Acme\\\": "src/"}, "classmap": ["../outside"], "files": ["helpers.php"]}, "extra": {"psalm": {"pluginClass": "Acme\\\Plugin"}}}',
            '../outside/Class.php' => '<?php',
            '../stubs/deep/a.phpstub' => '<?php',
            'helpers.php' => '<?php',
            'src/Plugin.php' => '<?php namespace Acme; class Plugin {}',
            'stubs/a.phpstub' => '<?php',
            'tests/psalm/a/psalm.xml' => '<psalm autoloader="../boot/autoload.php"/>',
            'tests/psalm/a/fixtures/A.php' => '<?php',
            'tests/psalm/boot/autoload.php' => '<?php require __DIR__ . "/beside.php";',
            'tests/psalm/boot/beside.php' => '<?php',
            'vendor/autoload.php' => '<?php',
            'vendor/bin/psalm' => "#!/usr/bin/env php\n<?php",
            'vendor/lib/Plugin.php' => '<?php namespace Lib; class Plugin {}',
            'vendor/composer/installed.php' => '<?php return ["versions" => ["vimeo/psalm" => ["pretty_version" => "7.54.0", "install_path" => __DIR__ . "/../vimeo/psalm"]]];',
            'vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => "<?php 'selection'; Witness::SKIPPED;",
            ...$files,
        ]);

        return $root;
    }
}
