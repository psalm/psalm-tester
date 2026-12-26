<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

/**
 * One reason for a verdict, or an info that does not count.
 */
final readonly class Finding
{
    /**
     * @param non-empty-string $kind for programs that read the JSON report
     * @param ?Verdict $verdict Fail, Unchecked, Skipped, or null for an info
     * @param array<string, mixed> $data the parts of the message, by kind
     */
    public function __construct(
        public string $kind,
        public ?Verdict $verdict,
        public string $message,
        public ?int $line = null,
        public ?int $column = null,
        public array $data = [],
    ) {}

    /**
     * A part of $data that is a text, '' when there is none.
     */
    public function text(string $key): string
    {
        /** @var mixed $text */
        $text = $this->data[$key] ?? null;

        return \is_string($text) ? $text : '';
    }
}
