<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Psalm\Tester\Cli\Application;
use Psalm\Tester\Cli\BlessCommand;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * The commands in this process, without the variables of the CI service that may run these tests.
 */
trait RunsCommands
{
    /** @var array<string, string|false> */
    private array $variables = [];

    #[Before]
    protected function leaveCi(): void
    {
        foreach (['CI', ...BlessCommand::CI_SERVICES] as $variable) {
            $this->variables[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    #[After]
    protected function returnToCi(): void
    {
        foreach ($this->variables as $variable => $value) {
            putenv($value === false ? $variable : $variable . '=' . $value);
        }
    }

    /**
     * @param list<string> $arguments
     * @param string $directory of the project
     * @return array{int, string, string} exit code, stdout and stderr
     */
    private function command(array $arguments, string $directory = __DIR__ . '/..'): array
    {
        $application = new Application($directory, 'psalm-tester');
        $application->setAutoExit(false);
        $command = array_shift($arguments);
        $input = ['command' => $command];

        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '-')) {
                [$option, $value] = explode('=', $argument, 2) + [1 => null];
                $input[$option] = match ($option) {
                    '--filter' => [...$input[$option] ?? [], $value],
                    '-v' => true,
                    default => $value,
                };
            } else {
                $input[$command === 'bless' ? 'fixture' : 'path'][] = $argument;
            }
        }

        $tester = new ApplicationTester($application);
        $exitCode = $tester->run($input, ['capture_stderr_separately' => true]);

        return [$exitCode, $tester->getDisplay(), $tester->getErrorOutput()];
    }
}
