<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

enum Verdict: string
{
    case Pass = 'pass';

    /** A fixture whose requirements do not hold here: not analysed, does not fail */
    case Skipped = 'skipped';
    case Fail = 'fail';

    /** Not known to pass */
    case Unchecked = 'unchecked';

    /**
     * As `psalm --test` ends: what was not checked outranks a mismatch.
     *
     * @return 0|2|255
     */
    public function exitCode(): int
    {
        return match ($this) {
            self::Pass, self::Skipped => 0,
            self::Fail => 2,
            self::Unchecked => 255,
        };
    }

    /**
     * @param iterable<self> $verdicts
     */
    public static function worst(iterable $verdicts): self
    {
        $worst = self::Pass;

        foreach ($verdicts as $verdict) {
            $worst = $verdict->exitCode() > $worst->exitCode() ? $verdict : $worst;
        }

        return $worst;
    }
}
