<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Cli\BlessCommand;
use Psalm\Tester\Tests\RunsCommands;
use Psalm\Tester\Tests\RunsSuites;

final class BlessTest extends TestCase
{
    use RunsCommands;
    use RunsSuites;
    private const PLACEHOLDERS = <<<'PHP'
        <?php

        namespace Example\Bless;

        use function Psalm\Testing\assertType;

        final class Box {}

        assertType('?', example_answer());
        assertType('?', [new Box()]);
        assertType(
            value: 'a',
            expected: '?',
        );
        // error: ?
        $_ = [example_forbidden(), example_forbidden()];

        PHP;
    private const FILLED = <<<'PHP'
        <?php

        namespace Example\Bless;

        use function Psalm\Testing\assertType;

        final class Box {}

        assertType('42', example_answer());
        assertType('list{Box}', [new Box()]);
        assertType(
            value: 'a',
            expected: '\'a\'',
        );
        // error: ExampleForbiddenCall "example_forbidden() must not be called", ExampleForbiddenCall "example_forbidden() must not be called"
        $_ = [example_forbidden(), example_forbidden()];

        PHP;

    public function testItFillsPlaceholdersAndRunsAgain(): void
    {
        $fixture = $this->suite(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';

        [$exitCode, $output, $error] = $this->bless([$fixture]);

        self::assertSame(self::FILLED, file_get_contents($fixture), $output . $error);
        self::assertSame([0, ''], [$exitCode, $error]);
        self::assertStringContainsString("--- {$fixture}\n+++ {$fixture}\n@@ -9 +9 @@\n-assertType('?', example_answer());\n+assertType('42', example_answer());\n", $output);
        self::assertStringContainsString("\nOK: 4 passed", $output);

        [$exitCode, $output] = $this->bless([$fixture]);

        self::assertSame(0, $exitCode);
        self::assertStringEndsWith("No placeholder to fill.\n", $output);
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('provideItRefusesUnderCiCases')]
    public function testItRefusesUnderCi(array $environment, bool $isLocal, string $reason): void
    {
        $fixture = $this->suite(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';

        foreach ($environment as $variable => $value) {
            putenv($variable . '=' . $value);
        }

        [$exitCode, $output, $error] = $this->bless($isLocal ? ['--local', $fixture] : [$fixture]);

        self::assertStringContainsString($reason, $error);
        self::assertSame([1, ''], [$exitCode, $output]);
        self::assertSame(self::PLACEHOLDERS, file_get_contents($fixture));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, string}> with --local or not
     */
    public static function provideItRefusesUnderCiCases(): iterable
    {
        foreach (BlessCommand::CI_SERVICES as $variable) {
            yield $variable => [[$variable => 'true'], true, $variable . ' is set'];
        }

        yield 'set to nothing' => [['CI' => 'true', 'GITHUB_ACTIONS' => ''], true, 'GITHUB_ACTIONS is set'];
        yield 'CI' => [['CI' => 'true'], false, 'pass --local'];
        yield 'CI, set to nothing' => [['CI' => ''], false, 'pass --local'];
    }

    public function testCiWithLocal(): void
    {
        $fixture = $this->suite(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        putenv('CI=true');

        self::assertSame(0, $this->bless(['--local', $fixture])[0]);
        self::assertSame(self::FILLED, file_get_contents($fixture));
    }

    /**
     * @param array<string, string> $others
     */
    #[TestWith(["function dead(): void\n{\n    return;\n    assertType('?', 1);\n}\n", 'Bless.php:20: Psalm did not analyse this assertType() call'])]
    #[TestWith(["\$_ = example_answer(); // error: ?\n", 'Bless.php:17: Psalm reports no error for this `error: ?` comment'])]
    #[TestWith(["assertType('?', new class {});\n", 'Bless.php:17: the type cannot be written in this scope'])]
    #[TestWith(['', 'was not checked', ['fixtures/Dead.php' => "<?php\nexit;\nPsalm\\Testing\\assertType('1', 1);\n"]])]
    #[TestWith(["example_rewrite();\n", 'fixtures/Bless.php changed since Psalm read it'])]
    #[TestWith(["// psalm-tester: requires php <8\n", 'fixtures/Skipped.php is skipped: requires php <8', ['fixtures/Skipped.php' => "<?php\n// psalm-tester: requires php <8\nf(); // error: ?\n"]])]
    public function testItWritesNothingWithoutAProof(string $code, string $problem, array $others = []): void
    {
        $contents = str_contains($code, 'requires') ? self::PLACEHOLDERS : self::PLACEHOLDERS . $code;
        $suite = $this->suite(['fixtures/Bless.php' => $contents, ...$others]);
        $fixtures = [$suite . '/fixtures/Bless.php'];

        if (isset($others['fixtures/Skipped.php'])) {
            $fixtures[] = $suite . '/fixtures/Skipped.php';
        }

        [$exitCode, , $error] = $this->bless($fixtures);

        self::assertStringContainsString('bless wrote nothing', $error);
        self::assertStringContainsString($problem, $error);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString("assertType('?', example_answer())", (string) file_get_contents($fixtures[0]));
        self::assertStringContainsString('// error: ?', (string) file_get_contents($fixtures[0]));
    }

    public function testTheDiffShowsControlCharacters(): void
    {
        $fixture = $this->suite(['fixtures/A.php' => "<?php\n\\Psalm\\Testing\\assertType('?', 1); // \e[8mhidden\n"]) . '/fixtures/A.php';

        [, $output] = $this->bless([$fixture]);

        self::assertStringContainsString("+\\Psalm\\Testing\\assertType('1', 1); // \\x1B[8mhidden\n", $output);
        self::assertStringNotContainsString("\e", $output);
        self::assertStringContainsString("\e[8mhidden", (string) file_get_contents($fixture));
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function bless(array $arguments): array
    {
        return $this->command(['bless', '--no-cache', '--plugin=' . self::PLUGIN, ...$arguments]);
    }
}
