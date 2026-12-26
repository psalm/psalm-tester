<?php

declare(strict_types=1);

namespace Psalm\Tester\Process;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Process\Process;
use Amp\Process\ProcessException;
use Psalm\Tester\Files;

use function Amp\Process\escapeArgument;

/**
 * A process with a private temporary directory, which also holds what it reads from and writes for the tester.
 */
final readonly class ChildProcess
{
    public string $directory;

    /**
     * @throws \RuntimeException
     */
    public function __construct(private Cancellation $cancellation)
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
     * @return array{int, string, string} the exit code (128 + the signal that ended it), stdout and stderr
     * @throws CancelledException when the process is no more
     * @throws ProcessException
     */
    public function run(array $command, string $cwd, array $environment = [], string $input = ''): array
    {
        // files, since nothing reads the output before the end
        $files = [];

        foreach (['stdin' => '<', 'stdout' => '>', 'stderr' => '2>'] as $name => $redirection) {
            $files[] = $redirection . escapeArgument($this->directory . '/' . $name);
        }

        \file_put_contents($this->directory . '/stdin', $input);
        $temporary = $this->directory . '/tmp';
        \mkdir($temporary);
        $process = Process::start(
            'exec ' . \implode(' ', [...\array_map(escapeArgument(...), $command), ...$files]),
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

        return [$exitCode, (string) @\file_get_contents($this->directory . '/stdout'), (string) @\file_get_contents($this->directory . '/stderr')];
    }

    /**
     * Removes the files of the process.
     */
    public function dispose(): void
    {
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
