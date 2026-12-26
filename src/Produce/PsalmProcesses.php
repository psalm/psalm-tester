<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

/**
 * The Psalm processes of a run: none of them, nor their files, outlives it.
 */
final class PsalmProcesses
{
    /** @var array<int, PsalmProcess> */
    private array $live = [];

    /**
     * Gives $use a process and disposes of it afterwards.
     *
     * @template T
     * @param \Closure(PsalmProcess): T $use
     * @return T
     * @throws \RuntimeException
     */
    public function with(\Closure $use): mixed
    {
        $directory = self::temporaryDirectory() . '/psalm-tester-' . \bin2hex(\random_bytes(6));

        if (!@\mkdir($directory, 0700)) {
            throw new \RuntimeException(\sprintf('Failed to create the temporary directory %s.', $directory));
        }

        $process = new PsalmProcess($directory);
        $id = \spl_object_id($process);
        $this->live[$id] = $process;

        try {
            return $use($process);
        } finally {
            $process->dispose();
            unset($this->live[$id]);
        }
    }

    /**
     * Runs $body so that nothing is left behind when it throws, or when SIGINT or SIGTERM ends this process (that needs
     * ext-pcntl).
     *
     * @template T
     * @param \Closure(): T $body
     * @param \Closure(): void $afterwards called however the run ends
     * @return T
     */
    public function guard(\Closure $body, \Closure $afterwards): mixed
    {
        if (!\function_exists('pcntl_signal')) {
            try {
                return $body();
            } finally {
                $this->disposeAll();
                $afterwards();
            }
        }

        $async = \pcntl_async_signals(true);
        $previous = [];

        foreach ([\SIGINT, \SIGTERM] as $signal) {
            $previous[$signal] = \pcntl_signal_get_handler($signal);
            \pcntl_signal($signal, function (int $signal) use ($afterwards): never {
                $this->disposeAll();
                $afterwards();

                /** @psalm-suppress ForbiddenCode the status of a process that a signal ended */
                exit(128 + $signal);
            });
        }

        try {
            return $body();
        } finally {
            $this->disposeAll();
            $afterwards();

            foreach ($previous as $signal => $handler) {
                \pcntl_signal($signal, \is_callable($handler) || \is_int($handler) ? $handler : \SIG_DFL);
            }

            \pcntl_async_signals($async);
        }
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

    private function disposeAll(): void
    {
        foreach ($this->live as $process) {
            $process->dispose();
        }

        $this->live = [];
    }
}
