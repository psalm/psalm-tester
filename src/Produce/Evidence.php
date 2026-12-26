<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

/**
 * What one Psalm run of a suite leaves: the receipt and the issues Psalm reports once the expectations are applied.
 * Or why there is no evidence.
 */
final readonly class Evidence
{
    /**
     * @param list<Issue> $final
     * @param int $exitCode the status of the Psalm process
     */
    private function __construct(
        public ?string $failure,
        public ?Receipt $receipt,
        public array $final,
        public int $exitCode,
        public float $seconds,
    ) {}

    /**
     * @param list<Issue> $final
     */
    public static function of(Receipt $receipt, array $final, int $exitCode, float $seconds = 0.0): self
    {
        return new self(null, $receipt, $final, $exitCode, $seconds);
    }

    public static function missing(string $why, float $seconds = 0.0): self
    {
        return new self($why, null, [], -1, $seconds);
    }
}
