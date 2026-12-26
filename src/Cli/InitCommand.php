<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Psalm\Tester\Files;
use Psalm\Tester\Project;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[AsCommand('init', 'Write a first suite')]
final class InitCommand extends Command
{
    private const SUITE = 'tests/psalm/default';
    private const IGNORED = '.psalm-tester-*.xml';
    private const SCRIPT = 'test:psalm';
    private const SKILLS = __DIR__ . '/../../skills';
    private const AGENTS = ['.agents/skills', '.claude/skills'];
    private const FIXTURE = <<<'PHP'
        <?php // An example: replace it with what your plugin changes

        declare(strict_types=1);

        use function Psalm\Testing\assertType;

        // The type Psalm has to infer. With '?' as the type, `psalm-tester bless` fills it in.
        assertType('3', 1 + 2);

        // An error Psalm has to report on this line. Any other error fails the fixture.
        undefined_function(); // error: UndefinedFunction "undefined_function"

        PHP;

    public function __construct(
        private readonly string $directory,
        private readonly string $program,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('skills', null, InputOption::VALUE_NONE, 'Also link the agent skills of this package into .agents/skills/ and .claude/skills/')->setHelp(<<<'TXT'
            Writes a first suite, tests/psalm/default/, with a psalm.xml for the plugin that composer.json names in
            extra.psalm.pluginClass (else for the files in stubs/) and one example fixture. Adds .psalm-tester-*.xml to
            .gitignore and a script test:psalm to composer.json, and prints the step for CI.

            It never changes a suite: when tests/psalm/default/ exists, it writes nothing. With <info>--skills</info> it then still
            adds the skills. It leaves a skill that exists alone.
            TXT);
    }

    /**
     * @throws Refusal
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!is_file($this->directory . '/composer.json')) {
            throw new Refusal('There is no composer.json here.');
        }

        $hasSkills = $input->getOption('skills') === true;
        $hasSuite = file_exists($this->directory . '/' . self::SUITE);

        if ($hasSuite && !$hasSkills) {
            throw new Refusal(self::SUITE . '/ exists: init writes nothing.');
        }

        if (!$hasSuite && file_exists($this->directory . '/.gitignore') && !is_readable($this->directory . '/.gitignore')) {
            throw new Refusal('.gitignore cannot be read: init writes nothing.');
        }

        if ($hasSkills) {
            $this->addSkills($output);
        }

        if ($hasSuite) {
            return 0;
        }

        $this->write($output, self::SUITE . '/psalm.xml', $this->config(new Project($this->directory)));
        $this->write($output, self::SUITE . '/fixtures/Example.php', self::FIXTURE);
        $this->ignore($output);
        $hasScript = $this->addScript($output);
        $output->writeln([
            '',
            'Run it:',
            '  ' . ($hasScript ? 'composer ' . self::SCRIPT : $this->program . ' run'),
        ]);

        if (!InitCiCommand::hasWorkflow($this->directory)) {
            $output->writeln([
                '',
                'In CI, after `composer install` (GitHub Actions):',
                '  - run: composer exec -- psalm-tester run',
                'Or write a workflow:',
                '  ' . $this->program . ' init-ci',
            ]);
        }

        return 0;
    }

    /**
     * Agents do not look into vendor/.
     */
    private function addSkills(OutputInterface $output): void
    {
        $filesystem = new Filesystem();
        $installed = (new Project($this->directory))->vendorDirectory() . '/psalm/tester/skills';
        $isInstalled = is_dir($installed);
        $directories = array_filter(Files::in($isInstalled ? $installed : self::SKILLS), 'is_dir');

        foreach (self::AGENTS as $agent) {
            foreach ($directories as $skill) {
                $name = $agent . '/' . basename($skill);
                $link = $this->directory . '/' . $name;

                if (file_exists($link) || is_link($link)) {
                    $output->writeln('Exists ' . $name);

                    continue;
                }

                try {
                    // relative, so that it holds in every clone, which a link out of the project does not
                    $isInstalled
                        ? $filesystem->symlink(rtrim($filesystem->makePathRelative($skill, \dirname($link)), '/'), $link)
                        : $filesystem->mirror($skill, $link);
                } catch (IOException) {
                    // Windows, for example
                    $filesystem->mirror($skill, $link);
                }

                $output->writeln('Wrote ' . $name);
            }
        }
    }

    private function config(Project $project): string
    {
        $up = str_repeat('../', substr_count(self::SUITE, '/') + 1);
        $vendor = $project->vendorDirectory();
        $vendor = str_starts_with($vendor, $this->directory . '/') ? $up . substr($vendor, \strlen($this->directory) + 1) : $vendor;
        $class = $project->pluginClass();
        $stubs = $class === null ? $this->stubs() : [];
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES);
        $subject = '';

