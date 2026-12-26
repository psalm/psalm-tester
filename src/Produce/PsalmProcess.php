<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Files;

/**
 * One Psalm process with a private temporary directory, which also holds what it writes for the tester.
 */
final class PsalmProcess
{
    private const POLL_MICROSECONDS = 5_000;

    /** Removed with the process: a config copy beside a suite's psalm.xml */
    public ?string $configCopy = null;

    /** @var ?resource */
    private mixed $process = null;

    /**
     * @param string $directory exists, empty
     */
    public function __construct(public readonly string $directory) {}

    /**
     * Runs $command to its end. Inside a fiber it suspends while Psalm works, so that the Scheduler can run others.
     *
     * @param non-empty-list<string> $command
     * @param array<string, string> $environment added to this process's own
     * @return array{int, string} the exit code (128 + the signal that ended it) and what it printed, stderr first
     * @throws \RuntimeException
     */
    public function run(array $command, string $cwd, array $environment = []): array
    {
        $output = $this->directory . '/stdout';
        $error = $this->directory . '/stderr';
        $temporary = $this->directory . '/tmp';
        \mkdir($temporary);
        $pipes = [];
        $process = \proc_open(
            $command,
            [['file', '/dev/null', 'r'], ['file', $output, 'w'], ['file', $error, 'w']],
            $pipes,
            $cwd,
            // plugins that write there do not race
            $environment + ['TMPDIR' => $temporary, 'TMP' => $temporary, 'TEMP' => $temporary] + \getenv(),
        );

        if ($process === false) {
            throw new \RuntimeException(\sprintf('Failed to start %s.', \implode(' ', $command)));
        }

        $this->process = $process;

        for ($status = \proc_get_status($process); $status['running']; $status = \proc_get_status($process)) {
            if (\Fiber::getCurrent() === null) {
                /** @psalm-suppress ForbiddenCode the wait between two looks at the process */
                \usleep(self::POLL_MICROSECONDS);
            } else {
                \Fiber::suspend();
            }
        }

        \proc_close($process);
        $this->process = null;

        return [
            $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'],
            $this->keepCrashReports(\trim((string) @\file_get_contents($error) . "\n" . (string) @\file_get_contents($output))),
        ];
    }

    /**
     * Ends the process, when it still runs, and removes what belongs to it.
     */
    public function dispose(): void
    {
        if ($this->process !== null) {
            self::kill($this->process);
            \proc_close($this->process);
            $this->process = null;
        }

        if ($this->configCopy !== null) {
            @\unlink($this->configCopy);
        }

        Files::remove($this->directory);
    }

    /**
     * Moves the crash reports Psalm wrote into the private directory to one that outlives the run.
     */
    private function keepCrashReports(string $output): string
    {
        if (\preg_match_all('~\S*/(crash-[^/\s]+\.txt)~', $output, $matches, \PREG_SET_ORDER) === 0) {
            return $output;
        }

        foreach ($matches as [$path, $name]) {
            $kept = \sys_get_temp_dir() . '/psalm-tester-' . \bin2hex(\random_bytes(4)) . '-' . $name;

            if (@\rename($path, $kept)) {
                $output = \str_replace($path, $kept, $output);
            }
        }

        return $output;
    }

    /**
     * Kills the process and those it started, the last ones first: Psalm restarts itself in a child process, which
     * would live on.
     *
     * @param resource $process
     */
    private static function kill(mixed $process): void
    {
        /** @psalm-suppress ForbiddenCode a fixed command */
        $list = (string) @\shell_exec('ps -A -o pid=,ppid= 2>/dev/null');
        \preg_match_all('/^\s*(\d+)\s+(\d+)\s*$/m', $list, $rows, \PREG_SET_ORDER);
        $children = [];

        foreach ($rows as [, $pid, $parent]) {
            $children[(int) $parent][] = (int) $pid;
        }

        $family = [\proc_get_status($process)['pid']];

        for ($i = 0; isset($family[$i]); ++$i) {
            $family = [...$family, ...$children[$family[$i]] ?? []];
        }

        /** @psalm-suppress ForbiddenCode the numbers of our own processes */
        @\shell_exec('kill -9 ' . \implode(' ', \array_reverse($family)) . ' 2>/dev/null');
    }
}
