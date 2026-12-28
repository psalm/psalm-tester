<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Composer\InstalledVersions;
use Psalm\Tester\Files;
use Psalm\Tester\Interrupted;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Exit codes: 0 every fixture passes, 2 a mismatch, 255 something was not checked, 1 a usage error or a refusal.
 */
final class Application extends ConsoleApplication
{
    /**
     * @param string $directory of the project
     * @param string $program how the developer called psalm-tester
     */
    public function __construct(private readonly string $directory, string $program = 'vendor/bin/psalm-tester')
    {
        // Composer's proxy and `composer exec` give an absolute path
        $program = Files::relative(Path::canonicalize($program), $directory);
        parent::__construct('psalm-tester', InstalledVersions::getPrettyVersion('psalm/tester') ?? 'dev');
        $this->addCommands([
            new RunCommand($directory, $program),
            new BlessCommand($directory, $program),
            new InitCommand($directory, $program),
            new InitCiCommand($directory),
        ]);
        // not the list of commands, which would end a CI step without a command with 0
        $this->setDefaultCommand('run');
    }

    #[\Override]
    public function find(string $name): Command
    {
        try {
            return parent::find($name);
        } catch (CommandNotFoundException $e) {
            throw file_exists(Path::makeAbsolute($name, $this->directory)) ? new CommandNotFoundException(\sprintf('%s is no command. Add `run` before the path.', $name)) : $e;
        }
    }

    #[\Override]
    protected function doRunCommand(Command $command, InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::doRunCommand($command, $input, $output);
        } catch (ExceptionInterface $e) {
            // shown with the usage of the command; the exit code is 1
            throw $e;
        } catch (Interrupted $e) {
            return 128 + $e->signal;
        } catch (\Exception $e) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');

            // anything but a wrong path or a refusal means that something was not checked
            return $e instanceof \InvalidArgumentException || $e instanceof Refusal ? 1 : 255;
        }
    }
}
