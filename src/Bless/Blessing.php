<?php

declare(strict_types=1);

namespace Psalm\Tester\Bless;

/**
 * What fills the placeholders of a fixture, and those that cannot be filled.
 */
final readonly class Blessing
{
    /**
     * @param list<Edit> $edits
     * @param array<int, string> $problems by line
     */
    public function __construct(
        public array $edits,
        public array $problems,
    ) {}
}
