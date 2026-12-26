<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Psalm\Tester\Files;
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

    /** What Psalm runs on */
    private const PHP = ['8.2', '8.3', '8.4', '8.5', '8.6'];

    public function __construct(private readonly string $directory)
    {
        parent::__construct();
    }

    /**
     * Whether a workflow of the project runs psalm-tester.
     */
    public static function hasWorkflow(string $directory): bool
    {
        foreach (Files::in($directory . '/.github/workflows') as $workflow) {
            if (preg_match('/\.ya?ml$/', $workflow) === 1 && str_contains((string) file_get_contents($workflow), 'psalm-tester')) {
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

        if (file_exists($path) && $input->getOption('force') !== true) {
            throw new Refusal(self::WORKFLOW . ' exists: init-ci writes nothing. Overwrite it with --force.');
        }

        $project = new Project($this->directory);
        $template = file_get_contents(self::TEMPLATE);

        if ($template === false) {
            throw new \RuntimeException(\sprintf('Failed to read %s.', self::TEMPLATE));
        }

        (new Filesystem())->dumpFile($path, strtr($template, ["__ENV__\n" => $this->environment($project), '__PHP_VERSION__' => self::lowestPhp($project->phpConstraint()), '__SOURCES__' => self::patterns($project)]));
        $output->writeln(['Wrote ' . self::WORKFLOW, 'It runs on pull requests. Its comments tell how to add pushes to the main branch and a matrix of dependencies.']);

        return 0;
    }

    /**
     * The version of a package that Psalm itself requires, such as psalm/plugin-phpunit: a CI job has no branch to take
     * it from, and Composer refuses to install a Psalm that this package does not fit.
     */
    private function environment(Project $project): string
    {
        /** @var mixed $psalm */
        $psalm = json_decode((string) @file_get_contents($project->vendorDirectory() . '/vimeo/psalm/composer.json'), true);

        if (!\is_array($psalm) || !\is_array($psalm['require'] ?? null) || !isset($psalm['require'][(string) $project->name()])) {
            return '';
        }

        $branch = $this->git('refs/remotes/origin/HEAD') ?? $this->git('HEAD') ?? 'main';

        return "    env:\n      # Psalm requires this package: Composer has to know its version, and cannot tell it in CI\n"
            . '      COMPOSER_ROOT_VERSION: dev-' . (string) preg_replace('~^origin/~', '', $branch) . "\n";
    }

    /**
     * The branch that a symbolic ref names.
     */
    private function git(string $ref): ?string
    {
        /** @psalm-suppress ForbiddenCode a fixed command in the directory of the developer */
        $branch = trim((string) shell_exec('git -C ' . escapeshellarg($this->directory) . ' symbolic-ref --short ' . $ref . ' 2>/dev/null'));

        return $branch === '' ? null : $branch;
    }

    /**
     * The lowest version that Psalm runs on and the constraint allows, or the running one.
     */
    private static function lowestPhp(?string $constraint): string
    {
        $parser = new VersionParser();

        try {
            $allowed = $constraint === null ? null : $parser->parseConstraints($constraint);
        } catch (\UnexpectedValueException) {
            // Composer refuses it too
            $allowed = null;
        }

        foreach (self::PHP as $version) {
            if ($allowed !== null && Intervals::haveIntersections($allowed, $parser->parseConstraints('~' . $version . '.0'))) {
                return $version;
            }
        }

        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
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
                : [...$patterns, $path . (is_dir($project->root . '/' . $path) ? '/**' : '')];
        }

        return implode(', ', array_map(static fn(string $pattern): string => "'" . str_replace("'", "''", $pattern) . "'", $patterns));
    }
}
