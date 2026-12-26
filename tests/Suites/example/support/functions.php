<?php

declare(strict_types=1);

/** @psalm-pure */
function example_answer(): int
{
    return 42;
}

/** @psalm-pure */
function example_forbidden(): int
{
    return 0;
}

/** @psalm-pure */
function example_crash(): int
{
    return 0;
}

/** @psalm-pure */
function example_exit(): int
{
    return 0;
}

/** @psalm-pure */
function example_rewrite(): int
{
    return 0;
}
