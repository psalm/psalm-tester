<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Cli\Application;

/**
 * The skills in skills/, which agents of our users read: they have to load and to name what exists.
 */
final class AgentSkillTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSkills(): iterable
    {
        foreach ((array) \glob(self::ROOT . '/skills/*', \GLOB_ONLYDIR) as $skill) {
            yield \basename((string) $skill) => [(string) $skill];
        }
    }

    #[DataProvider('provideSkills')]
    public function testTheFrontmatter(string $skill): void
    {
        $contents = (string) \file_get_contents($skill . '/SKILL.md');

        self::assertSame(1, \preg_match('/\A---\n(.*?)\n---\n/s', $contents, $frontmatter));
        self::assertStringContainsString("name: " . \basename($skill) . "\n", $frontmatter[1]);
        self::assertMatchesRegularExpression('/^description: \S.{20,}$/m', $frontmatter[1]);
        // installers skip those
        self::assertStringNotContainsString('internal:', $frontmatter[1]);
    }

    #[DataProvider('provideSkills')]
    public function testWhatItNamesExists(string $skill): void
    {
        $contents = (string) \preg_replace('/\A---\n.*?\n---\n/s', '', (string) \file_get_contents($skill . '/SKILL.md'));
        \preg_match_all('~vendor/psalm/tester/([\w./-]*\w)~', $contents, $paths);
        \preg_match_all('~\]\((?!https?:|#)([^)#]+)~', $contents, $links);
        \preg_match_all('~vendor/bin/psalm-tester (\w+)((?: --[\w-]+)*)~', $contents, $calls, \PREG_SET_ORDER);

        foreach ($paths[1] as $path) {
            self::assertFileExists(self::ROOT . '/' . $path);
        }

        foreach ($links[1] as $link) {
            self::assertFileExists($skill . '/' . $link);
        }

        $application = new Application(self::ROOT);

        foreach ($calls as [, $command, $options]) {
            $definition = $application->find($command)->getDefinition();

            foreach (\array_filter(\explode(' --', $options)) as $option) {
                self::assertTrue($definition->hasOption($option), $command . ' has no --' . $option);
            }
        }
    }

    public function testTheyShipWithThePackage(): void
    {
        self::assertGreaterThan(1, \count([...self::provideSkills()]));
        self::assertDoesNotMatchRegularExpression('~^/?skills~m', (string) \file_get_contents(self::ROOT . '/.gitattributes'));
        // where llm/skills looks
        self::assertStringContainsString('"source": "skills"', (string) \file_get_contents(self::ROOT . '/composer.json'));
    }
}
