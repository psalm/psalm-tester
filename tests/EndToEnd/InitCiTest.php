<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Tests\RunsCommands;
use Psalm\Tester\Tests\RunsSuites;
use Symfony\Component\Yaml\Yaml;

final class InitCiTest extends TestCase
{
    use RunsCommands;
    use RunsSuites;
    private const WORKFLOW = '/.github/workflows/psalm-tester.yml';
    private const RUNNING = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

    #[TestWith(['{"require": {"php": "^8.2"}}', '8.2'])]
    #[TestWith(['{"require": {"php": ">=8.3"}}', '8.3'])]
    #[TestWith(['{"require": {"php": "~8.4.0 || ~8.3.0"}}', '8.3'])]
    // the tester needs 8.2
    #[TestWith(['{"require": {"php": ">=7.4"}}', '8.2'])]
    #[TestWith(['{"require": {"php": "~8.1.0 || ^8.3"}}', '8.3'])]
    #[TestWith(['{"require": {"php": ">=8.2.27 <8.4"}}', '8.2'])]
    #[TestWith(['{"require": {"php": "*"}}', '8.2'])]
    // no version that it runs on
    #[TestWith(['{"require": {"php": "^7.4"}}', self::RUNNING])]
    #[TestWith(['{"require": {"php": "no version"}}', self::RUNNING])]
    #[TestWith(['{}', self::RUNNING])]
    public function testTheWorkflow(string $composer, string $php): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => $composer]);

        [$exitCode, $output, $error] = $this->command(['init-ci'], $root);

        self::assertSame([0, ''], [$exitCode, $error]);
        self::assertStringStartsWith("Wrote .github/workflows/psalm-tester.yml\n", $output);
        $steps = self::steps($root);
        self::assertSame(['actions/checkout', 'shivammathur/setup-php', 'composer install --no-interaction --no-progress --prefer-dist', 'composer exec -- psalm-tester run'], array_map(
            static fn(array $step): string => explode('@', (string) ($step['uses'] ?? $step['run'] ?? ''))[0],
            $steps,
        ));
        self::assertSame(['php-version' => $php, 'coverage' => 'none'], $steps[1]['with'] ?? null);
    }

    /**
     * The step is a comment, which has to be right when somebody makes it one.
     */
    public function testTheKeyOfTheCacheNamesTheSources(): void
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => '{"autoload": {"psr-4": {"A\\\": ["src/", "gone"]}, "files": ["it\'s.php"]}, "autoload-dev": {"psr-4": {"T\\\": "tests"}}}',
            'src/A.php' => '',
            "it's.php" => '',
            'stubs/a.phpstub' => '',
            'tests/T.php' => '',
        ]);

        self::assertSame(0, $this->command(['init-ci'], $root)[0]);

        $workflow = (string) file_get_contents($root . self::WORKFLOW);
        self::write($root, [self::WORKFLOW => (string) preg_replace_callback(
            '~^      # - uses: actions/cache.*?\n\n~ms',
            static fn(array $match): string => str_replace('      # ', '      ', $match[0]),
            $workflow,
        )]);
        $cache = self::steps($root)[3]['with'] ?? [];
        $start = 'psalm-tester-${{ runner.os }}-' . (version_compare(self::RUNNING, '8.2', '<') ? '8.2' : self::RUNNING) . "-\${{ hashFiles('composer.lock') }}-";
        $sources = "\${{ hashFiles('composer.json', 'src/**', 'it''s.php', 'stubs/**') }}-";
        self::assertSame([
            'path' => '~/.cache/psalm-tester',
            'key' => $start . $sources . '${{ github.run_id }}',
            'restore-keys' => $start . $sources . "\n" . $start . "\n",
        ], $cache);
    }

    public function testThePushIsRightOnceItIsNoComment(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => '{}']);
        self::assertSame(0, $this->command(['init-ci'], $root)[0]);
        $workflow = (string) file_get_contents($root . self::WORKFLOW);

        $on = Yaml::parse((string) preg_replace('~^  # (?= *(?:push:|branches:|- main))~m', '  ', $workflow))['on'] ?? null;

        self::assertSame(['pull_request' => null, 'push' => ['branches' => ['main']]], $on);
    }

    /**
     * Composer cannot install such a package in CI without knowing its version.
     *
     * @param list<string> $git
     */
    #[TestWith([['init -q -b trunk', 'symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/master'], 'psalm/plugin-acme', 'dev-master'])]
    #[TestWith([['init -q -b trunk'], 'psalm/plugin-acme', 'dev-trunk'])]
    #[TestWith([[], 'psalm/plugin-acme', 'dev-main'])]
    #[TestWith([['init -q -b trunk'], 'acme/plugin', null])]
    public function testTheRootVersionOfAPackageThatPsalmRequires(array $git, string $package, ?string $expected): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => '{"name": "' . $package . '"}', 'vendor/vimeo/psalm/composer.json' => '{"require": {"psalm/plugin-acme": "^1.3"}}']);

        foreach ($git as $command) {
            exec('git -C ' . escapeshellarg($root) . ' ' . $command);
        }

        self::assertSame(0, $this->command(['init-ci'], $root)[0]);
        $workflow = Yaml::parseFile($root . self::WORKFLOW);
        self::assertSame($expected === null ? null : ['COMPOSER_ROOT_VERSION' => $expected], $workflow['jobs']['psalm-tester']['env'] ?? null);
        self::assertCount(4, self::steps($root));
    }

    public function testAWorkflowThatExistsIsKept(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => '{}', self::WORKFLOW => 'mine']);

        [$exitCode, $output, $error] = $this->command(['init-ci'], $root);

        self::assertStringContainsString('.github/workflows/psalm-tester.yml exists', $error);
        self::assertSame([1, '', 'mine'], [$exitCode, $output, file_get_contents($root . self::WORKFLOW)]);

        self::assertSame(0, $this->command(['init-ci', '--force'], $root)[0]);
        self::assertCount(4, self::steps($root));
    }

    public function testInitNamesItOnlyWithoutAWorkflow(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => '{}', '.github/workflows/tests.yaml' => 'run: phpunit']);
        self::assertStringContainsString('psalm-tester init-ci', $this->command(['init'], $root)[1]);

        $root = $this->directory();
        self::write($root, ['composer.json' => '{}', '.github/workflows/tests.yaml' => 'run: vendor/bin/psalm-tester run']);
        self::assertStringNotContainsString('init-ci', $this->command(['init'], $root)[1]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function steps(string $root): array
    {
        /** @var array{permissions: array, jobs: array{psalm-tester: array{runs-on: string, steps: list<array<string, mixed>>}}} $workflow */
        $workflow = Yaml::parseFile($root . self::WORKFLOW);
        self::assertArrayHasKey('pull_request', (array) ($workflow['on'] ?? null));
        self::assertSame(['contents' => 'read'], $workflow['permissions']);
        self::assertSame('ubuntu-latest', $workflow['jobs']['psalm-tester']['runs-on']);

        return $workflow['jobs']['psalm-tester']['steps'];
    }
}
