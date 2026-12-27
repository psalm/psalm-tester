<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit\Proof;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Proof\Units;

final class UnitsTest extends TestCase
{
    /**
     * @param array<string, string> $files
     * @param list<list<string>> $expected
     */
    #[DataProvider('provideFilesThatAreOneTestCases')]
    public function testFilesThatAreOneTest(array $files, array $expected): void
    {
        $contents = [];

        foreach ($files as $file => $code) {
            $contents['/s/fixtures/' . $file] = "<?php\n" . $code;
        }

        self::assertSame($expected, array_map(
            static fn(array $unit): array => array_map(static fn(string $file): string => substr($file, 12), $unit),
            Units::of(array_keys($contents), $contents, '/s/fixtures'),
        ));
    }

    /**
     * @return iterable<string, array{array<string, string>, list<list<string>>}>
     */
    public static function provideFilesThatAreOneTestCases(): iterable
    {
        $helper = 'namespace T; final class Helper {}';

        yield 'by an import' => [['X/a.php' => 'namespace A; use T\Helper; new Helper();', 'X/tests/Helper.php' => $helper], [['X/a.php', 'X/tests/Helper.php']]];
        yield 'by a docblock' => [['X/a.php' => 'namespace T; /** @var Helper $a */ f($a);', 'X/b.php' => $helper], [['X/a.php', 'X/b.php']]];
        yield 'by a docblock of PHPUnit' => [['X/a.php' => 'namespace T; /** @dataProvider Helper::make */ f();', 'X/b.php' => 'class Helper {}'], [['X/a.php', 'X/b.php']]];
        yield 'not by prose' => [['X/a.php' => "namespace T; // A helper of the Helper\n/**\n * A Helper\n * @return void a helper\n */ f();", 'X/b.php' => $helper], [['X/a.php'], ['X/b.php']]];
        yield 'by a string' => [['X/a.php' => "f('\\T\\Helper::make');", 'X/b.php' => $helper], [['X/a.php', 'X/b.php']]];
        yield 'by a function' => [['X/a.php' => 'namespace T; f(g());', 'X/b.php' => 'namespace T; function g(): void {}'], [['X/a.php', 'X/b.php']]];
        yield 'through a third file' => [
            ['X/a.php' => 'namespace T; new B();', 'X/b.php' => 'namespace T; class B extends Helper {}', 'X/c.php' => $helper],
            [['X/a.php', 'X/b.php', 'X/c.php']],
        ];
        yield 'not beside a file on its own' => [['X/a.php' => 'new \T\Helper();', 'X/b.php' => $helper, 'X/c.php' => ''], [['X/a.php'], ['X/b.php'], ['X/c.php']]];
        yield 'in one directory of many' => [
            ['X/a.php' => '', 'X/Y/a.php' => 'new \T\Helper();', 'X/Y/b.php' => $helper],
            [['X/a.php'], ['X/Y/a.php', 'X/Y/b.php']],
        ];
        yield 'a function is no class' => [['X/a.php' => "f('g');", 'X/b.php' => 'function g(): void {}'], [['X/a.php'], ['X/b.php']]];
        yield 'the same name in another namespace' => [['X/a.php' => 'namespace A; new Helper();', 'X/b.php' => $helper], [['X/a.php'], ['X/b.php']]];
        yield 'both declare it' => [['X/a.php' => $helper . ' new Helper();', 'X/b.php' => $helper], [['X/a.php'], ['X/b.php']]];
        yield 'in other directories' => [['X/a.php' => 'new \T\Helper();', 'Y/b.php' => $helper], [['X/a.php'], ['Y/b.php']]];
        yield 'in directories beside each other' => [['X/m/a.php' => 'new \T\Helper();', 'X/n/b.php' => $helper], [['X/m/a.php', 'X/n/b.php']]];
        yield 'directly in fixtures/' => [['a.php' => 'new \T\Helper();', 'b.php' => $helper, 'X/c.php' => 'new \T\Helper();'], [['a.php'], ['b.php'], ['X/c.php']]];
    }
}
