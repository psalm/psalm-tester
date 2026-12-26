<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\MarkerLint;

/**
 * The cases of Psalm\Tests\Internal\Testing\TestRunTest (vimeo/psalm#18592, #18593 and #18594) that tell the rules apart.
 */
final class MarkerLintTest extends TestCase
{
    #[TestWith(['// eror: InvalidArgument'])]
    #[TestWith(['// rror: InvalidArgument'])]
    #[TestWith(['// erorr: InvalidArgument'])]
    #[TestWith(['# err: InvalidArgument'])]
    #[TestWith(['// errors: InvalidArgument'])]
    #[TestWith(['// @error: InvalidArgument'])]
    #[TestWith(['// error : InvalidArgument'])]
    #[TestWith(['// error@-2: InvalidArgument'])]
    #[TestWith(['// error+1: InvalidArgument'])]
    #[TestWith(['// error 12: InvalidArgument'])]
    #[TestWith(['// error (PHP >= 8.4): InvalidArgument'])]
    #[TestWith(['// error[8.4]: InvalidArgument'])]
    #[TestWith(['// error InvalidArgument'])]
    #[TestWith(['// error Trace'])]
    #[TestWith(['// Error Trace, InvalidArgument'])]
    #[TestWith(['// errors: InvalidArgument "a, "b" c", Trace'])]
    #[TestWith(['// error; InvalidArgument'])]
    #[TestWith(['// error = InvalidArgument, Trace "message"'])]
    #[TestWith(['// eror = InvalidArgument'])]
    #[TestWith(['/// error: InvalidArgument'])]
    #[TestWith(['## error: InvalidArgument'])]
    #[TestWith(['/* error InvalidArgument */'])]
    #[TestWith(["/**\n * error: InvalidArgument\n */"])]
    public function testANearMiss(string $comment): void
    {
        self::assertTrue(MarkerLint::isNearMiss($comment));
    }

    /** What Psalm 7.51 reads or calls malformed itself */
    #[TestWith(['// error: InvalidArgument'])]
    #[TestWith(['// error: two words'])]
    #[TestWith(['// Error: InvalidArgument'])]
    #[TestWith(['/* error: InvalidArgument */'])]
    /** Ordinary comments */
    #[TestWith(['// error'])]
    #[TestWith(['// error handling: the plugin has none'])]
    #[TestWith(['// error-prone: the type is lost'])]
    #[TestWith(['// err: retry'])]
    #[TestWith(['# errno: 2 (No such file or directory)'])]
    #[TestWith(['// errno: ENOENT'])]
    #[TestWith(['// err = ENOENT'])]
    #[TestWith(['// Errors::clear();'])]
    #[TestWith(['// Error Handling'])]
    #[TestWith(['// error Trace is not reported here'])]
    #[TestWith(['// Error InvalidArgument, however, is not reported here'])]
    #[TestWith(['// no error: InvalidArgument is for others'])]
    #[TestWith(['// f(); // error: InvalidArgument'])]
    #[TestWith(['// mirror: InvalidArgument'])]
    #[TestWith(['/** @return InvalidArgument */'])]
    public function testNoNearMiss(string $comment): void
    {
        self::assertFalse(MarkerLint::isNearMiss($comment));
    }
}
