<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use Amp\NullCancellation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Files;
use Psalm\Tester\Requirement\ComposerRuntimeProbe;
use Psalm\Tester\Plan\Capabilities;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Plan\ScanCache;
use Psalm\Tester\Project;
use Psalm\Tester\Tester;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Produce\Producer;
use Psalm\Tester\Produce\Evidence;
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
            $plugin = PluginUnderTest::of($project, $class, $autoloadFiles, (new ComposerRuntimeProbe($autoloadFiles, $root, new NullCancellation()))->fileOfPlugin(...));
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

    /**
     * The receipt speaks of the class that ran, so nothing else is asked.
     */
    #[TestWith(['src/Plugin.php', []])]
    #[TestWith(['vendor/lib/Plugin.php', ['The plugin under test, Acme\Plugin, was loaded from ROOT/vendor/lib/Plugin.php, which is not the code of this project.']])]
    public function testAReceiptThatNamesTheFilesOfPlugins(string $file, array $problems): void
    {
        $root = $this->project(['vendor/autoload.php' => '<?php throw new Exception("asked");']);
        $receipt = new Receipt('7.54.0', 0, ['Acme\Plugin'], [$root . '/tests/psalm/a/fixtures/A.php'], [$root . '/tests/psalm/a/fixtures/A.php' => [6 => [['line' => 2, 'expected' => '1', 'actual' => '1', 'mismatch' => null, 'suggested_type' => '1']]]], [], null, ['Acme\Plugin' => $root . '/' . $file]);
        $producer = new class (Evidence::of($receipt, [], 0)) implements Producer {
            public function __construct(private Evidence $evidence) {}

            #[\Override]
            public function produce(RunPlan $plan): Evidence
            {
                return $this->evidence;
            }

            #[\Override]
            public function name(): string
            {
                return 'fake';
            }
        };
        $tester = new Tester($root, producer: $producer);
        $result = $tester->run(new RunRequest($tester->select()));

        self::assertSame(\str_replace('ROOT', $root, $problems), \array_column($result->suites[0]->problems, 'message'));
    }

    public function testWhatPsalmCanDo(): void
    {
        $root = $this->project();
        $binary = $root . '/vendor/bin/psalm';
        $capabilities = Capabilities::of($binary);

        self::assertSame(['7.54.0', $root . '/vendor/vimeo/psalm'], [$capabilities->version, $capabilities->source]);
        self::assertSame([\PHP_BINARY, $binary, '--test'], $capabilities->command(['--test']));

        // as in Psalm 7.53
        self::write($root, ['vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => '<?php']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('which psalm-tester cannot read: it needs Psalm 7.54 or later');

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
            self::assertNotNull($directory, $file . \implode(', ', $this->notes));
            self::assertArrayNotHasKey($directory, $seen, $file);
            $seen[$directory] = true;
        }
    }

    public function testASuiteThatIsFastEnoughIsNotCached(): void
    {
        $root = $this->project();

        self::assertNull($this->cacheDirectory($root, 2.9));
        self::assertNull($this->cacheDirectory($root, 3.0), 'the last cold run took less than 3 s');
        self::assertNotNull($this->cacheDirectory($root));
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
    public function testARunThatDependsOnTheUnknownIsCold(string $config, string $why, array $links = []): void
    {
        $root = $this->project(['tests/psalm/a/psalm.xml' => $config, '../boot.php' => '<?php', 'resources/a' => '']);

        foreach ($links as $link => $target) {
            \symlink($target, $root . '/' . $link);
        }

        self::assertNull($this->cacheDirectory($root));
        self::assertNull($this->cacheDirectory($root));
        self::assertStringContainsString($why, \implode("\n", $this->notes));
    }

    public function testALinkedDirectoryOfTheProjectIsLookedAt(): void
    {
        $root = $this->project(['../elsewhere/rules.json' => '1']);
        \symlink($root . '/../elsewhere', $root . '/rules');
        \symlink($root, $root . '/loop');
        $this->cacheDirectory($root);
        self::assertNotNull($this->cacheDirectory($root));
        self::write($root, ['../elsewhere/rules.json' => '2']);

        self::assertNull($this->cacheDirectory($root));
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
     * What a run gets, which takes $seconds when it is cold.
     */
    private function cacheDirectory(string $root, float $seconds = 5.0): ?string
    {
        $cache = $this->cache($root);
        $plan = self::plan($root);
        $directory = $cache->directory($plan);
        $cache->measured($plan->withCacheDirectory($directory), $seconds);
        $this->notes = $cache->close();

        return $directory;
    }

    private function cache(string $root): ScanCache
    {
        $project = new Project($root);
        $psalm = Capabilities::of($root . '/vendor/bin/psalm');

        return new ScanCache($project, $psalm, $psalm->autoloadFiles($project), $root . '/cache', [$root . '/junit.xml']);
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
        $root = $this->directory() . '/project';
        self::write($root, [
            'composer.json' => '{"autoload": {"psr-4": {"Acme\\\\": "src/"}, "classmap": ["../outside"], "files": ["helpers.php"]}, "extra": {"psalm": {"pluginClass": "Acme\\\\Plugin"}}}',
            '../outside/Class.php' => '<?php',
            '../stubs/deep/a.phpstub' => '<?php',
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
            'vendor/composer/installed.php' => '<?php return ["versions" => ["vimeo/psalm" => ["pretty_version" => "7.54.0", "install_path" => __DIR__ . "/../vimeo/psalm"]]];',
            'vendor/vimeo/psalm/src/Psalm/Internal/Testing/TestRun.php' => "<?php 'plugin_files'",
            ...$files,
        ]);

        return $root;
    }
}
