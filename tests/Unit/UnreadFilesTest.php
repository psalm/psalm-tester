<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Files;
use Psalm\Tester\Suite\UnreadFiles;
use Psalm\Tester\Tests\RunsSuites;

final class UnreadFilesTest extends TestCase
{
    use RunsSuites;
    private const MARKER = "<?php\nf(); // error: InvalidArgument\n";
    private const CALL = "<?php\nuse function Psalm\\Testing\\assertType;\nassertType('int', f());\n";

    /**
     * Of a run of all suites, here the suite `a`.
     *
     * @param array<string, string> $files in tests/psalm
     * @param array<string, string> $expected the start of each message, by file
     */
    #[DataProvider('provideAFileThatNoSuiteReadsCases')]
    public function testAFileThatNoSuiteReads(array $files, array $expected): void
    {
        $directory = $this->directory();
        self::write($directory, ['a/psalm.xml' => '<psalm/>', 'a/fixtures/A.php' => self::MARKER, ...$files]);
        $unread = UnreadFiles::find([], $directory, array_fill_keys([$directory . '/a/psalm.xml', $directory . '/a/fixtures/A.php'], true));

        self::assertSame(array_keys($expected), array_map(static fn(string $file): string => Files::relative($file, $directory), array_keys($unread)));

        foreach (array_combine(array_values($expected), $unread) as $start => $message) {
            self::assertStringStartsWith((string) $start, $message);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function provideAFileThatNoSuiteReadsCases(): iterable
    {
        yield 'fixtures without a config' => [['c/fixtures/Sub/A.php' => self::CALL, 'c/fixtures/B.php' => self::MARKER, 'c/psalm.xml.dist' => '<psalm/>'], ['c/fixtures' => 'No suite has these fixtures']];
        yield 'a suite a level too deep' => [['c/d/fixtures/A.php' => self::CALL, 'c/d/psalm.xml' => '<psalm/>'], ['c/d/psalm.xml' => 'A run without paths does not find this suite']];
        yield 'a suite in another one' => [['a/b/fixtures/A.php' => self::CALL, 'a/b/psalm.xml' => '<psalm/>'], ['a/b/psalm.xml' => 'A run without paths does not find this suite']];
        yield 'a suite a level too high' => [['fixtures/A.php' => self::CALL, 'psalm.xml' => '<psalm/>'], ['psalm.xml' => 'A run without paths does not find this suite']];
        yield 'a fixture in no suite' => [['A.php' => self::MARKER], ['A.php' => 'Nothing reads']];
        yield 'a fixture beside fixtures/' => [['a/B.php' => self::MARKER], ['a/B.php' => 'Nothing reads']];
        yield 'another extension' => [['a/fixtures/B.inc' => self::CALL], ['a/fixtures/B.inc' => 'Nothing reads']];

        yield 'documentation, templates and data' => [[
            'README' => 'Psalm\Testing\assertType',
            'README.md' => self::MARKER,
            'a/new-fixture.php.dist' => self::MARKER,
            'a/data.php' => "<?php return ['f(); // error: InvalidArgument', 'Psalm\\Testing\\assertType'];",
            'a/helper.php' => "<?php // assertType() and `error: InvalidArgument` are for fixtures\n",
            'a/view.php' => "<p>// error: InvalidArgument</p>\n",
            'a/vendor/b/fixtures/A.php' => self::CALL,
        ], []];
    }

    /**
     * The run knows a linked fixture by the file that the link leads to.
     */
    public function testALinkToAFileThatIsRead(): void
    {
        $root = $this->directory();
        self::write($root, ['a/psalm.xml' => '<psalm/>', 'a/fixtures/README.md' => '', 'shared/A.php' => self::CALL]);
        symlink($root . '/shared/A.php', $root . '/a/fixtures/A.php');
        symlink($root . '/shared', $root . '/a/fixtures/shared');

        self::assertSame([], UnreadFiles::find([$root . '/a'], null, [$root . '/shared/A.php' => true]));
        self::assertSame([$root . '/a/fixtures/A.php'], array_keys(UnreadFiles::find([$root . '/a'], null, [])));
    }

    /**
     * The path of the outer suite does not ask for the inner one.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testASuiteInOneThatIsRunByItsPath(bool $isInnerRunToo): void
    {
        $root = $this->directory();
        self::write($root, ['a/psalm.xml' => '<psalm/>', 'a/fixtures/README.md' => '', 'a/b/psalm.xml' => '<psalm/>', 'a/b/fixtures/A.php' => self::CALL]);
        $directories = $isInnerRunToo ? [$root . '/a', $root . '/a/b'] : [$root . '/a'];

        self::assertSame([], UnreadFiles::find($directories, null, [$root . '/a/b/fixtures/A.php' => true]));
        self::assertSame($isInnerRunToo ? [$root . '/a/b/fixtures/A.php'] : [], array_keys(UnreadFiles::find($directories, null, [])));
    }
}
