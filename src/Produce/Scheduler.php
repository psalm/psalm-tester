<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Sync\LocalSemaphore;
use Psalm\Tester\Plan\RunPlan;

use function Amp\async;
use function Amp\Future\awaitAll;

/**
 * Runs plans beside each other within a number of slots, one per Psalm process or worker thread. The largest suite
 * starts first, since the slowest run bounds the time of all.
 */
final readonly class Scheduler
{
    /**
     * @param positive-int $slots
     * @param DeferredCancellation $cancellation of what the tasks wait for: cancelled when one throws
     */
    public function __construct(
        private int $slots,
        private DeferredCancellation $cancellation,
    ) {}

    /**
     * Returns or throws when every task has ended.
     *
     * @template T
     * @param list<RunPlan> $plans
     * @param \Closure(RunPlan): T $task
     * @return list<T> in the order of $plans
     * @throws CancelledException
     */
    public function run(array $plans, \Closure $task): array
    {
        $order = \array_map(static fn(RunPlan $plan): int => \count($plan->fixtures), $plans);
        \arsort($order);
        $semaphore = new LocalSemaphore($this->slots);
        $failure = null;
        $futures = [];

        foreach (\array_keys($order) as $i) {
            $locks = [];

            // only this loop takes slots, so two suites cannot each wait for those of the other
            for ($slot = 0; $slot < \min($this->slots, $plans[$i]->threads); ++$slot) {
                $locks[] = $semaphore->acquire();
            }

            if ($this->cancellation->isCancelled()) {
                break;
            }

            $futures[$i] = async(function () use ($task, $plans, $i, $locks, &$failure): mixed {
                try {
                    return $task($plans[$i]);
                } catch (\Throwable $e) {
                    $failure ??= $e;
                    $this->cancellation->cancel();

                    throw $e;
                } finally {
                    foreach ($locks as $lock) {
                        $lock->release();
                    }
                }
            });
        }

        [, $results] = awaitAll($futures);

        if ($failure !== null) {
            throw $failure;
        }

        // a signal came between two tasks
        $this->cancellation->getCancellation()->throwIfRequested();
        \ksort($results);

        return \array_values($results);
    }
}
