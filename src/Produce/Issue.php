<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Plan\ConfigCopy;

/**
 * An issue as Psalm's JSON report gives it.
 */
final readonly class Issue
{
    /** The issues `psalm --test` adds for an expectation that is not met */
    public const MISMATCHED_TYPE = 'AssertTypeMismatch';
    public const MISMATCHED_COMMENT = 'ErrorCommentMismatch';
    public const UNCHECKED = 'UncheckedTest';

    /**
     * @param string $file absolute path
     * @param int $from byte offset
     */
    public function __construct(
        public bool $isError,
        public string $type,
        public string $message,
        public string $file,
        public int $line,
        public int $column,
        public int $from,
        public int $to,
    ) {}

    /**
     * @param ?ConfigCopy $config the config of the run, when it was a copy: its issues are about psalm.xml
     * @throws \UnexpectedValueException
     */
    public static function fromReport(mixed $row, ?ConfigCopy $config = null): self
    {
        if (!\is_array($row)) {
            throw new \UnexpectedValueException('an issue is not an object');
        }

        ['severity' => $severity, 'type' => $type, 'message' => $message, 'file_path' => $file] = $row + ['severity' => null, 'type' => null, 'message' => null, 'file_path' => null];
        ['line_from' => $line, 'column_from' => $column, 'from' => $from, 'to' => $to] = $row + ['line_from' => null, 'column_from' => null, 'from' => null, 'to' => null];

        if (($severity !== 'error' && $severity !== 'info') || !\is_string($type) || !\is_string($message) || !\is_string($file)
            || !\is_int($line) || !\is_int($column) || !\is_int($from) || !\is_int($to)
        ) {
            throw new \UnexpectedValueException('an issue lacks a field, or has one of another kind: ' . \substr((string) \json_encode($row), 0, 500));
        }

        if ($config !== null) {
            [$file, $line] = $config->locate($file, $line);
            $message = $config->relocateText($message);
        }

        return new self($severity === 'error', $type, $message, $file, $line, $column, $from, $to);
    }

    /**
     * @return list<self>
     * @throws \UnexpectedValueException when $json is not Psalm's JSON report
     */
    public static function listFromJson(string $json, ?ConfigCopy $config = null): array
    {
        /** @var mixed $rows */
        $rows = \json_decode($json, true);

        if (!\is_array($rows) || !\array_is_list($rows)) {
            throw new \UnexpectedValueException('Psalm\'s report is not a list of issues.');
        }

        try {
            return \array_map(static fn(mixed $row): self => self::fromReport($row, $config), $rows);
        } catch (\UnexpectedValueException $e) {
            throw new \UnexpectedValueException('Psalm\'s report cannot be read: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * Whether `psalm --test` made this issue, for an expectation that is not met.
     */
    public function isFinding(): bool
    {
        return \in_array($this->type, [self::MISMATCHED_TYPE, self::MISMATCHED_COMMENT, self::UNCHECKED], true);
    }

    /**
     * The same for one issue before and after the expectations are applied, which only changes the severity.
     */
    public function key(): string
    {
        return \implode("\0", [$this->file, $this->from, $this->to, $this->line, $this->type, $this->message]);
    }
}
