<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\MarkerLint;

final class MarkerLintTest extends TestCase
{
    #[TestWith(['// error@-2: UndefinedClass'])]
    #[TestWith(['// error@+1: UndefinedClass'])]
    #[TestWith(['# error(level 2): Foo'])]
    #[TestWith(['//error[2]: Foo'])]
    #[TestWith(['// error 2: Foo'])]
    #[TestWith(['// error : UndefinedClass'])]
    #[TestWith(['// errors: UndefinedClass, UndefinedFunction'])]
    #[TestWith(['// eror: UndefinedClass'])]
    #[TestWith(['// erorr: UndefinedClass "text", Foo'])]
    #[TestWith(['// Err: UndefinedClass'])]
    #[TestWith(['// @error: UndefinedClass'])]
    #[TestWith(['// info: MissingPureAnnotation'])]
    #[TestWith(['// error UndefinedClass'])]
    #[TestWith(['// error = UndefinedClass "text"'])]
    #[TestWith(['// error Foo "text"'])]
    #[TestWith(['/// error: UndefinedClass'])]
    #[TestWith(['/* error@1: UndefinedClass */'])]
    #[TestWith(["/**\n * error: UndefinedClass\n */", 1])]
    #[TestWith(["/*\n\n   eror: UndefinedClass \"text\" */", 2])]
    public function testANearMiss(string $comment, int $line = 0): void
    {
        self::assertSame($line, MarkerLint::find($comment));
    }

    /** What Psalm reads, or calls malformed itself */
    #[TestWith(['// error: UndefinedClass'])]
    #[TestWith(['# error:UndefinedClass "text"'])]
    #[TestWith(['// error: two words'])]
    #[TestWith(['// Error: UndefinedClass'])]
    #[TestWith(['/* error: UndefinedClass */'])]
    /** Prose */
    #[TestWith(['// an error: UndefinedClass'])]
    #[TestWith(['// error handling is tested elsewhere'])]
    #[TestWith(['// error UndefinedClass is reported by Psalm, not by the plugin'])]
    #[TestWith(['// Errors Here'])]
    #[TestWith(['// ever: Foo'])]
    #[TestWith(['// mirror: Foo'])]
    #[TestWith(['// f(); // error: UndefinedFunction'])]
    #[TestWith(['// info: see the docs'])]
    #[TestWith(["/**\n * error: what the user sees\n * @param int \$error the code\n */"])]
    public function testNoNearMiss(string $comment): void
    {
        self::assertNull(MarkerLint::find($comment));
    }
}
