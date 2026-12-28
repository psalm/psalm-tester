<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Psalm\Tester\Files;
use Psalm\Tester\Proof\FixtureProof;
use Psalm\Tester\Proof\ProofResult;
use Psalm\Tester\Proof\SuiteProof;
use Psalm\Tester\Verdict\Finding;

/**
 * All that `prove` knows, for programs. No times, as in JsonReporter.
 */
final readonly class ProofJsonReporter
{
    /** Raised by a change that breaks a reader */
    public const VERSION = 1;

    public function render(ProofResult $result): string
    {
        return json_encode([
            'version' => self::VERSION,
            'exit' => $result->verdict()->exitCode(),
            'psalm' => $result->psalm,
            'since' => $result->since,
            'suites' => array_map(static fn(SuiteProof $suite): array => self::suite($suite, $result->root), $result->suites),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    private static function suite(SuiteProof $suite, string $root): array
    {
        return [
            'suite' => Files::relative($suite->result->plan->suite->directory, $root),
            'exit' => $suite->verdict->exitCode(),
            'verdict' => $suite->result->verdict->value,
            'removed' => $suite->removed,
            'green_without' => $suite->isGreenWithout(),
            'problem' => $suite->problem === null ? null : Files::relative($suite->problem, $root),
            'fixtures' => array_map(static fn(FixtureProof $fixture): array => [
                'file' => Files::relative($fixture->result->file, $root),
                'title' => $fixture->result->head->title,
                'effect' => $fixture->effect->value,
                'counts' => $fixture->counts,
                'guard' => $fixture->result->head->guard,
                'without' => array_map(
                    static fn(Finding $finding): array => ['line' => $finding->line, 'kind' => $finding->kind, 'message' => $finding->message],
                    $fixture->control?->mistakes() ?? [],
                ),
            ], $suite->fixtures),
        ];
    }
}
