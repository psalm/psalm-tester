<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Tests\RunsCommands;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Tests\SuiteCases;

/**
 * bin/psalm-tester as a developer runs it.
 */
final class RunTest extends TestCase
{
    use RunsCommands;
    use RunsSuites;
    private const CALLS = "<?php\nuse function Psalm\\Testing\\assertType;\n";

    /**
     * @param list<string> $arguments
     */
    #[TestWith([['walk'], 'Command "walk" is not defined.'])]
    #[TestWith([['tests/Suites/example'], 'tests/Suites/example is no command. Add `run` before the path.'])]
    #[TestWith([['run', '--fast'], 'The "--fast" option does not exist.'])]
    #[TestWith([['run', '--local'], 'The "--local" option does not exist.'])]
    #[TestWith([['run', '--jobs=0', 'tests/Suites/example'], '--jobs takes a whole number from 1 up, not 0.'])]
    #[TestWith([['run', '--threads=x', 'tests/Suites/example'], '--threads takes a whole number from 1 up, not x.'])]
    #[TestWith([['run', '--psalm'], 'The "--psalm" option requires a value.'])]
    #[TestWith([['run', '--format=xml', 'tests/Suites/example'], '--format takes text, json, github, not xml.'])]
    #[TestWith([['run', '--psalm=nowhere', 'tests/Suites/example'], 'Psalm not found at'])]
    #[TestWith([['run', 'tests/Suites'], 'is not inside a suite'])]
    #[TestWith([['run', '--filter=Nothing', 'tests/Suites/example'], 'No fixture has a path or title that matches Nothing.'])]
    #[TestWith([['run', '--filter=(', 'tests/Suites/example'], 'is not a valid regular expression'])]
    #[TestWith([['run', '--plugin=', 'tests/Suites/example'], 'The plugin under test needs the name of a class.'])]
    #[TestWith([['run', '--plugin=\\', 'tests/Suites/example'], 'The plugin under test needs the name of a class.'])]
    #[TestWith([['bless'], 'Not enough arguments (missing: "fixture").'])]
    #[TestWith([['bless', 'tests/Suites/example/psalm.xml'], 'is not a fixture'])]
    #[TestWith([['bless', 'tests/Suites/example/fixtures'], 'is not a fixture'])]
    public function testAUsageErrorIsExitCode1(array $arguments, string $message): void
    {
        [$exitCode, $output, $error] = $this->command($arguments);

        self::assertStringContainsString($message, $error);
        self::assertSame([1, ''], [$exitCode, $output]);
    }

    /**
     * In a project without packages, `requires` is about those of the Psalm that analyses, and so is the report.
     */
    public function testTheVersionsAreThoseOfAPsalmElsewhere(): void
    {
        $root = $this->directory();
        self::write($root, [
            'tests/psalm/a/psalm.xml' => '<?xml version="1.0"?><psalm errorLevel="1" findUnusedCode="false" xmlns="https://getpsalm.org/schema/config"><projectFiles><directory name="fixtures"/></projectFiles></psalm>',
            'tests/psalm/a/fixtures/A.php' => str_replace("<?php\n", "<?php\n// psalm-tester: requires nikic/php-parser\n", self::CALLS) . "assertType('3', 1 + 2);\n",
        ]);

        [$exitCode, $output, $error] = $this->psalmTester(['run', '--no-cache', '--format=json', '--psalm=' . realpath(self::ROOT . '/vendor/bin/psalm')], [], $root);

        self::assertSame(0, $exitCode, $output . $error);
        /** @var array{versions: array{packages: array<string, string>}} $report */
        $report = json_decode($output, true);
        self::assertSame(['nikic/php-parser' => InstalledVersions::getPrettyVersion('nikic/php-parser')], array_diff_key($report['versions']['packages'], ['vimeo/psalm' => true]));
    }

