<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

/**
 * How to look for fixtures whose verdict depends on others.
 */
enum Isolation: string
{
    /** In runs of groups, see Groups */
    case Groups = 'groups';

    /** In a run per fixture */
    case Alone = 'alone';
}
