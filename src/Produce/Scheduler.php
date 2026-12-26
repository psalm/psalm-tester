<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Plan\RunPlan;

/**
 * Runs plans beside each other within a number of slots, one per Psalm process or worker thread. The largest suite
 * starts first, since the slowest run bounds the time of all.
 */
final readonly class Scheduler
{
    private const POLL_MICROSECONDS = 5_000;

    /**
     * @param positive-int $slots
     */
    public function __construct(private int $slots) {}

    /**
     * @template T
     * @param list<RunPlan> $plans
     * @param \Closure(RunPlan, int): T $task gets the plan and its index, may suspend its fiber
     * @return list<T> in the order of $plans
     */
    public function run(array $plans, \Closure $task): array
    {
        $queue = \array_map(static fn(RunPlan $plan): int => \count($plan->fixtures), $plans);
        \arsort($queue);
        /** @var array<int, \Fiber> $running */
        $running = [];
        $results = [];
        $free = $this->slots;

        while ($queue !== [] || $running !== []) {
            foreach (\array_keys($queue) as $i) {
                $plan = $plans[$i];

                if ($running === [] || $plan->threads <= $free) {
                    unset($queue[$i]);
                    $free -= $plan->threads;
                    $running[$i] = new \Fiber($task);
                    $running[$i]->start($plan, $i);
                }
            }

            $hasEnded = false;

            foreach ($running as $i => $fiber) {
                if (!$fiber->isTerminated()) {
                    $fiber->resume();
                }

                if ($fiber->isTerminated()) {
                    /** @var T $value */
                    $value = $fiber->getReturn();
                    $results[$i] = $value;
                    $free += $plans[$i]->threads;
                    unset($running[$i]);
                    $hasEnded = true;
                }
            }

            if (!$hasEnded) {
                /** @psalm-suppress ForbiddenCode the wait between two looks at the processes */
                \usleep(self::POLL_MICROSECONDS);
            }
        }

        \ksort($results);

        return \array_values($results);
    }
}