    /**
     * One report, whatever the number of processes and threads and whether the scan cache is cold or warm.
     */
    public function testTheReportIsTheSameForAnyScheduleAndCache(): void
    {
        $files = [];

        for ($i = 0; $i < 12; ++$i) {
            $files['fixtures/Many/' . $i . '.php'] = self::CALLS . "assertType('42', example_answer());\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n";
        }

        $wrong = ['fixtures/Many/5.php' => self::CALLS . "assertType('int', example_answer());\n\$_ = example_forbidden();\n"];
        $dead = ['fixtures/Many/7.php' => self::CALLS . "exit;\nassertType('42', example_answer());\n"];
        $files['psalm.xml'] = str_replace(self::PLUGIN, 'Acme\Plugin', SuiteCases::config());
        $suites = [$this->suite($files, 'a'), $this->suite([...$files, ...$wrong], 'b'), $this->suite([...$files, ...$wrong, ...$dead], 'c')];
        $root = $this->pluginProject('src');
        $cache = ['XDG_CACHE_HOME' => $this->directory()];
        $run = fn(string ...$options): array => $this->psalmTester(['run', '--format=json', ...$options, ...$suites], $cache, $root);
        $expected = $run('--no-cache', '--jobs=1');

        self::assertSame(255, $expected[0], $expected[2]);
        self::assertSame([], glob($cache['XDG_CACHE_HOME'] . '/*'));
        self::assertSame($expected, $run('--jobs=4', '--threads=4'), 'cold, with workers');
        self::assertSame($expected, $run('--jobs=4', '--threads=4'), 'fills the cache, with workers');
        self::assertSame($expected, $run('--jobs=4', '--threads=4'), 'warm, with workers');
        self::assertSame($expected, $run('--jobs=3'), 'warm');
        // Psalm 6 has no cache for `--test`
        self::assertCount(self::isPsalm6() ? 0 : 3, (array) glob($cache['XDG_CACHE_HOME'] . '/psalm-tester/*/*', GLOB_ONLYDIR));
    }

    public function testAnEditIsSeenThroughAWarmCache(): void
    {
        $root = $this->pluginProject('src');
        $suite = $root . '/tests/psalm/example';
        $cache = $this->warm($root);
        self::write($suite, ['support/functions.php' => str_replace('example_forbidden', 'example_allowed', (string) file_get_contents($suite . '/support/functions.php'))]);

        [$exitCode, $output] = $this->psalmTester(['run'], $cache, $root);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('unexpected UndefinedFunction', $output);
    }

    /**
     * A hook that acts while Psalm scans leaves its effect in the cache, and no fixture changes when its input does.
     *
     * @param array{string, string} $edit
     */
    #[TestWith(['<plugin filename="../../../hooks/Hook.php"/>', ['hooks/inc/rules.php', "<?php return 'x';"]], 'a file that a plugin file requires')]
    #[TestWith(['<pluginClass class="Acme\Hook"/>', ['resources/rules.json', '"x"']], 'data that a plugin class reads')]
    #[TestWith(['<pluginClass class="Acme\StubHook"/>', ['data/a.phpstub', '<?php // nothing']], 'a stub that a plugin class reads too')]
    #[TestWith(['<pluginClass class="Acme\SupportHook"/>', ['tests/psalm/example/support/Rules.php', '<?php // nothing']], 'a file of support/')]
    public function testAnEditOfWhatAPluginReadsIsSeenThroughAWarmCache(string $plugin, array $edit): void
    {
        $root = $this->pluginProject('src');
        $hook = <<<'PHP'
            final class Hook implements \Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface, \Psalm\Plugin\PluginEntryPointInterface
            {
                public function __invoke(\Psalm\Plugin\RegistrationInterface $registration, ?\SimpleXMLElement $config = null): void
                {
                    $registration->registerHooksFromClass(self::class);
                }

                public static function afterClassLikeVisit(\Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent $event): void
                {
                    $storage = $event->getStorage();
                    $storage->deprecated = $storage->deprecated || $storage->name === RULES;
                }
            }
            PHP;
        self::write($root, [
            'hooks/Hook.php' => "<?php\n" . str_replace('RULES', "(require __DIR__ . '/inc/rules.php')", $hook),
            'hooks/inc/rules.php' => "<?php return 'Target';",
            'src/Hook.php' => "<?php\nnamespace Acme;\n" . str_replace('RULES', "json_decode((string) file_get_contents(__DIR__ . '/../resources/rules.json'))", $hook),
            'resources/rules.json' => '"Target"',
            'src/StubHook.php' => "<?php\nnamespace Acme;\n" . str_replace(['class Hook', 'RULES'], ['class StubHook', "substr((string) file_get_contents(__DIR__ . '/../data/a.phpstub'), 9)"], $hook),
            'src/SupportHook.php' => "<?php\nnamespace Acme;\n" . str_replace(['class Hook', 'RULES'], ['class SupportHook', "substr((string) file_get_contents(__DIR__ . '/../tests/psalm/example/support/Rules.php'), 9)"], $hook),
            'data/a.phpstub' => '<?php // Target',
            'tests/psalm/example/support/Rules.php' => '<?php // Target',
            'tests/psalm/example/support/Target.php' => '<?php final class Target {}',
            'tests/psalm/example/fixtures/Answer.php' => "<?php\nnew Target(); // error: DeprecatedClass\n",
            'tests/psalm/example/psalm.xml' => str_replace(
                ['</plugins>', 'errorLevel="1"'],
                [$plugin . '</plugins><stubs><file name="../../../data/a.phpstub"/></stubs>', 'errorLevel="1" loadLibraryPlugins="false"'],
                (string) file_get_contents($root . '/tests/psalm/example/psalm.xml'),
            ),
        ]);
        $cache = $this->warm($root);
        self::write($root, [$edit[0] => $edit[1]]);

        [$exitCode, $output] = $this->psalmTester(['run'], $cache, $root);

        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('Psalm reported no DeprecatedClass on line 2', $output);
        self::assertSame(2, $this->psalmTester(['run', '--no-cache'], $cache, $root)[0]);
    }

