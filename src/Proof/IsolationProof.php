<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

/**
 * Whether the fixtures of a suite depend on each other.
 */
final readonly class IsolationProof
{
    /**
     * @param list<Leak> $leaks by file
     * @param ?string $problem why a part of the question has no answer
     * @param list<non-empty-list<string>> $units the fixtures that are one test in several files, and were never apart
     * @param int $runs of Psalm that it took
     */
    public function __construct(
        public array $leaks,
        public ?string $problem,
        public array $units,
        public int $runs,
    ) {}
}
