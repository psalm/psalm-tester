<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Report\GithubReporter;
use Psalm\Tester\Report\JsonReporter;
use Psalm\Tester\Report\JunitReporter;
use Psalm\Tester\Report\TextReporter;
use Psalm\Tester\RunResult;
use Psalm\Tester\Suite\FixtureHead;
use Psalm\Tester\Suite\Selection;
use Psalm\Tester\Suite\Snapshot;
use Psalm\Tester\Suite\Suite;
use Psalm\Tester\Suite\SuiteConfig;
use Psalm\Tester\Verdict\FileResult;
use Psalm\Tester\Verdict\Finding;
use Psalm\Tester\Verdict\SuiteResult;
use Psalm\Tester\Verdict\Verdict;
use Psalm\Tester\Version\Versions;

final class ReporterTest extends TestCase
{
    /**
     * @param list<SuiteResult> $suites
     */
    #[DataProvider('provideTextCases')]
    public function testText(array $suites, string $expected, bool $isVerbose = false): void
    {
        $text = (new TextReporter($isVerbose))->render(new RunResult('/p', '7.54.0', $suites));

        self::assertSame($expected, (string) preg_replace('/^psalm-tester \S+,/', 'psalm-tester,', $text));
    }

    /**
     * @return iterable<string, array{0: list<SuiteResult>, 1: string, 2?: bool}>
     */
    public static function provideTextCases(): iterable
    {
        $wrong = new Finding('assert_type', Verdict::Fail, 'expected string, Psalm inferred int', 3, 2);

        yield 'a wrong type' => [
            [
                self::suite('a', ["<?php\n\n\tassertType('string', \$cents);\n" => [$wrong], '<?php' => []]),
                ...array_map(static fn(string $name): SuiteResult => self::suite($name, ['<?php' => []]), ['b', 'c', 'd', 'e']),
            ],
            <<<TXT
                psalm-tester, Psalm 7.54.0, 5 suites, 6 fixtures

                FAIL  a/fixtures/0.php
                      What it is about
                  a/fixtures/0.php:3:2
                    3 | \tassertType('string', \$cents);
                      | \t^ expected string, Psalm inferred int

                a  1 passed, 1 failed  0.3 s
                (4 more suites passed)

                FAILED: 5 passed, 1 failed. Exit code 2.

                TXT,
        ];

        $code = "<?php\n\nf(); // error: A \"not defined\"\n";

        yield 'another message is one mistake' => [
            [self::suite('a', [$code => [
                new Finding('unexpected_issue', Verdict::Fail, 'unexpected A: x is unknown', 3, 1, ['type' => 'A', 'issue_message' => 'x is unknown']),
                new Finding('unexpected_issue', Verdict::Fail, 'unexpected B: y', 3, 1, ['type' => 'B', 'issue_message' => 'y']),
                new Finding('missing_issue', Verdict::Fail, 'no A', 3, 6, ['type' => 'A', 'text' => 'not defined', 'expected_line' => 3]),
            ]])],
            <<<'TXT'
                psalm-tester, Psalm 7.54.0, 1 suite, 1 fixture

                FAIL  a/fixtures/0.php
                      What it is about
                  a/fixtures/0.php:3:1
                    3 | f(); // error: A "not defined"
                      | ^ unexpected B: y
                  a/fixtures/0.php:3:6
                    3 | f(); // error: A "not defined"
                      |      ^ the message differs: expected a part "not defined", Psalm reported "x is unknown"

                a  0 passed, 1 failed  0.3 s

                FAILED: 0 passed, 1 failed. Exit code 2.

                TXT,
        ];

        yield 'a run that proved nothing says so once' => [
            [self::suite(
                'a',
                ['<?php' => [new Finding('nothing_proved', Verdict::Unchecked, 'nothing')], '<?php ' => [new Finding('nothing_proved', Verdict::Unchecked, 'nothing')]],
                [new Finding('no_evidence', Verdict::Unchecked, "Psalm crashed\nwith a trace")],
            )],
            <<<'TXT'
                psalm-tester, Psalm 7.54.0, 1 suite, 2 fixtures

                UNCHECKED  a
                  Psalm crashed
                  with a trace

                a  0 passed, 2 unchecked  0.3 s

                NOT CHECKED: 0 passed, 2 unchecked. Exit code 255: what was not checked is not known to pass.

                TXT,
        ];

        $outside = static fn(string $file, int $line): Finding => new Finding('issue_outside', Verdict::Fail, 'A: b', $line, 1, ['file' => $file, 'type' => 'A']);

        yield 'errors outside the suite are grouped' => [
            [self::suite('a', ['<?php' => []], [$outside('/p/src/A.php', 1), $outside('/p/vendor/x/y/A.php', 2), $outside('/p/vendor/x/y/B.php', 3)])],
            <<<'TXT'
                psalm-tester, Psalm 7.54.0, 1 suite, 1 fixture

                FAIL  a
                  Errors outside the files of the suite:
                  vendor/x/y/A.php:2: A: b (and 1 more of this type in vendor/x/y)
                  src/A.php:1: A: b

                a  1 passed  0.3 s

                FAILED: 1 passed. Exit code 2.

                TXT,
        ];

        yield 'a scoped run with a skip and an info' => [
            [self::suite(
                'a',
                ['<?php' => [new Finding('unexpected_info', null, 'info: A: b', 1, 1)], '<?php ' => [new Finding('skipped', Verdict::Skipped, 'requires x', 2)], '<?php  ' => []],
                scope: ['0', '1'],
            )],
            <<<'TXT'
                psalm-tester, Psalm 7.54.0, scoped: 2 of 3 fixtures of a

                a  1 passed, 1 skipped  0.3 s
                  1 skipped: requires x

                OK (scoped): 1 passed, 1 skipped. 1 fixture was not analysed: run `vendor/bin/psalm-tester run a` before pushing.
                Exit code 0.

                TXT,
        ];
    }

