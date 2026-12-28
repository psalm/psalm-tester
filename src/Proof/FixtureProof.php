<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Verdict\FileResult;

final readonly class FixtureProof
{
    /**
     * @param FileResult $result with the plugin
     * @param ?FileResult $control without it, null when that run gave no verdict
     * @param bool $counts it has to be proven: false for one that is older than `--since`
     */
    public function __construct(
        public FileResult $result,
        public ?FileResult $control,
        public Effect $effect,
        public bool $counts,
    ) {}
}
