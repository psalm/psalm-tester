# Commands

`vendor/bin/psalm-tester list` shows all commands, and `--help` the options of one. The command without a name is `run`.

## run

```shell
vendor/bin/psalm-tester run [options] [PATH ...]
```

A path is a suite directory, its `psalm.xml`, a fixture, or a directory inside `fixtures/`. A path that selects no fixture is a usage error, and so are filters that match none of the selected fixtures.

| Option | |
|---|---|
| `--filter=PATTERN` | Only the fixtures whose path inside `fixtures/` or [title](fixtures.md) matches this regular expression, in upper or lower case. With several `--filter`, one of them has to match |
| `--whole-suite` | Analyse the whole suite of each path or filter and only show the given fixtures |
| `--jobs=N` | How many Psalm processes and worker threads run at once. Default: what the cores and the free memory allow |
| `--threads=N` | Worker threads per suite, never more than `--jobs`. Default: the free jobs, for large suites |
| `--memory-limit=SIZE` | Memory of each Psalm process and worker thread, such as `512M` or `8G`. Default: Psalm's own variable [`PSALM_MEMORY_LIMIT`](https://psalm.dev/docs/running_psalm/command_line_usage/#memory-limit), else `4G`. A suite that needs more is unchecked. The limit is not one of the whole run, which can take it once per job. `-1` for no limit |
| `--no-cache` | Run [cold](performance.md#cache) |
| `--format=FORMAT` | `text`, [`json`](json-report.md) or `github` (the text and an annotation per mistake). Default: `github` in GitHub Actions, else `text` |
| `--log-junit=FILE` | Also write a JUnit XML report, with one test case per fixture |
| `--psalm=PATH` | The Psalm to run. Default: `vendor/bin/psalm`. A development branch needs an alias such as `7.x-dev`, which tells its major version: from Composer or, in a checkout of Psalm, from its `composer.json` |
| `--plugin=CLASS` | The plugin under test. Default: `extra.psalm.pluginClass` of `composer.json` |
| `-v`, `--verbose` | Also show what passed, the skipped fixtures and the infos |

The verdicts and the JSON report are the same for any `--jobs` and `--threads`.

### Scoped runs

A fixture, a directory inside `fixtures/` or a `--filter` makes a scoped run of its suite, unless that is every fixture of the suite. It is a run of [`psalm --test` with paths](https://psalm.dev/docs/running_psalm/command_line_usage/#some-of-the-fixtures), as if the other fixtures did not exist. `support/` and the rest of `<projectFiles>` stay, and errors there count.

It leaves out what needs the whole suite: unused code, `ClassMustBeFinal`, unused suppressions and the type coverage. A comment that expects such an issue, and any expectation inside a trait, leaves its fixture unchecked. Use `--whole-suite` for it. Selected fixtures that `psalm.xml` leaves out make the run unchecked.

A run of a whole suite with skipped fixtures writes a copy of `psalm.xml` beside it and removes it at the end. Add `.psalm-tester-*.xml` to `.gitignore`, since a killed run can leave one behind. Such a suite needs its `<projectFiles>` in `psalm.xml` itself, not in a file it includes, with the directories of the skipped fixtures and not their names.

## bless

```shell
vendor/bin/psalm-tester bless FIXTURE ... [--local]
```

Replaces `assertType('?', $x)` with the type Psalm infers and `// error: ?` with the errors that the comment is about and no other comment takes. It runs the whole suite, prints the diff, writes the files and runs the suite again. `--no-cache`, `--memory-limit`, `--psalm` and `--plugin` work as for `run`.

It writes nothing and exits with 1 when a `?` cannot be filled, when something in the suite was not checked, when a file changed since Psalm read it, and in CI. Agents and some terminals set the variable `CI` on a developer's machine: pass `--local` there.

A `?` that is not filled in fails, in `run` and in `psalm --test`.

## prove

```shell
vendor/bin/psalm-tester prove [options] [PATH ...]
```

Runs each suite with and without the plugin, and lists the fixtures that pass both times. See [Do the tests notice the plugin?](prove.md)

## init

```shell
vendor/bin/psalm-tester init [--skills]
```

Writes the first suite, see [Quick start](../README.md#quick-start). It writes nothing when `tests/psalm/default/` exists.

`--skills` also adds the [agent skill](ai-agents.md), and works in a project that has the suite too. It leaves entries that exist alone, and copies the skills where it cannot link them.

## init-ci

```shell
vendor/bin/psalm-tester init-ci [--force]
```

Writes a workflow for GitHub Actions that tests the lowest, the highest and the next versions, see [Continuous integration](continuous-integration.md).

## Shell completion

For `bash`, `zsh` and `fish`. Add the line to the configuration of your shell, with the absolute path of a project that has psalm/tester:

```shell
eval "$(/path/to/project/vendor/bin/psalm-tester completion bash)" # ~/.bashrc
eval "$(/path/to/project/vendor/bin/psalm-tester completion zsh)"  # ~/.zshrc, after compinit
/path/to/project/vendor/bin/psalm-tester completion fish | source  # ~/.config/fish/config.fish
```
