<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Report\TextReporter;
use Psalm\Tester\RunRequest;
use Psalm\Tester\Tester;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Tests\SuiteCase;
use Psalm\Tester\Tests\SuiteCases;

final class SuiteCasesTest extends TestCase
{
    use RunsSuites;

    #[DataProviderExternal(SuiteCases::class, 'all')]
    public function testTheInstalledPsalmGivesTheVerdict(SuiteCase $case): void
    {
        $suite = $this->suite($case->files);
        $tester = new Tester(self::ROOT);
        $result = $tester->run(new RunRequest(
            $tester->select($case->paths === [] ? [$suite] : \array_map(static fn(string $path): string => $suite . '/' . $path, $case->paths), $case->wholeSuite),
            useCache: false,
            plugin: self::PLUGIN,
        ));

        self::assertSame($case->expected, self::describe($result), (new TextReporter(true))->render($result));
        self::assertSame($case->exitCode, $result->verdict()->exitCode());
        self::assertSame([], \glob($suite . '/.psalm-tester-*'));
    }
}
