<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests;

/**
 * What a run has to say about good and broken suites. EndToEnd\SuiteCasesTest runs the installed Psalm on them,
 * Unit\RecordedRunTest replays what Psalm 7 left (tests/recorded, written by tests/record.php).
 */
final class SuiteCases
{
    private const USE = "<?php\nuse function Psalm\\Testing\\assertType;\n";

    /**
     * @return iterable<string, array{SuiteCase}>
     */
    public static function all(): iterable
    {
        foreach ([...self::passing(), ...self::failing(), ...self::unchecked(), ...self::skipping(), ...self::scoped()] as $name => $case) {
            yield $name => [$case];
        }
    }

    /**
     * @return iterable<string, SuiteCase>
     */
    private static function passing(): iterable
    {
        yield 'the example suite' => new SuiteCase([], 0);

        yield 'an alias, named arguments and the returned value' => new SuiteCase([
            'fixtures/A.php' => "<?php\nuse function Psalm\\Testing\\assertType as same;\nsame(value: example_answer(), expected: '42');\n\$one = same('1', 1);\nsame('1', \$one);\n",
        ], 0);

        yield 'a loop' => new SuiteCase(['fixtures/A.php' => self::loop('int|null')], 0);

        yield 'a trait two classes use' => new SuiteCase(['fixtures/A.php' => self::traitOf('int')], 0);

        yield 'errors inside a docblock' => new SuiteCase([
            'fixtures/A.php' => "<?php\ninterface Documented {\n    // error: UndefinedDocblockClass \"Missing\", UndefinedDocblockClass \"Other\"\n    /**\n     * @param Missing \$a\n     * @return Other\n     */\n    public function a(\$a);\n}\n",
        ], 0);

        yield 'a suite with taint analysis' => new SuiteCase([
            'psalm.xml' => self::config('', 'runTaintAnalysis="true"'),
            'fixtures/A.php' => self::USE . "assertType('42', example_answer());\n\$name = \$_GET['name'] ?? null;\necho is_string(\$name) ? \$name : ''; // error: TaintedHtml, TaintedTextWithQuotes\n",
            'fixtures/Forbidden.php' => "<?php\n",
        ], 0);

        // the example suite has a marker for an error that is no taint
        yield 'a marker for another error in a taint analysis' => new SuiteCase(['psalm.xml' => self::config('', 'runTaintAnalysis="true"')], 0);

        yield 'comments that look like markers' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$_ = example_answer(); // not allowed, error: ExampleForbiddenCall\n\$_ = example_answer(); // expect: InvalidArgument\n"],
            0,
            ['note: unread_comment A.php@2', 'note: unread_comment A.php@3'],
        );

        yield 'files with expectations that nothing reads' => new SuiteCase(
            [
                'psalm.xml' => self::config('<directory name="shared"/>'),
                'shared/More.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
                'Beside.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
                'fixtures/A.inc' => self::USE . "assertType('int', 1);\n",
                'fixtures/data.inc' => "<?php return '// error: ExampleForbiddenCall';",
            ],
            0,
            ['note: unread_file Beside.php', 'note: unread_file A.inc'],
        );

        yield 'a marker in another project file' => new SuiteCase([
            'psalm.xml' => self::config('<file name="Extra.php"/>'),
            'Extra.php' => self::USE . "assertType('42', example_answer());\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
        ], 0);

        yield 'witnesses with reportInfo="false"' => new SuiteCase(
            ['psalm.xml' => self::config('', 'reportInfo="false"'), 'fixtures/A.php' => self::loop('int|null')],
            0,
        );

        yield 'fixtures that are no PHP' => new SuiteCase([
            'psalm.xml' => self::config('', '', '<fileExtensions><extension name=".php"/><extension name=".html"/></fileExtensions>'),
            'fixtures/Empty.php' => '',
            'fixtures/Html.php' => "<p>assertType() finds an error: the type</p>\n<code>assertType('int', 1)</code>\n",
            'fixtures/Echo.php' => "<p><?= 'a template' ?></p>\n",
            'fixtures/Page.html' => "<p>A template</p>\n",
        ], 0);

