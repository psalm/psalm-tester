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
}
