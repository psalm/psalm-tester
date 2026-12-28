<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Files;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\SuiteLocator;
use Psalm\Tester\Tests\RunsSuites;

final class SuiteLocatorTest extends TestCase
{
    use RunsSuites;

    /**
     * @param list<string> $paths
     * @param list<string> $expected
     * @param list<string> $filters
     */
    #[DataProvider('provideLocateCases')]
    public function testLocate(array $paths, bool $wholeSuite, array $expected, array $filters = []): void
    {
        $root = $this->project();

        self::assertSame($expected, array_map(static fn(Selection $selection): string => \sprintf(
            '%s %d%s',
            Files::relative($selection->suite->directory, $root),
            \count($selection->fixtures),
            $selection->scope !== null ? ' scoped' : ($selection->displayed !== null ? ' narrowed' : ''),
        ), (new SuiteLocator($root))->locate($paths, $wholeSuite, $filters)));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: bool, 2: list<string>, 3?: list<string>}>
     */
    public static function provideLocateCases(): iterable
    {
        $a = 'tests/psalm/a';

        yield 'nothing' => [[], false, [$a . ' 3', 'tests/psalm/b 1']];
        yield 'a suite' => [[$a], false, [$a . ' 3']];
        yield 'its config' => [[$a . '/psalm.xml'], false, [$a . ' 3']];
        yield 'a fixture' => [[$a . '/fixtures/One.php'], false, [$a . ' 1 scoped']];
        yield 'a directory and a fixture' => [[$a . '/fixtures/Sub', $a . '/fixtures/One.php'], false, [$a . ' 3']];
        yield 'a directory' => [[$a . '/fixtures/Sub/'], false, [$a . ' 2 scoped']];
        yield 'a fixture, shown alone' => [[$a . '/fixtures/One.php'], true, [$a . ' 3 narrowed']];
        yield 'a fixture and its suite' => [[$a . '/fixtures/One.php', $a], false, [$a . ' 3']];
        yield 'two suites, sorted' => [['tests/psalm/b', $a . '/fixtures/One.php'], false, [$a . ' 1 scoped', 'tests/psalm/b 1']];
        yield 'a suite elsewhere' => [['other'], false, ['other 1']];
        yield 'a filter over all suites' => [[], false, [$a . ' 1 scoped', 'tests/psalm/b 1'], ['two']];
        yield 'one of two filters' => [[], false, [$a . ' 2 scoped'], ['^One', '^Sub/T.+E\.php$']];
        yield 'a filter for a title' => [[], false, ['tests/psalm/b 1'], ['returns ~ a number']];
        yield 'a filter for the whole of a suite' => [[$a], false, [$a . ' 3'], ['php']];
        yield 'a filter and a directory' => [[$a . '/fixtures/Sub', 'other'], false, [$a . ' 1 scoped'], ['two']];
        yield 'a filter, shown alone' => [[], true, [$a . ' 3 narrowed', 'tests/psalm/b 1 narrowed'], ['two']];
        yield 'a filter and a directory, shown alone' => [[$a . '/fixtures/Sub'], true, [$a . ' 3 narrowed'], ['two', 'three']];
    }

    #[TestWith(['tests/psalm/a/fixtures/Empty', 'selects no fixture'])]
    #[TestWith(['tests/psalm/a/notes.php', 'selects no fixture'])]
    #[TestWith(['tests/psalm/c', 'does not exist'])]
    #[TestWith(['src', 'is not inside a suite'])]
    public function testAPathThatSelectsNothingIsAnError(string $path, string $message): void
    {
        $locator = new SuiteLocator($this->project());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $locator->locate([$path]);
    }

    #[TestWith([['Four', 'psalm/a'], 'No fixture has a path or title that matches Four or psalm/a.'])]
    #[TestWith([['One', 'Tow'], 'No fixture has a path or title that matches Tow.'])]
    #[TestWith([['.', '(Two'], 'The filter (Two is not a valid regular expression: preg_match(): Compilation failed: missing closing parenthesis at offset 4.'])]
    public function testAFilterThatFindsNothingIsAnError(array $filters, string $message): void
    {
        $locator = new SuiteLocator($this->project());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $locator->locate([], false, $filters);
    }

