<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Composer\Semver\VersionParser;
use Psalm\Tester\Project;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[AsCommand('init-ci', 'Write a GitHub Actions workflow')]
final class InitCiCommand extends Command
{
    private const WORKFLOW = '.github/workflows/psalm-tester.yml';
    private const TEMPLATE = __DIR__ . '/../../resources/github-actions-psalm-tester.yml';

    /** What this package runs on */
    private const LOWEST_PHP = '8.2';

    public function __construct(private readonly string $directory)
    {
        parent::__construct();
    }

    /**
     * Whether a workflow of the project runs psalm-tester.
     */
    public static function hasWorkflow(string $directory): bool
    {
        $workflows = \glob($directory . '/.github/workflows/*.y*ml');

        foreach ($workflows === false ? [] : $workflows as $workflow) {
            if (\str_contains((string) \file_get_contents($workflow), 'psalm-tester')) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite the workflow when it exists')
            ->setHelp(\sprintf(<<<'TXT'
                Writes %s: a job for pull requests that installs the dependencies with the lowest
                PHP version composer.json allows, keeps Psalm's scan cache and runs the suites. Edit it as you like.

                Exit codes: 0, or 1 when the file exists.
                TXT, self::WORKFLOW));
    }

    /**
     * @throws Refusal
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $this->directory . '/' . self::WORKFLOW;

        if (\file_exists($path) && $input->getOption('force') !== true) {
            throw new Refusal(self::WORKFLOW . ' exists: init-ci writes nothing. Overwrite it with --force.');
        }

        $project = new Project($this->directory);
        $template = \file_get_contents(self::TEMPLATE);

        if ($template === false) {
            throw new \RuntimeException(\sprintf('Failed to read %s.', self::TEMPLATE));
        }

        (new Filesystem())->dumpFile($path, \strtr($template, ['__PHP_VERSION__' => self::lowestPhp($project->phpConstraint()), '__SOURCES__' => self::patterns($project)]));
        $output->writeln(['Wrote ' . self::WORKFLOW, 'It runs on pull requests. Its comments tell how to add pushes to the main branch and a matrix of dependencies.']);

        return 0;
    }

    /**
     * The lowest version the constraint allows, or the running one when it has none.
     */
    private static function lowestPhp(?string $constraint): string
    {
        $version = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;

        try {
            $bound = $constraint === null ? null : (new VersionParser())->parseConstraints($constraint)->getLowerBound();
        } catch (\UnexpectedValueException) {
            // Composer refuses it too
            $bound = null;
        }

        if ($bound !== null && !$bound->isZero()) {
            $version = \implode('.', \array_slice(\explode('.', $bound->getVersion()), 0, 2));
        }

        return \version_compare($version, self::LOWEST_PHP, '<') ? self::LOWEST_PHP : $version;
    }

    /**
     * The sources of the package as arguments of hashFiles().
     */
    private static function patterns(Project $project): string
    {
        $patterns = ['composer.json'];

        foreach ($project->sources() as $path) {
            $patterns = $path === ''
                ? [...$patterns, '**/*.php', '!vendor/**']
                : [...$patterns, $path . (\is_dir($project->root . '/' . $path) ? '/**' : '')];
        }

        return \implode(', ', \array_map(static fn(string $pattern): string => "'" . \str_replace("'", "''", $pattern) . "'", $patterns));
    }
}
