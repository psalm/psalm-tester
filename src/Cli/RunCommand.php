<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Psalm\Tester\Machine;
use Psalm\Tester\Report\GithubReporter;
use Psalm\Tester\Report\JsonReporter;
use Psalm\Tester\Report\JunitReporter;
use Psalm\Tester\Report\TextReporter;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[AsCommand('run', 'Check what Psalm reports in suites of fixtures')]
final class RunCommand extends Command
{
    private const FORMATS = ['text', 'json', 'github'];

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
            ->addOption('filter', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only the fixtures whose path inside fixtures/ or title matches this regular expression, in any case. Several: one of them has to match')
            ->addOption('whole-suite', null, InputOption::VALUE_NONE, 'Analyse the whole suite of each path or filter and only show the given fixtures')
            ->addOption('jobs', null, InputOption::VALUE_REQUIRED, 'How many Psalm processes and worker threads run at once (default: what the cores and the free memory allow)')
            ->addOption('threads', null, InputOption::VALUE_REQUIRED, 'Worker threads per suite, at most as many as jobs (default: the free jobs, for large suites)')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Memory of each Psalm process and worker thread, such as 512M or 8G, or -1 for no limit', RunRequest::MEMORY_LIMIT)
            ->addOption('no-cache', null, InputOption::VALUE_NONE, 'Run cold: do not keep Psalm\'s scan cache between runs')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text, json or github (default: github under GitHub Actions, else text)', null, self::FORMATS)
            ->addOption('log-junit', null, InputOption::VALUE_REQUIRED, 'Also write a JUnit XML report to this file')
            ->addOption('psalm', null, InputOption::VALUE_REQUIRED, 'The Psalm to run (default: vendor/bin/psalm)')
            ->addOption('plugin', null, InputOption::VALUE_REQUIRED, 'The class of the plugin under test (default: extra.psalm.pluginClass of composer.json)')
            ->setHelp(<<<'TXT'
                A path inside fixtures/ or a <info>--filter</info> makes a scoped run: Psalm leaves the other fixtures out, and does not
                look for what needs the whole suite, such as unused classes.

                Psalm's scan cache is kept between runs while nothing but fixtures changes. The first run after another
                change is cold, the second one fills the cache, and later ones use it. <info>--no-cache</info> always runs cold.

                <info>--format=github</info> prints the text and an annotation per mistake. <info>--log-junit</info> writes a test case per fixture.
                <info>-v</info> also shows what passed, the skipped fixtures and the infos.

                Exit codes: 0 every fixture passes, 2 a mismatch, 255 something was not checked, 1 a usage error.
                TXT);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var array{jobs: ?string, threads: ?string, memory-limit: string, format: ?string, log-junit: ?string, psalm: ?string, plugin: ?string, filter: list<string>, whole-suite: bool, no-cache: bool, ...} $options */
        $options = $input->getOptions();
        /** @var list<string> $paths */
        $paths = $input->getArgument('path');
        $format = $options['format'] ?? (Machine::variable('GITHUB_ACTIONS') === 'true' ? 'github' : 'text');
        $text = new TextReporter($output->isVerbose(), $this->program);
        $reporter = match ($format) {
            'text' => $text,
            'github' => new GithubReporter($text),
            'json' => new JsonReporter(),
            default => throw new InvalidOptionException(\sprintf('--format takes %s, not %s.', implode(', ', self::FORMATS), $format)),
        };
        $tester = new Tester($this->directory);
        $junit = $options['log-junit'] === null ? null : Path::makeAbsolute($options['log-junit'], $this->directory);
        $selections = $tester->select($paths, $options['whole-suite'], $options['filter']);
        $result = $tester->run(new RunRequest(
            $selections,
            self::positive('jobs', $options['jobs']),
            self::positive('threads', $options['threads']),
            !$options['no-cache'],
            $options['psalm'] === null ? null : Path::makeAbsolute($options['psalm'], $this->directory),
            $options['plugin'],
            $junit === null ? [] : [$junit],
            self::memoryLimit($options['memory-limit']),
        ), self::progress(\count($selections), $output));

        // first: when it fails, the exit code is another one than the summary tells
        if ($junit !== null) {
            (new Filesystem())->dumpFile($junit, (new JunitReporter())->render($result));
        }

        $output->write($reporter->render($result), false, OutputInterface::OUTPUT_RAW);

        return $result->verdict()->exitCode();
    }

    /**
     * @return \Closure(): void to call for each suite that has ended; shows how many on a terminal
     */
    private static function progress(int $total, OutputInterface $output): \Closure
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : null;
        $done = 0;

        return static function () use ($total, $error, &$done): void {
            if ($error?->isDecorated() === true) {
                // cleared by the last one
                $error->write(++$done === $total ? "\r\033[K" : \sprintf("\r%d of %d suites", $done, $total), false, OutputInterface::OUTPUT_RAW);
            }
        };
    }

    /**
     * @return non-empty-string
     * @internal for the commands that run suites
     */
    public static function memoryLimit(string $value): string
    {
        if ($value === '' || preg_match('/^(?:-1|[1-9]\d{0,8}[MG])$/i', $value) !== 1) {
            throw new InvalidOptionException(\sprintf('--memory-limit takes a size such as 512M or 8G, or -1, not %s.', $value));
        }

        return $value;
    }

    /**
     * @return ?positive-int
     * @internal for the commands that run suites
     */
    public static function positive(string $option, ?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $number = preg_match('/^[1-9]\d{0,8}$/', $value) === 1 ? (int) $value : 0;

        if ($number < 1) {
            throw new InvalidOptionException(\sprintf('--%s takes a whole number from 1 up, not %s.', $option, $value));
        }

        return $number;
    }
}
