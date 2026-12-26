<?php

declare(strict_types=1);

namespace Psalm\Tester\Requirement;

use Amp\Cancellation;
use Amp\Process\ProcessException;
use Psalm\Tester\Process\ChildProcess;

/**
 * Asks a child PHP process that loads the autoloaders Psalm loads, in the environment and directory where Psalm runs.
 * So the tester's own classes and packages never answer for the project: Composer's InstalledVersions, the running PHP
 * and its extensions, and class_exists() and its kin.
 */
final readonly class ComposerRuntimeProbe implements RequirementProbe
{
    /**
     * @param list<string> $autoloadFiles from Capabilities::autoloadFiles()
     * @param string $cwd the project directory, where Psalm runs too
     */
    public function __construct(
        private array $autoloadFiles,
        private string $cwd,
        private Cancellation $cancellation,
    ) {}

    #[\Override]
    public function answer(array $requirements): array
    {
        $questions = \array_map(static fn(Requirement $requirement): array => [$requirement->kind, $requirement->name, $requirement->constraint], $requirements);

        try {
            return \array_combine(\array_keys($requirements), $this->ask(\array_values($questions)));
        } catch (\UnexpectedValueException $e) {
            throw new \RuntimeException('`requires` directives could not be answered ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * The real path of the file Psalm loads a plugin class from, null when it finds none.
     *
     * @throws \UnexpectedValueException when there is no answer
     */
    public function fileOfPlugin(string $class): ?string
    {
        return $this->ask([['plugin', $class, null]])[0] ?? null;
    }

    /**
     * @param list<array{string, string, ?string}> $questions
     * @return list<?string>
     * @throws \UnexpectedValueException
     */
    private function ask(array $questions): array
    {
        if ($this->autoloadFiles === []) {
            throw new \UnexpectedValueException('without a Composer autoloader.');
        }

        $nonce = \bin2hex(\random_bytes(16));
        $process = new ChildProcess($this->cancellation);

        try {
            [$exitCode, $output, $error] = $process->run(
                [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/probe.php', $nonce],
                $this->cwd,
                input: \json_encode([$this->autoloadFiles, $questions], \JSON_THROW_ON_ERROR),
            );
        } catch (ProcessException $e) {
            throw new \UnexpectedValueException('here: ' . $e->getMessage(), previous: $e);
        } finally {
            $process->dispose();
        }

        $answers = self::decode($output, $nonce);

        if ($exitCode !== 0 || $answers === null || \count($answers) !== \count($questions)) {
            throw new \UnexpectedValueException(\trim(\sprintf(
                "with %s (exit code %d).\n%s\n%s",
                \implode(' and ', $this->autoloadFiles),
                $exitCode,
                \trim($error),
                \trim($output),
            )));
        }

        return $answers;
    }

    /**
     * The answers, printed last between two nonces.
     *
     * @return ?list<?string>
     */
    private static function decode(string $output, string $nonce): ?array
    {
        if (\preg_match('/' . $nonce . '(.*)' . $nonce . '$/s', \rtrim($output, "\n"), $match) !== 1) {
            return null;
        }

        /** @var mixed $answers */
        $answers = \json_decode($match[1], true);

        if (!\is_array($answers) || !\array_is_list($answers)) {
            return null;
        }

        foreach ($answers as $answer) {
            if ($answer !== null && !\is_string($answer)) {
                return null;
            }
        }

        /** @var list<?string> $answers */
        return $answers;
    }
}
