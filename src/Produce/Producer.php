<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Plan\RunPlan;

interface Producer
{
    /**
     * Runs Psalm as planned. A run that proves nothing is evidence that is missing, not an exception.
     */
    public function produce(RunPlan $plan): Evidence;

    /**
     * How the evidence is made, for reports.
     *
     * @return non-empty-string
     */
    public function name(): string;
}
