<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

/**
 * A fixture whose verdict depends on the other fixtures of its run.
 */
final readonly class Leak
{
    /**
     * @param string $file absolute path
     * @param Outcome $together beside all other fixtures of the suite
     * @param Outcome $apart without some of them
     * @param bool $isAlone $apart is from a run of this fixture alone, not from one with a part of the others
     * @param list<string> $causes the smallest set found that gives this fixture another verdict than it has alone, none when nobody looked
     */
    public function __construct(
        public string $file,
        public Outcome $together,
        public Outcome $apart,
        public bool $isAlone = false,
        public array $causes = [],
    ) {}
}
