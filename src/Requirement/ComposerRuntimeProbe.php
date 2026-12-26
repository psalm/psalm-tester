<?php

declare(strict_types=1);

namespace Psalm\Tester\Requirement;

/**
 * Asks one child PHP process that loads only the autoloader of the project, so that the tester's own classes and
 * packages never answer for it: Composer's InstalledVersions, the running PHP and its extensions, and class_exists()
 * and its kin.
 */
final readonly class ComposerRuntimeProbe implements RequirementProbe
{
    /**
     * @param ?string $vendor the vendor directory of the Psalm that analyses, null when it is in none
     * @param string $cwd the project directory, where Psalm runs too
     */
    public function __construct(
        private ?string $vendor,
        private string $cwd,
    ) {}

    #[\Override]
    public function answer(array $requirements): array
    {
        if ($this->vendor === null) {
            throw new \RuntimeException('Psalm is not in one Composer vendor directory, so `requires` cannot be answered.');
        }

        // files, not pipes: nothing the project prints can block either side
        $input = \tmpfile();
        $stdout = \tmpfile();
        $stderr = \tmpfile();

        if ($input === false || $stdout === false || $stderr === false) {
            throw new \RuntimeException('Failed to create a temporary file.');
        }

        $questions = \array_map(static fn(Requirement $requirement): array => [$requirement->kind, $requirement->name, $requirement->constraint], $requirements);
        \fwrite($input, \json_encode(\array_values($questions), \JSON_THROW_ON_ERROR));
        \rewind($input);
        $nonce = \bin2hex(\random_bytes(16));
        $pipes = [];
        $process = \proc_open(
            [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/probe.php', $this->vendor . '/autoload.php', $nonce],
            [$input, $stdout, $stderr],
            $pipes,
            $this->cwd,
        );
        $exitCode = $process === false ? -1 : \proc_close($process);
        \rewind($stdout);
        \rewind($stderr);
        $output = (string) \stream_get_contents($stdout);
        $answers = self::decode($output, $nonce);

        if ($exitCode !== 0 || $answers === null || \count($answers) !== \count($requirements)) {
            throw new \RuntimeException(\trim(\sprintf(
                "`requires` directives could not be answered with %s/autoload.php (exit code %d).\n%s\n%s",
                $this->vendor,
                $exitCode,
                \trim((string) \stream_get_contents($stderr)),
                \trim($output),
            )));
        }

        return \array_combine(\array_keys($requirements), $answers);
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
