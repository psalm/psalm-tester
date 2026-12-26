<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Produce\RecordedProducer;
use Psalm\Tester\Report\TextReporter;
use Psalm\Tester\Requirement\FixedProbe;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Tests\SuiteCase;
use Psalm\Tester\Tests\SuiteCases;

/**
 * The whole pipeline but Psalm, on what Psalm 7 left (tests/record.php).
 */
final class RecordedRunTest extends TestCase
{
    use RunsSuites;

    #[DataProviderExternal(SuiteCases::class, 'all')]
    public function testARecordedRunGivesTheVerdict(SuiteCase $case): void
    {
        $suite = $this->suite($case->files);
        $tester = new Tester(
            self::ROOT,
            new FixedProbe(['package acme/not-installed ^1.0' => 'it is not installed', 'package vimeo/psalm ' => null]),
            new RecordedProducer(__DIR__ . '/../recorded/' . SuiteCases::slug((string) $this->dataName()), (string) \realpath(self::ROOT)),
        );
        $result = $tester->run(new RunRequest(
            $tester->select($case->paths === [] ? [$suite] : \array_map(static fn(string $path): string => $suite . '/' . $path, $case->paths), $case->wholeSuite),
            plugin: self::PLUGIN,
        ));

        self::assertSame($case->expected, self::describe($result), (new TextReporter(true))->render($result));
        self::assertSame($case->exitCode, $result->verdict()->exitCode());
    }
}
