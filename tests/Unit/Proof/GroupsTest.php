<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit\Proof;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Proof\Groups;

final class GroupsTest extends TestCase
{
    #[TestWith([1, 1])]
    #[TestWith([12, 12])]
    #[TestWith([13, 8])]
    #[TestWith([28, 10])]
    #[TestWith([500, 24])]
    #[TestWith([1_099, 32])]
    public function testEveryTwoThingsAreApartOnce(int $count, int $runs): void
    {
        $groups = Groups::of(range(1, $count));
        $groupsOf = [];

        foreach ($groups as $i => $group) {
            foreach ($group as $thing) {
                $groupsOf[$thing][] = $i;
            }
        }

        self::assertCount($runs, $groups);
        self::assertCount($count, $groupsOf);
        // no two share all of their groups, and each has the same number of them
        self::assertCount($count, array_unique(array_map(static fn(array $of): string => implode(' ', $of), $groupsOf)));
        self::assertCount(1, array_unique(array_map('count', $groupsOf)));
    }

    public function testNeighboursAreAllMissingFromOneGroup(): void
    {
        $groups = Groups::of(range(1, 500));

        foreach (range(8, 493) as $thing) {
            $neighbours = [...range($thing - 7, $thing - 1), ...range($thing + 1, $thing + 7)];
            self::assertNotSame([], array_filter($groups, static fn(array $group): bool => \in_array($thing, $group, true) && array_intersect($group, $neighbours) === []));
        }
    }
}
