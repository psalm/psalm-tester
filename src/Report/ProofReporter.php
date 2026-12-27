<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Composer\InstalledVersions;
use Psalm\Tester\Files;
use Psalm\Tester\Proof\Effect;
use Psalm\Tester\Proof\FixtureProof;
use Psalm\Tester\Proof\Leak;
use Psalm\Tester\Proof\ProofResult;
use Psalm\Tester\Proof\SuiteProof;
use Psalm\Tester\Verdict\Verdict;

/**
 * What `prove` tells a developer: the fixtures that prove nothing, a line per suite, and what to do.
 */
final readonly class ProofReporter
{
    /** The fixtures of a list that are printed without -v */
    private const LISTED = 10;

    public function __construct(
        private bool $isVerbose = false,
        private string $program = 'vendor/bin/psalm-tester',
    ) {}

    public function render(ProofResult $result): string
    {
        $out = \sprintf('psalm-tester %s, Psalm %s, prove: ', InstalledVersions::getPrettyVersion('psalm/tester') ?? 'dev', $result->psalm);

        if ($result->suites === []) {
            return $out . \sprintf("no fixture is new, changed or moved since %s\n\nOK: there is nothing to prove. Exit code 0.\n", (string) $result->since);
        }

        $out .= self::plural(\count($result->suites), 'suite') . ', ' . self::plural(self::count($result), 'fixture') . "\n\n";
        $subject = $result->isPlugin ? 'the plugin' : 'the stubs';

        foreach ($result->suites as $suite) {
            $out .= $this->suite($suite, $result->root, $subject);
        }

        foreach ($result->suites as $suite) {
            $out .= Files::relative($suite->result->plan->suite->directory, $result->root) . '  ' . self::counts($suite) . "\n";
        }

        return TextReporter::printable($out . "\n" . self::summary($result, $subject));
    }

    private function suite(SuiteProof $suite, string $root, string $subject): string
    {
        $name = Files::relative($suite->result->plan->suite->directory, $root);
        $out = '';

        if ($suite->runVerdict->exitCode() !== 0) {
            $out .= \sprintf("%s  %s\n  A fixture that does not pass proves nothing: see `%s run %s`.\n\n", $suite->runVerdict === Verdict::Fail ? 'FAILED' : 'NOT CHECKED', $name, $this->program, $name);
        }

        $out .= $suite->problem === null
            ? $this->fixtures($suite, $root, Effect::Unknown, 'NOT KNOWN', 'that Psalm did not analyse completely without ' . $subject)
            : \sprintf("NOT KNOWN  %s\n%s\n", $name, self::indent(Files::relative($suite->problem, $root)));

        if ($suite->isGreenWithout()) {
            $out .= \sprintf("GREEN ANYWAY  %s\n  The whole suite passes without %s.\n\n", $name, implode(', ', $suite->removed));
        }

        if ($suite->isolation?->problem !== null) {
            $out .= \sprintf("NOT KNOWN  %s\n%s\n", $name, self::indent(Files::relative($suite->isolation->problem, $root)));
        }

        foreach ($suite->isolation->leaks ?? [] as $leak) {
            $out .= self::leak($leak, $root);
        }

        return $out
            . $this->fixtures($suite, $root, Effect::HoldsAnyway, 'HOLDS ANYWAY', 'whose expectations hold without ' . $subject)
            . $this->fixtures($suite, $root, Effect::NoExpectation, 'NO EXPECTATION', 'without expectations, and Psalm reports nothing without ' . $subject . ' either')
            . ($this->isVerbose ? $this->fixtures($suite, $root, Effect::Guard, 'GUARD', 'on purpose the same without ' . $subject) : '');
    }

    private static function leak(Leak $leak, string $root): string
    {
        // the one that is no pass tells what it is about
        $reason = $leak->apart->reason === '' ? $leak->together->reason : $leak->apart->reason;

        return \sprintf(
            "LEAK  %s\n  It %s beside the other fixtures and %s %s%s\n%s\n",
            Files::relative($leak->file, $root),
            $leak->together->verb(),
            $leak->apart->verb(),
            $leak->isAlone ? 'alone' : 'beside only some of them',
            $reason === '' ? '' : ': ' . trim(self::indent(Files::relative($reason, $root))),
            match (\count($leak->causes)) {
                0 => '',
                1 => \sprintf("  Because of %s\n", Files::relative($leak->causes[0], $root)),
                default => \sprintf("  Because of several fixtures together, all among %d that --format=json lists\n", \count($leak->causes)),
            },
        );
    }

    private function fixtures(SuiteProof $suite, string $root, Effect $effect, string $title, string $what): string
    {
        // one that fails is listed by `run`
        $fixtures = array_values(array_filter($suite->with($effect, counts: true), static fn(FixtureProof $fixture): bool => $fixture->result->verdict === Verdict::Pass));

        if ($fixtures === []) {
            return '';
        }

        $directory = $suite->result->plan->suite->directory;
        $out = \sprintf("%s  %s: %s %s\n", $title, Files::relative($directory, $root), self::plural(\count($fixtures), 'fixture'), $what);

        foreach ($this->isVerbose ? $fixtures : \array_slice($fixtures, 0, self::LISTED) as $fixture) {
            $head = $fixture->result->head;
            $about = ($head->guard['reason'] ?? '') === '' ? $head->title : $head->guard['reason'];
            $out .= rtrim('  ' . Files::relative($fixture->result->file, $directory) . '  ' . $about) . "\n";
        }

        $more = \count($fixtures) - self::LISTED;

        return $out . ($more > 0 && !$this->isVerbose ? \sprintf("  ... and %d more: -v shows them\n", $more) : '') . "\n";
    }

    /**
     * What becomes of the fixtures of a suite, in the style of `run`: "230 noticed, 1 guarding".
     */
    private static function counts(SuiteProof $suite): string
    {
        $counts = [];

        foreach (['noticed' => Effect::Noticed, 'guarding' => Effect::Guard, 'hold anyway' => Effect::HoldsAnyway, 'without expectation' => Effect::NoExpectation, 'not known' => Effect::Unknown] as $name => $effect) {
            $count = \count($suite->with($effect));

            if ($count > 0 || $effect === Effect::Noticed) {
                $counts[] = $count . ' ' . $name;
            }
        }

        if ($suite->isolation !== null) {
            $counts[] = self::plural(\count($suite->isolation->leaks), 'leak');
        }

        return implode(', ', $counts);
    }

    private static function summary(ProofResult $result, string $subject): string
    {
        $unproven = self::count($result, Effect::HoldsAnyway) + self::count($result, Effect::NoExpectation);
        $unknown = self::count($result, Effect::Unknown);
        $guards = self::count($result, Effect::Guard);
        $out = $unproven === 0 ? '' : \sprintf(
            "%s would also pass if %s did nothing. Do one of these for each:\n"
            . "- add an expectation that fails without %s;\n"
            . "- when it is there to show that something is not reported, say so in it: // psalm-tester: guard;\n"
            . "- delete it, when it only tests Psalm.\n\n",
            self::plural($unproven, 'fixture'),
            $subject,
            $subject,
        );

        $leaks = array_sum(array_map(static fn(SuiteProof $suite): int => \count($suite->isolation->leaks ?? []), $result->suites));

        if ($leaks > 0) {
            $out .= \sprintf("%s on others: rename what they share, or move one of them to another suite.\n\n", self::plural($leaks, 'fixture') . ($leaks === 1 ? ' depends' : ' depend'));
        }

        if ($result->since !== null) {
            $older = array_sum(array_map(static fn(SuiteProof $suite): int => \count([...$suite->with(Effect::HoldsAnyway, false), ...$suite->with(Effect::NoExpectation, false)]), $result->suites));
            $out .= \sprintf("Only fixtures that are new, changed or moved since %s count%s.\n\n", $result->since, $older === 0 ? '' : \sprintf(': %s would also pass', self::plural($older, 'older one')));
        }

        return $out . \sprintf(
            "%s: %d of %s %s %s%s%s%s. Exit code %d.\n",
            match ($result->verdict()) {
                Verdict::Fail => 'NOT PROVEN',
                Verdict::Unchecked => 'NOT KNOWN',
                default => 'OK',
            },
            self::count($result, Effect::Noticed),
            self::plural($all = self::count($result), 'fixture'),
            $all === 1 ? 'notices' : 'notice',
            $subject,
            $guards === 0 ? '' : \sprintf(', %s', self::plural($guards, 'guard')),
            $unknown === 0 ? '' : \sprintf(', %d not known', $unknown),
            $leaks === 0 ? '' : ', ' . self::plural($leaks, 'leak'),
            $result->verdict()->exitCode(),
        );
    }

    /**
     * The fixtures that count.
     *
     * @param ?Effect $effect null for all
     */
    private static function count(ProofResult $result, ?Effect $effect = null): int
    {
        return array_sum(array_map(
            static fn(SuiteProof $suite): int => array_sum(array_map(static fn(Effect $case): int => \count($suite->with($case, true)), $effect === null ? Effect::cases() : [$effect])),
            $result->suites,
        ));
    }

    private static function indent(string $text): string
    {
        return '  ' . str_replace("\n", "\n  ", rtrim($text)) . "\n";
    }

    private static function plural(int $count, string $what): string
    {
        return $count . ' ' . $what . ($count === 1 ? '' : 's');
    }
}
