<?php

declare(strict_types=1);

/*
 * Writes tests/recorded: what the installed Psalm leaves for each of SuiteCases, for Unit\RecordedRunTest.
 * Run it when a case is new: php tests/record.php
 */

use Psalm\Tester\Files;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Psalm\Tester\Tests\SuiteCases;

require __DIR__ . '/../vendor/autoload.php';

Files::remove(__DIR__ . '/recorded');
$scratch = sys_get_temp_dir() . '/psalm-tester-record-' . bin2hex(random_bytes(6));
$tester = new Tester(dirname(__DIR__));

foreach (SuiteCases::all() as $name => [$case]) {
    $suite = $scratch . '/example';
    $files = [];

    foreach (['psalm.xml', 'support/functions.php', 'fixtures/Answer.php', 'fixtures/Forbidden.php', 'fixtures/Nested/Scope.php'] as $file) {
        $files[$file] = (string) file_get_contents(__DIR__ . '/Suites/example/' . $file);
    }

    foreach ([...$files, ...$case->files] as $file => $contents) {
        @mkdir(dirname($suite . '/' . $file), 0o777, true);
        file_put_contents($suite . '/' . $file, $contents);
    }

    $recorded = __DIR__ . '/recorded/' . SuiteCases::slug($name);
    putenv('PSALM_TESTER_RECORD=' . $recorded);
    $paths = $case->paths === [] ? [$suite] : array_map(static fn(string $path): string => $suite . '/' . $path, $case->paths);
    $tester->run(new RunRequest($tester->select($paths, $case->wholeSuite), useCache: false));
    Files::remove($scratch);

    // a crash of Psalm would be recorded as what the case gives
    if (is_file($recorded . '/example/receipt.json') === in_array('unchecked: no_evidence', $case->expected, true)) {
        fwrite(STDERR, sprintf("%s: Psalm left %s evidence.\n", $name, is_file($recorded . '/example/receipt.json') ? 'unexpected' : 'no'));
        exit(1);
    }
}
