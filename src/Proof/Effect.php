<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

/**
 * What the verdicts of a fixture with and without the plugin (or stubs) under test tell.
 */
enum Effect: string
{
    /** Psalm analysed all of it both times, and it only passes with the plugin */
    case Noticed = 'noticed';

    /** It passes both ways, and says that this is its purpose */
    case Guard = 'guard';

    /** It passes both ways, though it has expectations */
    case HoldsAnyway = 'holds_anyway';

    /** It passes both ways, since it expects nothing and Psalm reports nothing */
    case NoExpectation = 'no_expectation';

    /** It does not pass, or Psalm did not analyse all of it without the plugin */
    case Unknown = 'unknown';
}
