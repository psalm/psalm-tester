<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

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
    #[TestWith([['tests/Suites/example'], 'Command "tests/Suites/example" is not defined.'])]
    #[TestWith([['run', '--fast'], 'The "--fast" option does not exist.'])]
    #[TestWith([['run', '--local'], 'The "--local" option does not exist.'])]
    #[TestWith([['run', '--jobs=0', 'tests/Suites/example'], '--jobs takes a whole number from 1 up, not 0.'])]
    #[TestWith([['run', '--threads=x', 'tests/Suites/example'], '--threads takes a whole number from 1 up, not x.'])]
    #[TestWith([['run', '--psalm'], 'The "--psalm" option requires a value.'])]
    #[TestWith([['run', '--format=xml', 'tests/Suites/example'], '--format takes text, json, github, not xml.'])]
    #[TestWith([['run', '--psalm=nowhere', 'tests/Suites/example'], 'Psalm not found at'])]
    #[TestWith([['run', 'tests/Suites'], 'is not inside a suite'])]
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
        $suites = [$this->suite($files, 'a'), $this->suite([...$files, ...$wrong], 'b'), $this->suite([...$files, ...$wrong, ...$dead], 'c')];
        $cache = ['XDG_CACHE_HOME' => $this->directory()];
        $run = fn(string ...$options): array => $this->psalmTester(['run', '--format=json', ...$options, ...$suites], $cache);
        $expected = $run('--no-cache', '--jobs=1');

        self::assertSame(255, $expected[0], $expected[2]);
        self::assertSame([], \glob($cache['XDG_CACHE_HOME'] . '/*'));
        self::assertSame($expected, $run('--jobs=4', '--threads=4'), 'cold, with workers');
        self::assertSame($expected, $run('--jobs=4', '--threads=4'), 'fills the cache, with workers');
        self::assertSame($expected, $run('--jobs=4', '--threads=4'), 'warm, with workers');
        self::assertSame($expected, $run('--jobs=3'), 'warm');
        self::assertCount(3, (array) \glob($cache['XDG_CACHE_HOME'] . '/psalm-tester/*/*', \GLOB_ONLYDIR));
    }

    public function testMoreThreadsThanJobs(): void
    {
        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '-v', '--jobs=1', '--threads=8', $this->suite()]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString("\n\nEach suite gets at most 1 of the 8 threads: that is how many jobs may run at once.\n\n", $output);
    }

    public function testWhatALinkedDirectoryHoldsIsUnchecked(): void
    {
        $suite = $this->suite();
        $elsewhere = $this->directory();
        self::write($elsewhere, ['shared/Wrong.php' => "<?php\n\$_ = example_forbidden();\n", 'Linked.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n"]);
        \symlink($elsewhere . '/Linked.php', $suite . '/fixtures/Linked.php');
        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);
        self::assertSame(0, $exitCode, $output);
        self::assertSame(0, $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/Linked.php'])[0]);

        $directive = "<?php\n// psalm-tester: requires php <8\n";
        self::write($elsewhere, ['Skipped.php' => $directive]);
        \symlink($elsewhere . '/Skipped.php', $suite . '/fixtures/Skipped.php');
        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);
        self::assertSame(255, $exitCode);
        self::assertStringContainsString('Psalm cannot leave a linked file out', $output);
        \unlink($suite . '/fixtures/Skipped.php');

        \symlink($elsewhere . '/shared', $suite . '/fixtures/shared');
        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);
        self::assertSame(255, $exitCode);
        self::assertStringContainsString($suite . '/fixtures/shared: Psalm does not follow this link', $output);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/Answer.php']);
        self::assertSame(0, $exitCode, $output);
    }

    public function testAnEditIsSeenThroughAWarmCache(): void
    {
        $suite = $this->suite();
        $cache = ['XDG_CACHE_HOME' => $this->directory()];
        self::assertSame(0, $this->psalmTester(['run', $suite], $cache)[0]);
        self::assertSame(0, $this->psalmTester(['run', $suite], $cache)[0]);
        self::write($suite, ['support/functions.php' => \str_replace('example_forbidden', 'example_allowed', (string) \file_get_contents($suite . '/support/functions.php'))]);

        [$exitCode, $output] = $this->psalmTester(['run', $suite], $cache);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('unexpected UndefinedFunction', $output);
    }

    public function testACrashIsShownWithoutItsStackTrace(): void
    {
        $suite = $this->suite(['fixtures/A.php' => "<?php\n\$_ = example_crash();\n"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString('The example plugin crashes on example_crash().', $output);
        self::assertStringContainsString('  #2 ', $output);
        self::assertStringNotContainsString('  #3 ', $output);
        self::assertMatchesRegularExpression('/\(\d+ more lines\)/', $output);
        self::assertSame(1, \preg_match('/^ *Full report: (\S+)$/m', $output, $match), $output);
        self::assertStringContainsString('#3 ', (string) \file_get_contents($match[1]));
        \unlink($match[1]);
    }

    /**
     * What Psalm prints when it does not crash by its own account, such as a fatal error of PHP.
     */
    public function testLongOutputIsKeptInAFile(): void
    {
        $psalm = $this->directory() . '/psalm';
        \file_put_contents($psalm, "#!/usr/bin/env php\n<?php if (in_array('--version', \$argv)) { exit('Psalm 7.53.0'); } echo implode(\"\\n\", range(1, 50)); exit(9);");
        self::write(\dirname($psalm), ['src/Psalm/Internal/Testing/TestRun.php' => '']);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--psalm=' . $psalm, $this->suite()]);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString("  20\n  (30 more lines)\n  Full output: ", $output);
        self::assertSame(1, \preg_match('/Full output: (\S+)$/m', $output, $match));
        self::assertSame(\implode("\n", \range(1, 50)), \file_get_contents($match[1]));
        \unlink($match[1]);
    }

    public function testAFileThatChangesDuringTheRunIsUnchecked(): void
    {
        $suite = $this->suite(['fixtures/A.php' => "<?php\n\$_ = example_rewrite();\n"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString($suite . '/fixtures/A.php changed during the run', $output);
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

        self::assertStringContainsString("The plugin under test, Acme\\Plugin, was loaded from $other/vendor/acme/Plugin.php, which is not the code of this project.", $output);
        self::assertSame(255, $exitCode);
    }

    public function testAPluginThatIsNotLoadedIsUnchecked(): void
    {
        $root = $this->pluginProject('src');
        // Psalm reports what the fixtures expect without the plugin as well
        self::write($root . '/tests/psalm/example', [
            'psalm.xml' => (string) \preg_replace('~<plugins>.*</plugins>~s', '', SuiteCases::config()),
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
            'fixtures/Holds.php' => "<?php\n// psalm-tester: requires php >=8.2\n// psalm-tester: requires ext-tokenizer\n// psalm-tester: requires vimeo/psalm >=7.51\n// psalm-tester: requires class Psalm\\Config\n// psalm-tester: requires interface Psalm\\Plugin\\PluginEntryPointInterface\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
            'fixtures/Php.php' => "<?php\n// psalm-tester: requires php <8.2\n",
            'fixtures/Extension.php' => "<?php\n// psalm-tester: requires ext-nothing ^1\n",
            'fixtures/Package.php' => "<?php\n// psalm-tester: requires vimeo/psalm <6\n",
            'fixtures/Type.php' => "<?php\n// psalm-tester: requires class Acme\\Nothing\n",
        ]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite]);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('4 passed, 4 skipped', $output);
        self::assertStringContainsString('1 skipped: requires php <8.2, running ' . \PHP_VERSION . "\n", $output);
        self::assertStringContainsString("1 skipped: requires ext-nothing ^1, which is not loaded\n", $output);
        self::assertStringContainsString('1 skipped: requires vimeo/psalm <6, installed ', $output);
        self::assertStringContainsString("1 skipped: requires class Acme\\Nothing, which does not exist here\n", $output);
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
        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('Type coverage ', $output);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', $suite . '/fixtures/A.php']);
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('not checked in a scoped run: Type coverage ', $output);
    }

    /**
     * A CI step that forgot the command must not pass without a check.
     */
    public function testWithoutACommandItRuns(): void
    {
        $root = $this->pluginProject('src');
        self::write($root . '/tests/psalm/example', ['fixtures/Answer.php' => "<?php\n"  . "\$_ = example_forbidden();\n"]);

        self::assertSame(2, $this->psalmTester([], [], $root)[0]);
    }

    public function testASuiteThatCannotBeReadIsExitCode255(): void
    {
        $suite = $this->suite();
        \chmod($suite . '/fixtures/Answer.php', 0);

        if (\is_readable($suite . '/fixtures/Answer.php')) {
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
        self::assertSame(['4', '1', '0'], \array_map(static fn(string $name): ?string => $element?->getAttribute($name), ['tests', 'failures', 'errors']));

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--format=text', $suite], ['GITHUB_ACTIONS' => 'true']);

        self::assertSame(2, $exitCode);
        self::assertStringNotContainsString('::', $output);
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestWith([\SIGINT, 1])]
    #[TestWith([\SIGTERM, 1])]
    #[TestWith([\SIGHUP, 4])]
    // an image without ps
    #[TestWith([\SIGTERM, 4, '/nonexistent'])]
    public function testAnInterruptedRunLeavesNothingBehind(int $signal, int $jobs, ?string $path = null): void
    {
        // scoped runs write a copy of psalm.xml; with one job the second suite never starts
        $files = ['psalm.xml' => SuiteCases::config('', 'autoloader="slow.php"'), 'slow.php' => '<?php sleep(30);'];
        $suites = [$this->suite($files, 'a'), $this->suite($files, 'b')];
        // they run in the order of their paths
        \sort($suites);
        $isStarted = static fn(string $suite): bool => \glob($suite . '/.psalm-tester-*') !== [];
        $temporary = $this->directory();
        $process = \proc_open(
            [\PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--no-cache', '--jobs=' . $jobs, ...\array_map(static fn(string $suite): string => $suite . '/fixtures/Answer.php', $suites)],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::ROOT,
            ($path === null ? [] : ['PATH' => $path]) + ['TMPDIR' => $temporary] + \getenv(),
        );
        self::assertIsResource($process);

        for ($i = 0; $i < 1000 && !($isStarted($suites[0]) && ($jobs === 1 || $isStarted($suites[1]))); ++$i) {
            \usleep(5_000);
        }

        \usleep(200_000);
        self::assertSame([true, $jobs > 1], \array_map($isStarted, $suites));
        $interrupted = \microtime(true);
        \proc_terminate($process, $signal);

        self::assertSame(128 + $signal, \proc_close($process));
        self::assertLessThan(10, \microtime(true) - $interrupted, 'it waited for Psalm');
        self::assertSame([false, false], \array_map($isStarted, $suites));
        $commands = (string) \shell_exec('ps -A -o command=');
        self::assertStringNotContainsString($suites[0], $commands);
        self::assertStringNotContainsString($suites[1], $commands);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAnInterruptWhileRequirementsAreAsked(): void
    {
        $root = $this->pluginProject('src');
        self::write($root, ['vendor/autoload.php' => "<?php file_put_contents(__DIR__ . '/started', getmypid()); sleep(30);"]);
        self::write($root . '/tests/psalm/example', ['fixtures/A.php' => "<?php\n// psalm-tester: requires class A\n"]);
        $process = \proc_open(
            [\PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--no-cache'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            $root,
        );
        self::assertIsResource($process);

        for ($i = 0; $i < 1000 && (string) @\file_get_contents($root . '/vendor/started') === ''; ++$i) {
            \usleep(5_000);
        }

        $child = (int) \file_get_contents($root . '/vendor/started');
        self::assertTrue(\posix_kill($child, 0));
        \proc_terminate($process, \SIGTERM);

        self::assertSame(128 + \SIGTERM, \proc_close($process));
        self::assertFalse(\posix_kill($child, 0), 'the child process lives on');
    }

    /**
     * A plugin can print the path of a file that is not the tester's.
     */
    public function testOnlyACrashReportOfTheRunIsMoved(): void
    {
        $directory = $this->directory();
        self::write($directory, ['crash-mine.txt' => 'mine']);
        self::write($directory . '/psalm', ['src/Psalm/Internal/Testing/TestRun.php' => '', 'psalm' => "#!/usr/bin/env php\n<?php if (in_array('--version', \$argv)) { exit('Psalm 7.53.0'); } echo 'See $directory/crash-mine.txt'; exit(9);"]);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache', '--psalm=' . $directory . '/psalm/psalm', $this->suite()]);

        self::assertSame(255, $exitCode);
        self::assertStringContainsString("See $directory/crash-mine.txt", $output);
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
        self::assertStringNotContainsString('"ext-posix": "*"', (string) \file_get_contents(self::ROOT . '/composer.json'));
        $suite = $this->suite(['fixtures/A.php' => "<?php\n\$_ = example_forbidden();\n"]);
        $process = \proc_open(
            [\PHP_BINARY, '-d', 'disable_functions=' . $functions, self::ROOT . '/bin/psalm-tester', 'run', '--format=text', '--jobs=4', '--no-cache', '--plugin=' . self::PLUGIN, $suite, $this->suite()],
            [['file', '/dev/null', 'r'], ['file', $output = $this->directory() . '/out', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::ROOT,
        );
        self::assertIsResource($process);

        self::assertSame(2, \proc_close($process), (string) \file_get_contents($output));
        self::assertStringContainsString('FAILED: 6 passed, 1 failed.', (string) \file_get_contents($output));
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
        $process = \proc_open(
            [\PHP_BINARY, self::ROOT . '/bin/psalm-tester', ...$arguments],
            [['file', '/dev/null', 'r'], ['file', $files[0], 'w'], ['file', $files[1], 'w']],
            $pipes,
            $directory ?? self::ROOT,
            $environment + \array_diff_key(\getenv(), ['GITHUB_ACTIONS' => true]),
        );
        self::assertIsResource($process);

        return [\proc_close($process), (string) \file_get_contents($files[0]), (string) \file_get_contents($files[1])];
    }
}
