<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Tests\RunsCommands;
use Psalm\Tester\Tests\RunsSuites;

/**
 * `psalm-tester prove` with the installed Psalm. ProverTest has the conclusions.
 */
final class ProveTest extends TestCase
{
    use RunsCommands;
    use RunsSuites;
    private const ASSERT = "use function Psalm\\Testing\\assertType;\n";

    /**
     * @param list<string> $arguments
     */
    #[TestWith([['prove', '--format=github'], '--format takes text, json, not github.'])]
    #[TestWith([['prove', '--isolation=some'], '--isolation takes groups, alone, not some.'])]
    #[TestWith([['prove', '--jobs=0', 'tests/Suites/example'], '--jobs takes a whole number from 1 up, not 0.'])]
    #[TestWith([['prove', '--since='], '--since takes a commit or a branch, such as origin/main.'])]
    #[TestWith([['prove', '--since=nowhere', 'tests/Suites/example'], 'git knows no commit or branch nowhere.'])]
    #[TestWith([['prove', 'tests/Suites'], 'is not inside a suite'])]
    public function testAUsageErrorIsExitCode1(array $arguments, string $message): void
    {
        [$exitCode, $output, $error] = $this->command($arguments);

        self::assertStringContainsString($message, $error);
        self::assertSame([1, ''], [$exitCode, $output]);
    }

    public function testAPlugin(): void
    {
        $root = $this->pluginProject('src');
        self::write($root . '/tests/psalm/example/fixtures', [
            'Empty.php' => "<?php // Nothing is reported\n\$_ = example_answer();\n",
            'Guards.php' => "<?php // A title\n// psalm-tester: guard no error for a call\n\$_ = example_answer();\n",
            'Skipped.php' => "<?php\n// psalm-tester: requires acme/missing\n",
        ]);

        [$exitCode, $output, $error] = $this->command(['prove', '--jobs=2', '-v'], $root);

        self::assertSame('', $error);
        self::assertStringEndsWith(<<<'TXT'
            prove: 1 suite, 5 fixtures

            HOLDS ANYWAY  tests/psalm/example: 1 fixture whose expectations hold without the plugin
              fixtures/Nested/Scope.php

            NO EXPECTATION  tests/psalm/example: 1 fixture without expectations, and Psalm reports nothing without the plugin either
              fixtures/Empty.php  Nothing is reported

            GUARD  tests/psalm/example: 1 fixture on purpose the same without the plugin
              fixtures/Guards.php  no error for a call

            tests/psalm/example  2 noticed, 1 guarding, 1 hold anyway, 1 without expectation

            2 fixtures would also pass if the plugin did nothing. Do one of these for each:
            - add an expectation that fails without the plugin;
            - when it is there to show that something is not reported, say so in it: // psalm-tester: guard;
            - delete it, when it only tests Psalm.

            NOT PROVEN: 2 of 5 fixtures notice the plugin, 1 guard. Exit code 2.

            TXT, $output);
        self::assertSame(2, $exitCode);
        self::assertSame([], glob($root . '/tests/psalm/example/.psalm-tester-*'));
    }

    /**
     * Without its scanner, Psalm still analyses the files of the extension.
     */
    public function testAFixtureThatThePluginScans(): void
    {
        $root = $this->pluginProject('src');
        $suite = $root . '/tests/psalm/example';
        self::write($root, ['src/Scanner.php' => "<?php\nnamespace Acme;\nfinal class Scanner extends \\Psalm\\Internal\\Scanner\\FileScanner {}\n"]);
        self::write($suite, [
            'psalm.xml' => str_replace('<plugins>', '<fileExtensions><extension name=".php"/><extension name=".tpl" scanner="../../../src/Scanner.php"/></fileExtensions><plugins>', (string) file_get_contents($suite . '/psalm.xml')),
            'fixtures/Page.tpl' => "<?php\n" . self::ASSERT . "assertType('1', 1);\n",
        ]);

        [$exitCode, $output, $error] = $this->command(['prove', '--jobs=2'], $root);

        self::assertStringContainsString("2 fixtures whose expectations hold without the plugin\n  fixtures/Nested/Scope.php\n  fixtures/Page.tpl\n", $output, $error);
        self::assertSame(2, $exitCode);
    }

