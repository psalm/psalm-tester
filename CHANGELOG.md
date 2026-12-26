# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Steps between versions are in [UPGRADING.md](UPGRADING.md).

## 0.1.0 (unreleased)

The first release of `psalm/tester`, which replaces `alies-dev/psalm-tester`. It needs PHP 8.2 and Psalm 7.51 or later.

### Added

- `psalm-tester run` checks suites of plain PHP fixtures (`tests/psalm/<suite>/`) with `psalm --test`. Exit code 0 when everything passes, 2 for a mismatch, 255 when something was not checked.
- Scoped runs: a fixture or a directory inside `fixtures/` analyses only these fixtures and `support/`. `--whole-suite` analyses the whole suite and narrows the output.
- `// psalm-tester: requires` directives skip a fixture whose package, PHP version, extension or class is missing.
- Suites run beside each other, with worker threads for large ones. `--jobs` and `--threads` set the limits.
- Psalm's scan cache is kept between runs while the plugin, the config and the installed packages stay the same. `--no-cache` turns this off.
- Checks that `psalm --test` does not make: the plugin under test was loaded from this project, the suite has an expectation, no file changed during the run, and no comment only looks like an expectation.
- `psalm-tester bless` replaces `assertType('?', $x)` and `// error: ?` with what Psalm reports.
- `psalm-tester init` creates the first suite. `init --skills` also links the agent skills into the project.
- `psalm-tester init-ci` writes a workflow for GitHub Actions.
- Reports as text, JSON, GitHub annotations (the default in GitHub Actions) and JUnit XML (`--log-junit=FILE`).
- Shell completion for bash, zsh and fish: `psalm-tester completion`.
- A [migration guide](docs/migrating.md) from Behat, Codeception, `.phpt` files and PHPUnit, two [agent skills](skills) and [llms.txt](llms.txt).
