<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

/**
 * The suite's psalm.xml for a run of the whole suite that skips fixtures: they join <ignoreFiles>. Psalm runs the others
 * by path too, but then leaves out what needs the whole suite. The copy lies beside psalm.xml, since Psalm reads
 * relative paths from there, and has the same lines.
 */
final class ConfigCopy
{
    /**
     * Where a copy of $config goes: a new name beside it.
     */
    public static function pathBeside(string $config): string
    {
        return \dirname($config) . '/.psalm-tester-' . \bin2hex(\random_bytes(6)) . '.xml';
    }

    /**
     * @param list<string> $skipped absolute paths
     * @throws \RuntimeException when the files are named in a way that has no simple place for them
     */
    public static function contents(string $xml, array $skipped): string
    {
        // comments keep their length
        $code = (string) \preg_replace_callback('/<!--.*?-->/s', static fn(array $match): string => \str_repeat(' ', \strlen($match[0])), $xml);
        $files = \implode('', \array_map(static fn(string $file): string => \sprintf('<file name="%s"/>', \htmlspecialchars($file, \ENT_XML1 | \ENT_QUOTES)), $skipped));

        if (\preg_match('~<projectFiles\b.*?(</projectFiles\s*>)~s', $code, $project, \PREG_OFFSET_CAPTURE) === 1) {
            if (\preg_match('~<ignoreFiles\b.*?(</ignoreFiles\s*>)~s', $project[0][0], $ignore, \PREG_OFFSET_CAPTURE) === 1) {
                return \substr_replace($xml, $files, $project[0][1] + $ignore[1][1], 0);
            }

            if (!\str_contains($project[0][0], '<ignoreFiles')) {
                return \substr_replace($xml, '<ignoreFiles>' . $files . '</ignoreFiles>', $project[1][1], 0);
            }
        }

        throw new \RuntimeException('Fixtures are skipped, and psalm.xml has no place to leave them out: write <projectFiles> into psalm.xml itself, not into a file it includes, and no empty <ignoreFiles/>.');
    }
}
