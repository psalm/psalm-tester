<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Scheduler;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteConfig;

use function Amp\delay;

final class SchedulerTest extends TestCase
{
    public function testTheLargestFirstWithinTheSlotsAndResultsInOrder(): void
    {
        $started = [];
        $used = 0;
        $most = 0;
        $plans = [self::plan(1), self::plan(9, 3), self::plan(4, 2), self::plan(2), self::plan(3, 8)];
        $scheduler = new Scheduler(4, new DeferredCancellation());

        $results = $scheduler->run($plans, static function (RunPlan $plan) use (&$started, &$used, &$most): int {
            $size = \count($plan->fixtures);
            $started[] = $size;
            $used += \min(4, $plan->threads);
            $most = \max($most, $used);
            delay(0.005 * $size);
            $used -= \min(4, $plan->threads);

            return $size;
        });

        self::assertSame([1, 9, 4, 2, 3], $results);
        self::assertSame([9, 4, 3, 2, 1], $started);
        self::assertSame(4, $most);
    }

    public function testAnExceptionEndsTheOthersAndStartsNoMore(): void
    {
        $deferred = new DeferredCancellation();
        $cancellation = $deferred->getCancellation();
        $ended = [];

        try {
            (new Scheduler(2, $deferred))->run([self::plan(3), self::plan(2), self::plan(1)], static function (RunPlan $plan) use ($cancellation, &$ended): void {
                try {
                    self::work(\count($plan->fixtures), $cancellation);
                } finally {
                    $ended[] = \count($plan->fixtures);
                }
            });
            self::fail('Nothing was thrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('no more', $e->getMessage());
        }

        self::assertSame([2, 3], $ended);
    }

    private static function work(int $size, Cancellation $cancellation): void
    {
        if ($size === 2) {
            delay(0.005);

            throw new \RuntimeException('no more');
        }

        delay(60, cancellation: $cancellation);
    }

    /**
     * @param positive-int $size
     * @param positive-int $threads
     */
    private static function plan(int $size, int $threads = 1): RunPlan
    {
        $fixtures = \array_map(static fn(int $i): string => '/s/fixtures/' . $i . '.php', \range(1, $size));

        return new RunPlan(Selection::whole(new Suite('/s', new SuiteConfig('/s/psalm.xml', ''), $fixtures, [])), new Snapshot([], ''), [], $fixtures, threads: $threads);
    }
}
