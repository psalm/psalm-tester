<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Psalm\Tester\Files;
use Psalm\Tester\RunResult;
use Psalm\Tester\Verdict\Finding;

/**
 * The text report, and an annotation per mistake for GitHub Actions.
 */
final readonly class GithubReporter implements Reporter
{
    public function __construct(private TextReporter $text) {}

    #[\Override]
    public function render(RunResult $result): string
    {
        $text = $this->text->render($result);
        // the text shows source code and what Psalm printed, which must not be read as commands
        $token = hash('xxh128', $text);
        $out = '::stop-commands::' . $token . "\n" . $text . '::' . $token . "::\n";

        foreach ($result->suites as $suite) {
            foreach ($suite->problems as $problem) {
                $file = $problem->text('file');
                $out .= self::annotation($file === '' ? $suite->plan->suite->config->path : $file, $problem, $result->root);
            }

            foreach ($suite->files as $file) {
                foreach ($suite->displays($file) ? $file->mistakes() : [] as $mistake) {
                    $out .= self::annotation($file->file, $mistake, $result->root);
                }
            }
        }

        foreach ($result->unread as $note) {
            $out .= self::annotation($note->text('file'), $note, $result->root, 'warning');
        }

        return $out;
    }

    private static function annotation(string $file, Finding $finding, string $root, string $level = 'error'): string
    {
        $properties = ['file' => Files::relative($file, $root), 'line' => $finding->line, 'col' => $finding->column];
        $written = [];

        foreach ($properties as $name => $value) {
            if ($value !== null) {
                $written[] = $name . '=' . str_replace(['%', "\r", "\n", ':', ','], ['%25', '%0D', '%0A', '%3A', '%2C'], (string) $value);
            }
        }

        $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], Files::relative($finding->message, $root));

        return '::' . $level . ' ' . implode(',', $written) . '::' . $message . "\n";
    }
}
