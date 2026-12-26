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
     */
    #[DataProvider('providePaths')]
    public function testLocate(array $paths, bool $wholeSuite, array $expected): void
    {
        $root = $this->project();

        self::assertSame($expected, \array_map(static fn(Selection $selection): string => \sprintf(
            '%s %d%s',
            Files::relative($selection->suite->directory, $root),
            \count($selection->fixtures),
            $selection->scope !== null ? ' scoped' : ($selection->displayed !== null ? ' narrowed' : ''),
        ), (new SuiteLocator($root))->locate($paths, $wholeSuite)));
    }

    /**
     * @return iterable<string, array{list<string>, bool, list<string>}>
     */
    public static function providePaths(): iterable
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

    public function testALinkedFixtureBelongsToTheSuiteWithTheLink(): void
    {
        $root = $this->project();
        \symlink($root . '/other/fixtures/One.php', $root . '/tests/psalm/b/fixtures/Linked.inc');
        \symlink($root . '/tests/psalm/a', $root . '/linked-suite');
        $locator = new SuiteLocator($root);

        [$selection] = $locator->locate(['tests/psalm/a/../b/fixtures/Linked.inc']);
        self::assertSame([$root . '/tests/psalm/b', [$root . '/other/fixtures/One.php']], [$selection->suite->directory, $selection->fixtures]);

        [$selection] = $locator->locate(['linked-suite/fixtures/One.php']);
        self::assertSame([$root . '/tests/psalm/a', [$root . '/tests/psalm/a/fixtures/One.php']], [$selection->suite->directory, $selection->fixtures]);
    }

    public function testALinkedConfigIsAnError(): void
    {
        $root = $this->project();
        \rename($root . '/tests/psalm/a/psalm.xml', $root . '/shared.xml');
        \symlink($root . '/shared.xml', $root . '/tests/psalm/a/psalm.xml');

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
            'tests/psalm/b/fixtures/Two.inc' => '',
            'other/psalm.xml' => '<psalm/>',
            'other/fixtures/One.php' => '',
        ]);

        return $root;
    }
}
