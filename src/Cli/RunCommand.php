<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

use Psalm\Tester\Report\JsonReporter;
use Psalm\Tester\Report\TextReporter;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;

/**
 * @internal
 */
final readonly class RunCommand
{
    public const OPTIONS = ['--jobs', '--threads', '--format', '--psalm', '--plugin'];
    public const FLAGS = ['--whole-suite' => '--whole-suite', '--no-cache' => '--no-cache', '--verbose' => '--verbose', '-v' => '--verbose'];

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private string $directory,
        private mixed $out,
        private mixed $err,
        private string $program,
    ) {}

    /**
     * @throws \InvalidArgumentException a usage error
     * @throws \RuntimeException
     */
    public function run(Options $options): int
    {
        $format = $options->get('--format') ?? 'text';
        $reporter = match ($format) {
            'text' => new TextReporter($options->has('--verbose'), $this->program),
            'json' => new JsonReporter(),
            default => throw new \InvalidArgumentException(\sprintf('Unknown format %s: use text or json.', $format)),
        };
        $tester = new Tester($this->directory);
        $selections = $tester->select($options->paths, $options->has('--whole-suite'));
        $psalm = $options->get('--psalm');
        $total = \count($selections);
        $done = 0;
        $isTerminal = \stream_isatty($this->err);
        $progress = function () use ($total, $isTerminal, &$done): void {
            if ($isTerminal) {
                // cleared by the last one
                \fwrite($this->err, ++$done === $total ? "\r\033[K" : \sprintf("\r%d of %d suites", $done, $total));
            }
        };

        $result = $tester->run(new RunRequest(
            $selections,
            $options->positive('--jobs'),
            $options->positive('--threads'),
            !$options->has('--no-cache'),
            $psalm === null || \str_starts_with($psalm, '/') ? $psalm : $this->directory . '/' . $psalm,
            $options->get('--plugin'),
        ), $progress);
        \fwrite($this->out, $reporter->render($result));

        return $result->verdict()->exitCode();
    }
}