        yield 'other functions with the name assertType' => new SuiteCase([
            'support/more.php' => "<?php\nnamespace Lib;\n/** @psalm-assert int \$value */\nfunction assertType(mixed \$value): void { if (!is_int(\$value)) { throw new \\Exception(); } }\n",
            'fixtures/Function.php' => "<?php\nnamespace A;\nfunction assertType(string \$type): string { return \$type; }\n\$_ = assertType('int');\n",
            'fixtures/Method.php' => "<?php\nfinal class B {\n    public function assertType(string \$type): string { return \$type; }\n}\n\$_ = (new B())->assertType('int');\n",
            'fixtures/Support.php' => self::USE . "/** @var mixed \$a */\n\$a = \$GLOBALS['a'] ?? null;\n\\Lib\\assertType(\$a);\nassertType('int', \$a);\n",
            'fixtures/Text.php' => "<?php\n// \\PHPStan\\Testing\\assertType('int', 1);\necho \"assertType('int', 1); // error: InvalidArgument\", '\\PHPStan\\Testing\\assertType(1)';\n",
        ], 0);

        yield 'an unknown function of PHPStan that a comment expects' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$_ = \\PHPStan\\Testing\\assertType('int', 1); // error: UndefinedFunction\n"],
            0,
        );
    }

    /**
     * @return iterable<string, SuiteCase>
     */
    private static function failing(): iterable
    {
        yield 'a wrong type' => new SuiteCase(['fixtures/A.php' => self::USE . "assertType('int', example_answer());\n"], 2, ['fail fixtures/A.php: assert_type@3']);

        yield 'a missing error' => new SuiteCase(['fixtures/A.php' => "<?php\n\$_ = example_answer(); // error: ExampleForbiddenCall\n"], 2, ['fail fixtures/A.php: missing_issue@2']);

        yield 'an extra error' => new SuiteCase(['fixtures/A.php' => "<?php\n\$_ = example_forbidden();\n"], 2, ['fail fixtures/A.php: unexpected_issue@2']);

        yield 'an extra error in a taint analysis' => new SuiteCase(
            ['psalm.xml' => self::config('', 'runTaintAnalysis="true"'), 'fixtures/A.php' => "<?php\n\$_ = example_forbidden();\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@2'],
        );

        // Psalm 6 stops at such an error, Psalm 7 goes on
        yield 'an extra error after an expected one' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$a = null;\n\$a->b(); // error: NullReference\n\$_ = example_forbidden();\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@4'],
            onPsalm6: [255, ['unchecked fixtures/A.php: code_not_analysed@4']],
        );

        yield 'an extra error in a function that an error hides' => new SuiteCase(
            ['fixtures/A.php' => "<?php\nforeach (null as \$_) { // error: NullIterator\n    function f(): void { example_forbidden(); }\n}\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@3'],
            onPsalm6: [255, ['unchecked fixtures/A.php: code_not_analysed@3']],
        );

        yield 'a second error of a line' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$_ = example_forbidden() + example_forbidden(); // error: ExampleForbiddenCall\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@2'],
        );

        yield 'another message' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall \"may be called\"\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@2, missing_issue@2'],
        );

        yield 'a malformed marker' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall must not\n\$_ = example_forbidden(); /* error: ExampleForbiddenCall */\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@2, malformed_marker@2, unexpected_issue@3, malformed_marker@3'],
        );

        yield 'near misses of a marker, where nothing is reported' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$_ = example_answer(); // error@-1: ExampleForbiddenCall\n\$_ = example_answer(); // eror: ExampleForbiddenCall\n/**\n * error: ExampleForbiddenCall\n */\n\$_ = example_answer();\n"],
            2,
            ['fail fixtures/A.php: malformed_marker@2, malformed_marker@3, malformed_marker@4'],
        );

        yield 'a marker for an info' => new SuiteCase(
            [
                'psalm.xml' => self::config('', '', '<issueHandlers><PluginIssue name="ExampleForbiddenCall" errorLevel="info"/></issueHandlers>'),
                'fixtures/Forbidden.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
            ],
            2,
            ['fail fixtures/Forbidden.php: unexpected_info@2, missing_issue@2'],
        );

        yield 'placeholders' => new SuiteCase(
            ['fixtures/A.php' => self::USE . "assertType('?', example_answer());\n\$_ = example_forbidden(); // error: ?\n"],
            2,
            ['fail fixtures/A.php: placeholder_assert_type@3, unexpected_issue@4, placeholder_marker@4'],
        );

        yield 'expectations outside of PHP' => new SuiteCase(
            [
                'fixtures/Call.php' => "use function Psalm\\Testing\\assertType;\nassertType('int', example_answer());\n",
                'fixtures/Closed.php' => "<?php\n\$_ = example_answer(); ?>\n\$_ = example_answer(); // error: ExampleForbiddenCall\n",
                'fixtures/Halted.php' => self::USE . "assertType('42', example_answer());\n__halt_compiler();\nassertType('int', example_answer());\n",
                'fixtures/Marker.php' => "\$_ = example_answer(); // error: ExampleForbiddenCall\n",
            ],
            2,
            [
                'fail fixtures/Call.php: expectation_in_text@2',
                'fail fixtures/Closed.php: expectation_in_text@3',
                'fail fixtures/Halted.php: expectation_in_text@5',
                'fail fixtures/Marker.php: expectation_in_text@1',
            ],
        );

        // whatever makes them known to Psalm
        foreach (['a stub' => self::config('', '', '<stubs><file name="phpstan.php"/></stubs>'), 'the autoloader' => self::config('', 'autoloader="phpstan.php"')] as $by => $config) {
            yield 'functions of PHPStan that Psalm knows by ' . $by => new SuiteCase(
                [
                    'psalm.xml' => $config,
                    'phpstan.php' => "<?php\nnamespace PHPStan\\Testing;\nfunction assertType(string \$type, mixed \$value): mixed { return [\$type, \$value]; }\nfunction assertNativeType(string \$type, mixed \$value): mixed { return [\$type, \$value]; }\n",
                    'fixtures/A.php' => "<?php\nuse function PHPStan\\Testing\\assertType;\nassertType('string', example_answer());\n\\PHPStan\\Testing\\assertNativeType('string', example_answer());\n",
                    'fixtures/Beside.php' => self::USE . "assertType('42', example_answer());\n\\PHPStan\\Testing\\assertType('string', example_answer());\n",
                ],
                2,
                ['fail fixtures/A.php: phpstan_call@3, phpstan_call@4', 'fail fixtures/Beside.php: phpstan_call@4'],
            );
        }

        // Psalm says so itself, unless the config or dead code hides it
        yield 'unknown functions of PHPStan' => new SuiteCase(
            [
                'psalm.xml' => self::config('', '', '<issueHandlers><UndefinedFunction><errorLevel type="suppress"><file name="fixtures/Hidden.php"/></errorLevel></UndefinedFunction></issueHandlers>'),
                'fixtures/A.php' => "<?php\nuse function PHPStan\\Testing\\assertType;\nassertType('string', example_answer());\n",
                'fixtures/Dead.php' => "<?php\nexit;\n\\PHPStan\\Testing\\assertType('string', example_answer());\n",
                'fixtures/Hidden.php' => "<?php\n\\PHPStan\\Testing\\assertType('string', example_answer());\n",
            ],
            2,
            ['fail fixtures/A.php: unexpected_issue@3', 'fail fixtures/Dead.php: phpstan_call@3', 'fail fixtures/Hidden.php: phpstan_call@2'],
        );

        yield 'an unknown function of PHPStan after an error' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$a = null;\n\$a->b(); // error: NullReference\n\\PHPStan\\Testing\\assertType('string', example_answer());\n"],
            2,
            ['fail fixtures/A.php: unexpected_issue@4'],
            onPsalm6: [255, ['unchecked fixtures/A.php: code_not_analysed@4']],
        );

        yield 'a call through a string' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$check = 'Psalm\\Testing\\assertType';\n\$check('int', example_answer());\n"],
            2,
            ['fail fixtures/A.php: assert_type_in_string@2, assert_type@3'],
            // where the call is not seen
            onPsalm6: [2, ['fail fixtures/A.php: assert_type_in_string@2']],
        );

        yield 'a call through a binary string' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n\$check = b'Psalm\\Testing\\assertType';\n\$check('int', example_answer());\n\$check = B\"\\\\Psalm\\\\Testing\\\\assertType\";\n"],
            2,
            ['fail fixtures/A.php: assert_type_in_string@2, assert_type@3, assert_type_in_string@4'],
            onPsalm6: [2, ['fail fixtures/A.php: assert_type_in_string@2, assert_type_in_string@4']],
        );

        yield 'one call, two types' => new SuiteCase(['fixtures/A.php' => self::traitOf('float')], 2, ['fail fixtures/A.php: assert_type_conflict@3']);

        yield 'an error in support/' => new SuiteCase(['support/more.php' => "<?php\n\$_ = example_forbidden();\n"], 2, ['fail support/more.php: unexpected_issue@2']);

        yield 'an error in another project file' => new SuiteCase(
            ['psalm.xml' => self::config('<file name="Extra.php"/>'), 'Extra.php' => "<?php\n\$_ = example_forbidden();\n"],
            2,
            ['fail: issue_outside'],
        );

        yield 'a near miss in another project file' => new SuiteCase(
            ['psalm.xml' => self::config('<file name="Extra.php"/>'), 'Extra.php' => "<?php\n\$_ = example_answer(); // error (2): ExampleForbiddenCall\n"],
            2,
            ['fail: issue_outside'],
        );

        yield 'an issue handler that suppresses nothing' => new SuiteCase(
            ['psalm.xml' => self::config('', 'findUnusedIssueHandlerSuppression="true"', '<issueHandlers><UndefinedFunction><errorLevel type="suppress"><file name="fixtures/Answer.php"/></errorLevel></UndefinedFunction></issueHandlers>')],
            2,
            ['fail: issue_outside'],
        );
    }

    /**
     * @return iterable<string, SuiteCase>
     */
    private static function unchecked(): iterable
    {
        yield 'a call in dead code' => new SuiteCase(['fixtures/A.php' => self::USE . "exit;\nassertType('42', example_answer());\n"], 255, ['unchecked fixtures/A.php: assert_type_not_analysed@4']);

        yield 'a first-class callable' => new SuiteCase(['fixtures/A.php' => self::USE . "\$_ = assertType(...);\n"], 255, ['unchecked fixtures/A.php: assert_type_not_analysed@3']);

        yield 'an unchecked call beside a wrong type' => new SuiteCase(
            ['fixtures/A.php' => self::USE . "assertType('int', example_answer());\nexit;\nassertType('42', example_answer());\n"],
            255,
            ['unchecked fixtures/A.php: assert_type@3, assert_type_not_analysed@5'],
        );

        yield 'no expectation in the whole suite' => new SuiteCase(
            ['fixtures/Answer.php' => "<?php\n", 'fixtures/Forbidden.php' => "<?php\n", 'fixtures/Nested/Scope.php' => "<?php\n"],
            255,
            ['unchecked: no_control'],
        );

        yield 'an import of assertType is no expectation' => new SuiteCase(
            ['fixtures/Answer.php' => self::USE . "\$_ = example_answer();\n", 'fixtures/Forbidden.php' => "<?php\n", 'fixtures/Nested/Scope.php' => "<?php\n"],
            255,
            ['unchecked: no_control'],
        );

        yield 'an attribute is no expectation' => new SuiteCase(
            [
                'fixtures/Answer.php' => "<?php\nuse function Psalm\\Testing\\assertType as at;\n#[\\Attribute]\nfinal class At { public function __construct(string \$expected, int \$value) { echo \$expected, \$value; } }\n#[At('string', 1)]\nfinal class Example {}\n",
                'fixtures/Forbidden.php' => "<?php\n",
                'fixtures/Nested/Scope.php' => "<?php\n",
            ],
            255,
            ['unchecked: no_control'],
        );

        yield 'the plugin under test is not in the config' => new SuiteCase(
            ['psalm.xml' => str_replace('<pluginClass class="Psalm\Tester\Tests\Plugin\Plugin"/>', '', self::config()), 'fixtures/Answer.php' => "<?php\n", 'fixtures/Forbidden.php' => "<?php\n"],
            255,
            ['unchecked: plugin_not_loaded'],
        );

        yield 'an ignored fixture' => new SuiteCase(
            ['psalm.xml' => self::config('<ignoreFiles><file name="fixtures/Answer.php"/></ignoreFiles>')],
            255,
            ['unchecked fixtures/Answer.php: not_analysed, assert_type_not_analysed@9'],
        );

        yield 'support/ that is not in the project' => new SuiteCase(
            ['psalm.xml' => str_replace('<directory name="support"/>', '<file name="support/functions.php"/>', self::config()), 'support/more.php' => "<?php\n"],
            255,
            ['unchecked support/more.php: not_analysed'],
        );

        yield 'a fixture that is only included' => new SuiteCase(
            [
                'psalm.xml' => self::config('<ignoreFiles><file name="fixtures/Included.php"/></ignoreFiles>'),
                'fixtures/A.php' => "<?php\nrequire_once __DIR__ . '/Included.php';\n",
                'fixtures/Included.php' => self::USE . "assertType('42', example_answer());\n",
            ],
            255,
            ['unchecked fixtures/Included.php: not_analysed, assert_type_not_analysed@3'],
        );

        yield 'a fixture Psalm cannot parse' => new SuiteCase(
            ['fixtures/A.php' => "<?php\nuse Foo\\Clash;\nfinal class Clash {}\n"],
            255,
            ['unchecked fixtures/A.php: not_analysed, unexpected_issue@3'],
        );

        yield 'a crash' => new SuiteCase(['fixtures/A.php' => "<?php\n\$_ = example_crash();\n"], 255, self::unproved('A.php'));

        yield 'a plugin that ends the run early with exit code 0' => new SuiteCase(['fixtures/A.php' => "<?php\n\$_ = example_exit();\n"], 255, self::unproved('A.php'));

        yield 'a config Psalm refuses' => new SuiteCase(['psalm.xml' => self::config('<nonsense/>')], 255, self::unproved());
    }

    /**
     * @return iterable<string, SuiteCase>
     */
    private static function skipping(): iterable
    {
        $requires = "// psalm-tester: requires acme/not-installed ^1.0\n";

        yield 'a requirement that does not hold' => new SuiteCase(
            [
                'fixtures/A.php' => "<?php\n" . $requires . "new Acme\\Missing(); // error: Whatever\n",
                'fixtures/B.php' => "<?php\ndeclare(strict_types=1);\n// psalm-tester: requires vimeo/psalm\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
            ],
            0,
            ['skipped fixtures/A.php: skipped@2'],
        );

        yield 'a skipped fixture with expectations that Psalm would not see' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n" . $requires . "\\PHPStan\\Testing\\assertType('int', 1); ?>\nassertType('int', 1);\n"],
            0,
            ['skipped fixtures/A.php: skipped@2'],
        );

        yield 'a skip beside a wrong type and an unchecked call' => new SuiteCase(
            [
                'fixtures/A.php' => "<?php\n" . $requires . "use function Psalm\\Testing\\assertType;\nassertType('int', 1);\nnope(); // error: UndefinedFunction\n",
                'fixtures/B.php' => self::USE . "assertType('int', example_answer());\n",
                'fixtures/C.php' => self::USE . "exit;\nassertType('42', example_answer());\n",
            ],
            255,
            ['skipped fixtures/A.php: skipped@2', 'fail fixtures/B.php: assert_type@3', 'unchecked fixtures/C.php: assert_type_not_analysed@4'],
        );

        yield 'a skip in a config with an include' => new SuiteCase(
            [
                'psalm.xml' => (string) preg_replace('~<plugins>.*</plugins>~s', '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="shared/plugins.xml"/>', self::config()),
                'shared/plugins.xml' => '<plugins xmlns="https://getpsalm.org/schema/config"><pluginClass class="Psalm\Tester\Tests\Plugin\Plugin"/></plugins>',
                'fixtures/A.php' => "<?php\n" . $requires . "\$_ = example_forbidden();\n",
            ],
            0,
            ['skipped fixtures/A.php: skipped@2'],
        );

        yield 'a skip in a config that names the fixture' => new SuiteCase(
            ['psalm.xml' => self::config('<file name="fixtures/A.php"/>'), 'fixtures/A.php' => "<?php\n" . $requires . "\$_ = example_forbidden();\n"],
            2,
            ['fail: left_out_yet_analysed', 'skipped fixtures/A.php: skipped@2'],
        );

        yield 'a skipped fixture with a near miss' => new SuiteCase(
            ['fixtures/A.php' => "<?php\n" . $requires . "\$_ = example_forbidden(); // errors: ExampleForbiddenCall\n"],
            2,
            ['fail fixtures/A.php: skipped@2, malformed_marker@3'],
        );

        yield 'skipped fixtures with malformed markers and placeholders' => new SuiteCase(
            [
                'fixtures/A.php' => "<?php\n" . $requires . "\$_ = 1; // error: Whatever must not\n\$_ = 1; // error: ?\n\$_ = 1; // error: Whatever\n",
                'fixtures/B.php' => "<?php\n" . $requires . "\\Psalm\\Testing\\assertType('?', 1);\n",
            ],
            2,
            ['fail fixtures/A.php: skipped@2, malformed_marker@3, placeholder_marker@4', 'fail fixtures/B.php: skipped@2, placeholder_assert_type@3'],
        );

        yield 'directives that cannot be read' => new SuiteCase(
            [
                'fixtures/A.php' => "<?php\n// psalm-tester: requires nothing\n// psalm-tester: requires acme/a ^^1\n\$_ = 1;\n// psalm-tester: requires vimeo/psalm\n/* psalm-tester: requires vimeo/psalm */\n",
                'support/more.php' => "<?php\n// psalm-tester: requires vimeo/psalm\n",
            ],
            2,
            [
                'fail fixtures/A.php: malformed_directive@2, malformed_directive@3, malformed_directive@5, malformed_directive@6',
                'fail support/more.php: requires_in_support@2',
            ],
        );

        yield 'only skipped fixtures' => new SuiteCase(
            ['fixtures/Answer.php' => "<?php\n" . $requires, 'fixtures/Forbidden.php' => "<?php\n" . $requires, 'fixtures/Nested/Scope.php' => "<?php\n" . $requires],
            255,
            [
                'unchecked: no_evidence',
                'skipped fixtures/Answer.php: skipped@2',
                'skipped fixtures/Forbidden.php: skipped@2',
                'skipped fixtures/Nested/Scope.php: skipped@2',
                'unchecked support/functions.php: nothing_proved',
            ],
        );
    }

    /**
     * @return iterable<string, SuiteCase>
     */
    private static function scoped(): iterable
    {
        $broken = [
            'fixtures/Dead.php' => self::USE . "exit;\nassertType('42', example_answer());\n",
            'fixtures/Wrong.php' => self::USE . "assertType('int', example_answer());\n\$_ = example_answer(); // error: ExampleForbiddenCall\n",
        ];

        yield 'one good fixture of a broken suite' => new SuiteCase($broken, 0, [], ['fixtures/Answer.php']);

        yield 'a wrong fixture, others left out' => new SuiteCase($broken, 2, ['fail fixtures/Wrong.php: assert_type@3, missing_issue@4'], ['fixtures/Wrong.php']);

        yield 'an unchecked fixture, others left out' => new SuiteCase($broken, 255, ['unchecked fixtures/Dead.php: assert_type_not_analysed@4'], ['fixtures/Dead.php', 'fixtures/Answer.php']);

        yield 'a fixture without an expectation, the control left out' => new SuiteCase(['fixtures/Plain.php' => "<?php\n\$_ = example_answer();\n"], 0, [], ['fixtures/Plain.php']);

        yield 'a file that nothing reads, one fixture selected' => new SuiteCase(
            ['Beside.php' => "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n"],
            0,
            [],
            ['fixtures/Answer.php'],
        );

        yield 'a fixture that uses another one' => new SuiteCase(
            ['fixtures/A.php' => "<?php\nfunction of_a(): int { return 1; }\n", 'fixtures/B.php' => "<?php\n\$_ = of_a();\n"],
            2,
            ['fail fixtures/B.php: unexpected_issue@2'],
            ['fixtures/B.php'],
        );

        yield 'a fixture that includes one left out' => new SuiteCase(
            ['fixtures/A.php' => "<?php\nrequire_once __DIR__ . '/Answer.php';\n"],
            255,
            ['unchecked: unchecked_outside'],
            ['fixtures/A.php'],
        );

        $strict = [
            'psalm.xml' => str_replace(
                ['<directory name="fixtures"/>', '</psalm>'],
                ['<directory name="fixtures/strict" useStrictTypes="true"/><directory name="fixtures/Nested"/>', '<issueHandlers><InvalidScalarArgument errorLevel="suppress"/></issueHandlers></psalm>'],
                self::config(),
            ),
            'fixtures/strict/A.php' => "<?php\n\$_ = strlen(123);\n",
        ];

        yield 'a directory with a policy of its own' => new SuiteCase($strict, 2, ['fail fixtures/strict/A.php: unexpected_issue@2'], ['fixtures/strict/A.php']);

        yield 'a fixture that is not in the project' => new SuiteCase(
            $strict,
            255,
            self::unproved(only: 'fixtures/Answer.php'),
            ['fixtures/Answer.php'],
        );

        yield 'a fixture that uses another file of the project' => new SuiteCase(
            [
                'psalm.xml' => str_replace(['<directory name="fixtures"/>', '<directory name="support"/>'], ['<directory name="."/>', ''], self::config()),
                'Other.php' => "<?php\nfunction of_other(): int { return 1; }\n",
                'fixtures/A.php' => self::USE . "assertType('int', of_other());\n",
            ],
            0,
            [],
            ['fixtures/A.php'],
        );

        yield 'an error in another project file, one fixture selected' => new SuiteCase(
            ['psalm.xml' => self::config('<file name="Extra.php"/>'), 'Extra.php' => "<?php\n\$_ = example_forbidden();\n"],
            2,
            ['fail: issue_outside'],
            ['fixtures/Answer.php'],
        );

        yield 'a selected fixture that is skipped' => new SuiteCase(
            ['fixtures/Nested/A.php' => "<?php\n// psalm-tester: requires acme/not-installed ^1.0\n\$_ = example_forbidden();\n"],
            0,
            ['skipped fixtures/Nested/A.php: skipped@2'],
            ['fixtures/Nested'],
        );

        yield 'issues that need the whole suite' => new SuiteCase(
            [
                'psalm.xml' => self::config('', 'findUnusedIssueHandlerSuppression="true"', '<issueHandlers><UndefinedFunction><errorLevel type="suppress"><file name="fixtures/Forbidden.php"/></errorLevel></UndefinedFunction></issueHandlers>'),
                'fixtures/Open.php' => "<?php\nclass Open {}\n",
            ],
            0,
            [],
            ['fixtures/Open.php'],
        );

        yield 'a marker that needs the whole suite' => new SuiteCase(
            ['fixtures/Open.php' => "<?php\nclass Open {} // error: ClassMustBeFinal\nclass Base {} // error: ClassMustBeFinal\nfinal class Child extends Base {}\n"],
            255,
            ['unchecked fixtures/Open.php: whole_suite_marker@2, whole_suite_marker@3'],
            ['fixtures/Open.php'],
        );

        yield 'a trait two classes use, selected' => new SuiteCase(['fixtures/A.php' => self::traitOf('int')], 255, ['unchecked fixtures/A.php: whole_suite_marker@3'], ['fixtures/A.php']);

        yield 'the whole suite, one fixture shown' => new SuiteCase($broken, 255, [
            'unchecked fixtures/Dead.php: assert_type_not_analysed@4',
            'fail fixtures/Wrong.php: assert_type@3, missing_issue@4',
        ], ['fixtures/Answer.php'], true);
    }

    /**
     * The directory of a case in tests/recorded.
     */
    public static function slug(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    /**
     * @param string $project more elements of <projectFiles>
     */
    public static function config(string $project = '', string $attributes = '', string $sections = ''): string
    {
        return str_replace(
            ['errorLevel="1"', '    </projectFiles>', '</psalm>'],
            ['errorLevel="1" ' . $attributes, $project . '</projectFiles>', $sections . '</psalm>'],
            (string) file_get_contents(__DIR__ . '/Suites/example/psalm.xml'),
        );
    }

    /**
     * @return list<string>
     */
    private static function unproved(string $fixture = '', ?string $only = null): array
    {
        return [
            'unchecked: no_evidence',
            ...array_map(
                static fn(string $file): string => 'unchecked ' . $file . ': nothing_proved',
                $only !== null ? [$only, 'support/functions.php'] : [...($fixture === '' ? [] : ['fixtures/' . $fixture]), 'fixtures/Answer.php', 'fixtures/Forbidden.php', 'fixtures/Nested/Scope.php', 'support/functions.php'],
            ),
        ];
    }

    private static function loop(string $type): string
    {
        return self::USE . "/**\n * @psalm-pure\n * @param list<int> \$items\n */\nfunction last_item(array \$items): ?int\n{\n    \$last = null;\n\n    foreach (\$items as \$item) {\n        assertType('{$type}', \$last);\n        \$last = \$item;\n    }\n\n    return \$last;\n}\n";
    }

    private static function traitOf(string $second): string
    {
        return self::USE . "trait T { public function f(): void { assertType('int', \$this->p); } }\n"
            . "final class A { use T; public int \$p = 1; }\nfinal class B { use T; public {$second} \$p = 2; }\n(new A())->f();\n(new B())->f();\n";
    }
}
