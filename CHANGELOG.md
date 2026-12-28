# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Steps between versions are in [UPGRADING.md](UPGRADING.md).

## Unreleased

### Added

- `psalm-tester prove` lists the fixtures that would also pass without the plugin, or without the stubs of a package that has no plugin. `--since=COMMIT` fails only for new, changed and moved ones. See [`prove`](docs/prove.md).
- `psalm-tester prove --isolation=groups` also finds fixtures that only pass or fail because of another fixture, and names that one. See [On its own](docs/prove.md#on-its-own).
- `// psalm-tester: guard [reason]` says that a fixture passes without the plugin on purpose, for example since it shows that something is not reported.
- Every report shows the versions of PHP and of the libraries beside that of Psalm. In the [JSON report](docs/json-report.md#versions) they are `versions`, in JUnit the properties of each suite.

### Changed

- `init-ci` writes a workflow that tests the lowest and the highest versions for pull requests and every night, and the next Psalm every night. It wrote one job with the lowest PHP and `composer install`. Run `init-ci --force` to replace a workflow that you did not change.
- `init-ci` sets `COMPOSER_ROOT_VERSION` for plugins that Psalm requires itself. Without it Composer can install an old Psalm there.
- Psalm 6.24 or 7.55 is the lowest version, the first ones that read `PSALM_MEMORY_LIMIT`.
- `PSALM_MEMORY_LIMIT` sets the memory limit of Psalm when `--memory-limit` does not. The default of 4 GB overrode it.

## 0.2.0 (2026-12-27)

### Added

- Psalm 6.23.2 and later is supported, beside Psalm 7.54 and later. 6.23.0 and 6.23.1 are not, since their `psalm --test` hid errors. See [what is different on Psalm 6](docs/psalm-6.md).
- The [JSON report](docs/json-report.md) has the kind `code_not_analysed`: Psalm 6 skipped the code after an error, which makes the run unchecked (exit code 255).

### Changed

- One scan cache is kept per suite, not two, which halves the disk space.
- `// psalm-tester requires ...` without the colon, or with a space before it, fails. It was read as a part of the description, so the fixture ran everywhere.
- When a scoped run misses an error that a comment in `support/` or another project file expects, the message suggests `--whole-suite`: a fixture that is not selected may cause it.
- The major version of Psalm has to be known, from its version (`7.54.0` or `v7.54.0`) or from a branch alias such as `7.x-dev`. A Psalm that tells neither is refused (exit code 1).
- Each Psalm process and worker thread gets at most 4 GB of memory, where it had no limit. A suite that needs more is unchecked (exit code 255). `--memory-limit` sets another limit.

### Fixed

- Psalm ends when psalm-tester is killed, by the timeout of another tool for example. It ran on.
- A `requires` directive without an answer, in a fixture that nobody selected, no longer blocks the requirements of the selected ones. The run still needs a fixture with an expectation that is known to run, selected or not.
- JUnit: a fixture with a malformed directive in a run that Psalm did not finish is an `<error>`, not a `<failure>`.
- Control characters in a fixture or in the output of Psalm are shown as text, in the report and in the diff of `bless`. They could hide a part of it in a terminal.

## 0.1.0 (2026-12-26)

The first release of `psalm/tester`, which replaces `alies-dev/psalm-tester`. It needs PHP 8.2 and Psalm 7.54 or later.

### Added

- `psalm-tester run` checks suites of plain PHP fixtures (`tests/psalm/<suite>/`) with `psalm --test`. Exit code 0 when everything passes, 2 for a mismatch, 255 when something was not checked.
- Scoped runs: a fixture, a directory inside `fixtures/` or `--filter=PATTERN` runs only these fixtures of the suite. `--whole-suite` analyses the whole suite and narrows the output.
- `// psalm-tester: requires` directives skip a fixture whose package, PHP version, extension or class is missing.
- Suites run beside each other, with worker threads for large ones. `--jobs` and `--threads` set the limits.
- Psalm's scan cache is kept between runs, while nothing but fixtures changes. `--no-cache` turns this off.
- Checks that `psalm --test` does not make: the plugin under test was loaded from this project, the suite has an expectation, and no file changed during the run.
- `psalm-tester bless` replaces `assertType('?', $x)` and `// error: ?` with what Psalm reports.
- `psalm-tester init` creates the first suite. `init --skills` also links the agent skill into the project.
- `psalm-tester init-ci` writes a workflow for GitHub Actions.
- Reports as text, JSON, GitHub annotations (the default in GitHub Actions) and JUnit XML (`--log-junit=FILE`).
- Shell completion for bash, zsh and fish: `psalm-tester completion`.
- An [agent skill](skills) for writing fixtures, and [llms.txt](llms.txt).
