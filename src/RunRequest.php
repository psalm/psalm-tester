<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Psalm\Tester\Suite\Selection;

/**
 * What to run and how.
 */
final readonly class RunRequest
{
    /**
     * @param non-empty-list<Selection> $selections from Tester::select()
     * @param ?positive-int $slots Psalm processes and worker threads at once, null for what the machine can take
     * @param ?positive-int $threads per suite, null to share the slots
     * @param bool $useCache keep Psalm's scan cache between runs
     * @param ?string $psalm the Psalm binary, null for vendor/bin/psalm
     * @param ?string $plugin the class of the plugin under test, null for the one composer.json names
     * @param list<string> $written files that the caller writes with the result, absolute paths: a change of them is not one of the project
     */
    public function __construct(
        public array $selections,
        public ?int $slots = null,
        public ?int $threads = null,
        public bool $useCache = true,
        public ?string $psalm = null,
        public ?string $plugin = null,
        public array $written = [],
    ) {}
}
