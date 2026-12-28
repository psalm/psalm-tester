<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\UnseenExpectations;

final class UnseenExpectationsTest extends TestCase
{
    #[TestWith(["\nassertType('int', f());", 2])]
    #[TestWith(["\n\n\$_ = \\Psalm\\Testing\\assertType(\n    A::class, f());", 3])]
    #[TestWith(['f(); // error: InvalidArgument'])]
    #[TestWith(['f(); # error: InvalidArgument "text", NullReference'])]
    #[TestWith(["// error:InvalidArgument\r\nf();"])]
    #[TestWith(["<?php f(); ?>\n<?php g(); ?>\nassertType('int', 1);\nassertType('int', 2);", 3])]
    public function testAnExpectationInText(string $contents, int $line = 1): void
    {
        self::assertSame([['expectation_in_text', $line]], self::describe($contents));
    }

    #[TestWith([''])]
    #[TestWith(['<p>Use assertType() for an error: InvalidArgument</p>'])]
    #[TestWith(["<code>assertType('int', 1)</code>"])]
    #[TestWith(['<script>assert.assertType(a); a.b = c => this.assertType(c); // error: the server is gone</script>'])]
    #[TestWith(["<?php assertType('int', 1); // error: InvalidArgument"])]
    #[TestWith(["<?php namespace PHPStan\\Testing; strlen(''); f();"])]
    #[TestWith(['<?php use function PHPStan\\dumpType; dumpType(1); \\PHPStan\\Testing\\A::assertType(1);'])]
    public function testNone(string $contents): void
    {
        self::assertSame([], self::describe($contents));
    }

    /**
     * The names are right for a call with an import and for one without.
     */
    #[TestWith(['use function PHPStan\Testing\assertType; assertType("int", 1);', 'Psalm does not check PHPStan\Testing\assertType(): replace this name with `Psalm\Testing\assertType`, here or in the import'])]
    #[TestWith(['use function PHPStan\Testing\{assertType as same}; same("int", 1);', 'Psalm does not check PHPStan\Testing\assertType(): replace'])]
    #[TestWith(['namespace A; \phpstan\testing\assertType("int", 1);', 'Psalm does not check phpstan\testing\assertType(): replace'])]
    #[TestWith(['namespace A; use PHPStan\Testing; Testing\assertNativeType("int", 1);', 'Psalm does not check PHPStan\Testing\assertNativeType(), and has only `Psalm\Testing\assertType()`: use that one, or remove the call'])]
    #[TestWith(['use function PHPStan\Testing\assertVariableCertainty; assertVariableCertainty(1, $a);', 'Psalm does not check PHPStan\Testing\assertVariableCertainty(), and has only'])]
    public function testAFunctionOfPhpstan(string $code, string $message): void
    {
        $problems = UnseenExpectations::find("<?php\n" . $code);

        self::assertSame([['phpstan_call', 2]], self::describe("<?php\n" . $code));
        self::assertStringStartsWith($message, current($problems)['message'] ?? '');
    }

    /**
     * @return list<array{string, int}>
     */
    private static function describe(string $contents): array
    {
        return array_map(static fn(array $problem): array => [$problem['kind'], $problem['line']], array_values(UnseenExpectations::find($contents)));
    }
}
