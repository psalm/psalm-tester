<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Psalm\Tester\Suite\Selection;

/**
 * What to run and how.
 */
final readonly class RunRequest
{
    /** Far above the 0.9 GB of a large suite, see Machine: what needs more is likely an endless loop */
    public const MEMORY_LIMIT = '4G';

    /**
     * @param non-empty-list<Selection> $selections from Tester::select()
     * @param ?positive-int $slots Psalm processes and worker threads at once, null for what the machine can take
     * @param ?positive-int $threads per suite, null to share the slots
     * @param bool $useCache keep Psalm's scan cache between runs
     * @param ?string $psalm the Psalm binary, null for vendor/bin/psalm
     * @param ?string $plugin the class of the plugin under test, null for the one composer.json names
     * @param ?string $memoryLimit of each Psalm process and worker, as PHP writes it: `4G`, or `-1` for none; null for PSALM_MEMORY_LIMIT, else MEMORY_LIMIT
     * @param list<string> $written files that the caller writes with the result, absolute paths: a change of them is not one of the project
     * @param array<string, string> $configs by suite directory, the XML that Psalm reads in place of psalm.xml. The plugin under test does not have to be loaded there
     */
    public function __construct(
        public array $selections,
        public ?int $slots = null,
        public ?int $threads = null,
        public bool $useCache = true,
        public ?string $psalm = null,
        public ?string $plugin = null,
        public array $written = [],
        public ?string $memoryLimit = null,
        public array $configs = [],
    ) {}
}
