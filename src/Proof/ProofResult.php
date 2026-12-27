<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Verdict\Verdict;

/**
 * @api
 */
final readonly class ProofResult
{
    /**
     * @param string $root the project directory, real path
     * @param string $psalm the version of the installed Psalm
     * @param bool $isPlugin the package has a plugin; else its stubs are under test
     * @param ?string $since the commit that decides what is new, null when all fixtures count
     * @param list<SuiteProof> $suites none when nothing is new
     */
    public function __construct(
        public string $root,
        public string $psalm,
        public bool $isPlugin,
        public ?string $since,
        public array $suites,
    ) {}

    public function verdict(): Verdict
    {
        return Verdict::worst(array_column($this->suites, 'verdict'));
    }
}
