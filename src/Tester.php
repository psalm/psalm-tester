<?php

declare(strict_types=1);

namespace Psalm\Tester;

use Amp\DeferredCancellation;
use Psalm\Tester\Plan\Capabilities;
use Psalm\Tester\Plan\Planner;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Plan\ScanCache;
use Psalm\Tester\Process\Interrupts;
use Psalm\Tester\Produce\Evidence;
use Psalm\Tester\Produce\NativeProducer;
use Psalm\Tester\Produce\Producer;
use Psalm\Tester\Produce\Scheduler;
use Psalm\Tester\Requirement\ComposerRuntimeProbe;
use Psalm\Tester\Requirement\RequirementProbe;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Stubs;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteLocator;
use Psalm\Tester\Suite\UnreadComments;
use Psalm\Tester\Suite\UnreadFiles;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\PluginUnderTest;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verifier;
use Psalm\Tester\Version\Versions;

/**
 * The whole run as a library: the CLI is a thin layer over it, and an adapter for a test framework can be one too.
 *
 * @api
 * @psalm-import-type Problem from FixtureHead
 * @psalm-import-type Package from Installation
 */
final readonly class Tester
{
    private string $root;

    /**
     * @param string $root the project directory, where Psalm runs
     * @param ?RequirementProbe $probe null to ask the project's Composer installation
     * @param ?Producer $producer null for `psalm --test`
     */
    public function __construct(
        string $root,
        private ?RequirementProbe $probe = null,
        private ?Producer $producer = null,
    ) {
        $real = realpath($root);
        $this->root = $real === false ? $root : $real;
    }

    /**
     * @param list<string> $paths suite directories, their psalm.xml, fixtures or directories inside fixtures/; none for every tests/psalm/<suite>/psalm.xml
     * @param bool $wholeSuite analyse the whole suite of each path and only narrow what is displayed
     * @param list<string> $filters regular expressions without delimiters, in any case: of what the paths select, only the fixtures whose path inside fixtures/ or title one of them finds
     * @return non-empty-list<Selection>
     * @throws \InvalidArgumentException when a path or all filters select nothing
     * @throws \RuntimeException when a file of a suite cannot be read
     */
    public function select(array $paths = [], bool $wholeSuite = false, array $filters = []): array
    {
        return (new SuiteLocator($this->root))->locate($paths, $wholeSuite, $filters);
    }

    /**
     * @param ?callable(SuiteResult): void $onSuite called for each suite when its run ends, in that order
     * @throws \InvalidArgumentException when the installed Psalm cannot run suites
     * @throws \RuntimeException when a file of a suite cannot be read
     * @throws Interrupted on SIGINT, SIGTERM, SIGHUP and SIGQUIT, with ext-pcntl
     */
    public function run(RunRequest $request, ?callable $onSuite = null): RunResult
    {
        $cancellation = new DeferredCancellation();

        return Interrupts::during($cancellation, fn(): RunResult => $this->runAll($request, $onSuite, $cancellation));
    }

    /**
     * @param ?callable(SuiteResult): void $onSuite
     */
    private function runAll(RunRequest $request, ?callable $onSuite, DeferredCancellation $cancellation): RunResult
    {
        $project = new Project($this->root);
        $psalm = Capabilities::of($request->psalm ?? $project->vendorDirectory() . '/bin/psalm');
        $slots = $request->slots ?? Machine::slots();
        $producer = $this->producer ?? new NativeProducer($psalm, $this->root, $cancellation->getCancellation(), $request->memoryLimit);
        $autoloadFiles = $psalm->autoloadFiles($project);
        $plugin = PluginUnderTest::of($project, $request->plugin, $autoloadFiles);
        $plans = (new Planner($slots, $psalm->canFork, $request->threads))->plan(
            $request->selections,
            array_map(static fn(Selection $selection): Snapshot => Snapshot::take($selection->suite), $request->selections),
            $this->probe ?? new ComposerRuntimeProbe($autoloadFiles, $this->root, $cancellation->getCancellation()),
        );
        $cache = null;

        $base = ScanCache::defaultBase();

        if ($request->useCache && $this->producer === null && $base !== null && !$psalm->isPsalm6) {
            $cache = new ScanCache($project, $psalm, $autoloadFiles, $base, $request->written);
            $plans = array_map(static fn(RunPlan $plan): RunPlan => $plan->withCacheDirectory($plan->obstacle === null ? $cache->directory($plan) : null), $plans);
        }

        $task = function (RunPlan $plan) use ($producer, $plugin, $psalm, $onSuite): SuiteResult {
            $evidence = $plan->obstacle === null ? $producer->produce($plan) : Evidence::missing($plan->obstacle);
            $result = Verifier::verify(
                $plan,
                $evidence,
                $producer->name(),
                $plan->snapshot->drift($plan->selection, Verifier::hasControl($plan, $evidence) ? null : $plan->control),
                $plugin,
                self::problemsOutside($plan, $evidence) + Stubs::problems($plan->suite->config->stubFiles($this->root), $psalm->isPsalm6),
            );
            $onSuite === null || $onSuite($result);

            return $result;
        };

        try {
            /** @var non-empty-list<SuiteResult> $suites one per plan */
            $suites = (new Scheduler($slots, $cancellation))->run($plans, $task);
        } finally {
            $notes = $cache?->close() ?? [];
        }

        if ($request->threads !== null && $request->threads > $slots) {
            $notes[] = \sprintf('Each suite gets at most %d of the %d threads: that is how many jobs may run at once.', $slots, $request->threads);
        }

        return new RunResult($this->root, $psalm->version, $suites, $notes, Versions::of($project, self::installed($autoloadFiles, $psalm->binary), $psalm->version, $plans), $this->unread($suites));
    }

    /**
     * The packages that Psalm sees, as Composer's InstalledVersions answers for them: the autoloader that is loaded last
     * comes first. Psalm is the one that analyses.
     *
     * @param list<string> $autoloadFiles
     * @return array<string, Package>
     */
    private static function installed(array $autoloadFiles, string $binary): array
    {
        $packages = [];

        foreach (array_reverse($autoloadFiles) as $file) {
            $packages += Installation::at(\dirname($file))->packages ?? [];
        }

        unset($packages['vimeo/psalm']);
        $psalm = Installation::ofBinary($binary)->packages['vimeo/psalm'] ?? null;

        return $psalm === null ? $packages : ['vimeo/psalm' => $psalm] + $packages;
    }

    /**
     * What looks like an expectation in the files that the run shows, and in those beside them that nothing read.
     *
     * @param non-empty-list<SuiteResult> $suites
     * @return list<Finding> sorted by place
     */
    private function unread(array $suites): array
    {
        $unread = [];
        $read = [];
        $directories = [];
        $isWhole = true;

        foreach ($suites as $suite) {
            foreach ($suite->files as $file) {
                foreach ($suite->displays($file) ? UnreadComments::lines($suite->plan->snapshot->contents[$file->file] ?? '') : [] as $line) {
                    $unread[$file->file . ':' . $line] = new Finding('unread_comment', null, 'Psalm reads no expectation in this comment. To expect an error, write `// error: IssueType "text"` with nothing before it', $line, data: ['file' => $file->file]);
                }
            }

            $own = $suite->plan->suite;
            $directories[] = $own->directory;
            $read += array_fill_keys([$own->config->path, ...$own->fixtures, ...$own->support, ...array_map(static fn(string $path): string => (string) realpath($path), $suite->receipt->analyzed ?? [])], true);
            // else it is not known which other files the run was to read
            $isWhole = $isWhole && $suite->receipt !== null && !$suite->plan->isScoped() && $suite->plan->selection->displayed === null;
        }

        if ($isWhole) {
            $parent = $this->root . '/tests/psalm';
            $elsewhere = array_values(array_filter($directories, static fn(string $directory): bool => !str_starts_with($directory, $parent . '/')));
            $left = array_filter(Files::in($parent), static fn(string $directory): bool => Suite::isSuite($directory) && !\in_array(realpath($directory), $directories, true));

            // as a run without paths, which finds all suites there
            $isAll = $left === [] && $elsewhere !== $directories;

            foreach (UnreadFiles::find($isAll ? $elsewhere : $directories, $isAll ? $parent : null, $read) as $file => $why) {
                $unread[$file] = new Finding('unread_file', null, $why, data: ['file' => $file]);
            }
        }

        ksort($unread, SORT_NATURAL);

        return array_values($unread);
    }

    /**
     * The problems in the source of project files that Psalm analysed beside the suite's: their markers count too.
     *
     * @return array<string, list<Problem>>
     */
    private static function problemsOutside(RunPlan $plan, Evidence $evidence): array
    {
        $problems = [];

        foreach ($evidence->receipt->analyzed ?? [] as $file) {
            if (!isset($plan->snapshot->contents[$file])) {
                $problems[$file] = FixtureHead::parse((string) @file_get_contents($file))->problems;
            }
        }

        return array_filter($problems);
    }
}
