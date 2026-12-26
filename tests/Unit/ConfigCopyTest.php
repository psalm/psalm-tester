<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\ConfigCopy;

final class ConfigCopyTest extends TestCase
{
    /**
     * @param string $xml with [] where the files belong
     */
    #[TestWith(["<psalm>\n<projectFiles>\n<ignoreFiles allowMissingFiles=\"true\">\n<file name=\"x\"/>\n[]</ignoreFiles>\n</projectFiles>\n</psalm>"])]
    #[TestWith(['<psalm><projectFiles><!-- </projectFiles> <ignoreFiles></ignoreFiles> --><ignoreFiles>[]</ignoreFiles ></projectFiles></psalm>'])]
    #[TestWith(['<psalm><taintAnalysis><ignoreFiles></ignoreFiles></taintAnalysis><projectFiles><ignoreFiles>[]</ignoreFiles></projectFiles></psalm>'])]
    public function testSkippedFixturesJoinTheIgnoredFiles(string $xml): void
    {
        self::assertSame(
            \str_replace('[]', '<file name="/s/A&amp;B.php"/><file name="/s/C.php"/>', $xml),
            ConfigCopy::contents(\str_replace('[]', '', $xml), ['/s/A&B.php', '/s/C.php']),
        );
    }

    public function testAConfigThatIgnoresNothing(): void
    {
        self::assertSame(
            "<psalm><projectFiles>\n<directory name=\"fixtures\"/>\n<ignoreFiles><file name=\"/s/A.php\"/></ignoreFiles></projectFiles><issueHandlers><X><errorLevel><file/></errorLevel></X></issueHandlers></psalm>",
            ConfigCopy::contents("<psalm><projectFiles>\n<directory name=\"fixtures\"/>\n</projectFiles><issueHandlers><X><errorLevel><file/></errorLevel></X></issueHandlers></psalm>", ['/s/A.php']),
        );
    }

    #[TestWith(['<psalm><xi:include href="project.xml"/></psalm>'])]
    #[TestWith(['<psalm><projectFiles><directory name="fixtures"/><ignoreFiles/></projectFiles></psalm>'])]
    public function testAConfigWithoutAPlaceForThem(string $xml): void
    {
        $this->expectExceptionMessage('write <projectFiles> into psalm.xml itself');

        ConfigCopy::contents($xml, ['/s/A.php']);
    }
}
