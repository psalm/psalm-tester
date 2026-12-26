<?php

declare(strict_types=1);

namespace Psalm\Tester\Bless;

/**
 * A change of some bytes of a file.
 */
final readonly class Edit
{
    public function __construct(
        public int $offset,
        public int $length,
        public string $text,
    ) {}

    /**
     * @param list<self> $edits that do not overlap
     */
    public static function apply(array $edits, string $contents): string
    {
        \usort($edits, static fn(self $a, self $b): int => $b->offset <=> $a->offset);

        foreach ($edits as $edit) {
            $contents = \substr_replace($contents, $edit->text, $edit->offset, $edit->length);
        }

        return $contents;
    }
}