    public function testVerboseShowsInfosAndPasses(): void
    {
        $result = new RunResult('/p', '7.54.0', [self::suite('a', ['<?php f();' => [new Finding('unexpected_info', null, 'info: A: b', 1, 7)], '<?php' => []])]);
        $text = (new TextReporter(true))->render($result);

        self::assertStringContainsString("PASS  a/fixtures/0.php\n", $text);
        self::assertStringContainsString("    1 | <?php f();\n      |       ^ info: A: b\n", $text);
        self::assertStringContainsString("PASS  a/fixtures/1.php\n", $text);
    }

    public function testControlCharactersAreShown(): void
    {
        $result = new RunResult('/p', '7.54.0', [self::suite('a', [
            "<?php // \e[8m\u{9b}8m \x9b8m é\u{45b}\tx\r" => [new Finding('unexpected_issue', Verdict::Fail, "A: \e[1A\x7f\0", 1, 7)],
        ], [new Finding('no_evidence', Verdict::Unchecked, "Psalm crashed\n\e[2K\rOK")])]);
        $text = (new TextReporter())->render($result);

        self::assertSame(0, preg_match('/(?![\n\t])\p{Cc}/u', $text));
        self::assertStringContainsString("    1 | <?php // \\x1B[8m\\u{9B}8m \\x9B8m é\u{45b}\tx\n", $text);
        self::assertStringContainsString('A: \x1B[1A\x7F\x00', $text);
        self::assertStringContainsString("Psalm crashed\n  \\x1B[2K\\x0DOK\n", $text);
    }

    public function testTheMarkIsUnderItsColumnAfterControlCharacters(): void
    {
        $result = new RunResult('/p', '7.54.0', [self::suite('a', ["<?php /* \e */ f();" => [new Finding('unexpected_issue', Verdict::Fail, 'A: b', 1, 15)]])]);

        self::assertStringContainsString("    1 | <?php /* \\x1B */ f();\n      |                  ^ A: b\n", (new TextReporter())->render($result));
    }

