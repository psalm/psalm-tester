<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Psalm\Tester\Files;
use Psalm\Tester\Installation;
use Psalm\Tester\Project;
use Psalm\Tester\Version\RootVersion;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 * @psalm-import-type Package from Installation
 */
#[AsCommand('init-ci', 'Write a GitHub Actions workflow')]
final class InitCiCommand extends Command
{
    private const WORKFLOW = '.github/workflows/psalm-tester.yml';
    private const TEMPLATE = __DIR__ . '/../../resources/github-actions-psalm-tester.yml';
    private const ENV = <<<'YAML'

        env:
          # Psalm requires this package, and in a checkout Composer does not know which version it is. Without this variable
          # it installs an old Psalm, or none
          COMPOSER_ROOT_VERSION: %s

        YAML;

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
                Writes %s, which runs the suites for pull requests and every night: with the lowest
                and with the highest versions of PHP, Psalm and all other packages that composer.json allows. Every night it also
                tests the next Psalm. Edit it as you like.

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

        $template = file_get_contents(self::TEMPLATE);

        if ($template === false) {
            throw new \RuntimeException(\sprintf('Failed to read %s.', self::TEMPLATE));
        }

        $project = new Project((string) realpath($this->directory));
        $require = [$project->constraint('php') ?? '*'];
        $conflict = array_values(array_filter([$project->conflict('php')], 'is_string'));
        $psalm = Installation::at($project->vendorDirectory())->packages['vimeo/psalm'] ?? [];
        $rootVersion = self::rootVersion($project, $psalm);
        $branch = self::nextPsalm($psalm);
        (new Filesystem())->dumpFile($path, strtr($template, [
            // not all projects at the same minute
            '__CRON__' => crc32($project->name() ?? '') % 60 . ' 3 * * *',
            '__ENV__' => $rootVersion === null ? '' : \sprintf(self::ENV, $rootVersion),
            '__LOWEST_PHP__' => self::php($require, $conflict)[0],
            // the installed packages are known to work together there
            '__HIGHEST_PHP__' => array_reverse(self::php([...$require, ...self::installedPhp($project, 'require')], [...$conflict, ...self::installedPhp($project, 'conflict')]))[0],
            '__PSALM_BRANCH__' => $branch,
            '__SOURCES__' => self::patterns($project),
        ]));
        $output->writeln([
            'Wrote ' . self::WORKFLOW,
            'It tests the lowest and the highest versions for pull requests and every night, and ' . $branch . ' every night.',
            ...$rootVersion === null ? [] : [\sprintf('Psalm requires this package, so COMPOSER_ROOT_VERSION is %s there. Check that it is the version of your main branch.', $rootVersion)],
        ]);

        return 0;
    }

    /**
     * The versions that Psalm runs on and that the constraints allow, or the running one.
     *
     * @param list<string> $constraints that all have to hold
     * @param list<string> $conflicts of which none may hold
     * @return non-empty-list<string>
     */
    private static function php(array $constraints, array $conflicts): array
    {
        $parser = new VersionParser();
        $versions = [];

        try {
            foreach (self::PHP as $version) {
                $minor = $parser->parseConstraints('~' . $version . '.0');
                $allows = static fn(string $constraint): bool => Intervals::haveIntersections($parser->parseConstraints($constraint), $minor);
                $forbids = static fn(string $constraint): bool => Intervals::isSubsetOf($minor, $parser->parseConstraints($constraint));

                if (array_filter($constraints, $allows) === $constraints && array_filter($conflicts, $forbids) === []) {
                    $versions[] = $version;
                }
            }
        } catch (\UnexpectedValueException) {
            // Composer refuses such a constraint too
        }

        return $versions === [] ? [PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION] : $versions;
    }

    /**
     * What the installed packages say about PHP.
     *
     * @param 'require'|'conflict' $section
     * @return list<string>
     */
    private static function installedPhp(Project $project, string $section): array
    {
        /** @var array{packages?: list<array{require?: array<string, string>, conflict?: array<string, string>}>}|null $installed */
        $installed = json_decode((string) @file_get_contents($project->vendorDirectory() . '/composer/installed.json'), true);
        $constraints = [];

        foreach ($installed['packages'] ?? [] as $package) {
            $constraints[] = $package[$section]['php'] ?? null;
            $constraints[] = $package[$section]['php-64bit'] ?? null;
        }

        return array_values(array_filter($constraints, 'is_string'));
    }

    /**
     * The value of COMPOSER_ROOT_VERSION, null for a package that the installed Psalm does not require.
     *
     * @param Package $psalm
     */
    private static function rootVersion(Project $project, array $psalm): ?string
    {
        /** @var array{require?: array<string, string>}|null $composer */
        $composer = json_decode((string) @file_get_contents(($psalm['install_path'] ?? '') . '/composer.json'), true);
        $constraint = $composer['require'][$project->name() ?? ''] ?? null;

        return $constraint === null ? null : RootVersion::satisfying($constraint, $project->branchAliases());
    }

    /**
     * The branch of the next release of the installed major version.
     *
     * @param Package $psalm
     */
    private static function nextPsalm(array $psalm): string
    {
        foreach ([$psalm['version'] ?? '', ...$psalm['aliases'] ?? []] as $version) {
            if (preg_match('/^(\d+)\./', $version, $match) === 1) {
                return 'vimeo/psalm:' . $match[1] . '.x-dev';
            }
        }

        return 'vimeo/psalm:7.x-dev';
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
