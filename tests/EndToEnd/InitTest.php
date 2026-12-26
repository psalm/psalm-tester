<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use PHPUnit\Framework\TestCase;
use Psalm\Tester\Tests\RunsCommands;
use Psalm\Tester\Tests\RunsSuites;

final class InitTest extends TestCase
{
    use RunsCommands;
    use RunsSuites;
    private const STUBS = '{
  "name": "acme/stubs",
  "require": {},
  "scripts": {
    "cs": "fix"
  }
}
';

    public function testTheFirstSuiteOfAPluginPasses(): void
    {
        $root = $this->pluginProject('src');
        rename($root . '/tests/psalm/example', $root . '/old');

        [$exitCode, $output, $error] = $this->command(['init'], $root);

        self::assertSame([0, ''], [$exitCode, $error]);
        self::assertStringContainsString("Wrote tests/psalm/default/psalm.xml\nWrote tests/psalm/default/fixtures/Example.php\nWrote .gitignore\n", $output);
        self::assertStringContainsString('  - run: composer exec -- psalm-tester run', $output);
        $config = (string) file_get_contents($root . '/tests/psalm/default/psalm.xml');
        self::assertStringContainsString('loadLibraryPlugins="false"', $config);
        self::assertStringContainsString('<pluginClass class="Acme\Plugin"/>', $config);

        [$exitCode, $output, $error] = $this->command(['run', '--no-cache'], $root);

        self::assertSame(0, $exitCode, $output . $error);
        self::assertStringContainsString("\nOK: 1 passed", $output);
    }

    public function testStubsWithoutAPlugin(): void
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => self::STUBS,
            'stubs/b/B.phpstub' => "<?php\nfunction stubbed(): int {}\n",
            'stubs/a.php' => "<?php\n",
            'stubs/README.md' => '',
            '.gitignore' => 'vendor',
        ]);

        [$exitCode, $output] = $this->command(['init'], $root);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString("Changed .gitignore\nChanged composer.json\n", $output);
        self::assertSame("vendor\n.psalm-tester-*.xml\n", file_get_contents($root . '/.gitignore'));
        self::assertSame(str_replace('"cs": "fix"', "\"cs\": \"fix\",\n    \"test:psalm\": \"psalm-tester run\"", self::STUBS), file_get_contents($root . '/composer.json'));
        self::assertStringContainsString(
            "    <stubs>\n        <file name=\"../../../stubs/a.php\"/>\n        <file name=\"../../../stubs/b/B.phpstub\"/>\n    </stubs>\n",
            (string) file_get_contents($root . '/tests/psalm/default/psalm.xml'),
        );
        self::write($root . '/tests/psalm/default', ['fixtures/Stub.php' => "<?php\nPsalm\\Testing\\assertType('int', stubbed());\n"]);
        self::write($root, ['vendor/autoload.php' => '<?php']);

        [$exitCode, $output, $error] = $this->command(['run', '--no-cache', '--psalm=' . self::ROOT . '/vendor/bin/psalm'], $root);

        self::assertSame(0, $exitCode, $output . $error);
    }

    public function testItLeavesASuiteAlone(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => self::STUBS, 'tests/psalm/default/psalm.xml' => 'mine']);

        [$exitCode, $output, $error] = $this->command(['init'], $root);

        self::assertStringContainsString('tests/psalm/default/ exists', $error);
        self::assertSame([1, ''], [$exitCode, $output]);
        self::assertSame(['mine', self::STUBS], [file_get_contents($root . '/tests/psalm/default/psalm.xml'), file_get_contents($root . '/composer.json')]);
        self::assertFileDoesNotExist($root . '/.gitignore');
    }

    public function testAComposerJsonItWouldReformat(): void
    {
        $root = $this->directory();
        $json = '{"name": "acme/stubs"}';
        self::write($root, ['composer.json' => $json]);

        [$exitCode, $output] = $this->command(['init'], $root);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString("yourself, init cannot keep the format of the file:\n  \"test:psalm\": \"psalm-tester run\"\n", $output);
        self::assertSame($json, file_get_contents($root . '/composer.json'));
    }

    public function testAScriptOfThatNameForSomethingElse(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => $json = '{"scripts": {"test:psalm": "psalm"}}']);

        [$exitCode, $output] = $this->command(['init'], $root);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString("Run it:\n  psalm-tester run\n", $output);
        self::assertSame($json, file_get_contents($root . '/composer.json'));
    }

    public function testAGitignoreItCannotRead(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => self::STUBS, '.gitignore' => 'vendor']);
        chmod($root . '/.gitignore', 0o200);

        if (is_readable($root . '/.gitignore')) {
            self::markTestSkipped('This user can read every file.');
        }

        [$exitCode, $output, $error] = $this->command(['init'], $root);

        chmod($root . '/.gitignore', 0o600);
        self::assertStringContainsString('.gitignore cannot be read', $error);
        self::assertSame([1, ''], [$exitCode, $output]);
        self::assertSame('vendor', file_get_contents($root . '/.gitignore'));
        self::assertDirectoryDoesNotExist($root . '/tests');
    }

    public function testSkills(): void
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => self::STUBS,
            'tests/psalm/default/psalm.xml' => 'mine',
            'vendor/psalm/tester/skills/one/SKILL.md' => 'new',
            'vendor/psalm/tester/skills/two/SKILL.md' => 'two',
            '.claude/skills/one/SKILL.md' => 'mine',
        ]);

        [$exitCode, $output, $error] = $this->command(['init', '--skills'], $root);

        self::assertSame([0, ''], [$exitCode, $error]);
        self::assertSame("Wrote .agents/skills/one\nWrote .agents/skills/two\nExists .claude/skills/one\nWrote .claude/skills/two\n", $output);
        self::assertSame('../../vendor/psalm/tester/skills/two', readlink($root . '/.claude/skills/two'));
        self::assertSame('new', file_get_contents($root . '/.agents/skills/one/SKILL.md'));
        self::assertSame('mine', file_get_contents($root . '/.claude/skills/one/SKILL.md'));
    }

    public function testSkillsOfATesterOutsideTheProjectAreCopied(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => self::STUBS]);

        self::assertSame(0, $this->command(['init', '--skills'], $root)[0]);
        self::assertFileExists($root . '/tests/psalm/default/psalm.xml');
        self::assertFalse(is_link($root . '/.agents/skills/psalm-tester-write-fixtures'));
        self::assertFileExists($root . '/.agents/skills/psalm-tester-write-fixtures/SKILL.md');
    }

    public function testWithoutAPackage(): void
    {
        self::assertSame(1, $this->command(['init'], $root = $this->directory())[0]);
        self::assertSame([], glob($root . '/*'));
    }
}