    /**
     * Bytes that look like the start of a UTF-8 character and are none.
     */
    #[TestWith(["\xED\xA0\x9B", "\xED\xA0\\x9B"])]
    #[TestWith(["\xF4\x90\x80\x9B", "\xF4\\x90\\x80\\x9B"])]
    #[TestWith(["\xFF", "\xFF"])]
    public function testInvalidUtf8BeforeTheColumn(string $bytes, string $shown): void
    {
        $source = '<?php /* ' . $bytes . ' */ f();';
        $result = new RunResult('/p', '7.54.0', [self::suite('a', [$source => [new Finding('unexpected_issue', Verdict::Fail, 'A: b', 1, 1 + (int) strpos($source, 'f()'))]])]);

        self::assertStringContainsString('    1 | <?php /* ' . $shown . " */ f();\n      | " . str_repeat(' ', \strlen('<?php /* ' . $shown . ' */ ')) . "^ A: b\n", (new TextReporter())->render($result));
    }

    public function testGithub(): void
    {
        $result = new RunResult('/p', '7.54.0', [self::suite('a', [
            "<?php\n::error::from a fixture" => [
                new Finding('unexpected_issue', Verdict::Fail, "100% wrong:\r\nsee, there", 2, 7),
                new Finding('unexpected_info', null, 'an info', 2, 7),
            ],
            '<?php' => [new Finding('nothing_proved', Verdict::Unchecked, 'nothing')],
        ], [
            new Finding('no_evidence', Verdict::Unchecked, "Psalm crashed\n::error::from Psalm"),
            new Finding('issue_outside', Verdict::Fail, 'A: b', 7, 1, ['file' => "/p/src/100%: A,1\r\n.php", 'type' => 'A']),
        ])]);
        $text = (new TextReporter())->render($result);
        $token = hash('xxh128', $text);

        self::assertSame(
            "::stop-commands::{$token}\n{$text}::{$token}::\n"
            . "::error file=a/psalm.xml::Psalm crashed%0A::error::from Psalm\n"
            . "::error file=src/100%25%3A A%2C1%0D%0A.php,line=7,col=1::A: b\n"
            . "::error file=a/fixtures/0.php,line=2,col=7::100%25 wrong:%0D%0Asee, there\n",
            (new GithubReporter(new TextReporter()))->render($result),
        );
    }

    public function testJunit(): void
    {
        $result = new RunResult('/p', '7.54.0', [
            self::suite('a', [
                '<?php' => [],
                '<?php ' => [new Finding('skipped', Verdict::Skipped, 'requires x', 2)],
                '<?php  ' => [new Finding('assert_type', Verdict::Fail, 'expected "a<b>"', 3, 2), new Finding('malformed_marker', Verdict::Fail, "bad \x01\xFF byte", 4, 2)],
                '<?php   ' => [new Finding('assert_type', Verdict::Fail, 'x', 3), new Finding('assert_type_not_analysed', Verdict::Unchecked, 'y', 4)],
            ]),
            self::suite('b', ['<?php' => [new Finding('nothing_proved', Verdict::Unchecked, 'The run proved nothing')], '<?php ' => [new Finding('nothing_proved', Verdict::Unchecked, 'The run proved nothing'), new Finding('malformed_directive', Verdict::Fail, 'z', 2)]], [new Finding('no_evidence', Verdict::Unchecked, 'Psalm crashed')]),
        ]);

        self::assertSame(<<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="a" tests="4" failures="1" errors="1" skipped="1" time="0.310">
                <testcase name="a/fixtures/0.php" classname="a" file="a/fixtures/0.php"/>
                <testcase name="a/fixtures/1.php" classname="a" file="a/fixtures/1.php">
                  <skipped message="a/fixtures/1.php:2: requires x"/>
                </testcase>
                <testcase name="a/fixtures/2.php" classname="a" file="a/fixtures/2.php">
                  <failure message="a/fixtures/2.php:3: expected &quot;a&lt;b&gt;&quot;" type="fail">a/fixtures/2.php:3: expected "a&lt;b&gt;"
            a/fixtures/2.php:4: bad \u{FFFD}\u{FFFD} byte</failure>
                </testcase>
                <testcase name="a/fixtures/3.php" classname="a" file="a/fixtures/3.php">
                  <error message="a/fixtures/3.php:3: x" type="unchecked">a/fixtures/3.php:3: x
            a/fixtures/3.php:4: y</error>
                </testcase>
              </testsuite>
              <testsuite name="b" tests="3" failures="0" errors="3" skipped="0" time="0.310">
                <testcase name="b" classname="b" file="b">
                  <error message="b: Psalm crashed" type="unchecked">b: Psalm crashed</error>
                </testcase>
                <testcase name="b/fixtures/0.php" classname="b" file="b/fixtures/0.php">
                  <error message="b/fixtures/0.php: The run proved nothing" type="unchecked">b/fixtures/0.php: The run proved nothing</error>
                </testcase>
                <testcase name="b/fixtures/1.php" classname="b" file="b/fixtures/1.php">
                  <error message="b/fixtures/1.php:2: z" type="unchecked">b/fixtures/1.php:2: z</error>
                </testcase>
              </testsuite>
            </testsuites>

            XML, (new JunitReporter())->render($result));
    }