    /**
     * Runs the suite of a project until its cache is filled and used.
     *
     * @return array{XDG_CACHE_HOME: string}
     */
    private function warm(string $root): array
    {
        $cache = ['XDG_CACHE_HOME' => $this->directory()];

        for ($i = 0; $i < 3; ++$i) {
            [$exitCode, $output] = $this->psalmTester(['run', '-v'], $cache, $root);
            self::assertSame(0, $exitCode, $output);
        }

        self::assertCount(self::isPsalm6() ? 0 : 1, (array) glob($cache['XDG_CACHE_HOME'] . '/psalm-tester/*/*', GLOB_ONLYDIR), $output);

        return $cache;
    }

    public function testAFileThatChangesDuringTheRunIsUnchecked(): void
    {
        $suite = $this->suite(['fixtures/A.php' => "<?php\n\$_ = example_rewrite();\n"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString($suite . '/fixtures/A.php changed during the run', $output);
    }

    /**
     * Something went wrong after Psalm wrote that all is well.
     */
    public function testAPsalmThatEndsOtherwiseThanItsReceiptSaysIsUnchecked(): void
    {
        $suite = $this->suite([
            'boot.php' => '<?php final class Last { public function __destruct() { exit(3); } } $GLOBALS["last"] = new Last();',
            'psalm.xml' => SuiteCases::config('', 'autoloader="boot.php"'),
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(255, $exitCode, $output);
        self::assertStringContainsString('Psalm ended with exit code 3, its receipt says 0', $output);
    }

    /**
     * The selected fixture has no expectation, so its verdict rests on the one that is left out.
     */
    public function testAControlLeftOutThatChangesDuringTheRunIsUnchecked(): void
    {
        $suite = $this->suite([
            'fixtures/A.php' => "<?php\n\$_ = example_answer();\n",
            'fixtures/Forbidden.php' => "<?php\n",
            'fixtures/Nested/Scope.php' => "<?php\n",
            'boot.php' => "<?php file_put_contents(__DIR__ . '/fixtures/Answer.php', '<?php');",
            'psalm.xml' => SuiteCases::config('', 'autoloader="boot.php"'),
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/A.php']);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString($suite . '/fixtures/Answer.php changed during the run', $output);
    }

    /**
     * The plugin of a project is the one its composer.json names, from its own code: Psalm 7 loads its own plugins too.
     */
    #[TestWith(['src', 0, 'OK: 3 passed'])]
    #[TestWith(['vendor/acme', 255, 'which is not the code of this project'])]
    public function testThePluginComesFromTheProject(string $directory, int $expectedExitCode, string $expected): void
    {
        $root = $this->pluginProject($directory);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache'], [], $root);

        self::assertStringContainsString($expected, $output);
        self::assertSame($expectedExitCode, $exitCode);
    }

    /**
     * Psalm takes the plugin from the vendor directory of the environment, where a working copy is only a package.
     */
    public function testAPluginFromTheVendorDirectoryOfTheEnvironmentIsUnchecked(): void
    {
        $root = $this->pluginProject('src');
        $other = $this->pluginProject('vendor/acme');

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--psalm=vendor/bin/psalm'], ['COMPOSER_VENDOR_DIR' => $other . '/vendor'], $root);

        if (self::isPsalm6()) {
            // which does not look there
            self::assertSame(0, $exitCode, $output);

            return;
        }

        self::assertStringContainsString("The plugin under test, Acme\\Plugin, was loaded from {$other}/vendor/acme/Plugin.php, which is not the code of this project.", $output);
        self::assertSame(255, $exitCode);
    }

    /**
     * A file that two suites share is read when one of them names it, whichever suites run.
     */
    public function testARunOfAllSuitesNamesWhatItDidNotRead(): void
    {
        $root = $this->pluginProject('src');
        $config = (string) file_get_contents($root . '/tests/psalm/example/psalm.xml');
        $marker = "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n";
        self::write($root . '/tests/psalm', [
            'example/psalm.xml' => str_replace('</projectFiles>', '<directory name="../shared"/></projectFiles>', $config),
            'shared/Common.php' => $marker,
            'example/deep/psalm.xml' => $config,
            'example/deep/fixtures/A.php' => $marker,
            'forgotten/fixtures/A.php' => $marker,
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache'], [], $root);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString("beside the directory:\n    tests/psalm/forgotten/fixtures\n", $output);
        self::assertStringContainsString("run it with its path:\n    tests/psalm/example/deep/psalm.xml\n", $output);
        self::assertStringNotContainsString('Common.php', $output);

        rename($root . '/tests/psalm/example', $root . '/tests/example');

        foreach (['tests/example/fixtures/Answer.php', 'tests/example'] as $path) {
            self::assertStringNotContainsString('NOTE', $this->psalmTester(['run', '--no-cache', $path], [], $root)[1]);
        }
    }

    public function testAPluginThatIsNotLoadedIsUnchecked(): void
    {
        $root = $this->pluginProject('src');
        // Psalm reports what the fixtures expect without the plugin as well
        self::write($root . '/tests/psalm/example', [
            'psalm.xml' => (string) preg_replace('~<plugins>.*</plugins>~s', '', SuiteCases::config()),
            'fixtures/Answer.php' => self::CALLS . "assertType('int', example_answer());\n",
            'fixtures/Forbidden.php' => "<?php\n",
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache'], [], $root);

        self::assertStringContainsString('The plugin under test, Acme\Plugin, was not loaded', $output);
        self::assertSame(255, $exitCode);
    }

    public function testRequirementsAreAnsweredByTheProject(): void
    {
        $suite = $this->suite([
            'fixtures/Holds.php' => "<?php\n// psalm-tester: requires php >=8.2\n// psalm-tester: requires ext-tokenizer\n// psalm-tester: requires vimeo/psalm >=6.23\n// psalm-tester: requires class Psalm\\Config\n// psalm-tester: requires interface Psalm\\Plugin\\PluginEntryPointInterface\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
            'fixtures/Php.php' => "<?php\n// psalm-tester: requires php <8.2\n",
            'fixtures/Extension.php' => "<?php\n// psalm-tester: requires ext-nothing ^1\n",
            'fixtures/Package.php' => "<?php\n// psalm-tester: requires vimeo/psalm <6\n",
            'fixtures/Type.php' => "<?php\n// psalm-tester: requires class Acme\\Nothing\n",
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('4 passed, 4 skipped', $output);
        self::assertStringContainsString('1 skipped: requires php <8.2, running ' . PHP_VERSION . "\n", $output);
        self::assertStringContainsString("1 skipped: requires ext-nothing ^1, which is not loaded\n", $output);
        self::assertStringContainsString('1 skipped: requires vimeo/psalm <6, installed ', $output);
        self::assertStringContainsString("1 skipped: requires class Acme\\Nothing, which does not exist here\n", $output);
    }

    /**
     * As a skip it would hide the fixture, although what it needs is there.
     */
    #[TestWith(['class', 'Psalm\Plugin\PluginEntryPointInterface', 'interface'])]
    #[TestWith(['interface', 'Psalm\Config', 'class'])]
    #[TestWith(['trait', 'PhpParser\PrettyPrinterAbstract', 'class'])]
    #[TestWith(['enum', 'Psalm\Tester\Tests\RunsSuites', 'trait'])]
    #[TestWith(['class', 'Psalm\Tester\Verdict\Verdict', 'enum'])]
    public function testARequirementOfAnotherKindFails(string $written, string $name, string $kind): void
    {
        $suite = $this->suite(['fixtures/A.php' => "<?php\n// psalm-tester: requires {$written} {$name}\n"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString("Malformed directive: {$name} is declared as `{$kind}` here, not as `{$written}`: write `requires {$kind} {$name}`", $output);
        self::assertStringNotContainsString('skipped', $output);
    }

    /**
     * That cache is in no world: nothing would notice a change of the plugin.
     */
    public function testACacheDirectoryOfTheConfigIsNotUsed(): void
    {
        $suite = $this->suite(['psalm.xml' => SuiteCases::config('', 'cacheDirectory="psalm-cache"')]);

        [$exitCode, $output] = $this->psalmTester(['run', '-v', $suite], ['XDG_CACHE_HOME' => $this->directory()]);

        self::assertSame(0, $exitCode, $output);
        self::assertSame([], glob($suite . '/psalm-cache/*'));
    }

    public function testAProjectWhoseAutoloaderFailsAnswersNothing(): void
    {
        $root = $this->pluginProject('src');
        self::write($root, ['vendor/autoload.php' => "<?php throw new Exception('no classes today');"]);
        self::write($root . '/tests/psalm/example', ['fixtures/A.php' => "<?php\n// psalm-tester: requires class A\n"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache'], [], $root);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString('`requires` directives could not be answered', $output);
        self::assertStringContainsString('no classes today', $output);
    }

    public function testTypeCoverageBelowTheMinimum(): void
    {
        $suite = $this->suite([
            'psalm.xml' => SuiteCases::config('', 'minTypeCoverage="100"', '<issueHandlers><MixedAssignment errorLevel="info"/></issueHandlers>'),
            'fixtures/A.php' => "<?php\n\$a = json_decode('1');\necho gettype(\$a);\n",
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        if (self::isPsalm6()) {
            // it ignores the attribute
            self::assertSame(0, $exitCode, $output);
            self::assertStringNotContainsString('Type coverage', $output);
        } else {
            self::assertSame(2, $exitCode, $output);
            self::assertStringContainsString('Type coverage ', $output);
        }

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/A.php']);
        self::assertSame(0, $exitCode, $output);
        self::assertStringNotContainsString('Type coverage', $output);
    }

    /**
     * Psalm knows a linked fixture by the file that the link leads to, and says which other links it did not follow.
     */
    public function testLinks(): void
    {
        $suite = $this->suite(['fixtures/links/A.php' => "<?php\n", 'shared/B.php' => "<?php\n\$_ = example_forbidden();\n"]);
        symlink($suite . '/shared/B.php', $suite . '/fixtures/links/B.php');

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/links']);

        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('scoped: 2 of 5 fixtures', $output);
        self::assertStringContainsString('run `bin/psalm-tester run ' . $suite . '` before pushing', $output);
        self::assertStringContainsString($suite . '/shared/B.php:2', $output);

        unlink($suite . '/fixtures/links/B.php');
        symlink($suite . '/shared', $suite . '/fixtures/directory');

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(255, $exitCode, $output);
        self::assertStringContainsString($suite . '/fixtures/directory:1: UncheckedTest: Psalm did not analyze ', $output);
    }

    /**
     * Such a marker can be about an error that only a fixture left out causes.
     */
    public function testAScopedRunThatMissesAnErrorOutsideOfItsFixturesNamesTheWholeSuite(): void
    {
        $marker = "<?php\n\$_ = example_answer(); // error: ExampleForbiddenCall\n";
        $suite = $this->suite([
            'psalm.xml' => SuiteCases::config('<file name="Extra.php"/>'),
            'Extra.php' => $marker,
            'support/more.php' => $marker,
            'fixtures/A.php' => $marker,
        ]);
        $hint = ' (if a fixture that is not selected causes it, run with --whole-suite)';

        [, $output] = $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/A.php']);

        self::assertStringContainsString('ErrorCommentMismatch: Line 2 has no (other) error: ExampleForbiddenCall' . $hint, $output);
        self::assertStringContainsString('Psalm reported no ExampleForbiddenCall on line 2' . $hint, $output);
        self::assertStringContainsString("Psalm reported no ExampleForbiddenCall on line 2\n", $output);
        self::assertStringNotContainsString($hint, $this->psalmTester(['run', '--no-cache', $suite])[1]);
    }

    public function testAFilterRunsWhatItFindsInEachSuite(): void
    {
        $wrong = "<?php\n\$_ = example_forbidden();\n";
        $titled = "<?php // Finds a needle\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n";
        $suites = [
            $this->suite(['fixtures/Needle.php' => $wrong, 'fixtures/Wrong.php' => $wrong], 'a'),
            $this->suite(['fixtures/Titled.php' => $titled, 'fixtures/Other.php' => $titled], 'b'),
            $this->suite(['fixtures/Wrong.php' => $wrong], 'c'),
        ];

        [$exitCode, $output, $error] = $this->command(['run', '--format=json', '--filter=^needle\.php$', '--filter=a NEEDLE', $suites[0], $suites[1] . '/fixtures/Titled.php', $suites[2]]);

        self::assertSame(2, $exitCode, $error);
        /** @var array{suites: list<array{scope: array{fixtures: int}, files: list<array{file: string, kind: string, verdict: string}>}>} $report */
        $report = json_decode($output, true);
        self::assertSame([1, 1], array_column(array_column($report['suites'], 'scope'), 'fixtures'));
        $verdicts = [];

        foreach (array_merge(...array_column($report['suites'], 'files')) as $file) {
            if ($file['kind'] === 'fixture') {
                $verdicts[basename($file['file'])] = $file['verdict'];
            }
        }

        ksort($verdicts);
        self::assertSame(
            ['Needle.php' => 'fail', 'Titled.php' => 'pass'],
            $verdicts,
        );
    }

    /**
     * A CI step that forgot the command must not pass without a check.
     */
    public function testWithoutACommandItRuns(): void
    {
        $root = $this->pluginProject('src');
        self::write($root . '/tests/psalm/example', ['fixtures/Answer.php' => "<?php\n\$_ = example_forbidden();\n"]);

        self::assertSame(2, $this->psalmTester([], [], $root)[0]);
    }

    public function testASuiteThatCannotBeReadIsExitCode255(): void
    {
        $suite = $this->suite();
        chmod($suite . '/fixtures/Answer.php', 0);

        if (is_readable($suite . '/fixtures/Answer.php')) {
            self::markTestSkipped('This user can read every file.');
        }

        [$exitCode, , $error] = $this->command(['run', $suite]);

        self::assertSame(255, $exitCode, $error);
        self::assertStringContainsString('Answer.php', $error);
    }

    public function testGithubActionsAndJunit(): void
    {
        $suite = $this->suite(['fixtures/A.php' => "<?php\n\$_ = example_forbidden();\n"]);
        $junit = $this->directory() . '/new/junit.xml';

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--log-junit=' . $junit, $suite], ['GITHUB_ACTIONS' => 'true']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString("\n::error file=" . $suite . '/fixtures/A.php,line=2,col=6::unexpected ExampleForbiddenCall: example_forbidden() must not be called' . "\n", $output);
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($junit));
        $element = $xml->getElementsByTagName('testsuite')->item(0);
        self::assertSame(['4', '1', '0'], array_map(static fn(string $name): ?string => $element?->getAttribute($name), ['tests', 'failures', 'errors']));

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--format=text', $suite], ['GITHUB_ACTIONS' => 'true']);

        self::assertSame(2, $exitCode);
        self::assertStringNotContainsString('::', $output);
    }

    public function testASuiteDirectoryThatCannotBeEnteredIsExitCode255(): void
    {
        $root = $this->pluginProject('src');
        self::write($root, ['tests/psalm/closed/psalm.xml' => '<psalm/>']);
        chmod($root . '/tests/psalm/closed', 0);

        if (is_executable($root . '/tests/psalm/closed')) {
            self::markTestSkipped('This user can enter every directory.');
        }

        [$exitCode, $output, $error] = $this->command(['run', '--no-cache'], $root);

        chmod($root . '/tests/psalm/closed', 0o700);
        self::assertSame([255, ''], [$exitCode, $output]);
        self::assertStringContainsString($root . '/tests/psalm/closed cannot be entered', $error);
    }

    public function testTheFullOutputOfACrashIsOnlyForThisUser(): void
    {
        $directory = $this->directory();
        self::write($directory, ['src/Psalm/Internal/CliUtils.php' => "'PSALM_MEMORY_LIMIT'", 'psalm' => "#!/usr/bin/env php\n<?php if (in_array('--version', \$argv)) { exit('Psalm 7.54.0'); } echo str_repeat(\"line\\n\", 30); exit(9);"]);

        [, $output] = $this->psalmTester(['run', '--no-cache', '--psalm=' . $directory . '/psalm', $this->suite()], ['TMPDIR' => $directory]);

        self::assertSame(1, preg_match('/Full output: (\S+)/', $output, $match), $output);
        self::assertSame(0o600, fileperms($match[1]) & 0o777);
        self::assertStringContainsString(str_repeat("line\n", 30), file_get_contents($match[1]) . "\n");
    }

    public function testAJunitReportThatCannotBeWrittenComesBeforeTheSummary(): void
    {
        [$exitCode, $output, $error] = $this->psalmTester(['run', '--no-cache', '--log-junit=composer.json/junit.xml', $this->suite()]);

        self::assertSame([255, ''], [$exitCode, $output]);
        self::assertStringContainsString('composer.json', $error);
    }

    public function testWithoutAHomeThereIsNoCache(): void
    {
        $temporary = $this->directory();

        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(0, $this->psalmTester(['run'], ['XDG_CACHE_HOME' => '', 'HOME' => '', 'TMPDIR' => $temporary], $root ??= $this->pluginProject('src'))[0]);
        }

        self::assertDirectoryDoesNotExist($temporary . '/psalm-tester');
    }

    /**
     * Its version is a text such as `mysqlnd 8.4.1`.
     */
    #[RequiresPhpExtension('mysqlnd')]
    public function testAnExtensionWithoutAPlainVersion(): void
    {
        $suite = $this->suite([
            'fixtures/A.php' => "<?php\n// psalm-tester: requires ext-mysqlnd *\n",
            'fixtures/B.php' => "<?php\n// psalm-tester: requires ext-mysqlnd ^7\n",
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('4 passed, 1 skipped', $output);
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestWith([SIGINT, 1])]
    #[TestWith([SIGTERM, 1])]
    #[TestWith([SIGHUP, 4])]
    #[TestWith([SIGQUIT, 4])]
    // an image without ps
    #[TestWith([SIGTERM, 4, '/nonexistent'])]
    public function testAnInterruptedRunLeavesNothingBehind(int $signal, int $jobs, ?string $path = null): void
    {
        // a run with a skip writes a copy of psalm.xml; with one job the second suite never starts
        $files = ['fixtures/Skipped.php' => "<?php\n// psalm-tester: requires php <8\n", 'psalm.xml' => SuiteCases::config('', 'autoloader="slow.php"'), 'slow.php' => '<?php sleep(30);'];
        $suites = [$this->suite($files, 'a'), $this->suite($files, 'b')];
        // they run in the order of their paths
        sort($suites);
        $isStarted = static fn(string $suite): bool => glob($suite . '/.psalm-tester-*') !== [];
        $temporary = $this->directory();
        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--no-cache', '--jobs=' . $jobs, ...$suites],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::ROOT,
            ($path === null ? [] : ['PATH' => $path]) + ['TMPDIR' => $temporary] + getenv(),
        );
        self::assertIsResource($process);

        for ($i = 0; $i < 1_000 && !($isStarted($suites[0]) && ($jobs === 1 || $isStarted($suites[1]))); ++$i) {
            usleep(5_000);
        }

        usleep(200_000);
        self::assertSame([true, $jobs > 1], array_map($isStarted, $suites));
        $interrupted = microtime(true);
        proc_terminate($process, $signal);

        self::assertSame(128 + $signal, proc_close($process));
        self::assertLessThan(10, microtime(true) - $interrupted, 'it waited for Psalm');
        self::assertSame([false, false], array_map($isStarted, $suites));
        $commands = (string) shell_exec('ps -A -o command=');
        self::assertStringNotContainsString($suites[0], $commands);
        self::assertStringNotContainsString($suites[1], $commands);
    }

    /**
     * @param list<string> $options
     */
    #[TestWith([['--memory-limit=300M'], '', 'Allowed memory size of 314572800 bytes exhausted'])]
    #[TestWith([[], '300M', 'Allowed memory size of 314572800 bytes exhausted'], 'the variable of Psalm')]
    #[TestWith([['--memory-limit=300M'], '1G', 'Allowed memory size of 314572800 bytes exhausted'], 'the option wins')]
    #[TestWith([['--memory-limit=lots'], '', 'cannot set the memory limit to "lots"'], 'a limit that PHP cannot read')]
    public function testAPluginThatTakesAllMemoryIsUnchecked(array $options, string $variable, string $expected): void
    {
        $suite = $this->suite(['fixtures/Endless.php' => "<?php\n\$_ = example_endless();\n", 'support/endless.php' => "<?php\nfunction example_endless(): int { return 1; }\n"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', ...$options, $suite], ['PSALM_MEMORY_LIMIT' => $variable]);

        self::assertSame(255, $exitCode, $output);
        self::assertStringContainsString($expected, $output);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testPsalmEndsWithATesterThatIsKilled(): void
    {
        $root = $this->pluginProject('src');
        self::write($root, ['slow.php' => "<?php file_put_contents(__DIR__ . '/started', getmypid()); sleep(60);"]);
        $suite = $this->suite(['psalm.xml' => SuiteCases::config('', 'autoloader="' . $root . '/slow.php"')]);
        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--no-cache', $suite],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::ROOT,
        );
        self::assertIsResource($process);

        for ($i = 0; $i < 2_000 && (string) @file_get_contents($root . '/started') === ''; ++$i) {
            usleep(5_000);
        }

        $psalm = (int) file_get_contents($root . '/started');
        self::assertTrue(posix_kill($psalm, 0));
        // as a runner of mutation tests does after its timeout: no handler of the tester runs
        proc_terminate($process, SIGKILL);
        proc_close($process);

        for ($i = 0; $i < 600 && posix_kill($psalm, 0); ++$i) {
            usleep(5_000);
        }

        self::assertFalse(posix_kill($psalm, 0), 'Psalm lives on');
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAnInterruptWhileRequirementsAreAsked(): void
    {
        $root = $this->pluginProject('src');
        self::write($root, ['vendor/autoload.php' => "<?php file_put_contents(__DIR__ . '/started', getmypid()); sleep(30);"]);
        self::write($root . '/tests/psalm/example', ['fixtures/A.php' => "<?php\n// psalm-tester: requires class A\n"]);
        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--no-cache'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            $root,
        );
        self::assertIsResource($process);

        for ($i = 0; $i < 1_000 && (string) @file_get_contents($root . '/vendor/started') === ''; ++$i) {
            usleep(5_000);
        }

        $child = (int) file_get_contents($root . '/vendor/started');
        self::assertTrue(posix_kill($child, 0));
        proc_terminate($process, SIGTERM);

        self::assertSame(128 + SIGTERM, proc_close($process));

        // the system still has to clear it away
        for ($i = 0; $i < 600 && posix_kill($child, 0); ++$i) {
            usleep(5_000);
        }

        self::assertFalse(posix_kill($child, 0), 'the child process lives on');
    }

    /**
     * A plugin can print the path of a file that is not the tester's.
     */
    public function testOnlyACrashReportOfTheRunIsMoved(): void
    {
        $directory = $this->directory();
        self::write($directory, ['crash-mine.txt' => 'mine']);
        self::write($directory . '/psalm', ['src/Psalm/Internal/CliUtils.php' => "'PSALM_MEMORY_LIMIT'", 'psalm' => "#!/usr/bin/env php\n<?php if (in_array('--version', \$argv)) { exit('Psalm 7.54.0'); } echo 'See {$directory}/crash-mine.txt'; exit(9);"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--psalm=' . $directory . '/psalm/psalm', $this->suite()]);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString("See {$directory}/crash-mine.txt", $output);
        self::assertFileExists($directory . '/crash-mine.txt');
    }

    /**
     * ext-pcntl is optional: without it there are no worker threads and no cleanup after an interrupt. A php.ini can also
     * disable functions.
     */
    #[TestWith(['pcntl_exec,pcntl_fork,pcntl_signal,pcntl_signal_dispatch,pcntl_signal_get_handler,pcntl_async_signals,pcntl_waitpid'])]
    #[TestWith(['posix_setpgid,posix_getpgid'])]
    public function testWithoutOptionalFunctions(string $functions): void
    {
        // no suite runs without ext-posix on Unix, but Windows has to be able to install the package
        self::assertStringNotContainsString('"ext-posix": "*"', (string) file_get_contents(self::ROOT . '/composer.json'));
        $suite = $this->suite(['fixtures/A.php' => "<?php\n\$_ = example_forbidden();\n"]);
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=' . $functions, self::ROOT . '/bin/psalm-tester', 'run', '--format=text', '--jobs=4', '--no-cache', '--plugin=' . self::PLUGIN, $suite, $this->suite()],
            [['file', '/dev/null', 'r'], ['file', $output = $this->directory() . '/out', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::ROOT,
        );
        self::assertIsResource($process);

        self::assertSame(2, proc_close($process), (string) file_get_contents($output));
        self::assertStringContainsString('FAILED: 6 passed, 1 failed.', (string) file_get_contents($output));
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @param ?string $directory a project; null for this package, whose plugin under test is the example plugin
     * @return array{int, string, string} exit code, stdout and stderr
     */
    private function psalmTester(array $arguments, array $environment = [], ?string $directory = null): array
    {
        if ($directory === null && $arguments !== [] && $arguments[0] === 'run') {
            $arguments[] = '--plugin=' . self::PLUGIN;
        }

        $files = [$this->directory() . '/out', $this->directory() . '/err'];
        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/bin/psalm-tester', ...$arguments],
            [['file', '/dev/null', 'r'], ['file', $files[0], 'w'], ['file', $files[1], 'w']],
            $pipes,
            $directory ?? self::ROOT,
            $environment + array_diff_key(getenv(), ['GITHUB_ACTIONS' => true]),
        );
        self::assertIsResource($process);

        return [proc_close($process), (string) file_get_contents($files[0]), (string) file_get_contents($files[1])];
    }
}
