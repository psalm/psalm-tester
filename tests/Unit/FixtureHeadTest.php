<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Requirement\Requirement;
use Psalm\Tester\Suite\FixtureHead;

final class FixtureHeadTest extends TestCase
{
    #[DataProvider('provideTheTitleAndTheDescriptionCases')]
    public function testTheTitleAndTheDescription(string $contents, string $title, string $description): void
    {
        $head = FixtureHead::parse($contents);

        self::assertSame([$title, $description], [$head->title, $head->description]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTheTitleAndTheDescriptionCases(): iterable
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

    public function testAGuard(): void
    {
        $head = FixtureHead::parse("<?php // A title\n// psalm-tester: guard no error for a mock\n// psalm-tester: requires a/b\nf();\n");

        self::assertSame(['reason' => 'no error for a mock', 'line' => 2], $head->guard);
        self::assertSame(['', []], [$head->description, $head->problems]);
        self::assertCount(1, $head->requirements);
        self::assertSame(['reason' => '', 'line' => 2], FixtureHead::parse("<?php\n# psalm-tester: guard\n")->guard);
        self::assertSame('Malformed directive: the fixture is a guard already, on line 2', FixtureHead::parse("<?php\n// psalm-tester: guard\n// psalm-tester: guard a\n")->problems[0]['message']);
    }

    #[DataProvider('provideAMalformedDirectiveIsAProblemCases')]
    public function testAMalformedDirectiveIsAProblem(string $code): void
    {
        $head = FixtureHead::parse("<?php\n" . $code);

        self::assertSame(['malformed_directive'], array_column($head->problems, 'kind'));
        self::assertSame([], $head->requirements);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAMalformedDirectiveIsAProblemCases(): iterable
    {
        yield 'after a statement' => ["f();\n// psalm-tester: requires a/b"];
        yield 'in a declare block' => ["declare(ticks=1) {\n// psalm-tester: requires a/b\n}"];
        yield 'in a block comment' => ['/* psalm-tester: requires a/b */'];
        yield 'no colon' => ['// psalm-tester requires a/b'];
        yield 'a space before the colon' => ['# psalm-tester : requires a/b'];
        yield 'an unknown word' => ['// psalm-tester: needs a/b'];
        yield 'almost a guard' => ['// psalm-tester: guards a/b'];
        yield 'a guard after a statement' => ["f();\n// psalm-tester: guard"];
        yield 'php without a constraint' => ['// psalm-tester: requires php'];
        yield 'no constraint of Composer' => ['// psalm-tester: requires a/b ~~1'];
    }

    public function testAWordAboutTheTesterIsNoDirective(): void
    {
        $head = FixtureHead::parse("<?php\n// psalm-tester runs this, and\n// psalm-tester-old did not\n");

        self::assertSame([], $head->problems);
        self::assertSame("psalm-tester runs this, and\npsalm-tester-old did not", $head->description);
    }

    public function testMarkers(): void
    {
        self::assertTrue(FixtureHead::parse("<?php\nf(); // error: A")->hasMarker);
        self::assertFalse(FixtureHead::parse("<?php\necho 'error: A'; // no error: here\n/* error: A */")->hasMarker);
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
            array_map(static fn(array $placeholder): array => [$placeholder['line'], substr($contents, $placeholder['offset'], $placeholder['length'])], $placeholders),
        );
        self::assertSame((int) strpos($contents, "'?'"), $placeholders[0]['offset']);
        self::assertSame((int) strpos($contents, '"?"'), $placeholders[2]['offset']);
        self::assertSame([strpos($contents, "same('?'"), null, strpos($contents, 'same(value'), null], array_column($placeholders, 'call'));
    }

    #[DataProvider('provideAStringThatNamesAssertTypeIsAProblemCases')]
    public function testAStringThatNamesAssertTypeIsAProblem(string $code, bool $expected): void
    {
        self::assertSame($expected ? ['assert_type_in_string'] : [], array_column(FixtureHead::parse("<?php\n" . $code)->problems, 'kind'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideAStringThatNamesAssertTypeIsAProblemCases(): iterable
    {
        yield 'the name' => ["'Psalm\\Testing\\assertType'", true];
        yield 'escaped, with a leading backslash and another case' => ['"\\\psalm\\\testing\\\ASSERTTYPE"', true];
        yield 'another function' => ["'Acme\\assertType'", false];
    }
}
