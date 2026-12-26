<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\ConfigCopy;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Tests\RunsSuites;

final class ConfigCopyTest extends TestCase
{
    use RunsSuites;

    private const INCLUDING = <<<'XML'
        <psalm xmlns="https://getpsalm.org/schema/config" xmlns:xi="http://www.w3.org/2001/XInclude">
            <xi:include href="shared/plugins.xml"/>
            <projectFiles>
                <directory name="fixtures"/>
                <file name="Extra.php"/>
                <ignoreFiles><file name="x"/></ignoreFiles>
            </projectFiles>
            <issueHandlers/>
        </psalm>
        XML;

    private const PLUGINS = <<<'XML'
        <plugins xmlns="https://getpsalm.org/schema/config">


            <pluginClass class="A"/>
        </plugins>
        XML;

    public function testASkippedFixtureJoinsTheIgnoredFiles(): void
    {
        $directory = $this->suite(['psalm.xml' => self::INCLUDING, 'shared/plugins.xml' => self::PLUGINS]);
        $suite = Suite::load($directory);
        $xml = $this->copy($suite, new RunPlan(Selection::whole($suite), new Snapshot([], ''), [], [], ['/A.php' => ['reason' => '', 'line' => 1]]));

        self::assertStringContainsString('<ignoreFiles><file name="x"/><file name="/A.php"/></ignoreFiles>', $xml);
        self::assertStringContainsString('<file name="Extra.php"/>', $xml);
        // the included section is in the copy itself
        self::assertStringContainsString('<pluginClass class="A"/>', $xml);
        self::assertStringStartsWith('<psalm', $xml);
    }

    public function testAScopedRunNarrowsTheProject(): void
    {
        $directory = $this->suite(['psalm.xml' => self::INCLUDING, 'shared/plugins.xml' => self::PLUGINS]);
        $suite = Suite::load($directory);
        $fixture = $directory . '/fixtures/Answer.php';
        $xml = $this->copy($suite, new RunPlan(Selection::scoped($suite, [$fixture]), new Snapshot([], ''), [], [$fixture]));

        self::assertStringNotContainsString('Extra.php', $xml);
        self::assertStringNotContainsString('name="fixtures"', $xml);
        self::assertMatchesRegularExpression('~<ignoreFiles><file name="x"/></ignoreFiles>\s*<file name="' . $fixture . '"/><directory name="' . $directory . '/support"/></projectFiles>~', $xml);
    }

    public function testAPlaceInTheCopyIsShownWhereItWasWritten(): void
    {
        $directory = $this->suite(['psalm.xml' => self::INCLUDING, 'shared/plugins.xml' => self::PLUGINS]);
        $suite = Suite::load($directory);
        $copy = ConfigCopy::write(new RunPlan(Selection::whole($suite), new Snapshot([], ''), [], []), ConfigCopy::pathBeside($suite->config->path));
        $lines = \explode("\n", (string) \file_get_contents($copy->path));
        $line = static fn(string $text): int => 1 + (int) \array_key_first(\array_filter($lines, static fn(string $line): bool => \str_contains($line, $text)));

        self::assertSame([$directory . '/shared/plugins.xml', 4], $copy->locate($copy->path, $line('pluginClass')));
        self::assertSame([$directory . '/psalm.xml', 8], $copy->locate($copy->path, $line('issueHandlers')));
        self::assertSame(['/other', 3], $copy->locate('/other', 3));
        self::assertSame('Error on line 8 in ' . $directory . '/psalm.xml', $copy->relocateText('Error on line ' . $line('issueHandlers') . ' in ' . $copy->path));
    }

    public function testAnIncludeThatDoesNotExpandIsNoCopy(): void
    {
        $suite = Suite::load($this->suite(['psalm.xml' => self::INCLUDING]));

        $this->expectExceptionMessage('has XIncludes that do not expand');

        $this->copy($suite, new RunPlan(Selection::whole($suite), new Snapshot([], ''), [], []));
    }

    private function copy(Suite $suite, RunPlan $plan): string
    {
        return (string) \file_get_contents(ConfigCopy::write($plan, ConfigCopy::pathBeside($suite->config->path))->path);
    }
}
