<?php

declare(strict_types=1);

namespace Psalm\Tester\Produce;

use Psalm\Tester\Machine;
use Psalm\Tester\Plan\ConfigCopy;

/**
 * Evidence as two files, receipt.json and report.json. With PSALM_TESTER_RECORD=DIR in the environment each run leaves
 * its own in DIR/<suite>, with the paths of the suite and the project replaced, for RecordedProducer.
 */
final class EvidenceFiles
{
    private const SUITE = '%SUITE%';
    private const ROOT = '%ROOT%';

    /**
     * @throws \UnexpectedValueException
     */
    public static function read(string $directory, string $suite, string $root): Evidence
    {
        $files = [];

        foreach (['receipt.json', 'report.json'] as $name) {
            $json = @\file_get_contents($directory . '/' . $name);

            if ($json === false) {
                throw new \UnexpectedValueException(\sprintf('There is no %s in %s.', $name, $directory));
            }

            $files[] = \str_replace([self::SUITE, self::ROOT], [self::encode($suite), self::encode($root)], $json);
        }

        $receipt = Receipt::fromJson($files[0]);

        return Evidence::of($receipt, Issue::listFromJson($files[1]), $receipt->exitCode);
    }

    public static function record(string $suite, string $root, string $receipt, string $report, ?ConfigCopy $config = null): void
    {
        $target = Machine::variable('PSALM_TESTER_RECORD');

        if ($target === null) {
            return;
        }

        $directory = $target . '/' . \basename($suite);
        @\mkdir($directory, 0777, true);

        foreach (['receipt.json' => $receipt, 'report.json' => $report] as $name => $json) {
            $json = $config === null ? $json : \str_replace(self::encode($config->path), self::encode($config->source), $json);
            \file_put_contents($directory . '/' . $name, \str_replace([self::encode($suite), $suite, self::encode($root), $root], [self::SUITE, self::SUITE, self::ROOT, self::ROOT], $json));
        }
    }

    /**
     * A path as it is inside a JSON string.
     */
    private static function encode(string $path): string
    {
        return \substr((string) \json_encode($path), 1, -1);
    }
}
