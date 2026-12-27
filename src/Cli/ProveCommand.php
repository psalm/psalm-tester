<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Psalm\Tester\Proof\Isolation;
use Psalm\Tester\Report\ProofJsonReporter;
use Psalm\Tester\Report\ProofReporter;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[AsCommand('prove', 'Find the fixtures that would also pass without the plugin')]
final class ProveCommand extends Command
{
    private const FORMATS = ['text', 'json'];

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
            ->addArgument('path', InputArgument::IS_ARRAY, 'Suite directories, fixtures or directories inside fixtures/ (default: every suite in tests/psalm/)')
            ->addOption('filter', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only the fixtures whose path inside fixtures/ or title matches this regular expression, as for run')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Of the fixtures, only those new, changed or moved since the branch left this commit or branch can fail the command')
            ->addOption('isolation', null, InputOption::VALUE_REQUIRED, 'Also find the fixtures whose verdict depends on others: groups, or alone for a run of Psalm per fixture', null, array_column(Isolation::cases(), 'value'))
            ->addOption('jobs', null, InputOption::VALUE_REQUIRED, 'How many Psalm processes and worker threads run at once (default: what the cores and the free memory allow)')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Memory of each Psalm process and worker thread, such as 512M or 8G, or -1 for no limit (default: the variable PSALM_MEMORY_LIMIT, else ' . RunRequest::MEMORY_LIMIT . ')')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text', self::FORMATS)
            ->addOption('psalm', null, InputOption::VALUE_REQUIRED, 'The Psalm to run (default: vendor/bin/psalm)')
            ->addOption('plugin', null, InputOption::VALUE_REQUIRED, 'The class of the plugin under test (default: extra.psalm.pluginClass of composer.json)')
            ->setHelp(<<<'TXT'
                Runs each suite twice: as <info>run</info> does, and without the plugin, or without the stubs of a package that has no
                plugin. A fixture that passes both times would also pass if the plugin did nothing.

                <info>// psalm-tester: guard</info> before the first statement of a fixture says that this is its purpose, such as a test
                that nothing is reported.

                <info>--since=origin/main</info> is for pull requests: older fixtures do not fail the command.
                <info>--isolation=groups</info> runs each suite in groups too, and finds fixtures that only pass or fail beside others. It can
                take ten times as long as <info>run</info> and more.
                <info>-v</info> also lists the guards, and does not cut lists.

                Exit codes: 0 every fixture notices the plugin or is a guard, 2 one does not, fails or depends on others, 255 it is not known, 1 a usage error.
                TXT);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var array{jobs: ?string, memory-limit: ?string, format: string, psalm: ?string, plugin: ?string, filter: list<string>, since: ?string, isolation: ?string, ...} $options */
        $options = $input->getOptions();
        /** @var list<string> $paths */
        $paths = $input->getArgument('path');
        $reporter = match ($options['format']) {
            'text' => new ProofReporter($output->isVerbose(), $this->program),
            'json' => new ProofJsonReporter(),
            default => throw new InvalidOptionException(\sprintf('--format takes %s, not %s.', implode(', ', self::FORMATS), $options['format'])),
        };

        if ($options['since'] === '') {
            throw new InvalidOptionException('--since takes a commit or a branch, such as origin/main.');
        }

        $isolation = $options['isolation'] === null ? null : Isolation::tryFrom($options['isolation'])
            ?? throw new InvalidOptionException(\sprintf('--isolation takes %s, not %s.', implode(', ', array_column(Isolation::cases(), 'value')), $options['isolation']));
        $tester = new Tester($this->directory);
        $result = $tester->prove(new RunRequest(
            $tester->select($paths, false, $options['filter']),
            RunCommand::positive('jobs', $options['jobs']),
            psalm: $options['psalm'] === null ? null : Path::makeAbsolute($options['psalm'], $this->directory),
            plugin: $options['plugin'],
            memoryLimit: $options['memory-limit'],
        ), $options['since'], $isolation);
        $output->write($reporter->render($result), false, OutputInterface::OUTPUT_RAW);

        return $result->verdict()->exitCode();
    }
}
