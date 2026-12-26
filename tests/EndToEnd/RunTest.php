<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Tests\SuiteCases;

/**
 * bin/psalm-tester as a developer runs it.
 */
final class RunTest extends TestCase
{
    use RunsSuites;

    private const CALLS = "<?php\nuse function Psalm\\Testing\\assertType;\n";

    #[TestWith([[], 'No command given.'])]
    #[TestWith([['walk'], 'Unknown command walk.'])]
    #[TestWith([['run', '--fast'], 'Unknown option --fast.'])]
    #[TestWith([['run', '--jobs=0', 'tests/Suites/example'], '--jobs takes a whole number from 1 up, not 0.'])]
    #[TestWith([['run', '--psalm'], '--psalm needs a value.'])]
    #[TestWith([['run', '--format=xml', 'tests/Suites/example'], 'Unknown format xml'])]
    #[TestWith([['run', '--psalm=nowhere', 'tests/Suites/example'], 'Psalm not found at'])]
    #[TestWith([['run', 'tests/Suites'], 'is not inside a suite'])]
    public function testAUsageErrorIsExitCode1(array $arguments, string $message): void
    {
        [$exitCode, $output, $error] = $this->psalmTester($arguments);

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
     * The plugin of a project is the one its composer.json names, from its own code: Psalm 7 loads its own plugins too.
     */
    #[TestWith(['src', 0, 'OK: 3 passed'])]
    #[TestWith(['vendor/acme', 255, 'which is not the code of this project'])]
    public function testThePluginComesFromTheProject(string $directory, int $expectedExitCode, string $expected): void
    {
        $root = $this->project($directory);

        [$exitCode, $output] = $this->psalmTester(['run', '--no-cache'], [], $root);

        self::assertStringContainsString($expected, $output);
        self::assertSame($expectedExitCode, $exitCode);
    }

    public function testAPluginThatIsNotLoadedIsUnchecked(): void
    {
        $root = $this->project('src');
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
        $root = $this->project('src');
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

    #[RequiresPhpExtension('pcntl')]
    public function testAnInterruptedRunLeavesNothingBehind(): void
    {
        // a scoped run writes a copy of psalm.xml
        $suite = $this->suite();
        $temporary = $this->directory();
        $process = \proc_open(
            [\PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--no-cache', $suite . '/fixtures/Answer.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::ROOT,
            ['TMPDIR' => $temporary] + \getenv(),
        );
        self::assertIsResource($process);

        for ($i = 0; $i < 500 && \glob($suite . '/.psalm-tester-*') === []; ++$i) {
            \usleep(10_000);
        }

        \usleep(200_000);
        self::assertNotSame([], \glob($suite . '/.psalm-tester-*'), 'the run never started');
        \proc_terminate($process, \SIGINT);

        self::assertSame(130, \proc_close($process));
        self::assertSame([], \glob($suite . '/.psalm-tester-*'));
        self::assertStringNotContainsString($suite, (string) \shell_exec('ps -A -o command='));
    }

    /**
     * A project of its own with the example plugin as Acme\Plugin, whose vendor/ uses the packages of this one.
     *
     * @param string $directory where the plugin lies
     */
    private function project(string $directory): string
    {
        $root = $this->directory();
        $vendor = (string) \realpath(self::ROOT . '/vendor');
        $rename = static fn(string $file): string => \str_replace('Psalm\Tester\Tests\Plugin', 'Acme', (string) \file_get_contents($file));
        $files = [];

        foreach (['Plugin', 'Hooks', 'ExampleForbiddenCall'] as $class) {
            $files[$directory . '/' . $class . '.php'] = $rename(self::ROOT . '/tests/Plugin/' . $class . '.php');
        }

        foreach (['support/functions.php', 'fixtures/Answer.php', 'fixtures/Forbidden.php', 'fixtures/Nested/Scope.php', 'psalm.xml'] as $file) {
            $files['tests/psalm/example/' . $file] = $rename(self::ROOT . '/tests/Suites/example/' . $file);
        }

        self::write($root, $files + [
            'composer.json' => '{"autoload": {"psr-4": {"Acme\\\\": "src"}}, "extra": {"psalm": {"pluginClass": "Acme\\\\Plugin"}}}',
            'vendor/autoload.php' => \sprintf('<?php $loader = require %s; $loader->addPsr4("Acme\\\\", %s); return $loader;', \var_export($vendor . '/autoload.php', true), \var_export($root . '/' . $directory, true)),
            'vendor/bin/psalm' => \sprintf('<?php require %s;', \var_export($vendor . '/vimeo/psalm/psalm', true)),
            'vendor/composer/installed.php' => \sprintf('<?php return require %s;', \var_export($vendor . '/composer/installed.php', true)),
            'vendor/composer/autoload_psr4.php' => \sprintf('<?php return ["Acme\\\\" => %s];', \var_export($root . '/' . $directory, true)),
        ]);

        return $root;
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
            $environment + \getenv(),
        );
        self::assertIsResource($process);

        return [\proc_close($process), (string) \file_get_contents($files[0]), (string) \file_get_contents($files[1])];
    }
}
