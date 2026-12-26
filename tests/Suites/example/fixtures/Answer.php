<?php // The plugin narrows the return type of example_answer()

declare(strict_types=1);

// Psalm alone would infer int here.

use function Psalm\Testing\assertType;

assertType('42', example_answer());
