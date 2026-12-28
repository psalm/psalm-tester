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
 *
 * @psalm-import-type Kind from Requirement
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
        $questions = array_map(static fn(Requirement $requirement): array => [$requirement->kind, $requirement->name, $requirement->constraint], $requirements);

        if ($this->autoloadFiles === []) {
            throw new \RuntimeException('`requires` directives could not be answered without a Composer autoloader.');
        }

        $nonce = bin2hex(random_bytes(16));
        $process = new ChildProcess($this->cancellation);

        try {
            [$exitCode, $output, $error] = $process->run(
                [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/probe.php', $nonce],
                $this->cwd,
                input: json_encode([$this->autoloadFiles, array_values($questions)], JSON_THROW_ON_ERROR),
            );
        } catch (ProcessException $e) {
            throw new \RuntimeException('`requires` directives could not be answered: ' . $e->getMessage(), previous: $e);
        } finally {
            $process->dispose();
        }

        $answers = self::decode($output, $nonce);

        if ($exitCode !== 0 || $answers === null || \count($answers) !== \count($questions)) {
            throw new \RuntimeException(trim(\sprintf(
                "`requires` directives could not be answered with %s (exit code %d).\n%s\n%s",
                implode(' and ', $this->autoloadFiles),
                $exitCode,
                trim($error),
                trim($output),
            )));
        }

        return array_combine(array_keys($requirements), array_map(
            static fn(Requirement $requirement, null|string|array $answer): null|string|Requirement => \is_array($answer) ? new Requirement($answer['kind'], $requirement->name) : $answer,
            $requirements,
            $answers,
        ));
    }

    /**
     * The answers, printed last between two nonces.
     *
     * @return ?list<null|string|array{kind: Kind}>
     */
    private static function decode(string $output, string $nonce): ?array
    {
        if (preg_match('/' . $nonce . '(.*)' . $nonce . '$/s', rtrim($output, "\n"), $match) !== 1) {
            return null;
        }

        /** @var mixed $answers */
        $answers = json_decode($match[1], true);

        if (!\is_array($answers) || !array_is_list($answers)) {
            return null;
        }

        foreach ($answers as $answer) {
            if ($answer !== null && !\is_string($answer) && !\in_array($answer, [['kind' => 'class'], ['kind' => 'interface'], ['kind' => 'trait'], ['kind' => 'enum']], true)) {
                return null;
            }
        }

        /** @var list<null|string|array{kind: Kind}> $answers */
        return $answers;
    }
}
