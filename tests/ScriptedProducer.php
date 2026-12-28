<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests;

use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Evidence;
use Psalm\Tester\Produce\Issue;
use Psalm\Tester\Produce\Producer;
use Psalm\Tester\Produce\Receipt;

/**
 * A Psalm that does what a test says. Every fixture has an expectation that it has looked at.
 */
final readonly class ScriptedProducer implements Producer
{
    /**
     * @param string $root of a pluginProject()
     * @param \Closure(string, bool, list<string>, int): (bool|string) $passes whether a fixture passes, by its name, whether the plugin
     *     is there, the names of all fixtures of the run and the number of threads. `loads` loads the plugin all the same,
     *     `omitted` leaves the file out, `unreached` does not get to its expectation, `contradicts` ends with another exit code than the receipt has, and any other text
     *     is what Psalm prints when it does not finish
     */
    public function __construct(
        private string $root,
        private \Closure $passes,
        private string $plugin = 'Acme\Plugin',
    ) {}

    #[\Override]
    public function produce(RunPlan $plan): Evidence
    {
        $issues = [];
        $unreached = [];
        $hasPlugin = $plan->config === null;
        $analyzed = [...$plan->fixtures, ...$plan->suite->support];
        $status = 0;

        foreach ($plan->fixtures as $file) {
            $passes = ($this->passes)(basename($file), $plan->config === null, array_map('basename', $plan->fixtures), $plan->threads);

            if ($passes === 'loads') {
                $hasPlugin = true;
            } elseif ($passes === 'omitted') {
                $analyzed = array_values(array_diff($analyzed, [$file]));
            } elseif ($passes === 'unreached') {
                $unreached[] = new Issue(true, Issue::UNCHECKED, 'Psalm did not analyze this assertType() call', $file, 2, 1, 9, 10);
            } elseif ($passes === 'contradicts') {
                $status = 1;
            } elseif (\is_string($passes)) {
                return Evidence::missing($passes);
            } elseif (!$passes) {
                $issues[] = new Issue(true, 'A', 'a', $file, 2, 1, 6, 7);
            }
        }

        $calls = array_fill_keys($plan->fixtures, [9 => [['line' => 2, 'expected' => 'int', 'actual' => 'int', 'mismatch' => null, 'suggested_type' => null]]]);
        $exitCode = Receipt::exitCodeOf([...$issues, ...$unreached], null);
        $plugins = $hasPlugin ? [$this->plugin => $this->root . ($this->plugin === 'Acme\Plugin' ? '/src/Plugin.php' : '/vendor/v/Plugin.php')] : [];

        return Evidence::of(new Receipt('7', $exitCode, $plugins, $analyzed, $calls, $issues, null), [...$issues, ...$unreached], $exitCode + $status);
    }

    #[\Override]
    public function name(): string
    {
        return 'scripted';
    }
}
