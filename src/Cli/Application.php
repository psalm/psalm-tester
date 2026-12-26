<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

/**
 * The command line: picks the command and turns what stops it into an exit code.
 */
final readonly class Application
{
    private const USAGE = <<<'TXT'
        Usage:
          psalm-tester run [options] [PATH ...]

        Checks what Psalm reports in the suites of tests/psalm/, or in the given suite directories, fixtures or
        directories inside fixtures/. A path inside fixtures/ makes a scoped run: Psalm analyses only these fixtures
        and support/, and what needs the whole suite is listed as not checked.

          --whole-suite     analyse the whole suite of each path and only show the given fixtures
          --jobs=N          how many Psalm processes and worker threads run at once (default: what the cores and the
                            free memory allow)
          --threads=N       worker threads per suite (default: the free jobs, for large suites)
          --no-cache        run cold: do not keep Psalm's scan cache between runs. By default the second run after a
                            change of the plugin fills it
          --format=FORMAT   text (default) or json
          --psalm=PATH      the Psalm to run (default: vendor/bin/psalm)
          --plugin=CLASS    the plugin under test (default: extra.psalm.pluginClass of composer.json)
          -v, --verbose     also show what passed, the skipped fixtures and the infos
          -h, --help        show this text

        Exit codes: 0 every fixture passes, 2 a mismatch, 255 something was not checked, 1 a usage error.

        TXT;

    /**
     * @param resource $out
     * @param resource $err
     * @param string $program how the developer called psalm-tester
     */
    public function __construct(
        private string $directory,
        private mixed $out,
        private mixed $err,
        private string $program = 'vendor/bin/psalm-tester',
    ) {}

    public static function main(): int
    {
        /**
         * The developer who runs a local tool typed these.
         *
         * @psalm-taint-escape input
         */
        $arguments = $_SERVER['argv'] ?? [];
        $program = \array_shift($arguments);

        return (new self((string) \getcwd(), \STDOUT, \STDERR, $program ?? 'psalm-tester'))->run($arguments);
    }

    /**
     * @param list<string> $arguments without the program
     */
    public function run(array $arguments): int
    {
        if (\in_array('--help', $arguments, true) || \in_array('-h', $arguments, true)) {
            \fwrite($this->out, self::USAGE);

            return 0;
        }

        $command = \array_shift($arguments);

        try {
            return match ($command) {
                'run' => (new RunCommand($this->directory, $this->out, $this->err, $this->program))->run(Options::parse($arguments, RunCommand::OPTIONS, RunCommand::FLAGS)),
                null => throw new \InvalidArgumentException('No command given.'),
                default => throw new \InvalidArgumentException(\sprintf('Unknown command %s.', $command)),
            };
        } catch (\InvalidArgumentException $e) {
            \fwrite($this->err, $e->getMessage() . "\nSee " . $this->program . " --help\n");

            return 1;
        } catch (\RuntimeException $e) {
            // a file of a suite that cannot be read: nothing was checked
            \fwrite($this->err, $e->getMessage() . "\n");

            return 255;
        }
    }
}
