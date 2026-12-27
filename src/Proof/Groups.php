<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

/**
 * Splits things into groups so that every two of them are apart at least once.
 *
 * The position of a thing, written with three digits in base m, puts it into one group per digit: 3 * m groups, where m
 * is the smallest number with m^3 >= n. Two things differ in some digit. So a fixture whose verdict changes as soon as
 * one certain other fixture is missing changes it in some group. When any of k others has the same effect, all k have to
 * be missing from one group; the chance of that is about (1 - 1/m)^k for each of the three. Neighbours in the list, which
 * test similar things, all miss from the group of the last digit.
 *
 * @internal
 */
final class Groups
{
    /** Up to this many run alone, which finds every dependence and takes about as many runs */
    private const ALONE = 12;

    /**
     * @template T
     * @param list<T> $things
     * @return list<non-empty-list<T>>
     */
    public static function of(array $things): array
    {
        $count = \count($things);

        if ($count <= self::ALONE) {
            return array_map(static fn(mixed $thing): array => [$thing], $things);
        }

        for ($base = 3; $base ** 3 < $count; ++$base);

        $groups = [];

        foreach ($things as $i => $thing) {
            foreach ([$i % $base, intdiv($i, $base) % $base, intdiv($i, $base ** 2)] as $round => $digit) {
                $groups[$round . ' ' . $digit][] = $thing;
            }
        }

        return array_values($groups);
    }
}
