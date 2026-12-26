# Upgrading

## From alies-dev/psalm-tester 0.4 to psalm/tester 0.1

`psalm/tester` is a new package with another test format. It has no `.phpt` support, no PHPUnit API and no `migrate` command. Convert the tests with the [migration guide](docs/migrating.md): it has the rules for each `.phpt` section and the steps that prove the result.

Both packages can be installed together while you migrate: they share no namespace, and 0.4 has no binary.

```shell
composer require --dev psalm/tester
# convert, verify, then
composer remove --dev alies-dev/psalm-tester
```

| alies-dev/psalm-tester 0.4 | psalm/tester 0.1 |
|---|---|
| Psalm 6.10 or later, and 7 | Psalm `^7.54`. Psalm 6 is planned for 0.2: stay on 0.4 until then if you need it |
| PHPUnit 11, 12 or 13 | No test framework |
| `AliesDev\PsalmTester\` | `Psalm\Tester\` |
| `vendor/bin/phpunit` | `vendor/bin/psalm-tester run` |
| `phpunit --filter name` | `psalm-tester run tests/psalm/<suite>/fixtures/Name.php` |
| `tests/.../*.phpt` | `tests/psalm/<suite>/fixtures/**/*.php` |
| `--EXPECT--`, `--EXPECTF--` | `// error: IssueType "part of the message"` on the line of the error |
| `@psalm-check-type-exact` | `assertType()`, which fails or is unchecked where Psalm ignored the tag |
| `--SKIPIF--` | `// psalm-tester: requires ...` |
| `--ARGS--` | One suite per config |
| `withConfig()`, or the bundled strict config | `psalm.xml` of the suite. There is no bundled config |
| `withPsalm()` | `--psalm=PATH` |
| `withConcurrency()` | `--jobs=N` |

Gone without a replacement:

- `PsalmPhptTestCase`, `PsalmTester`, `Phpt`, `Expectation`, `Result` and `Outcome`
- `--XFAIL--`: expect the current result, and say in the title that it is a known limitation
- `--CONFLICTS--`: use a namespace per fixture, or another suite
- `withTimeout()`: use the timeout of your CI job
- `withArguments()`, `withEnv()`, `withWorkingDirectory()` and `withTemporaryDirectory()`: put options into `psalm.xml`, and set environment variables for the command itself

## From the suites of the unreleased alies-dev/psalm-tester 1.x

The layout, `requires` directives, `assertType()` and exit codes are the same. What differs:

- An `// error:` comment expects an error. One that matched an `info` now fails.
- Comments and `assertType()` calls also count in project files outside `fixtures/` and `support/`.
- There is no polyfill, so Psalm 6 and Psalm 7 before 7.54 do not work.
- `migrate` is gone. `--log-junit=FILE` and `--format=github` are new.
- The package and the namespace have new names. The binary keeps its name.
