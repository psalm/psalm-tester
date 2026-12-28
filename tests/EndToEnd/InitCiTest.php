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

    #[TestWith(['{"require": {"php": "^8.2"}}', '8.2', '8.6'])]
    #[TestWith(['{"require": {"php": ">=8.3"}}', '8.3', '8.6'])]
    #[TestWith(['{"require": {"php": "~8.4.0 || ~8.3.0"}}', '8.3', '8.4'])]
    // the tester needs 8.2
    #[TestWith(['{"require": {"php": ">=7.4"}}', '8.2', '8.6'])]
    #[TestWith(['{"require": {"php": "~8.1.0 || ^8.3"}}', '8.3', '8.6'])]
    #[TestWith(['{"require": {"php": ">=8.2.27 <8.4"}}', '8.2', '8.3'])]
    #[TestWith(['{"require": {"php": "*"}}', '8.2', '8.6'])]
    #[TestWith(['{}', '8.2', '8.6'])]
    #[TestWith(['{"require": {"php": "^8.2"}, "conflict": {"php": "<8.3 || >=8.6"}}', '8.3', '8.5'])]
    // a conflict with some releases of a version leaves the others
    #[TestWith(['{"require": {"php": "^8.2"}, "conflict": {"php": "8.2.1 || 8.6.0"}}', '8.2', '8.6'])]
    // no version that it runs on
    #[TestWith(['{"require": {"php": "^7.4"}}', self::RUNNING, self::RUNNING])]
    #[TestWith(['{"require": {"php": "no version"}}', self::RUNNING, self::RUNNING])]
    // an installed package does not run on 8.6, and that another one needs 8.3 says nothing about its older versions
    #[TestWith(['{"require": {"php": "^8.2"}}', '8.2', '8.5', [['require' => ['php' => '>=8.3']], ['require' => ['php-64bit' => '~8.2.0 || ~8.3.0 || ~8.4.0 || ~8.5.0']]]])]
    #[TestWith(['{"require": {"php": "^8.2"}}', '8.2', '8.4', [['conflict' => ['php' => '>=8.5']]]])]
    public function testTheWorkflow(string $composer, string $lowest, string $highest, array $installed = []): void
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => $composer,
            'vendor/composer/installed.json' => json_encode(['packages' => $installed], JSON_THROW_ON_ERROR),
        ]);

        [$exitCode, $output, $error] = $this->command(['init-ci'], $root);

        self::assertSame([0, ''], [$exitCode, $error]);
        self::assertStringStartsWith("Wrote .github/workflows/psalm-tester.yml\n", $output);
        $workflow = self::workflow($root);
        self::assertSame(['psalm-tester', 'development'], array_keys($workflow['jobs']));
        self::assertArrayNotHasKey('env', $workflow);
        self::assertSame(['lowest' => $lowest, 'highest' => $highest], array_column($workflow['jobs']['psalm-tester']['strategy']['matrix']['include'], 'php', 'versions'));
        self::assertSame([
            'actions/checkout',
            'shivammathur/setup-php',
            'composer update --no-interaction --no-progress --prefer-stable ${{ matrix.update }}',
            'composer exec -- psalm-tester run',
        ], self::steps($workflow, 'psalm-tester'));
        // in no pull request, which it cannot block then
        self::assertSame("github.event_name != 'pull_request'", $workflow['jobs']['development']['if'] ?? null);
        self::assertSame(['package' => ['vimeo/psalm:7.x-dev']], $workflow['jobs']['development']['strategy']['matrix']);
        self::assertSame([
            'actions/checkout',
            'shivammathur/setup-php',
            'composer update --no-interaction --no-progress --prefer-stable --with=\'${{ matrix.package }}\'',
            'composer exec -- psalm-tester run',
        ], self::steps($workflow, 'development'));
    }

    /**
     * @param array<string, mixed> $package of the installed Psalm
     */
    #[TestWith([['version' => '8.1.0.0'], 'vimeo/psalm:8.x-dev'])]
    #[TestWith([['version' => '6.23.2.0'], 'vimeo/psalm:6.x-dev'])]
    #[TestWith([['version' => 'dev-master', 'aliases' => ['7.x-dev']], 'vimeo/psalm:7.x-dev'])]
    public function testAPluginThatPsalmRequires(array $package, string $branch): void
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => '{"name": "psalm/plugin-mockery"}',
            'vendor/autoload.php' => '',
            'vendor/composer/installed.php' => '<?php return ["versions" => ["vimeo/psalm" => ["install_path" => __DIR__ . "/../vimeo/psalm"] + ' . var_export($package, true) . ']];',
            'vendor/vimeo/psalm/composer.json' => '{"require": {"psalm/plugin-mockery": "^1.3.2"}}',
        ]);

        self::assertStringContainsString("\nPsalm requires this package, so COMPOSER_ROOT_VERSION is 1.x-dev there.", $this->command(['init-ci'], $root)[1]);
        $workflow = self::workflow($root);
        self::assertSame(['COMPOSER_ROOT_VERSION' => '1.x-dev'], $workflow['env'] ?? null);
        self::assertSame(['package' => [$branch]], $workflow['jobs']['development']['strategy']['matrix']);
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
        $cache = self::workflow($root)['jobs']['psalm-tester']['steps'][3]['with'] ?? [];
        $start = 'psalm-tester-${{ runner.os }}-${{ matrix.php }}-' . "\${{ hashFiles('composer.lock') }}-";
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

        self::assertSame(['pull_request' => null, 'workflow_dispatch' => null, 'schedule' => [['cron' => '0 3 * * *']], 'push' => ['branches' => ['main']]], $on);
    }

    public function testAWorkflowThatExistsIsKept(): void
    {
        $root = $this->directory();
        self::write($root, ['composer.json' => '{}', self::WORKFLOW => 'mine']);

        [$exitCode, $output, $error] = $this->command(['init-ci'], $root);

        self::assertStringContainsString('.github/workflows/psalm-tester.yml exists', $error);
        self::assertSame([1, '', 'mine'], [$exitCode, $output, file_get_contents($root . self::WORKFLOW)]);

        self::assertSame(0, $this->command(['init-ci', '--force'], $root)[0]);
        self::assertCount(4, self::steps(self::workflow($root), 'psalm-tester'));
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
     * @return array{env?: array, jobs: array<string, array{if?: string, strategy: array{matrix: array{include: list<array<string, string>>}}, steps: list<array{uses?: string, run?: string, with?: array}>}>}
     */
    private static function workflow(string $root): array
    {
        /** @var array{permissions: array, env?: array, jobs: array<string, array{if?: string, runs-on: string, strategy: array{matrix: array{include: list<array<string, string>>}}, steps: list<array{uses?: string, run?: string, with?: array}>}>} $workflow */
        $workflow = Yaml::parseFile($root . self::WORKFLOW);
        self::assertStringNotContainsString('__', (string) file_get_contents($root . self::WORKFLOW));
        self::assertSame(['contents' => 'read'], $workflow['permissions']);

        return $workflow;
    }

    /**
     * @param array{jobs: array<string, array{steps: list<array{uses?: string, run?: string}>}>} $workflow
     * @return list<string>
     */
    private static function steps(array $workflow, string $job): array
    {
        return array_map(static fn(array $step): string => $step['run'] ?? explode('@', $step['uses'] ?? '')[0], $workflow['jobs'][$job]['steps']);
    }
}