    public function testAPackageOfStubs(): void
    {
        $root = $this->pluginProject('src');
        $suite = $root . '/tests/psalm/example';
        self::write($root, ['composer.json' => '{"name": "acme/stubs"}', 'stubs/a.phpstub' => "<?php\n/** @return non-empty-string */\nfunction example_text(): string {}\n"]);
        self::write($suite, [
            'psalm.xml' => (string) preg_replace('~<plugins>.*</plugins>~s', '<stubs><file name="../../../stubs/a.phpstub"/></stubs>', (string) file_get_contents($suite . '/psalm.xml')),
            'fixtures/Answer.php' => "<?php\n" . self::ASSERT . "assertType('non-empty-string', example_text());\n",
            'fixtures/Forbidden.php' => "<?php\nstrlen([]); // error: InvalidArgument\n",
        ]);
        unlink($suite . '/fixtures/Nested/Scope.php');

        [$exitCode, $output, $error] = $this->command(['prove', '--jobs=2', '--format=json'], $root);
        self::assertJson($output, $error);
        /** @var array{exit: int, suites: array{array{removed: list<string>, fixtures: list<array{effect: string, without: list<array{line: ?int, kind: string}>}>}}} $report */
        $report = json_decode($output, true);
        [$suite] = $report['suites'];

        self::assertSame([2, 2], [$exitCode, $report['exit']]);
        self::assertSame(['../../../stubs/a.phpstub'], $suite['removed']);
        self::assertSame(['noticed', 'holds_anyway'], array_column($suite['fixtures'], 'effect'));
        self::assertSame([3, 'assert_type'], [$suite['fixtures'][0]['without'][0]['line'], $suite['fixtures'][0]['without'][0]['kind']]);
        self::assertSame([], $suite['fixtures'][1]['without']);
    }

    public function testAFixtureThatNeedsAnother(): void
    {
        $root = $this->pluginProject('src');
        $suite = $root . '/tests/psalm/example';
        unlink($suite . '/fixtures/Nested/Scope.php');
        self::write($suite, [
            'psalm.xml' => str_replace('findUnusedCode="false"', 'findUnusedCode="true"', (string) file_get_contents($suite . '/psalm.xml')),
            'fixtures/Declares.php' => "<?php\n// psalm-tester: guard\nnamespace Declares;\nfinal class Helper { public const ID = 5; }\n",
            'fixtures/Needs.php' => "<?php\nnamespace Needs;\n" . self::ASSERT . "assertType('42', \\example_answer());\nassertType('5', \\Declares\\Helper::ID);\n",
            // only a run of the whole suite checks this, so it is no leak
            'fixtures/Unused.php' => "<?php\nnamespace Unused;\nfinal class Unused {} // error: UnusedClass\n\$_ = \\example_forbidden(); // error: ExampleForbiddenCall\n",
        ]);

        [$exitCode, $output, $error] = $this->command(['prove', '--isolation=groups', '--jobs=4'], $root);

        self::assertSame('', $error);
        self::assertStringContainsString("LEAK  tests/psalm/example/fixtures/Needs.php\n  It passes beside the other fixtures and fails alone: line 5: expected 5, Psalm inferred mixed\n  Because of tests/psalm/example/fixtures/Declares.php\n", $output);
        self::assertStringEndsWith("\n1 fixture depends on others: rename what they share, or move one of them to another suite.\n\nNOT PROVEN: 4 of 5 fixtures notice the plugin, 1 guard, 1 leak. Exit code 2.\n", $output);
        self::assertSame(2, $exitCode);
    }

    /**
     * What the tests bring along can need the plugin, so nothing is known without it.
     */
    public function testAHelperThatCrashesWithoutThePlugin(): void
    {
        $root = $this->pluginProject('src');
        $config = $root . '/tests/psalm/example/psalm.xml';
        self::write($root, ['tests/psalm/example/Helper.php' => <<<'PHP'
            <?php
            if (preg_grep('~/src/Hooks\.php$~', get_included_files()) === []) {
                throw new \RuntimeException('The helper needs the plugin');
            }
            final class Helper implements \Psalm\Plugin\PluginEntryPointInterface
            {
                public function __invoke(\Psalm\Plugin\RegistrationInterface $registration, ?\SimpleXMLElement $config = null): void {}
            }
            PHP]);
        file_put_contents($config, str_replace('</plugins>', '<plugin filename="Helper.php"/></plugins>', (string) file_get_contents($config)));

        [$exitCode, $output] = $this->command(['prove', '--jobs=2'], $root);

        self::assertStringContainsString("NOT KNOWN  tests/psalm/example\n  The suite needs the plugin to run at all: Psalm crashes without it, so nothing is known about any fixture.\n", $output);
        self::assertStringContainsString('The helper needs the plugin', $output);
        self::assertStringEndsWith("\nNOT KNOWN: 0 of 3 fixtures notice the plugin, 3 not known. Exit code 255.\n", $output);
        self::assertSame(255, $exitCode);
    }
}
