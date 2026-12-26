<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests;

use PHPUnit\Framework\Attributes\After;
use Psalm\Tester\Files;
use Psalm\Tester\RunResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\Verdict;

/**
 * Copies of the example suite in a temporary directory, and results in the form of SuiteCase::$expected.
 */
trait RunsSuites
{
    private const ROOT = __DIR__ . '/..';
    private const PLUGIN = 'Psalm\Tester\Tests\Plugin\Plugin';

    /** @var list<string> */
    private array $directories = [];

    #[After]
    protected function removeDirectories(): void
    {
        \array_map(Files::remove(...), $this->directories);
        $this->directories = [];
    }

    private function directory(): string
    {
        $directory = \sys_get_temp_dir() . '/psalm-tester-tests-' . \bin2hex(\random_bytes(6));
        \mkdir($directory);
        $directory = (string) \realpath($directory);
        $this->directories[] = $directory;

        return $directory;
    }

    /**
     * @param array<string, string> $files
     * @return string the suite directory
     */
    private function suite(array $files = [], string $name = 'example'): string
    {
        $suite = $this->directory() . '/' . $name;
        self::write($suite, [
            ...\array_map(
                static fn(string $file): string => (string) \file_get_contents(__DIR__ . '/Suites/example/' . $file),
                \array_combine($names = ['psalm.xml', 'support/functions.php', 'fixtures/Answer.php', 'fixtures/Forbidden.php', 'fixtures/Nested/Scope.php'], $names),
            ),
            ...$files,
        ]);

        return $suite;
    }

    /**
     * @param array<string, string> $files
     */
    private static function write(string $directory, array $files): void
    {
        foreach ($files as $file => $contents) {
            $path = $directory . '/' . $file;
            @\mkdir(\dirname($path), 0777, true);
            \file_put_contents($path, $contents);
        }
    }

    /**
     * @return list<string>
     */
    private static function describe(RunResult $result): array
    {
        $lines = [];

        foreach ($result->suites as $suite) {
            foreach ($suite->problems as $problem) {
                $lines[] = ($problem->verdict->value ?? 'note') . ': ' . $problem->kind;
            }

            foreach ($suite->files as $file) {
                if ($file->verdict !== Verdict::Pass) {
                    $lines[] = \sprintf(
                        '%s %s: %s',
                        $file->verdict->value,
                        Files::relative($file->file, $suite->plan->suite->directory),
                        \implode(', ', \array_map(static fn(Finding $finding): string => $finding->kind . ($finding->line === null ? '' : '@' . $finding->line), $file->findings)),
                    );
                }
            }

            foreach ($suite->notChecked as $what) {
                $lines[] = 'not checked: ' . $what;
            }
        }

        return $lines;
    }
}
