<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Requirement\Requirement;
use Psalm\Tester\Suite\FixtureHead;

final class FixtureHeadTest extends TestCase
{
    #[DataProvider('provideTitles')]
    public function testTheTitleAndTheDescription(string $contents, string $title, string $description): void
    {
        $head = FixtureHead::parse($contents);

        self::assertSame([$title, $description], [$head->title, $head->description]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTitles(): iterable
    {
        yield 'none' => ["<?php\nf(); // not a title\n", '', ''];
        yield 'on the line of the tag' => ["<?php // A title\nf();\n", 'A title', ''];
        yield 'with a description' => ["<?php // A title\n\n// One\ndeclare(strict_types=1);\n// two\nuse A\\B;\n// three\n", 'A title', "One\ntwo"];
        yield 'only a description' => ["<?php\n// One\nf();\n", '', 'One'];
        yield 'directives and markers are neither' => ["<?php // psalm-tester: requires php ^8.2\n// error: A\n// One\nf();\n", '', 'One'];
        yield 'other comments are neither' => ["<?php /* A */\n# B\n/** C */\nf();\n", '', ''];
    }

    public function testRequirements(): void
    {
        $head = FixtureHead::parse(<<<'PHP'
            <?php
            // psalm-tester: requires php ^8.4
            # psalm-tester: requires ext-zend-opcache
            declare(strict_types=1);
            // psalm-tester: requires laravel/ai >=1.0 <2.0
            // psalm-tester: requires enum \Acme\Suit
            f();
            PHP);

        self::assertEquals([
            new Requirement('php', 'php', '^8.4', 2),
            new Requirement('extension', 'zend-opcache', null, 3),
            new Requirement('package', 'laravel/ai', '>=1.0 <2.0', 5),
            new Requirement('enum', 'Acme\Suit', null, 6),
        ], $head->requirements);
        self::assertSame([], $head->problems);
    }

    #[DataProvider('provideMalformedDirectives')]
    public function testAMalformedDirectiveIsAProblem(string $code): void
    {
        $head = FixtureHead::parse("<?php\n" . $code);

        self::assertSame(['malformed_directive'], \array_column($head->problems, 'kind'));
        self::assertSame([], $head->requirements);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMalformedDirectives(): iterable
    {
        yield 'after a statement' => ["f();\n// psalm-tester: requires a/b"];
        yield 'in a declare block' => ["declare(ticks=1) {\n// psalm-tester: requires a/b\n}"];
        yield 'in a block comment' => ['/* psalm-tester: requires a/b */'];
        yield 'an unknown word' => ['// psalm-tester: needs a/b'];
        yield 'php without a constraint' => ['// psalm-tester: requires php'];
        yield 'no constraint of Composer' => ['// psalm-tester: requires a/b ~~1'];
    }

    #[DataProvider('provideExpectations')]
    public function testWhatIsAnExpectation(string $code, bool $expected): void
    {
        self::assertSame($expected, FixtureHead::parse("<?php\n" . $code)->hasExpectation);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideExpectations(): iterable
    {
        yield 'a marker' => ['f(); // error: A', true];
        yield 'an imported call' => ["use function Psalm\\Testing\\assertType;\nassertType('1', 1);", true];
        yield 'an alias' => ["use function Psalm\\Testing\\{assertType as same};\nsame('1', 1);", true];
        yield 'a qualified call' => ["\\Psalm\\Testing\\assertType('1', 1);", true];
        yield 'in a group of a namespace' => ["use Psalm\\{Config, function Testing\\assertType};\nassertType('1', 1);", true];
        yield 'through an imported namespace' => ["namespace A;\nuse Psalm\\Testing as T;\nT\\assertType('1', 1);", true];
        yield 'through a parent namespace' => ["namespace Psalm;\nTesting\\assertType('1', 1);", true];
        yield 'in the namespace itself' => ["namespace Psalm\\Testing;\nnamespace\\assertType('1', 1);", true];
        yield 'an import beside others, in capitals' => ["use A, B\\C;\nuse function f, PSALM\\Testing\\AssertType /* it */;\nASSERTTYPE ('1', 1);", true];
        yield 'a second namespace' => ["namespace A { use function Psalm\\Testing\\assertType; f(); }\nnamespace B { use function Psalm\\Testing\\assertType; assertType('1', 1); }", true];
        yield 'only an import' => ["use function Psalm\\Testing\\assertType;\n\$_ = f(1);", false];
        yield 'an import of another namespace' => ["namespace A { use function Psalm\\Testing\\assertType; }\nnamespace B { assertType('1', 1); }", false];
        yield 'another function of that name' => ["use function Acme\\assertType;\nassertType('1', 1);", false];
        yield 'a method and a declaration of that name' => ["namespace Psalm\\Testing;\n\$a->assertType('1', 1);\nA::assertType('1', 1);\nfunction assertType(): void {}", false];
        yield 'text about them' => ["echo 'error: A assertType'; // no error: here, assertType() would do\n/* error: A */", false];
    }

    public function testMarkersThatNeedTheWholeSuite(): void
    {
        $head = FixtureHead::parse("<?php\nclass A {} // error: ClassMustBeFinal, UnusedClass \"A, UnusedMethod\"\n// error: UndefinedClass, UnusedVariable\nnew B();");

        self::assertSame([['line' => 2, 'type' => 'ClassMustBeFinal'], ['line' => 2, 'type' => 'UnusedClass']], $head->wholeSuiteMarkers);
    }

    public function testPlaceholders(): void
    {
        $contents = <<<'PHP'
            <?php
            use function Psalm\Testing\assertType as same;
            same('?', f('?')); // error: ?
            same(value: ['?'], expected: "?");
            same('int', '?');
            f('?'); // error: A "?"
            // error: ?
            /** @var int $a */

            $a = 1;
            PHP;
        $placeholders = FixtureHead::parse($contents)->placeholders;

        self::assertSame(
            [[3, "'?'"], [3, '?'], [4, '"?"'], [10, '?']],
            \array_map(static fn(array $placeholder): array => [$placeholder['line'], \substr($contents, $placeholder['offset'], $placeholder['length'])], $placeholders),
        );
        self::assertSame((int) \strpos($contents, "'?'"), $placeholders[0]['offset']);
        self::assertSame((int) \strpos($contents, '"?"'), $placeholders[2]['offset']);
        self::assertSame([\strpos($contents, "same('?'"), null, \strpos($contents, 'same(value'), null], \array_column($placeholders, 'call'));
    }

    #[DataProvider('provideStrings')]
    public function testAStringThatNamesAssertTypeIsAProblem(string $code, bool $expected): void
    {
        self::assertSame($expected ? ['assert_type_in_string'] : [], \array_column(FixtureHead::parse("<?php\n" . $code)->problems, 'kind'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideStrings(): iterable
    {
        yield 'the name' => ["'Psalm\\Testing\\assertType'", true];
        yield 'escaped, with a leading backslash and another case' => ['"\\\\psalm\\\\testing\\\\ASSERTTYPE"', true];
        yield 'another function' => ["'Acme\\assertType'", false];
    }
}
