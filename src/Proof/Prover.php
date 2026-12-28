<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Plan\Capabilities;
use Psalm\Tester\Project;
use Psalm\Tester\RunRequest;
use Psalm\Tester\RunResult;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Tester;
use Psalm\Tester\Verdict\PluginUnderTest;
use Psalm\Tester\Verdict\SuiteResult;

/**
 * Runs the suites with and without the plugin (or stubs) under test.
 *
 * @internal
 */
final readonly class Prover
{
    /**
     * @param string $root the project directory, real path
     */
    public function __construct(
        private Tester $tester,
        private string $root,
    ) {}

    /**
     * @see Tester::prove()
     */
    public function prove(RunRequest $request, ?string $since): ProofResult
    {
        $new = $since === null ? null : Changes::since($this->root, $since);
        $selections = $new === null ? $request->selections : array_values(array_filter(
            $request->selections,
            static fn(Selection $selection): bool => array_intersect_key(array_flip($selection->fixtures), $new) !== [],
        ));

        $project = new Project($this->root);
        $psalm = Capabilities::of($request->psalm ?? $project->vendorDirectory() . '/bin/psalm');
        $autoloadFiles = $psalm->autoloadFiles($project);
        $plugin = PluginUnderTest::of($project, $request->plugin, $autoloadFiles);

        if ($selections === []) {
            return new ProofResult($this->root, $psalm->version, $plugin !== null, $since, []);
        }

        $vendors = PluginUnderTest::vendors($project, $autoloadFiles);
        $results = $this->run($request, $selections)->suites;
        $configs = [];
        $controlled = [];

        foreach ($results as $result) {
            // a run without evidence says itself what is wrong. The others tell which plugins Psalm loads by itself
            $config = $result->receipt === null ? null : ControlConfig::of($result->plan->suite->config, $this->root, $vendors, $plugin, $result->receipt->pluginFiles);

            if ($config !== null) {
                $configs[$result->plan->suite->directory] = $config;
                $controlled[] = $result->plan->selection;
            }
        }

        $controls = [];

        foreach ($controlled === [] ? [] : $this->run($request, $controlled, array_map(static fn(ControlConfig $config): string => $config->contents, $configs))->suites as $control) {
            $controls[$control->plan->suite->directory] = $control;
        }

        return new ProofResult($this->root, $psalm->version, $plugin !== null, $since, array_map(static function (SuiteResult $result) use ($configs, $controls, $plugin, $new): SuiteProof {
            $directory = $result->plan->suite->directory;
            $control = $controls[$directory] ?? null;

            return new SuiteProof($result, $control, $configs[$directory]->removed ?? [], self::problem($result, $control, $plugin), $new);
        }, $results));
    }

    /**
     * Without a cache and with one thread: every run has the same conditions, and nothing but the config makes a difference.
     *
     * @param non-empty-list<Selection> $selections
     * @param array<string, string> $configs
     */
    private function run(RunRequest $request, array $selections, array $configs = []): RunResult
    {
        return $this->tester->run(new RunRequest($selections, $request->slots, 1, false, $request->psalm, $request->plugin, memoryLimit: $request->memoryLimit, configs: $configs));
    }

    /**
     * Why the two runs cannot be compared.
     */
    private static function problem(SuiteResult $result, ?SuiteResult $control, ?PluginUnderTest $plugin): ?string
    {
        if ($result->receipt === null) {
            return null;
        }

        if ($control === null) {
            return 'There is nothing to leave out: psalm.xml names no plugin and no stubs of this project, apart from those of its tests. Name the plugin there, or pass --plugin=CLASS.';
        }

        if ($control->plan->snapshot->contents !== $result->plan->snapshot->contents || \in_array('changed', array_column($control->problems, 'kind'), true)) {
            return 'A file of the suite changed between the two runs: run it again.';
        }

        if ($control->receipt === null || \in_array('no_evidence', array_column($control->problems, 'kind'), true)) {
            $failure = $control->problems[0]->message ?? '';

            // PHP ends with 255 after a crash. Out of memory, a signal or a config that Psalm refuses is not about the plugin
            return (str_starts_with($failure, 'Psalm ended with exit code 255 ') && !str_contains($failure, 'Allowed memory size of')
                ? \sprintf("The suite needs %s to run at all: Psalm crashes without it, so nothing is known about any fixture.\n", $plugin === null ? 'the stubs' : 'the plugin')
                : "The run without what is under test gave no result.\n") . $failure;
        }

        return $plugin !== null && isset(array_change_key_case($control->receipt->pluginFiles)[strtolower($plugin->class)])
            ? $plugin->class . ' was loaded in the run without it too, by another plugin for example, so the two runs do not differ.'
            : null;
    }
}
