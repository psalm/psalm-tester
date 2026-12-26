<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Plan\RunPlan;

/**
 * Replays evidence written by an earlier run (see EvidenceFiles).
 *
 * @api
 */
final readonly class RecordedProducer implements Producer
{
    /**
     * @param string $directory with one directory per suite, named like the suite's
     * @param string $root the project directory, real path
     */
    public function __construct(
        private string $directory,
        private string $root,
    ) {}

    #[\Override]
    public function produce(RunPlan $plan): Evidence
    {
        try {
            return EvidenceFiles::read($this->directory . '/' . \basename($plan->suite->directory), $plan->suite->directory, $this->root);
        } catch (\UnexpectedValueException $e) {
            return Evidence::missing($e->getMessage());
        }
    }

    #[\Override]
    public function name(): string
    {
        return 'recorded';
    }
}
