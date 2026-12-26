<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Process\Process;
use Amp\Process\ProcessException;
use Psalm\Tester\Files;

use function Amp\Process\escapeArgument;

/**
 * One Psalm process with a private temporary directory, which also holds what it writes for the tester.
 */
final class PsalmProcess
{
    /** Removed with the process: a config copy beside a suite's psalm.xml */
    public ?string $configCopy = null;

    public readonly string $directory;

    /**
     * @throws \RuntimeException
     */
    public function __construct(private readonly Cancellation $cancellation)
    {
        $this->directory = self::temporaryDirectory() . '/psalm-tester-' . \bin2hex(\random_bytes(6));

        if (!@\mkdir($this->directory, 0700)) {
            throw new \RuntimeException(\sprintf('Failed to create the temporary directory %s.', $this->directory));
        }
    }

    /**
     * Runs $command to its end, while the event loop does other work.
     *
     * @param non-empty-list<string> $command
     * @param array<string, string> $environment added to this process's own
     * @return array{int, string} the exit code (128 + the signal that ended it) and what it printed, stderr first
     * @throws CancelledException when the process is no more
     * @throws ProcessException
     */
    public function run(array $command, string $cwd, array $environment = []): array
    {
        $output = $this->directory . '/stdout';
        $error = $this->directory . '/stderr';
        $temporary = $this->directory . '/tmp';
        \mkdir($temporary);
        $process = Process::start(
            // files, since nothing reads the output before the end
            \sprintf('exec %s </dev/null >%s 2>%s', \implode(' ', \array_map(escapeArgument(...), $command)), escapeArgument($output), escapeArgument($error)),
            $cwd,
            // plugins that write there do not race
            $environment + ['TMPDIR' => $temporary, 'TMP' => $temporary, 'TEMP' => $temporary] + \getenv(),
        );

        try {
            $exitCode = $process->join($this->cancellation);
        } catch (CancelledException $e) {
            self::kill($process->getPid());
            $process->join();

            throw $e;
        }

        return [$exitCode, $this->keepCrashReports(\trim((string) @\file_get_contents($error) . "\n" . (string) @\file_get_contents($output)))];
    }

    /**
     * Removes the files of the process.
     */
    public function dispose(): void
    {
        if ($this->configCopy !== null) {
            @\unlink($this->configCopy);
        }

        Files::remove($this->directory);
    }

    /**
     * Psalm's workers talk through a Unix socket in the temporary directory, whose path is limited to 103 bytes on macOS
     * and 107 on Linux; 43 of them are its name. The temporary directory of macOS leaves no room for a private one.
     */
    private static function temporaryDirectory(): string
    {
        $directory = (string) \realpath(\sys_get_temp_dir());

        return \strlen($directory) > 30 && \is_writable('/tmp') ? (string) \realpath('/tmp') : $directory;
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
     */
    private static function kill(int $pid): void
    {
        /** @psalm-suppress ForbiddenCode a fixed command */
        $list = (string) @\shell_exec('ps -A -o pid=,ppid= 2>/dev/null');
        \preg_match_all('/^\s*(\d+)\s+(\d+)\s*$/m', $list, $rows, \PREG_SET_ORDER);
        $children = [];

        foreach ($rows as [, $child, $parent]) {
            $children[(int) $parent][] = (int) $child;
        }

        $family = [$pid];

        for ($i = 0; isset($family[$i]); ++$i) {
            $family = [...$family, ...$children[$family[$i]] ?? []];
        }

        foreach (\array_reverse($family) as $member) {
            \posix_kill($member, 9);
        }
    }
}
