<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        $xml = $this->copy($suite, new RunPlan(Selection::whole($suite), new Snapshot([], ''), [], [], [$directory . '/A.php' => ['reason' => '', 'line' => 1]]));

        self::assertStringContainsString('<ignoreFiles><file name="x"/><file name="' . $directory . '/A.php"/></ignoreFiles>', $xml);
        self::assertStringContainsString('<file name="Extra.php"/>', $xml);
        // the included section is in the copy itself
        self::assertStringContainsString('<pluginClass class="A"/>', $xml);
        self::assertStringStartsWith('<psalm', $xml);
    }

    /**
     * @param string $project the content of <projectFiles>
     * @param string $expected the same in the copy, SUITE for the suite directory
     */
    #[DataProvider('provideProjects')]
    public function testAScopedRunNarrowsTheProject(string $project, string $expected, string $attributes = ''): void
    {
        $directory = $this->suite([
            'psalm.xml' => '<psalm xmlns="https://getpsalm.org/schema/config" ' . $attributes . '><projectFiles>' . $project . '</projectFiles></psalm>',
            'Extra.php' => '<?php',
            'fixtures/strict/A.php' => '<?php',
            'data/D.php' => '<?php',
        ]);
        $suite = Suite::load($directory);
        $selection = Selection::scoped($suite, [$directory . '/fixtures/Answer.php']);
        $unselected = \array_fill_keys(\array_diff($suite->fixtures, $selection->fixtures), true);
        $xml = (string) \file_get_contents(ConfigCopy::write(new RunPlan($selection, new Snapshot([], ''), [], $selection->fixtures, [], $unselected), ConfigCopy::pathBeside($suite->config->path), $directory . '/fixtures')->path);
        $ignored = \implode('', \array_map(static fn(string $file): string => '<file name="' . $file . '"/>', \array_keys($unselected)));

        self::assertStringContainsString(\str_replace(['SUITE', 'UNSELECTED'], [$directory, $ignored], '<projectFiles>' . $expected . '</projectFiles>'), $xml);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function provideProjects(): iterable
    {
        $directories = '<directory name="fixtures" ignoreTypeStats="true"/><directory name="./fixtures/strict/" useStrictTypes="true"/>';

        yield 'attributes and ignored files stay' => [
            $directories . '<directory name="support"/><ignoreFiles allowMissingFiles="true"><file name="x"/></ignoreFiles>',
            $directories . '<directory name="support"/><ignoreFiles allowMissingFiles="true"><file name="x"/>UNSELECTED</ignoreFiles>',
        ];
        yield 'a directory around the suite' => ['<directory name=".."/>', '<directory name="SUITE/fixtures"/><directory name="SUITE/support"/><ignoreFiles>UNSELECTED</ignoreFiles>'];
        yield 'a directory around the suite with attributes' => [
            '<directory name="." useStrictTypes="true" resolveSymlinks="true"/>',
            '<directory name="SUITE/fixtures" useStrictTypes="true" resolveSymlinks="true"/><directory name="SUITE/support" useStrictTypes="true" resolveSymlinks="true"/><ignoreFiles>UNSELECTED</ignoreFiles>',
        ];
        yield 'directories with a wildcard' => ['<directory name="*" ignoreTypeStats="true"/>', '<directory name="SUITE/fixtures" ignoreTypeStats="true"/><directory name="SUITE/support" ignoreTypeStats="true"/><ignoreFiles>UNSELECTED</ignoreFiles>'];
        yield 'any depth at the end of a directory' => ['<directory name="fixtures/**"/>', '<directory name="fixtures/**"/><ignoreFiles>UNSELECTED</ignoreFiles>'];
        yield 'code elsewhere goes' => ['<directory name="/usr"/><file name="Extra.php"/><directory name="fixtures"/>', '<directory name="fixtures"/><ignoreFiles>UNSELECTED</ignoreFiles>'];
        yield 'files with a wildcard' => ['<file name="fixtures/*.php"/>', '<file name="SUITE/fixtures/Answer.php"/><ignoreFiles>UNSELECTED</ignoreFiles>'];
        yield 'one file' => ['<file name="fixtures/Answer.php"/>', '<file name="fixtures/Answer.php"/><ignoreFiles>UNSELECTED</ignoreFiles>'];
        yield 'paths relative to the project' => ['<file name="Answer.php"/><file name="Forbidden.php"/>', '<file name="Answer.php"/><ignoreFiles>UNSELECTED</ignoreFiles>', 'resolveFromConfigFile="false"'];
    }

    #[TestWith(['<file name="fixtures/**/*.php"/>', 'of which no part can be left out'])]
    #[TestWith(['<directory name="../**/fixtures"/>', 'of which no part can be left out'])]
    #[TestWith(['<file name="fixtures/Forbidden.php"/>', 'None of the selected files is in <projectFiles>'])]
    public function testAProjectThatCannotBeNarrowed(string $project, string $message): void
    {
        $directory = $this->suite(['psalm.xml' => '<psalm xmlns="https://getpsalm.org/schema/config"><projectFiles>' . $project . '</projectFiles></psalm>']);
        $suite = Suite::load($directory);
        $selection = Selection::scoped($suite, [$directory . '/fixtures/Answer.php']);

        $this->expectExceptionMessage($message);

        $this->copy($suite, new RunPlan($selection, new Snapshot([], ''), [], $selection->fixtures, [], [$directory . '/fixtures/Forbidden.php' => true]));
    }

    public function testAPlaceInTheCopyIsShownWhereItWasWritten(): void
    {
        $directory = $this->suite(['psalm.xml' => self::INCLUDING, 'shared/plugins.xml' => self::PLUGINS]);
        $suite = Suite::load($directory);
        $copy = ConfigCopy::write(new RunPlan(Selection::whole($suite), new Snapshot([], ''), [], []), ConfigCopy::pathBeside($suite->config->path), '/nowhere');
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
        return (string) \file_get_contents(ConfigCopy::write($plan, ConfigCopy::pathBeside($suite->config->path), '/nowhere')->path);
    }
}
