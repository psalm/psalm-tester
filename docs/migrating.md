# Migrating a test suite to psalm/tester

A guide for coding agents, and for people who review their work. It covers three sources:

- `.feature` files for Behat or Codeception, such as those of `weirdan/codeception-psalm-module`
- `.phpt` files of `alies-dev/psalm-tester` 0.4
- PHPUnit tests that call Psalm

There is no `migrate` command. Read [the README](../README.md) first: it defines suites, expectations, `requires` directives and exit codes, and this guide does not repeat them.

**The result** is one fixture per old test, a suite that passes on the lowest and highest dependencies, and a proof that the new suite fails where the old one did. Do not remove the old suite before that proof exists.

## Order of work

1. **Baseline.** Run the old suite on the lowest and the highest dependencies. Keep the list of tests with their results, their number, and the time. For each test, keep the issues Psalm printed (type, line, message): the lines of the comments come from there.
2. **Require** `vimeo/psalm: ^7.51` and `psalm/tester`. If this raises the Psalm version, run the old suite again before converting anything.
3. **Group** the old tests by Psalm config. One distinct config is one suite, `tests/psalm/<name>/`. Do not merge configs that change what is reported.
4. **Convert** one test into one fixture by the rules below, and keep a map from each old test to its fixture.
5. **Run** `vendor/bin/psalm-tester run` until it passes. When a fixture does not match, look for the cause. Change an expectation only when the old test proves the new value, or when you list it as a difference.
6. **Verify** by [the protocol](#verification-protocol).
7. **Remove** the old suite, its config, dependencies, CI steps and leftovers.

An expectation comes from the old test, and Psalm only confirms it. `bless` writes down what Psalm says today, so a fixture filled in by `bless` alone would pass on a broken plugin. Use it for the exact text of a type or message, then compare the result with the old expectation.

## Rules for every source

| Old | New |
|---|---|
| The name of the test | The title: `<?php // <name>` |
| The file or class that groups tests | A directory inside `fixtures/` |
| Code | The fixture. Give each one its own namespace, equal to its path: `MockReturn/AliasMock.php` is `namespace MockReturn\AliasMock;` |
| Declarations that every test repeats | Keep them in each fixture, or put them into `support/` when they are large |
| A test with several files | `support/`, or a directory of fixtures. A class that Psalm must find by autoloading stays outside `<projectFiles>`, with an `autoloader` in `psalm.xml` |
| An expected issue | `// error: Type "part of the message"` on its line |
| "No issues" | Nothing. Any error without a comment fails |
| `@psalm-check-type-exact $x = T` | `assertType('T', $x);` after the statement that sets `$x` |
| `@psalm-trace` and an expected `Trace` issue | `assertType()` |
| `@psalm-suppress` | Unchanged |
| A condition on a package, PHP or an extension | A `requires` directive. Nothing, if `composer.json` guarantees it |
| Another PHP version to analyse for | A suite with `phpVersion` in its `psalm.xml` |

The config of a suite:

- Start from the old config and keep everything that changes what is reported: `errorLevel`, `findUnusedCode`, `issueHandlers`, `ignoreFiles`, plugin settings.
- Set `loadLibraryPlugins="false"` and name every plugin the tests need.
- Paths are relative to `psalm.xml`. `../../vendor` in `tests/_run/` becomes `../../../vendor` in `tests/psalm/default/`.

## Behat and Codeception

| Step | Fixture or suite |
|---|---|
| `Feature: X` | The directory `fixtures/X/` |
| `Scenario: X` | One fixture with the title `X` |
| `Scenario Outline` with `Examples` | One fixture per row |
| `Background`: "the following config" | `psalm.xml` of the suite |
| `Background`: "the following code preamble" | Its `use` lines, in each fixture that needs them |
| "I have the following code" | The code |
| "I have the following code in `File.php`" | A test with several files, see above |
| "I have the following classmap" | An `autoloader` in `psalm.xml` |
| "I have the `x/y` package satisfying `^1.0`" | `// psalm-tester: requires x/y ^1.0` |
| "I have Psalm newer than `7.52`" | `// psalm-tester: requires vimeo/psalm >7.52` |
| "I run Psalm" | Nothing |
| "I run Psalm with dead code detection" | A suite with `findUnusedCode="true"` |
| "I run Psalm with taint analysis" | A suite with `runTaintAnalysis="true"` |
| "I run Psalm on `File.php`" | A suite, or a fixture whose other files are outside `<projectFiles>` |
| "I see these errors", a row `Type`, `Message` | `// error: Type "Message"` |
| "I see no errors", "I see no other errors", "I see exit code" | Nothing |

- The table does not say on which line an error is. Take the line from the baseline.
- In `weirdan/codeception-psalm-module`, `%` in a message stands for any text, and `/.../` is a regular expression. The text of a comment is a plain part of the message. Use the longest literal part that still tells this error from others.
- That module matches types as parts too: a row `Undefined` accepts `UndefinedClass`. A comment needs the whole type.

## `.phpt` files

| Section | Fixture or suite |
|---|---|
| `--TEST--` | The title |
| `--FILE--` | The fixture |
| `--EXPECT--`, a row `Type on line N: message` | A comment on that line of the code. `N` counts from the top of the `.phpt` file: subtract the line number of `--FILE--` |
| `--EXPECTF--` | The longest literal part of the message. For `on line %d`, take the line from the baseline |
| `--ARGS--` with another `--config` | Another suite |
| `--ARGS--` with `--taint-analysis` | A suite with `runTaintAnalysis="true"` |
| `--SKIPIF--` | `requires` directives that hold exactly when the script does not skip |
| `--XFAIL--` | No equivalent. Expect the current, wrong result, and say so in the title. The fixture fails when the behaviour changes |
| `--CONFLICTS--` | A namespace. If the fixtures still influence each other, a suite of its own |

- 0.4 passed the files to Psalm as arguments. A suite is a project, so new issues can appear: `ClassMustBeFinal` on fixture classes (make them `final`) and errors in `vendor/` about project classes (`hideExternalErrors="true"`). Suppressing them in `psalm.xml` keeps the old view. Say so in the proof.
- Tests without `withConfig()` ran with the config bundled in 0.4, which has `errorLevel="1"` and `findUnusedCode="true"`.
- Psalm ignores a `@psalm-check-type-exact` that it does not reach, or that is on a class or method docblock. Such a test never checked its type. When `assertType()` disagrees with it, the old expectation can be the wrong one: list it.
- `@psalm-check-type` without `exact` only checks that the type is contained in the given one. `assertType()` compares exactly, so write the inferred type and check that it is contained in the old one.

## PHPUnit tests that call Psalm

| Test | Fixture |
|---|---|
| A data set | One fixture, with the name of the data set as title |
| Expected types of variables, such as `'$x===' => 'int'` | `assertType('int', $x);` at the end of the code |
| An expected exception or message with the issue type | A comment on its line |
| Ignored issues or other error levels | `issueHandlers` for that file, or another suite |
| A PHP version | A suite with `phpVersion` |
| Output compared as a string | Run Psalm once with `--output-format=json` and take the issues from there |

- A test that expects an exception stops at the first issue. The code can have more errors that the old test never showed. Each one needs a comment or a fix, listed as a difference.
- Tests of classes that do not run Psalm stay in PHPUnit.

## What cannot be converted

Keep these in the old framework or in PHPUnit, and list them. Never drop one silently.

- Fixes by Psalter (`--alter`), and any output of Psalm that is not an issue.
- A `ParseError`. Psalm does not let a comment expect it.
- An error on a line that no comment can address, see [docblock lines](#pitfalls).
- A test for another version of Psalm than the ones you support.

## Pitfalls

1. **Psalm loads plugins that the config does not name.** `loadLibraryPlugins` is `true` by default, so Psalm enables its bundled plugins for the libraries in `composer.json`. psalm-plugin-mockery requires `mockery/mockery`: its suite still passed after the plugin was removed from `psalm.xml`, because Psalm loaded it anyway. Set `loadLibraryPlugins="false"`. To see what was loaded, run `vendor/bin/psalm -c tests/psalm/default/psalm.xml --test --test-receipt=receipt.json` and read `plugins`.
2. **Namespaces.** Two fixtures that declare the same class give `DuplicateClass` in one of them, and that one is unchecked (exit code 255).
3. **Class names in strings.** A new namespace changes more than `namespace` and `use`: also strings such as `'alias:NS\User'`, docblocks, and messages in comments. Search the fixtures for the old namespace.
4. **"No errors" can prove nothing.** A scenario such as "alias mocks are recognized, I see no errors" can pass without the plugin. Add an `assertType()` that fails without it. The protocol finds these fixtures.
5. **Info issues.** A comment expects errors only. If the old framework matched an `info`, raise it in the suite: `<PluginIssue name="AcmeForbiddenCall" errorLevel="error"/>` in `<issueHandlers>`. If that would disturb other fixtures, use another suite.
6. **Docblock lines.** An error can be on a line inside a docblock.
    - Up to Psalm 7.53, only a comment behind the closing `*/` can expect it, on that same line. Use a docblock of one line, or put the tag last: `* @param Missing $value */ // error: UndefinedDocblockClass`.
    - Later versions also accept a comment alone above the docblock, for all of its lines ([vimeo/psalm#18592](https://github.com/vimeo/psalm/pull/18592)). Do not rely on it while your lowest Psalm version is older.
7. **Unused code.** `assertType()` uses its argument. A variable or parameter that has to stay unused cannot be asserted: keep `@psalm-check-type-exact` there.
8. **Errors in `vendor/`.** A trait or parent class from a package can make Psalm report errors in that package. They fail the suite as "Errors outside the files of the suite". Keep the `<ignoreFiles>` of the old config.
9. **Skipped everywhere.** A fixture that is skipped in every CI job tests nothing, and no single run can tell you. Check that each one runs in at least one job.
10. **The project's own Psalm run and code style tools** can pick up the fixtures. Ignore `tests/psalm/` there.
11. **`COMPOSER_ROOT_VERSION`.** Psalm requires its first party plugins. In the repository of one, Composer needs a root version that satisfies Psalm, such as `COMPOSER_ROOT_VERSION=dev-master`, locally too.
12. **`requires` in a `support/` file** fails. Move a declaration that needs a package into the fixture that uses it.
13. **Functions in `support/`** are reported as `UndefinedFunction` in the fixtures, with or without a namespace. Set `allFunctionsGlobal="true"` in the suite's `psalm.xml`.

## Verification protocol

Do this while the old suite still exists. Use `--no-cache` for all runs, and restore the files after each planted change.

1. **Count.** The number of old tests equals the number of fixtures. Give a reason for each difference. The first line of `run` prints the number of fixtures.
2. **All pass** on the current plugin: exit code 0, on the lowest and on the highest dependencies. Compare the skipped fixtures with the tests the old suite skipped there.
3. **Without the plugin.** Remove its `<pluginClass>` (or the `<stubs>`) from each `psalm.xml` and run. The run must not pass: 255, "The plugin under test was not loaded", for a plugin and 2 for stubs. Then list the fixtures that still pass:

    ```shell
    vendor/bin/psalm-tester run --no-cache --format=json | jq -r '.suites[].files[] | select(.kind == "fixture" and .verdict == "pass") | .file'
    ```

    Each of them says nothing about the plugin. Add an `assertType()` or an expected error, or write down why it only guards against a false positive or a crash.
4. **Planted failures.** Plant each kind once per suite:

    | Plant | Exit code |
    |---|---|
    | Another type in an `assertType()` | 2 |
    | Another text in an `// error:` comment | 2 |
    | An `// error:` comment on a line without an error | 2 |
    | An `// error:` comment removed | 2 |
    | `// eror:` instead of `// error:` | 2 |
    | `exit;` before an `assertType()` | 255 |
    | A second fixture with the namespace and class of the first | 255 |

5. **Mutations.** Break the plugin in several ways: each handler not registered, each stub removed, a condition inverted. Run the old and the new suite on each. Every old test that fails needs a fixture that fails too. This finds more than any other step.
6. **CI** passes on the branch, with the old suite still there if it takes little work. Note the time of the test step before and after.

Put the results into the pull request:

- the number of old tests and fixtures per suite, with the differences and their reasons
- the versions of Psalm and of the tested library for the lowest and highest dependencies, with passed and skipped fixtures
- the planted failures and mutations with their exit codes, and the tests that failed in each suite
- fixtures that pass without the plugin, and why
- old expectations that turned out to be wrong, and what could not be converted
- the time before and after

## Leftovers

After the proof, search the repository for the name of the old framework: its config, `autoload-dev`, `.gitattributes`, CI jobs, the config and baseline of the project's own Psalm run, code style configs, contributing docs.

## Examples

- Codeception: [psalm/psalm-plugin-mockery#47](https://github.com/psalm/psalm-plugin-mockery/pull/47), 8 scenarios
- Behat: [psalm/psalm-plugin-phpunit#304](https://github.com/psalm/psalm-plugin-phpunit/pull/304), 466 scenarios in 13 suites
- `.phpt`: [psalm/psalm-plugin-laravel#2578](https://github.com/psalm/psalm-plugin-laravel/pull/2578), 1,098 files in 5 suites

The last two were made with a prototype of this package. Their fixtures have the same format, but the prototype also let a comment expect an `info`.
