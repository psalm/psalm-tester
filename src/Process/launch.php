<?php

declare(strict_types=1);

/*
 * php launch.php PROGRAM ARGUMENT ...
 * Becomes PROGRAM as the leader of a process group, so that one signal reaches everything it starts.
 */

(static function (): void {
    global $argv;
    posix_setpgid(0, 0);
    /**
     * What ChildProcess wants to run.
     *
     * @psalm-taint-escape shell
     * @var non-empty-list<string> $command
     */
    $command = array_slice($argv, 1);
    pcntl_exec($command[0], array_slice($command, 1));
    fwrite(STDERR, sprintf("Failed to start %s: %s\n", $command[0], pcntl_strerror(pcntl_get_last_error())));
    /** @psalm-suppress ForbiddenCode the status of a shell that cannot start a program */
    exit(126);
})();
