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

    /**
     * What glob($directory . '/*') finds, in a directory of any name.
     *
     * @return list<string>
     */
    public static function in(string $directory): array
    {
        $names = is_dir($directory) ? @scandir($directory) : false;

        return array_map(
            static fn(string $name): string => $directory . '/' . $name,
            array_values(array_filter($names === false ? [] : $names, static fn(string $name): bool => $name[0] !== '.')),
        );
    }

    public static function relative(string $path, string $root): string
    {
        return str_starts_with($path, $root . '/') ? substr($path, \strlen($root) + 1) : $path;
    }
}
