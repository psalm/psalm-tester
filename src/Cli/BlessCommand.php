<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Psalm\Tester\Bless\Blesser;
use Psalm\Tester\Bless\Edit;
use Psalm\Tester\Files;
use Psalm\Tester\Report\TextReporter;
use Psalm\Tester\RunRequest;
use Psalm\Tester\RunResult;
use Psalm\Tester\Tester;
use Psalm\Tester\Verdict\Verdict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[AsCommand('bless', 'Fill `assertType(\'?\', $x)` and `// error: ?` with what Psalm finds')]
final class BlessCommand extends Command
{
    /** What CI services set themselves; agent harnesses only set CI */
    public const CI_SERVICES = [
        'GITHUB_ACTIONS', 'GITLAB_CI', 'BUILDKITE', 'CIRCLECI', 'TF_BUILD', 'JENKINS_URL', 'TEAMCITY_VERSION', 'TRAVIS',
        'BITBUCKET_BUILD_NUMBER', 'APPVEYOR', 'CODEBUILD_BUILD_ID', 'DRONE', 'SEMAPHORE',
    ];

    public function __construct(
        private readonly string $directory,
        private readonly string $program,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('fixture', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The fixtures with placeholders')
            ->addOption('local', null, InputOption::VALUE_NONE, 'Run where the variable CI is set, as agent harnesses do: this run is local and reviewed')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Memory of each Psalm process and worker thread, such as 512M or 8G, or -1 for no limit', RunRequest::MEMORY_LIMIT)
            ->addOption('no-cache', null, InputOption::VALUE_NONE, 'Run cold: do not keep Psalm\'s scan cache between runs')
            ->addOption('psalm', null, InputOption::VALUE_REQUIRED, 'The Psalm to run (default: vendor/bin/psalm)')
            ->addOption('plugin', null, InputOption::VALUE_REQUIRED, 'The class of the plugin under test (default: extra.psalm.pluginClass of composer.json)')
            ->setHelp(<<<'TXT'
                Runs the suites of the given fixtures and fills their placeholders: <info>assertType('?', $x)</info> with the type
                of $x, <info>// error: ?</info> with the errors of its line that no other marker takes. Prints the changes, writes
                them and runs the suites again. Read the changes: Psalm found them, that does not make them right.

                It writes nothing when a placeholder cannot be filled, when something in the suite was not checked,
                when a file changed since Psalm read it, and never under a CI service.

                Exit codes: those of the second run, or 1 when nothing was written.
                TXT);
    }

    /**
     * @throws Refusal
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var array{local: bool, memory-limit: string, no-cache: bool, psalm: ?string, plugin: ?string, ...} $options */
        $options = $input->getOptions();
        /** @var non-empty-list<string> $paths */
        $paths = $input->getArgument('fixture');

        foreach (self::CI_SERVICES as $variable) {
            // set is enough, also to nothing
            if (getenv($variable) !== false) {
                throw new Refusal(\sprintf('%s is set, and expectations come from a local, reviewed run.', $variable));
            }
        }

        if (!$options['local'] && getenv('CI') !== false) {
            throw new Refusal('CI is set, and expectations come from a local, reviewed run. If this is one, pass --local.');
        }

        $memoryLimit = RunCommand::memoryLimit($options['memory-limit']);
        $named = $this->fixtures($paths);
        $tester = new Tester($this->directory);
        $run = fn(): RunResult => $tester->run(new RunRequest(
            // the whole suite: a type can depend on the other fixtures
            $tester->select($paths, true),
            useCache: !$options['no-cache'],
            psalm: $options['psalm'] === null ? null : Path::makeAbsolute($options['psalm'], $this->directory),
            plugin: $options['plugin'],
            memoryLimit: $memoryLimit,
        ));
        $report = fn(RunResult $result): string => (new TextReporter($output->isVerbose(), $this->program))->render($result);
        $result = $run();

        try {
            $changes = self::changes($result, $named);
        } catch (Refusal $e) {
            $output->write($report($result) . "\n", false, OutputInterface::OUTPUT_RAW);

            throw $e;
        }

        if ($changes === []) {
            $output->write($report($result) . "No placeholder to fill.\n", false, OutputInterface::OUTPUT_RAW);

            return $result->verdict()->exitCode();
        }

        foreach ($changes as $file => [$before, $after]) {
            $output->write(self::diff(Files::relative($file, $result->root), $before, $after), false, OutputInterface::OUTPUT_RAW);
            (new Filesystem())->dumpFile($file, $after);
        }

        $result = $run();
        $output->write("\n" . $report($result), false, OutputInterface::OUTPUT_RAW);

        return $result->verdict()->exitCode();
    }

    /**
     * @param list<string> $paths
     * @return array<string, true> by real path
     * @throws \InvalidArgumentException
     */
    private function fixtures(array $paths): array
    {
        $fixtures = [];

        foreach ($paths as $path) {
            $real = realpath(Path::makeAbsolute($path, $this->directory));

            if ($real === false || !is_file($real) || basename($real) === 'psalm.xml') {
                throw new \InvalidArgumentException(\sprintf('%s is not a fixture: bless takes files.', $path));
            }

            $fixtures[$real] = true;
        }

        return $fixtures;
    }

    /**
     * @param array<string, true> $named
     * @return array<string, array{string, string}> the contents of each fixture to change, before and after
     * @throws Refusal
     */
    private static function changes(RunResult $result, array $named): array
    {
        $changes = [];
        $problems = [];

        foreach ($result->suites as $suite) {
            if ($suite->verdict === Verdict::Unchecked) {
                $problems[] = \sprintf('something in %s was not checked', Files::relative($suite->plan->suite->directory, $result->root));
            }

            foreach ($suite->files as $file) {
                $path = Files::relative($file->file, $result->root);

                if (!isset($named[$file->file]) || $file->head->placeholders === []) {
                    continue;
                }

                if (isset($suite->plan->skipped[$file->file])) {
                    $problems[] = $path . ' is skipped: ' . $suite->plan->skipped[$file->file]['reason'];

                    continue;
                }

                $blessing = Blesser::bless($suite, $file);

                foreach ($blessing->problems as $line => $problem) {
                    $problems[] = $path . ($line === 0 ? '' : ':' . $line) . ': ' . $problem;
                }

                $before = $suite->plan->snapshot->contents[$file->file] ?? '';
                $changes[$file->file] = [$before, Edit::apply($blessing->edits, $before)];

                // the edits are about the bytes Psalm read
                if (@file_get_contents($file->file) !== $before) {
                    $problems[] = $path . ' changed since Psalm read it';
                }
            }
        }

        if ($problems !== []) {
            throw new Refusal("bless wrote nothing:\n  " . implode("\n  ", $problems));
        }

        return $changes;
    }

    private static function diff(string $path, string $before, string $after): string
    {
        $diff = \sprintf("--- %s\n+++ %s\n", $path, $path);
        $new = explode("\n", $after);

        // a placeholder is replaced within its line
        foreach (explode("\n", $before) as $i => $line) {
            if ($line !== ($new[$i] ?? null)) {
                $diff .= \sprintf("@@ -%d +%d @@\n-%s\n+%s\n", $i + 1, $i + 1, $line, $new[$i] ?? '');
            }
        }

        return TextReporter::printable($diff);
    }
}