        if ($class !== null) {
            $subject = \sprintf("\n    <plugins>\n        <pluginClass class=\"%s\"/>\n    </plugins>\n", $escape($class));
        } elseif ($stubs !== []) {
            $subject = "\n    <stubs>\n" . implode('', array_map(static fn(string $stub): string => \sprintf("        <file name=\"%s\"/>\n", $escape($up . $stub)), $stubs)) . "    </stubs>\n";
        }

        return <<<XML
            <?xml version="1.0"?>
            <!--
                loadLibraryPlugins="false": otherwise Psalm loads its own plugins for libraries in composer.json, and the
                fixtures would also pass without the plugin that is listed here.
            -->
            <psalm
                errorLevel="1"
                findUnusedCode="false"
                loadLibraryPlugins="false"
                xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                xmlns="https://getpsalm.org/schema/config"
                xsi:schemaLocation="https://getpsalm.org/schema/config {$escape($vendor)}/vimeo/psalm/config.xsd"
            >
                <projectFiles>
                    <directory name="fixtures"/>
                    <!--
                        <directory name="support"/> for declarations that several fixtures use. Functions there also need
                        allFunctionsGlobal="true" above.
                    -->
                    <ignoreFiles>
                        <directory name="{$escape($vendor)}"/>
                    </ignoreFiles>
                </projectFiles>
            {$subject}</psalm>

            XML;
    }

    /**
     * @return list<string> the stub files of the package, relative to it
     */
    private function stubs(): array
    {
        $stubs = [];

        foreach (['stubs', 'stub'] as $directory) {
            if (!is_dir($this->directory . '/' . $directory)) {
                continue;
            }

            /** @var iterable<\SplFileInfo> $files */
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory . '/' . $directory, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->isFile() && \in_array($file->getExtension(), ['php', 'phpstub', 'stub'], true)) {
                    $stubs[] = substr($file->getPathname(), \strlen($this->directory) + 1);
                }
            }
        }

        sort($stubs, SORT_STRING);

        return $stubs;
    }

    private function ignore(OutputInterface $output): void
    {
        $contents = (string) @file_get_contents($this->directory . '/.gitignore');

        // a run that skips fixtures has such a copy of psalm.xml beside it
        if (!\in_array(self::IGNORED, array_map('trim', explode("\n", $contents)), true)) {
            $this->write($output, '.gitignore', $contents . ($contents === '' || str_ends_with($contents, "\n") ? '' : "\n") . self::IGNORED . "\n");
        }
    }

    /**
     * @return bool whether composer.json has a script that runs the suites now
     */
    private function addScript(OutputInterface $output): bool
    {
        $json = (string) @file_get_contents($this->directory . '/composer.json');
        /** @var mixed $composer */
        $composer = json_decode($json);
        /** @var mixed $scripts */
        $scripts = $composer instanceof \stdClass ? $composer->scripts ?? new \stdClass() : null;

        if ($scripts instanceof \stdClass && isset($scripts->{self::SCRIPT})) {
            // one that does something else stays as it is
            return str_contains((string) json_encode($scripts->{self::SCRIPT}), 'psalm-tester');
        }

        // only when nothing else of the file would change
        if (!$composer instanceof \stdClass || !$scripts instanceof \stdClass || self::encode($composer, $json) !== $json) {
            $output->writeln([
                'Add this script to composer.json yourself, init cannot keep the format of the file:',
                \sprintf('  "%s": "psalm-tester run"', self::SCRIPT),
            ]);

            return false;
        }

        $scripts->{self::SCRIPT} = 'psalm-tester run';
        $composer->scripts = $scripts;
        $this->write($output, 'composer.json', self::encode($composer, $json));

        return true;
    }

    /**
     * JSON with the indentation and the last line end of $like.
     */
    private static function encode(\stdClass $data, string $like): string
    {
        $indent = preg_match('/^\{\R([ \t]+)"/', $like, $match) === 1 ? $match[1] : '    ';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $lines = array_map(static function (string $line) use ($indent): string {
            $depth = intdiv(strspn($line, ' '), 4);

            return str_repeat($indent, $depth) . substr($line, 4 * $depth);
        }, explode("\n", $json));

        return implode("\n", $lines) . (str_ends_with($like, "\n") ? "\n" : '');
    }

    private function write(OutputInterface $output, string $file, string $contents): void
    {
        $path = $this->directory . '/' . $file;
        $isNew = !file_exists($path);
        (new Filesystem())->dumpFile($path, $contents);
        $output->writeln(($isNew ? 'Wrote ' : 'Changed ') . $file);
    }
}
