<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\UnreadComments;

final class UnreadCommentsTest extends TestCase
{
    #[TestWith(['// returns int, error: InvalidArgument'])]
    #[TestWith(['// a string // error: InvalidArgument "expects"'])]
    #[TestWith(['// TODO error: InvalidArgument, NullReference "text"'])]
    #[TestWith(['// not allowed here. error: AcmeForbiddenCall'])]
    #[TestWith(['// psalm: error: \Psalm\Issue\InvalidArgument'])]
    #[TestWith(["//\u{A0}error: InvalidArgument"])]
    #[TestWith(['// error：InvalidArgument'])]
    #[TestWith(['// expect: InvalidArgument'])]
    #[TestWith(['# Expected errors: InvalidArgument'])]
    #[TestWith(['// @psalm-expect InvalidArgument'])]
    #[TestWith(['// expect-error InvalidArgument'])]
    #[TestWith(['// issue: InvalidArgument'])]
    #[TestWith(['/* warning: InvalidArgument */'])]
    #[TestWith(['// error - InvalidArgument'])]
    #[TestWith(['// error => InvalidArgument'])]
    #[TestWith(["/**\n * Text\n * error: InvalidArgument\n */", 4])]
    #[TestWith(["?>\n<!-- error: InvalidArgument -->", 3])]
    #[TestWith(["__halt_compiler();\ng(); // error: InvalidArgument", 3])]
    public function testACommentThatLooksLikeAMarker(string $code, int $line = 2): void
    {
        self::assertSame([$line], UnreadComments::lines("<?php\nf(); " . $code . "\n"));
    }

    // Psalm reads these, or says that they are malformed
    #[TestWith(['// error: InvalidArgument'])]
    #[TestWith(['// error: Foo "error: InvalidArgument"'])]
    #[TestWith(['// errors: InvalidArgument'])]
    #[TestWith(['/* error: InvalidArgument */'])]
    #[TestWith(["/**\n * error: InvalidArgument\n */"])]
    // prose
    #[TestWith(['// Expected DateTimeImmutable'])]
    #[TestWith(['// expected: ArrayObject'])]
    #[TestWith(['// Expected InvalidArgument'])]
    #[TestWith(['// the expected AssignmentToVoid'])]
    #[TestWith(['// Error — missing $subject'])]
    #[TestWith(['// no error: InvalidArgument'])]
    #[TestWith(['// This does not report an error: InvalidArgument'])]
    #[TestWith(['// PHP Fatal error: TypeError'])]
    #[TestWith(['// error handling: InvalidArgument is for callers'])]
    #[TestWith(['// reports an error: InvalidArgument is for callers'])]
    #[TestWith(['// Issue #1262: Relation::__call forwards'])]
    #[TestWith(['// see https://github.com/vimeo/psalm/issues/1 InvalidArgument'])]
    // a line that somebody turned off
    #[TestWith(['// acme_count("x"); // error: InvalidArgument'])]
    #[TestWith(['// ["x"], // error: InvalidArgument'])]
    // data
    #[TestWith(["\$a = '// expect: InvalidArgument';"])]
    #[TestWith(["\$a = <<<'A'\n  g(); // error: InvalidArgument\n  {{ validator.assertType(value) }}\n  A;"])]
    #[TestWith(["?>\n<p>An error: InvalidArgument</p>\n"])]
    public function testOtherComments(string $code): void
    {
        self::assertSame([], UnreadComments::lines("<?php // expect: InvalidArgument\nf(); " . $code . "\n"));
    }
}
