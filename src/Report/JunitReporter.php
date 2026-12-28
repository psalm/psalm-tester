<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Psalm\Tester\Files;
use Psalm\Tester\RunResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verdict;

/**
 * JUnit XML for CI servers: a test case per fixture, named by its path. A problem of the whole run is a test case with
 * the name of the suite, and a support file is one when something is wrong with it. What was not checked is an error, a
 * mismatch a failure.
 */
final readonly class JunitReporter implements Reporter
{
    #[\Override]
    public function render(RunResult $result): string
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $root = $document->createElement('testsuites');
        $document->appendChild($root);

        foreach ($result->suites as $suite) {
            $element = self::suite($document, $suite, $result->root);
            $root->appendChild($element);

            if ($result->versions !== null) {
                $properties = $document->createElement('properties');
                $element->insertBefore($properties, $element->firstChild);

                foreach (['php' => $result->versions->php] + $result->versions->packages as $name => $version) {
                    $properties->appendChild(self::element($document, 'property', ['name' => $name, 'value' => $version]));
                }
            }
        }

        return (string) $document->saveXML();
    }

    private static function suite(\DOMDocument $document, SuiteResult $suite, string $root): \DOMElement
    {
        $name = Files::relative($suite->plan->suite->directory, $root);
        $cases = $suite->problems === [] ? [] : [self::case($document, $name, $name, $suite->problems, Verdict::worst(array_filter(array_column($suite->problems, 'verdict'))), $root)];

        foreach ($suite->files as $file) {
            if (!$file->isSupport || $file->mistakes() !== []) {
                $path = Files::relative($file->file, $root);
                $findings = $file->verdict === Verdict::Skipped || $file->mistakes() === [] ? $file->findings : $file->mistakes();
                $cases[] = self::case($document, $name, $path, $findings, $file->verdict, $root);
            }
        }

        $count = static fn(string $element): string => (string) \count(array_filter($cases, static fn(\DOMElement $case): bool => $case->getElementsByTagName($element)->length > 0));
        $element = self::element($document, 'testsuite', [
            'name' => $name,
            'tests' => (string) \count($cases),
            'failures' => $count('failure'),
            'errors' => $count('error'),
            'skipped' => $count('skipped'),
            'time' => \sprintf('%.3F', $suite->seconds),
        ]);

        foreach ($cases as $case) {
            $element->appendChild($case);
        }

        return $element;
    }

    /**
     * @param list<Finding> $findings
     */
    private static function case(\DOMDocument $document, string $suite, string $path, array $findings, Verdict $worst, string $root): \DOMElement
    {
        $case = self::element($document, 'testcase', ['name' => $path, 'classname' => $suite, 'file' => $path]);
        $lines = [];

        foreach ($findings as $finding) {
            if ($finding->verdict !== null) {
                $file = $finding->text('file') === '' ? $path : Files::relative($finding->text('file'), $root);
                $lines[] = $file . ($finding->line === null ? '' : ':' . $finding->line) . ': ' . Files::relative($finding->message, $root);
            }
        }

        if ($lines === []) {
            return $case;
        }

        $element = self::element($document, match ($worst) {
            Verdict::Fail => 'failure',
            Verdict::Unchecked => 'error',
            default => 'skipped',
        }, ['message' => $lines[0]]);

        if ($worst->exitCode() !== 0) {
            $element->setAttribute('type', $worst->value);
            $element->appendChild($document->createTextNode(self::clean(implode("\n", $lines))));
        }

        $case->appendChild($element);

        return $case;
    }

    /**
     * @param array<string, string> $attributes
     */
    private static function element(\DOMDocument $document, string $name, array $attributes): \DOMElement
    {
        $element = $document->createElement($name);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, self::clean($value));
        }

        return $element;
    }

    /**
     * XML has no place for most control characters and for bytes that are not UTF-8.
     */
    private static function clean(string $text): string
    {
        /** @var string $text */
        $text = json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $text);
    }
}
