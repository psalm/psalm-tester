<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Project;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteConfig;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Version\RootVersion;
use Psalm\Tester\Version\Versions;

/**
 * The versions that a report shows, and the one that a checkout takes.
 */
final class VersionsTest extends TestCase
{
    use RunsSuites;

    public function testTheVersionsOfARun(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => <<<'JSON'
            {
                "require": {"php": "^8.2", "vimeo/psalm": "^7.54"},
                "require-dev": {"acme/library": "^1.0", "acme/tool": "^1.0", "acme/replaced": "*", "acme/missing": "*"},
                "conflict": {"acme/library": "<1.0", "acme/other": "<2"}
            }
            JSON]);
        $suite = new Suite('/s', new SuiteConfig('/s/psalm.xml', ''), ['/s/a.php'], []);
        $heads = ['/s/a.php' => FixtureHead::parse("<?php\n// psalm-tester: requires acme/indirect ^3\n// psalm-tester: requires php ^8.2\n")];
        $plan = new RunPlan(Selection::whole($suite), new Snapshot([], ''), $heads, ['/s/a.php'], [], []);

        $versions = Versions::of(new Project($root), [
            'vimeo/psalm' => ['pretty_version' => 'dev-master', 'reference' => '39c83fe39c3a25e2'],
            'acme/library' => ['pretty_version' => 'v1.2.0', 'reference' => 'abcdef'],
            'acme/tool' => ['pretty_version' => '1.0.1'],
            'acme/indirect' => ['pretty_version' => '3.0.0'],
            'acme/unrelated' => ['pretty_version' => '1.0.0'],
            'acme/replaced' => ['replaced' => ['v1.2.0'], 'provided' => ['1.0']],
        ], '7.x-dev', [$plan]);

        self::assertSame(PHP_VERSION, $versions->php);
        self::assertSame(['acme/indirect' => '3.0.0', 'acme/library' => 'v1.2.0', 'acme/replaced' => 'v1.2.0 || 1.0', 'acme/tool' => '1.0.1', 'vimeo/psalm' => 'dev-master@39c83fe'], $versions->packages);
        self::assertSame(['acme/indirect', 'acme/library'], $versions->named);
        self::assertSame(['vimeo/psalm' => '7.54.0'], Versions::of(new Project($root), [], '7.54.0', [$plan])->packages);
    }

    /**
     * @param list<string> $aliases
     */
    #[TestWith(['^4.22.7', [], '4.x-dev'])]
    #[TestWith(['^0.21 || ^0.22 || ^1.0', [], '1.x-dev'])]
    #[TestWith(['^0.22', [], '0.22.x-dev'])]
    #[TestWith(['^1.3.2', ['1.4.x-dev'], '1.4.x-dev'])]
    // the branch of the next major version
    #[TestWith(['^4.22.7', ['5.x-dev'], '4.x-dev'])]
    #[TestWith(['1.2.3', [], null])]
    #[TestWith(['nonsense!', [], null])]
    public function testTheVersionOfACheckout(string $constraint, array $aliases, ?string $expected): void
    {
        self::assertSame($expected, RootVersion::satisfying($constraint, $aliases));
    }
}
