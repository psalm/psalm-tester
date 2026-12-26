<?php

declare(strict_types=1);

namespace Psalm\Tester;

/**
 * @internal
 */
final class Files
{
    /**
     * Removes a directory, or a link and not what it leads to, as far as it can: what is left is only disk space.
     */
    public static function remove(string $directory): void
    {
        if (is_link($directory)) {
            @unlink($directory);

            return;
        }

        if (!is_dir($directory)) {
            return;
        }

        try {
            /** @var iterable<\SplFileInfo> $entries */
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($entries as $entry) {
                $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        } catch (\UnexpectedValueException) {
            // another process removes it too
        }

        @rmdir($directory);
    }

    public static function relative(string $path, string $root): string
    {
        return str_starts_with($path, $root . '/') ? substr($path, \strlen($root) + 1) : $path;
    }
}
