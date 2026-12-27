<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Tests\RunsSuites;

final class SnapshotTest extends TestCase
{
    use RunsSuites;

    public function testEveryChangeOfAWholeSuiteIsDrift(): void
    {
        $directory = $this->suite();
        $suite = Suite::load($directory);
        $before = Snapshot::take($suite);
        self::assertSame([], $before->drift(Selection::whole($suite)));

        self::write($directory, ['fixtures/Answer.php' => '<?php', 'fixtures/New.php' => '<?php', 'fixtures/README.md' => 'no fixture']);
        unlink($directory . '/support/functions.php');

        self::assertSame(
            [$directory . '/fixtures/Answer.php changed', $directory . '/support/functions.php was removed', $directory . '/fixtures/New.php appeared'],
            $before->drift(Selection::whole($suite)),
        );
    }

    public function testASuiteThatIsGoneIsDrift(): void
    {
        $directory = $this->suite();
        $suite = Suite::load($directory);
        $before = Snapshot::take($suite);
        unlink($directory . '/psalm.xml');

        self::assertSame([$directory . ' is not a suite: it needs psalm.xml and fixtures/.'], $before->drift(Selection::whole($suite)));
    }

    public function testAScopedRunIsAboutItsFixturesAndSupport(): void
    {
        $directory = $this->suite();
        $suite = Suite::load($directory);
        $before = Snapshot::take($suite);
        self::write($directory, ['fixtures/Answer.php' => '<?php', 'fixtures/Nested/New.php' => '<?php', 'support/New.php' => '<?php']);

        self::assertSame(
            [$directory . '/fixtures/Nested/New.php appeared', $directory . '/support/New.php appeared'],
            $before->drift(Selection::scoped($suite, [$directory . '/fixtures/Nested'])),
        );
        self::assertContains($directory . '/fixtures/Answer.php changed', $before->drift(Selection::scoped($suite, [$directory . '/fixtures/Nested']), $directory . '/fixtures/Answer.php'));
    }

    public function testAnIncludedPartOfTheConfigCounts(): void
    {
        $directory = $this->suite([
            'psalm.xml' => '<psalm xmlns:xi="http://www.w3.org/2001/XInclude"><xi:include href="part.xml"/></psalm>',
            'part.xml' => '<projectFiles/>',
        ]);
        $suite = Suite::load($directory);
        $before = Snapshot::take($suite);
        self::write($directory, ['part.xml' => '<projectFiles><directory name="fixtures"/></projectFiles>']);

        self::assertSame([$directory . '/psalm.xml changed'], $before->drift(Selection::whole($suite)));
    }
}
