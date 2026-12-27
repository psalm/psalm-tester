<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\AssertTypeCalls;

final class AssertTypeCallsTest extends TestCase
{
    #[DataProvider('provideWhatIsACallCases')]
    public function testWhatIsACall(string $code, bool $expected): void
    {
        self::assertSame($expected, AssertTypeCalls::find("<?php\n" . $code) !== []);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideWhatIsACallCases(): iterable
    {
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
        yield 'an attribute' => ["use function Psalm\\Testing\\assertType as at;\n#[At('string', 1)] final class A {}", false];
        yield 'an object' => ["use function Psalm\\Testing\\assertType;\nnew assertType('1', 1);", false];
        yield 'before a syntax error' => ["\\Psalm\\Testing\\assertType('1', 1);\n\$a = ;", true];
        yield 'text about it' => ["echo 'assertType(1)'; // assertType() would do", false];
    }

    /**
     * @param array<int, string> $expected
     */
    #[DataProvider('provideOtherFunctionsOfThatNameCases')]
    public function testOtherFunctionsOfThatName(string $code, array $expected): void
    {
        self::assertSame($expected, AssertTypeCalls::others("<?php\n" . $code));
    }

    /**
     * @return iterable<string, array{string, array<int, string>}>
     */
    public static function provideOtherFunctionsOfThatNameCases(): iterable
    {
        yield 'no import' => ["assertType('1', 1);", [2 => 'assertType']];
        yield 'no import in a namespace' => ["namespace A;\nassertType('1', 1);", [3 => 'A\assertType']];
        yield 'an import of a class' => ["namespace A;\nuse Psalm\\Testing\\assertType;\nassertType('1', 1);", [4 => 'A\assertType']];
        yield 'an import of another tool' => ["use function PHPStan\\Testing\\assertType;\nassertType('1', 1);", [3 => 'PHPStan\Testing\assertType']];
        yield 'a relative name' => ["namespace A;\nPsalm\\Testing\\assertType('1', 1);", [3 => 'A\Psalm\Testing\assertType']];
        yield 'an import of another namespace' => ["namespace A { use function Psalm\\Testing\\assertType; }\nnamespace B { assertType('1', 1); }", [3 => 'B\assertType']];
        yield 'an import and another function' => ["use function Psalm\\Testing\\assertType;\nassertType('1', 1);\n\\Acme\\assertType('1', 1);", [4 => 'Acme\assertType']];
        yield 'the function itself' => ["namespace A;\nuse function Psalm\\Testing\\assertType;\nassertType('1', 1);\n\\Psalm\\Testing\\assertType('1', 1);", []];
        yield 'an alias' => ["use function Psalm\\Testing\\{assertType as same};\nsame('1', 1);", []];
        yield 'methods' => ["\$a->assertType('1', 1);\nA::assertType('1', 1);", []];
        yield 'a function of the file' => ["namespace A;\nfunction assertType(): void {}\nassertType();\n\\A\\assertType();", []];
        yield 'a global function of the file' => ["namespace { function assertType(): void {} }\nnamespace A { assertType(); }", []];
        yield 'another function under another name' => ["use function Acme\\assertType as acmeAssertType;\nacmeAssertType('1', 1);", []];
        yield 'a method declares no function' => ["final class A { public function assertType(): void {} }\n// function assertType()\n\\PHPStan\\Testing\\assertType('1', 1);", [4 => 'PHPStan\Testing\assertType']];
        yield 'the function of the file does not stand for another' => ["namespace A;\nfunction assertType(): void {}\n\\PHPStan\\Testing\\assertType('1', 1);", [4 => 'PHPStan\Testing\assertType']];
    }
}
