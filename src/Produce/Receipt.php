<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Plan\ConfigCopy;

/**
 * Version 1 of the receipt of `psalm --test --test-receipt`: what Psalm found, before the expectations are applied.
 *
 * @psalm-type Call = array{line: int, expected: ?string, actual: ?string, mismatch: ?string, suggested_type: ?string}
 */
final readonly class Receipt
{
    /**
     * @param int $exitCode the status Psalm ends with
     * @param list<string> $plugins the plugin classes of the run
     * @param list<string> $analyzed the files analysed to their end
     * @param array<string, array<int, non-empty-list<Call>>> $calls by file and byte offset, what each analysis of an assertType() call saw
     * @param list<Issue> $issues
     * @param ?string $failedPolicy why the run fails without an issue
     * @param ?array<string, string> $pluginFiles the real path of the file of each plugin class, null when this Psalm does not say (vimeo/psalm#18603)
     */
    public function __construct(
        public string $psalm,
        public int $exitCode,
        public array $plugins,
        public array $analyzed,
        public array $calls,
        public array $issues,
        public ?string $failedPolicy,
        public ?array $pluginFiles = null,
    ) {}

    /**
     * Reads every field: a receipt of another version, or a damaged one, never stands in for evidence.
     *
     * @throws \UnexpectedValueException
     */
    public static function fromJson(string $json, ?ConfigCopy $config = null): self
    {
        /** @var mixed $data */
        $data = \json_decode($json, true);

        if (!\is_array($data)) {
            throw self::unreadable('it is not a JSON object');
        }

        if (($data['version'] ?? null) !== 1) {
            throw self::unreadable('its version is ' . (string) \json_encode($data['version'] ?? null) . ', not 1');
        }

        foreach (['psalm', 'exit_code', 'plugins', 'analyzed', 'calls', 'issues', 'failed_policy'] as $key) {
            if (!\array_key_exists($key, $data)) {
                throw self::unreadable('it has no ' . $key);
            }
        }

        /** @var array{psalm: mixed, exit_code: mixed, plugins: mixed, analyzed: mixed, calls: mixed, issues: mixed, failed_policy: mixed, plugin_files?: mixed} $data */
        ['psalm' => $psalm, 'exit_code' => $exitCode, 'issues' => $issues, 'failed_policy' => $failedPolicy] = $data;

        if (!\is_string($psalm)) {
            throw self::unreadable('psalm is not a string');
        }

        if ($exitCode !== 0 && $exitCode !== 2 && $exitCode !== 255) {
            throw self::unreadable('exit_code is not 0, 2 or 255');
        }

        if ($failedPolicy !== null && !\is_string($failedPolicy)) {
            throw self::unreadable('failed_policy is not a string');
        }

        if (!\is_array($issues) || !\array_is_list($issues)) {
            throw self::unreadable('issues is not a list');
        }

        try {
            $issues = \array_map(static fn(mixed $row): Issue => Issue::fromReport($row, $config), $issues);
        } catch (\UnexpectedValueException $e) {
            throw self::unreadable($e->getMessage());
        }

        return new self($psalm, $exitCode, self::strings('plugins', $data['plugins']), self::strings('analyzed', $data['analyzed']), self::calls($data['calls']), $issues, $failedPolicy, \array_key_exists('plugin_files', $data) ? self::pluginFiles($data['plugin_files']) : null);
    }

    /**
     * The status `psalm --test` ends with.
     *
     * @param list<Issue> $final
     * @return 0|2|255
     */
    public static function exitCodeOf(array $final, ?string $failedPolicy): int
    {
        $exitCode = $failedPolicy === null ? 0 : 2;

        foreach ($final as $issue) {
            if ($issue->isError && $issue->type === Issue::UNCHECKED) {
                return 255;
            }

            $exitCode = $issue->isError ? 2 : $exitCode;
        }

        return $exitCode;
    }

    /**
     * @return list<string>
     */
    private static function strings(string $key, mixed $list): array
    {
        if (!\is_array($list) || !\array_is_list($list) || \array_filter($list, 'is_string') !== $list) {
            throw self::unreadable($key . ' is not a list of strings');
        }

        /** @var list<string> $list */
        return $list;
    }

    /**
     * @return array<string, string>
     */
    private static function pluginFiles(mixed $files): array
    {
        if (!\is_array($files) || \array_filter($files, 'is_string') !== $files || \array_filter(\array_keys($files), 'is_string') !== \array_keys($files)) {
            throw self::unreadable('plugin_files does not give a path for each name');
        }

        /** @var array<string, string> $files */
        return $files;
    }

    /**
     * @return array<string, array<int, non-empty-list<Call>>>
     */
    private static function calls(mixed $calls): array
    {
        if (!\is_array($calls)) {
            throw self::unreadable('calls is not an object');
        }

        foreach ($calls as $file => $offsets) {
            if (!\is_string($file) || !\is_array($offsets)) {
                throw self::unreadable('calls is not keyed by file');
            }

            /** @var mixed $seen */
            foreach ($offsets as $offset => $seen) {
                if (!\is_int($offset) || $offset < 0 || !\is_array($seen) || $seen === [] || !\array_is_list($seen)) {
                    throw self::unreadable(\sprintf('the calls of %s are not lists by byte offset', $file));
                }

                foreach (\array_keys($seen) as $i) {
                    if (!self::isCall($seen[$i])) {
                        throw self::unreadable(\sprintf('a call of %s at offset %d is malformed', $file, $offset));
                    }
                }
            }
        }

        /** @var array<string, array<int, non-empty-list<Call>>> $calls */
        return $calls;
    }

    private static function isCall(mixed $call): bool
    {
        if (!\is_array($call) || !\is_int($call['line'] ?? null)) {
            return false;
        }

        foreach (['expected', 'actual', 'mismatch', 'suggested_type'] as $key) {
            if (!\array_key_exists($key, $call) || ($call[$key] !== null && !\is_string($call[$key]))) {
                return false;
            }
        }

        // what does not match says why
        return $call['mismatch'] !== null || ($call['expected'] !== null && $call['actual'] !== null);
    }

    private static function unreadable(string $why): \UnexpectedValueException
    {
        return new \UnexpectedValueException('The receipt of the run cannot be read: ' . $why . '.');
    }
}
