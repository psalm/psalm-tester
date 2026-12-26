<?php

declare(strict_types=1);

namespace Psalm\Tester;

/**
 * The machine and the environment the tester runs in.
 */
final class Machine
{
    /** What a Psalm process and its share of the workers may need: 0.3 GB for a small suite, 0.9 GB for a large one */
    private const BYTES_PER_SLOT = 1 << 30;

    /**
     * How many Psalm processes and worker threads to run at once.
     *
     * @return positive-int
     */
    public static function slots(): int
    {
        $memory = self::availableMemory();
        $cores = self::cores();

        return $memory === null ? $cores : \max(1, \min($cores, \intdiv($memory, self::BYTES_PER_SLOT)));
    }

    /**
     * @return positive-int
     */
    public static function cores(): int
    {
        return \max(1, (int) self::output(\PHP_OS_FAMILY === 'Darwin' ? 'sysctl -n hw.ncpu' : 'nproc'));
    }

    /**
     * Bytes that programs can take without swapping, null when unknown.
     */
    public static function availableMemory(): ?int
    {
        if (\PHP_OS_FAMILY === 'Darwin') {
            return self::parseVmStat(self::output('vm_stat'));
        }

        $available = self::parseMeminfo((string) @\file_get_contents('/proc/meminfo'));
        // the limit of a container (cgroup v2)
        $limit = \trim((string) @\file_get_contents('/sys/fs/cgroup/memory.max'));

        if (!\ctype_digit($limit)) {
            return $available;
        }

        $free = \max(0, (int) $limit - (int) @\file_get_contents('/sys/fs/cgroup/memory.current'));

        return $available === null ? $free : \min($available, $free);
    }

    public static function parseMeminfo(string $meminfo): ?int
    {
        return \preg_match('/^MemAvailable:\s+(\d+) kB$/m', $meminfo, $match) === 1 ? (int) $match[1] * 1024 : null;
    }

    public static function parseVmStat(string $vmStat): ?int
    {
        if (\preg_match('/page size of (\d+) bytes/', $vmStat, $match) !== 1) {
            return null;
        }

        \preg_match_all('/^Pages (?:free|inactive|speculative|purgeable):\s+(\d+)\.$/m', $vmStat, $pages);

        return \array_sum(\array_map('intval', $pages[1])) * (int) $match[1];
    }

    /**
     * An environment variable that is set and not empty.
     */
    public static function variable(string $name): ?string
    {
        /**
         * Set by the developer who runs a local tool.
         *
         * @psalm-taint-escape input
         */
        $value = \getenv($name);

        return $value === false || $value === '' ? null : $value;
    }

    private static function output(string $command): string
    {
        /** @psalm-suppress ForbiddenCode one of the fixed commands above */
        return \trim((string) @\shell_exec($command . ' 2>/dev/null'));
    }
}