    /** The parts a program reads, whose change needs a new version of the report. */
    /**
     * They change no verdict, so they have to be seen without -v.
     */
    public function testWhatNothingReadIsShown(): void
    {
        $note = static fn(string $file, ?int $line, string $message): Finding => new Finding('unread', null, $message, $line, data: ['file' => $file]);
        $unread = [$note('/p/a/A.php', null, 'Nothing reads this'), $note('/p/a/fixtures/0.php', 3, 'No marker'), $note('/p/a/fixtures/0.php', 5, 'No marker')];
        $result = new RunResult('/p', '7.54.0', [self::suite('a', ['<?php' => []])], unread: $unread);

        self::assertStringContainsString(<<<'TXT'
            a  1 passed  0.3 s

            NOTE  These look like expectations, and nothing checked them. The exit code does not count them.
              Nothing reads this:
                a/A.php
              No marker:
                a/fixtures/0.php:3
                a/fixtures/0.php:5

            OK: 1 passed. Exit code 0.
            TXT, (new TextReporter())->render($result));
        self::assertStringContainsString("::warning file=a/A.php::Nothing reads this\n::warning file=a/fixtures/0.php,line=3::No marker\n", (new GithubReporter(new TextReporter()))->render($result));
        self::assertStringContainsString("... and 5 more: see --format=json\n", (new TextReporter())->render(new RunResult('/p', '7.54.0', $result->suites, unread: [...$unread, ...$unread, ...$unread, ...$unread, ...$unread])));
        /** @var array{unread: list<array>} $json */
        $json = json_decode((new JsonReporter())->render($result), true);
        self::assertSame(['kind' => 'unread', 'file' => 'a/fixtures/0.php', 'line' => 3, 'message' => 'No marker'], $json['unread'][1]);
    }

    public function testJson(): void
    {
        $result = new RunResult('/p', '7.54.0', [self::suite('a', [
            '<?php' => [new Finding('assert_type', Verdict::Fail, 'expected int, Psalm inferred 1', 3, 2, ['verdict' => 'different', 'expected' => 'int', 'actual' => '1'])],
        ], [new Finding('issue_outside', Verdict::Fail, 'A: b', 7, 1, ['file' => '/p/src/A.php', 'type' => 'A'])])]);

        self::assertSame([
            'version' => 1,
            'exit' => 2,
            'versions' => null,
            'suites' => [[
                'suite' => 'a',
                'psalm' => '7.54.0@1',
                'producer' => 'native',
                'verdict' => 'fail',
                'exit' => 2,
                'scope' => null,
                'problems' => [['verdict' => 'fail', 'kind' => 'issue_outside', 'file' => 'src/A.php', 'line' => 7, 'message' => 'A: b']],
                'issues' => [],
                'notes' => [],
                'files' => [[
                    'file' => 'a/fixtures/0.php',
                    'kind' => 'fixture',
                    'title' => 'What it is about',
                    'description' => '',
                    'verdict' => 'fail',
                    'displayed' => true,
                    'reasons' => ['a/fixtures/0.php:3: expected int, Psalm inferred 1'],
                    'notes' => [],
                    'details' => [[
                        'file' => 'a/fixtures/0.php',
                        'kind' => 'assert_type',
                        'line' => 3,
                        'column' => 2,
                        'message' => 'expected int, Psalm inferred 1',
                        'verdict' => 'different',
                        'expected' => 'int',
                        'actual' => '1',
                    ]],
                ]],
            ]],
            'unread' => [],
        ], json_decode((new JsonReporter())->render($result), true));
    }

