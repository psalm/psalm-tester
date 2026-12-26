<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Amp\Cancellation;
use Amp\Process\ProcessException;
use Psalm\Tester\Plan\Capabilities;
use Psalm\Tester\Plan\ConfigCopy;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Process\ChildProcess;

/**
 * Runs `psalm --test`, which applies the expectations itself (Psalm 7.54 and later).
 */
final readonly class NativeProducer implements Producer
{
    /** What the output of a Psalm that crashed is cut to */
    private const FRAMES = 3;
    private const LINES = 20;

    public function __construct(
        private Capabilities $psalm,
        private string $root,
        private Cancellation $cancellation,
    ) {}

    #[\Override]
    public function produce(RunPlan $plan): Evidence
    {
        $started = \microtime(true);

        $process = null;
        $copy = null;

        try {
            $process = new ChildProcess($this->cancellation);

            if ($plan->excludesFiles()) {
                $copy = ConfigCopy::pathBeside($plan->suite->config->path);
            }

            return $this->run($plan, $copy === null ? null : ConfigCopy::write($plan, $copy, $this->root), $process, $started);
        } catch (\RuntimeException|ProcessException $e) {
            return Evidence::missing($e->getMessage(), \microtime(true) - $started);
        } finally {
            $process?->dispose();
            $copy === null || @\unlink($copy);
        }
    }

    #[\Override]
    public function name(): string
    {
        return 'native';
    }

    /**
     * @throws \RuntimeException
     * @throws ProcessException
     */
    private function run(RunPlan $plan, ?ConfigCopy $config, ChildProcess $process, float $started): Evidence
    {
        $receipt = $process->directory . '/receipt.json';
        $report = $process->directory . '/report.json';
        [$exitCode, $output, $error] = $process->run(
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
        $output = self::keepCrashReports(\trim($error . "\n" . $output), $process->directory);

        // written last: a run that did not end as it should leaves none
        if (!\is_file($receipt)) {
            return Evidence::missing(\sprintf("Psalm ended with exit code %d and left no receipt.\n%s", $exitCode, self::excerpt($config === null ? $output : $config->relocateText($output))), $seconds);
        }

        $receipt = (string) \file_get_contents($receipt);
        $report = (string) @\file_get_contents($report);
        EvidenceFiles::record($plan->suite->directory, $this->root, $receipt, $report, $config);

        return Evidence::of(Receipt::fromJson($receipt, $config), Issue::listFromJson($report, $config), $exitCode, $seconds);
    }

    /**
     * Moves the crash reports Psalm wrote into the private directory to one that outlives the run.
     */
    private static function keepCrashReports(string $output, string $directory): string
    {
        \preg_match_all('~\S*/(crash-[^/\s]+\.txt)~', $output, $matches, \PREG_SET_ORDER);

        foreach ($matches as [$path, $name]) {
            $kept = \sys_get_temp_dir() . '/psalm-tester-' . \bin2hex(\random_bytes(4)) . '-' . $name;

            // any other path is one that something printed
            if (\str_starts_with((string) \realpath($path), $directory . '/') && @\rename($path, $kept)) {
                $output = \str_replace($path, $kept, $output);
            }
        }

        return $output;
    }

    /**
     * What Psalm printed without most of a stack trace, and where all of it is.
     */
    private static function excerpt(string $output): string
    {
        $kept = [];
        $left = 0;

        foreach (\explode("\n", $output) as $line) {
            $isDeep = \preg_match('/^\s*#(\d+) /', $line, $match) === 1 && (int) $match[1] >= self::FRAMES;

            if ($isDeep || \count($kept) === self::LINES) {
                ++$left;
            } else {
                $kept[] = $line;
            }
        }

        if ($left === 0) {
            return $output;
        }

        $excerpt = \implode("\n", $kept) . \sprintf("\n(%d more lines)", $left);

        // the name of the crash report Psalm wrote
        if (\preg_match('/-crash-\S+\.txt/', $excerpt) === 1) {
            return $excerpt;
        }

        $log = \sys_get_temp_dir() . '/psalm-tester-' . \hash('xxh128', $output) . '.log';

        return @\file_put_contents($log, $output) === false ? $output : $excerpt . "\nFull output: " . $log;
    }
}
