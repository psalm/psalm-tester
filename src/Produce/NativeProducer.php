<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Plan\Capabilities;
use Psalm\Tester\Plan\ConfigCopy;
use Psalm\Tester\Plan\RunPlan;

/**
 * Runs `psalm --test`, which applies the expectations itself (Psalm 7.51 and later).
 */
final readonly class NativeProducer implements Producer
{
    public function __construct(
        private Capabilities $psalm,
        private string $root,
        private PsalmProcesses $processes,
    ) {}

    #[\Override]
    public function produce(RunPlan $plan): Evidence
    {
        $started = \microtime(true);

        try {
            return $this->processes->with(fn(PsalmProcess $process): Evidence => $this->run($plan, $process, $started));
        } catch (\RuntimeException $e) {
            return Evidence::missing($e->getMessage(), \microtime(true) - $started);
        }
    }

    #[\Override]
    public function name(): string
    {
        return 'native';
    }

    /**
     * @throws \RuntimeException
     */
    private function run(RunPlan $plan, PsalmProcess $process, float $started): Evidence
    {
        $config = null;

        if ($plan->excludesFiles()) {
            $process->configCopy = ConfigCopy::pathBeside($plan->suite->config->path);
            $config = ConfigCopy::write($plan, $process->configCopy);
        }

        $receipt = $process->directory . '/receipt.json';
        $report = $process->directory . '/report.json';
        [$exitCode, $output] = $process->run(
            $this->psalm->command([
                '-c',
                $config->path ?? $plan->suite->config->path,
                '--root=' . $this->root,
                '--test',
                '--test-receipt=' . $receipt,
                '--report=' . $report,
                '--output-format=compact',
                '--monochrome',
                '--no-progress',
                '--threads=' . $plan->threads,
                ...($plan->cacheDirectory === null ? ['--no-cache'] : []),
            ]),
            $this->root,
            ['XDG_CACHE_HOME' => $plan->cacheDirectory ?? $process->directory],
        );
        $seconds = \microtime(true) - $started;

        // written last: a run that did not end as it should leaves none
        if (!\is_file($receipt)) {
            return Evidence::missing(\sprintf("Psalm ended with exit code %d and left no receipt.\n%s", $exitCode, $config === null ? $output : $config->relocateText($output)), $seconds);
        }

        $receipt = (string) \file_get_contents($receipt);
        $report = (string) @\file_get_contents($report);
        EvidenceFiles::record($plan->suite->directory, $receipt, $report, $config);

        return Evidence::of(Receipt::fromJson($receipt, $config), Issue::listFromJson($report, $config), $exitCode, $seconds);
    }
}