    public function testEveryReportShowsTheVersions(): void
    {
        $result = new RunResult(
            '/p',
            '7.54.0',
            [self::suite('a', ['<?php' => []])],
            versions: new Versions('8.5.1', ['acme/a' => '1.0', 'acme/b' => '1.0', 'acme/dev' => '2.0', 'mockery/mockery' => '1.6.x-dev@0123456', 'vimeo/psalm' => '7.54.0'], ['acme/a', 'acme/b', 'mockery/mockery']),
        );

        self::assertSame(<<<'TXT'
            psalm-tester, Psalm 7.54.0, PHP 8.5.1, 1 suite, 1 fixture
            With acme/{a, b} 1.0, mockery/mockery 1.6.x-dev@0123456

            a  1 passed  0.3 s

            OK: 1 passed. Exit code 0.

            TXT, (string) preg_replace('/^psalm-tester \S+,/', 'psalm-tester,', (new TextReporter())->render($result)));

        /** @var array<string, mixed> $json */
        $json = json_decode((new JsonReporter())->render($result), true);
        self::assertSame(
            ['php' => '8.5.1', 'packages' => ['acme/a' => '1.0', 'acme/b' => '1.0', 'acme/dev' => '2.0', 'mockery/mockery' => '1.6.x-dev@0123456', 'vimeo/psalm' => '7.54.0']],
            $json['versions'],
        );

        self::assertSame(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="a" tests="1" failures="0" errors="0" skipped="0" time="0.310">
                <properties>
                  <property name="php" value="8.5.1"/>
                  <property name="acme/a" value="1.0"/>
                  <property name="acme/b" value="1.0"/>
                  <property name="acme/dev" value="2.0"/>
                  <property name="mockery/mockery" value="1.6.x-dev@0123456"/>
                  <property name="vimeo/psalm" value="7.54.0"/>
                </properties>
                <testcase name="a/fixtures/0.php" classname="a" file="a/fixtures/0.php"/>
              </testsuite>
            </testsuites>

            XML, (new JunitReporter())->render($result));
    }

    /**
     * @param non-empty-array<string, list<Finding>> $fixtures contents => findings; named by their number
     * @param list<Finding> $problems
     * @param ?list<string> $scope
     */
    private static function suite(string $name, array $fixtures, array $problems = [], ?array $scope = null): SuiteResult
    {
        $directory = '/p/' . $name;
        $paths = array_map(static fn(int $i): string => $directory . '/fixtures/' . $i . '.php', range(0, \count($fixtures) - 1));
        $suite = new Suite($directory, new SuiteConfig($directory . '/psalm.xml', ''), $paths, []);
        $selection = $scope === null ? Selection::whole($suite) : Selection::scoped($suite, array_map(static fn(string $i): string => $directory . '/fixtures/' . $i . '.php', $scope));
        $skipped = [];
        $files = [];

        foreach (array_values($fixtures) as $i => $findings) {
            if (\in_array($paths[$i], $selection->fixtures, true)) {
                $files[] = new FileResult($paths[$i], false, new FixtureHead('What it is about'), $findings);
            }

            if (($findings[0]->kind ?? '') === 'skipped') {
                $skipped[$paths[$i]] = ['reason' => $findings[0]->message, 'line' => 2];
            }
        }

        $plan = new RunPlan($selection, new Snapshot(array_combine($paths, array_keys($fixtures)), ''), [], $selection->fixtures, $skipped, array_fill_keys(array_diff($paths, $selection->fixtures), true));

        return new SuiteResult($plan, new Receipt('7.54.0@1', 0, [], [], [], [], null), 'native', $files, $problems, seconds: 0.31);
    }
}
