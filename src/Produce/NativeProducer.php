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
 * Runs `psalm --test`, which applies the expectations itself (Psalm 6.23.2 and 7.54, and later).
 */
final readonly class NativeProducer implements Producer
{
    /** What the output of a Psalm that crashed is cut to */
    private const FRAMES = 3;
    private const LINES = 20;

    /**
     * @param non-empty-string $memoryLimit of each process, as PHP writes it
     */
    public function __construct(
        private Capabilities $psalm,
        private string $root,
        private Cancellation $cancellation,
        private string $memoryLimit,
    ) {}

    #[\Override]
    public function produce(RunPlan $plan): Evidence
    {
        $started = microtime(true);

        $process = null;
        $config = $plan->suite->config->path;
        $leavesOut = $plan->skipped !== [] && !$plan->isScoped();
        $copy = $leavesOut || $plan->config !== null ? ConfigCopy::pathBeside($config) : null;

        try {
            $process = new ChildProcess($this->cancellation);

            if ($copy !== null) {
                $xml = $plan->config ?? (string) @file_get_contents($config);

                if (@file_put_contents($copy, $leavesOut ? ConfigCopy::contents($xml, array_keys($plan->skipped)) : $xml) === false) {
                    throw new \RuntimeException(\sprintf('Failed to write %s, a changed copy of psalm.xml.', $copy));
                }
            }

            return $this->run($plan, $copy ?? $config, $process, $started);
        } catch (\RuntimeException|ProcessException $e) {
            return Evidence::missing($e->getMessage(), microtime(true) - $started);
        } finally {
            $process?->dispose();
            $copy === null || @unlink($copy);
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
    private function run(RunPlan $plan, string $config, ChildProcess $process, float $started): Evidence
    {
        $receipt = $process->directory . '/receipt.json';
        $report = $process->directory . '/report.json';
        [$exitCode, $output, $error] = $process->run(
            $this->psalm->command([
                '-c',
                $config,
                '--root=' . $this->root,
                '--test',
                '--test-receipt=' . $receipt,
                '--report=' . $report,
                '--output-format=compact',
                '--monochrome',
                '--no-progress',
                '--threads=' . $plan->threads,
                ...$this->memoryLimit(),
                ...($plan->cacheDirectory === null ? ['--no-cache'] : []),
                ...$plan->paths(),
            ]),
            $this->root,
            ['XDG_CACHE_HOME' => $plan->cacheDirectory ?? $process->directory],
        );
        $seconds = microtime(true) - $started;
        // to a reader a copy is psalm.xml
        $original = static fn(string $text): string => str_replace(basename($config), 'psalm.xml', $text);
        $output = $original(self::keepCrashReports(trim($error . "\n" . $output), $process->directory));

        // written last: a run that did not end as it should leaves none
        if (!is_file($receipt)) {
            $hint = str_contains($output, 'Allowed memory size of') ? "\nAn endless loop in a plugin can cause this. If the suite needs more memory, pass --memory-limit." : '';

            return Evidence::missing(\sprintf("Psalm ended with exit code %d and left no receipt.\n%s%s", $exitCode, self::excerpt($output), $hint), $seconds);
        }

        $receipt = $original((string) file_get_contents($receipt));
        $report = $original((string) @file_get_contents($report));
        EvidenceFiles::record($plan->suite->directory, $this->root, $receipt, $report);

        return Evidence::of(Receipt::fromJson($receipt), Issue::listFromJson($report), $exitCode, $seconds);
    }

    /**
     * Without the option Psalm takes all it can get.
     *
     * @return list<string>
     */
    private function memoryLimit(): array
    {
        // PHP 8.5: Psalm crashes when it asks for more, and gets this much when it asks for all
        /** @var array{max_memory_limit?: non-empty-string, ...} $settings */
        $settings = ini_get_all(null, false);
        $bytes = ini_parse_quantity($settings['max_memory_limit'] ?? '-1');
        $limit = ini_parse_quantity($this->memoryLimit);

        return $bytes >= 0 && ($limit < 0 || $limit > $bytes) ? [] : ['--memory-limit=' . $this->memoryLimit];
    }

    /**
     * Moves the crash reports Psalm wrote into the private directory to one that outlives the run.
     */
    private static function keepCrashReports(string $output, string $directory): string
    {
        preg_match_all('~\S*/(crash-[^/\s]+\.txt)~', $output, $matches, PREG_SET_ORDER);

        foreach ($matches as [$path, $name]) {
            $kept = sys_get_temp_dir() . '/psalm-tester-' . bin2hex(random_bytes(4)) . '-' . $name;

            // any other path is one that something printed
            if (str_starts_with((string) realpath($path), $directory . '/') && @rename($path, $kept)) {
                $output = str_replace($path, $kept, $output);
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

        foreach (explode("\n", $output) as $line) {
            $isDeep = preg_match('/^\s*#(\d+) /', $line, $match) === 1 && (int) $match[1] >= self::FRAMES;

            if ($isDeep || \count($kept) === self::LINES) {
                ++$left;
            } else {
                $kept[] = $line;
            }
        }

        if ($left === 0) {
            return $output;
        }

        $excerpt = implode("\n", $kept) . \sprintf("\n(%d more lines)", $left);

        // the name of the crash report Psalm wrote
        if (preg_match('/-crash-\S+\.txt/', $excerpt) === 1) {
            return $excerpt;
        }

        // a new file that only this user can read
        $log = @tempnam(sys_get_temp_dir(), 'psalm-tester-');

        return $log === false || @file_put_contents($log, $output) === false ? $output : $excerpt . "\nFull output: " . $log;
    }
}
