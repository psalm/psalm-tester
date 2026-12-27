<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

/**
 * Asks git which files are new.
 *
 * @internal
 */
final class Changes
{
    /**
     * The files added, changed or moved since the merge base of $commit and HEAD, committed or not.
     *
     * @return array<string, true> by real path
     * @throws \InvalidArgumentException when git cannot tell
     */
    public static function since(string $root, string $commit): array
    {
        $top = rtrim(self::git($root, ['rev-parse', '--show-toplevel']) ?? throw new \InvalidArgumentException(\sprintf('--since asks git what is new, and %s is not in a git repository, or git is not installed.', $root)), "\n");
        // a name that starts with a dash is no option
        $sha = self::git($top, ['rev-parse', '--verify', '--quiet', '--end-of-options', $commit . '^{commit}'])
            ?? throw new \InvalidArgumentException(\sprintf('git knows no commit or branch %s. In CI, fetch it first: actions/checkout does with `fetch-depth: 0`.', $commit));
        $base = self::git($top, ['merge-base', trim($sha), 'HEAD'])
            ?? throw new \InvalidArgumentException(\sprintf('git finds no common commit of %s and HEAD, so there is no telling what is new. In CI, fetch the history: actions/checkout does with `fetch-depth: 0`.', $commit));
        $changed = self::git($top, ['diff', '--name-only', '-z', '--no-ext-diff', '--no-renames', '--diff-filter=d', trim($base), '--']);
        $untracked = self::git($top, ['ls-files', '--others', '--exclude-standard', '-z']);

        if ($changed === null || $untracked === null) {
            throw new \InvalidArgumentException(\sprintf('git does not list what changed since %s.', $commit));
        }

        $files = [];

        foreach (array_filter(explode("\0", $changed . $untracked), static fn(string $name): bool => $name !== '') as $name) {
            $files[(string) realpath($top . '/' . $name)] = true;
        }

        return $files;
    }

    /**
     * @param non-empty-list<string> $arguments
     * @return ?string the output, null when git fails
     */
    private static function git(string $directory, array $arguments): ?string
    {
        $process = @proc_open(['git', '-C', $directory, ...$arguments], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);

        if ($process === false) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);

        return proc_close($process) === 0 ? $output : null;
    }
}
