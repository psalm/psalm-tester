<?php

declare(strict_types=1);

/*
 * php launch.php TESTER PROGRAM ARGUMENT ...
 * Runs PROGRAM in a process group of its own, so that one signal reaches everything it starts, and ends as it does.
 * If the process TESTER is gone, kills the group: nothing else would stop a Psalm that runs forever.
 */

(static function (): void {
    global $argv;
    posix_setpgid(0, 0);
    // interrupts the sleep below, so that nobody waits for the end of a nap
    pcntl_signal(SIGCHLD, static function (): void {}, false);
    $pid = pcntl_fork();

    if ($pid < 1) {
        /**
         * What ChildProcess wants to run.
         *
         * @psalm-taint-escape shell
         * @var non-empty-list<string> $command
         */
        $command = array_slice($argv, 2);
        pcntl_exec($command[0], array_slice($command, 1));
        fwrite(STDERR, sprintf("Failed to start %s: %s\n", $command[0], pcntl_strerror(pcntl_get_last_error())));
        /** @psalm-suppress ForbiddenCode the status of a shell that cannot start a program */
        exit(126);
    }

    $status = 0;

    while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
        if (!posix_kill((int) $argv[1], 0)) {
            // this process too
            posix_kill(0, SIGKILL);
        }

        time_nanosleep(0, 200_000_000);
    }

    /** @psalm-suppress ForbiddenCode the status a shell gives */
    exit(pcntl_wifsignaled($status) ? 128 + pcntl_wtermsig($status) : pcntl_wexitstatus($status));
})();