    public function testADirectoryIsNotOneThatStartsWithItsName(): void
    {
        $root = $this->project();
        self::write($root, ['tests/psalm/a/fixtures/Subject/A.php' => "<?php\n"]);

        self::assertCount(2, (new SuiteLocator($root))->locate(['tests/psalm/a/fixtures/Sub'])[0]->fixtures);
    }

    public function testADirectoryThatCannotBeEnteredIsNoReasonToPass(): void
    {
        $root = $this->project();
        chmod($root . '/tests/psalm/b', 0o600);

        if (is_executable($root . '/tests/psalm/b')) {
            self::markTestSkipped('This user can enter every directory.');
        }

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('tests/psalm/b cannot be entered');
            (new SuiteLocator($root))->locate([]);
        } finally {
            chmod($root . '/tests/psalm/b', 0o700);
        }
    }

    public function testALinkedFixtureBelongsToTheSuiteWithTheLink(): void
    {
        $root = $this->project();
        symlink($root . '/other/fixtures/One.php', $root . '/tests/psalm/b/fixtures/Linked.inc');
        symlink($root . '/tests/psalm/a', $root . '/linked-suite');
        $locator = new SuiteLocator($root);

        [$selection] = $locator->locate(['tests/psalm/a/../b/fixtures/Linked.inc']);
        self::assertSame([$root . '/tests/psalm/b', [$root . '/other/fixtures/One.php']], [$selection->suite->directory, $selection->fixtures]);

        symlink($root . '/other/fixtures/One.php', $root . '/tests/psalm/a/fixtures/Sub/Linked.php');

        foreach ([[['tests/psalm/a/fixtures/Sub'], []], [['tests/psalm/a'], ['^Sub/']]] as [$paths, $filters]) {
            [$selection] = $locator->locate($paths, false, $filters);
            self::assertSame(['/other/fixtures/One.php', '/tests/psalm/a/fixtures/Sub/Three.PHP', '/tests/psalm/a/fixtures/Sub/Two.php'], array_map(static fn(string $file): string => substr($file, \strlen($root)), $selection->fixtures));
        }

        [$selection] = $locator->locate(['linked-suite/fixtures/One.php']);
        self::assertSame([$root . '/tests/psalm/a', [$root . '/tests/psalm/a/fixtures/One.php']], [$selection->suite->directory, $selection->fixtures]);
    }

    public function testAProjectInADirectoryWithAPattern(): void
    {
        $root = $this->directory() . '/project [1]';
        self::write($root, ['tests/psalm/a/psalm.xml' => '<psalm/>', 'tests/psalm/a/fixtures/A.php' => '']);

        self::assertCount(1, (new SuiteLocator($root))->locate([]));
    }

    public function testALinkedConfigIsAnError(): void
    {
        $root = $this->project();
        rename($root . '/tests/psalm/a/psalm.xml', $root . '/shared.xml');
        symlink($root . '/shared.xml', $root . '/tests/psalm/a/psalm.xml');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('tests/psalm/a/psalm.xml is a link');

        (new SuiteLocator($root))->locate([]);
    }

    public function testAProjectWithoutSuitesIsAnError(): void
    {
        $this->expectExceptionMessage('No suite found');

        (new SuiteLocator($this->directory()))->locate([]);
    }

    private function project(): string
    {
        $root = $this->directory();
        self::write($root, [
            'src/A.php' => '',
            'tests/psalm/a/psalm.xml' => '<psalm/>',
            'tests/psalm/a/notes.php' => '',
            'tests/psalm/a/fixtures/One.php' => '',
            'tests/psalm/a/fixtures/Sub/Two.php' => '',
            'tests/psalm/a/fixtures/Sub/Three.PHP' => '',
            'tests/psalm/a/fixtures/Empty/README.md' => '',
            'tests/psalm/b/psalm.xml' => '<psalm><fileExtensions><extension name=".inc"/></fileExtensions></psalm>',
            'tests/psalm/b/fixtures/One.php' => '',
            'tests/psalm/b/fixtures/Two.inc' => '<?php // It returns ~ a number',
            'other/psalm.xml' => '<psalm/>',
            'other/fixtures/One.php' => '',
        ]);

        return $root;
    }
}
