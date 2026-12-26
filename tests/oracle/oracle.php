<?php

declare(strict_types=1);

/*
 * Compares runs of this package on real plugins, which prepare.sh copies:
 *
 *   php tests/oracle/oracle.php [--runs=N] CORPUS ...
 *
 * - with alies-dev/psalm-tester, where the corpus has it in vendor/: the verdict of each fixture. A difference that
 *   expected-differences.php does not explain fails.
 * - with itself: one thread or as many as fit, a cold or a warm scan cache. Any difference fails: the cache is on by
 *   default, so this is a gate of each release.
 *
 * It prints the wall time of each kind of run, the least and the most of N.
 */

$runs = 1;
$corpora = [];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--runs=([1-9]\d*)$/', $argument, $match) === 1) {
        $runs = (int) $match[1];
    } else {
        $corpora[] = $argument;
    }
}

if ($corpora === []) {
    fwrite(STDERR, "Usage: php tests/oracle/oracle.php [--runs=N] CORPUS ...\n");
    exit(1);
}

$expected = require __DIR__ . '/expected-differences.php';
$tester = [\PHP_BINARY, dirname(__DIR__, 2) . '/bin/psalm-tester', 'run', '--format=json'];
$scratch = sys_get_temp_dir() . '/psalm-tester-oracle-' . bin2hex(random_bytes(6));
mkdir($scratch);
$isGood = true;

/**
 * @param list<string> $command
 * @return array{string, float} the report and the seconds
 */
$run = static function (array $command, string $directory, string $cache) use ($scratch): array {
    $started = microtime(true);
    $process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $scratch . '/out', 'w'], ['file', $scratch . '/err', 'w']], $pipes, $directory, ['XDG_CACHE_HOME' => $cache] + getenv());
    $exitCode = proc_close($process);
    $seconds = microtime(true) - $started;
    $report = (string) file_get_contents($scratch . '/out');

    // fixtures of the corpora fail, and then the report has the same exit code
    if ($exitCode !== (json_decode($report, true)['exit'] ?? null)) {
        throw new RuntimeException(sprintf("%s in %s ended with exit code %d, and its report says otherwise.\n%s%s", implode(' ', $command), $directory, $exitCode, $report, (string) file_get_contents($scratch . '/err')));
    }

    return [$report, $seconds];
};

/**
 * @return array<string, array{string, string}> the verdict and the reasons of each fixture
 */
$verdicts = static function (string $report): array {
    $verdicts = [];

    foreach (json_decode($report, true)['suites'] as $suite) {
        foreach ($suite['problems'] as $problem) {
            $verdicts[$suite['suite']] = [$problem['verdict'], $problem['message']];
        }

        foreach ($suite['files'] as $file) {
            $verdicts[$file['file']] = [$file['verdict'], implode("\n      ", $file['reasons'])];
        }
    }

    return $verdicts;
};

foreach ($corpora as $i => $corpus) {
    $corpus = (string) realpath($corpus);
    $package = json_decode((string) file_get_contents($corpus . '/composer.json'), true)['name'];
    $cache = $scratch . '/cache-' . $i;
    $kinds = [
        'cold, 1 thread' => [[...$tester, '--no-cache', '--threads=1'], $cache],
        'cold' => [[...$tester, '--no-cache'], $cache],
        // the default: the first run in a world is cold, the second fills the cache
        'default, first' => [$tester, null],
        'default, second' => [$tester, null],
        'default, warm' => [$tester, null],
    ];
    $prior = $corpus . '/vendor/alies-dev/psalm-tester/bin/psalm-tester';

    if (is_file($prior)) {
        $kinds = ['prior implementation' => [[\PHP_BINARY, $corpus . '/vendor/bin/psalm-tester', 'run', '--format=json'], $cache]] + $kinds;
    }

    $reports = [];
    $times = [];

    for ($n = 0; $n < $runs; ++$n) {
        foreach ($kinds as $kind => [$command, $home]) {
            [$report, $seconds] = $run($command, $corpus, $home ?? $cache . '-' . $n);
            $times[$kind][] = $seconds;
            $reports[$kind] ??= $report;

            if ($reports[$kind] !== $report) {
                $isGood = false;
                printf("%s: two runs (%s) differ\n", $package, $kind);
            }
        }
    }

    printf("\n%s, Psalm %s\n", $package, json_decode($reports['cold'], true)['suites'][0]['psalm']);

    foreach ($reports as $kind => $report) {
        $counts = array_count_values(array_map(static fn(array $verdict): string => $verdict[0], array_filter($verdicts($report), static fn(string $file): bool => str_contains($file, '/fixtures/'), \ARRAY_FILTER_USE_KEY)));
        ksort($counts);
        printf("  %-20s %6.2f to %6.2f s  %s\n", $kind, min($times[$kind]), max($times[$kind]), http_build_query($counts, '', ', '));

        if ($kind !== 'prior implementation' && $report !== $reports['cold, 1 thread']) {
            $isGood = false;
            $here = $verdicts($report);
            $there = $verdicts($reports['cold, 1 thread']);
            printf("    DIFFERS from cold, 1 thread: %s\n", implode(', ', array_keys(array_filter($here + $there, static fn(mixed $_, string $file): bool => ($here[$file] ?? null) !== ($there[$file] ?? null), \ARRAY_FILTER_USE_BOTH))));
        }
    }

    if (!isset($reports['prior implementation'])) {
        continue;
    }

    $old = $verdicts($reports['prior implementation']);
    $new = $verdicts($reports['cold']);
    // a suite is only listed for a problem of its own
    $missing = static fn(string $file): array => [str_contains($file, '/fixtures/') ? 'missing' : 'pass', ''];
    $different = array_filter(array_keys($old + $new), static fn(string $file): bool => ($old[$file] ?? $missing($file))[0] !== ($new[$file] ?? $missing($file))[0]);
    printf("  %d different from the prior implementation\n", count($different));

    foreach ($different as $file) {
        $why = $expected[$package][$file] ?? null;
        $isGood = $isGood && $why !== null;
        printf("    %s: %s\n", $file, $why ?? 'NOT EXPLAINED');

        foreach (['prior' => $old, 'new' => $new] as $name => $results) {
            printf("      %s: %s %s\n", $name, ...($results[$file] ?? $missing($file)));
        }
    }
}

exec('rm -rf ' . escapeshellarg($scratch));
echo $isGood ? "\nNo unexplained difference.\n" : "\nThere are differences.\n";
exit($isGood ? 0 : 1);
