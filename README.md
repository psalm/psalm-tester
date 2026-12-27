# psalm/tester

Tests what Psalm reports, for authors of Psalm plugins, stubs and configs. A test is a plain PHP file: expected errors are `// error:` comments, expected types are `Psalm\Testing\assertType()` calls. Psalm itself checks them with [`psalm --test`](https://psalm.dev/docs/running_psalm/command_line_usage/#testing-what-psalm-reports). psalm/tester finds the suites, runs them beside each other, skips fixtures whose requirements do not hold, fills in expectations, and reports. A run never passes on something that was not checked.

[Upgrading from alies-dev/psalm-tester](UPGRADING.md) · [JSON report](docs/json-report.md) · [AI agents](#using-with-ai-agents) · [Changelog](CHANGELOG.md)

## Install

```shell
composer require --dev psalm/tester
```

| | 0.2 |
|---|---|
| Psalm | `^6.24` or `^7.55`, the first versions with all of `psalm --test` that psalm/tester needs. See [Psalm 6](#psalm-6) |
| PHP | `^8.2` |
| Systems | Linux and macOS, with `ext-posix`: the package installs without it, as on Windows, but runs no suite there. `ext-pcntl` is optional: without it there are no worker threads, and after Ctrl+C the Psalm processes go on to their end and temporary files stay |

## Quick start

1. Create the first suite. `init` writes `tests/psalm/default/` with a `psalm.xml` for your plugin class (`extra.psalm.pluginClass` of `composer.json`), or for the files in `stubs/`, and an example fixture. It also adds a `.gitignore` line and the Composer script `test:psalm`.

    ```shell
    vendor/bin/psalm-tester init
    ```

2. Write a fixture, here `tests/psalm/default/fixtures/Count.php`. `?` stands for what you do not want to type yourself.

    ```php
    <?php // acme_count() never returns a negative number

    declare(strict_types=1);

    use function Psalm\Testing\assertType;

    assertType('?', acme_count([1, 2]));
    acme_count('x'); // error: ?
    ```

3. Fill it in, and review the printed diff: it is what Psalm says today, not what is right.

    ```shell
    vendor/bin/psalm-tester bless tests/psalm/default/fixtures/Count.php
    ```

    ```diff
    -assertType('?', acme_count([1, 2]));
    +assertType('int<0, max>', acme_count([1, 2]));
    -acme_count('x'); // error: ?
    +acme_count('x'); // error: InvalidArgument "Argument 1 of acme_count expects array<array-key, mixed>, but 'x' provided"
    ```

4. Run all suites, locally and [in CI](#continuous-integration).

    ```shell
    vendor/bin/psalm-tester run
    ```

    ```text
    psalm-tester 0.2.0, Psalm 7.54.0, PHP 8.5.1, 1 suite, 2 fixtures

    tests/psalm/default  2 passed  0.7 s

    OK: 2 passed. Exit code 0.
    ```

## Suites

A suite is a directory with a `psalm.xml` and `fixtures/`. Without paths, `run` takes every `tests/psalm/*/psalm.xml`.

```text
tests/psalm/default/psalm.xml        # loads the plugin or the stubs under test
tests/psalm/default/fixtures/**.php  # one test per file
tests/psalm/default/support/**.php   # optional declarations that fixtures share
```

```xml
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="false" loadLibraryPlugins="false" xmlns="https://getpsalm.org/schema/config">
    <plugins>
        <pluginClass class="Acme\PsalmPlugin\Plugin"/>
    </plugins>
    <projectFiles>
        <directory name="fixtures"/>
        <!-- <directory name="support"/> when there is one -->
        <ignoreFiles>
            <directory name="../../../vendor"/>
        </ignoreFiles>
    </projectFiles>
</psalm>
```

- **One suite per config.** Psalm analyses all fixtures of a suite in one run. Another error level, PHP version or plugin setting needs another suite. Suites can share parts of `psalm.xml` with XInclude. `psalm.xml` cannot be a symbolic link.
- **`errorLevel` left out means 2.** Then Psalm reports the issues of level 1, such as `MixedAssignment`, as infos, which no comment can expect.
- **Psalm runs in the directory of `psalm.xml`**, unless that sets `resolveFromConfigFile="false"`. Relative paths start there and not in the root of the project, also those in the configuration of a plugin.
- **One namespace per fixture**, if it declares anything. Two fixtures that declare the same class give a `DuplicateClass`, and one of them is not checked.
- **A fixture uses its own declarations and `support/`**, never another fixture's. A [scoped run](#scoped-runs) leaves the others out. If `support/` declares functions, set `allFunctionsGlobal="true"`, or Psalm reports them as undefined.
- **`loadLibraryPlugins="false"`** keeps Psalm from [enabling its bundled plugins](https://psalm.dev/docs/running_psalm/configuration/#loadlibraryplugins) for the libraries in your `composer.json`. Without it, the suite can depend on plugins that `psalm.xml` does not name.

## Expectations

```php
<?php // Calls of acme_forbidden() are reported

namespace Forbidden;

use function Psalm\Testing\assertType;

assertType('int<0, max>', \acme_count([1, 2]));
\acme_forbidden(); // error: AcmeForbiddenCall "must not be called"

// error: InvalidArgument, AcmeForbiddenCall
\acme_count(\acme_forbidden());
```

[Psalm's documentation](https://psalm.dev/docs/running_psalm/command_line_usage/#testing-what-psalm-reports) defines the comments and `assertType()`, and `psalm --test` gives a fixture the same meaning as `psalm-tester run`. In short:

- A comment that only looks like an expectation, such as `// eror: InvalidArgument` or `// error@-1: InvalidArgument`, fails.
- Any error without a comment fails the run. A fixture without expectations is a valid "no errors here" test.
- A comment expects an **error**. An issue at `info` level does not match and does not count. To test one, use a suite whose `psalm.xml` reports it as an error.
- An `assertType()` that Psalm never reaches, after an `exit` for example, is unchecked, not passed.

The `//` comment on the `<?php` line is the title of the fixture and is printed when it does not pass. More `//` lines before the first statement are its description.

psalm/tester adds rules that `psalm --test` does not have. Each one only makes a run stricter:

| Rule | Otherwise |
|---|---|
| The plugin under test was loaded, from the code of this project and not from `vendor/`, also when `COMPOSER_VENDOR_DIR` names another directory. It is `extra.psalm.pluginClass` of `composer.json`, or `--plugin=CLASS`. A package without one (stubs, a config) skips this rule, unless its `type` is `psalm-plugin` | unchecked |
| At least one fixture of the suite that is not skipped has an expectation: an `// error:` comment or a call of `assertType()` | unchecked |
| No file of the suite changed during the run | unchecked |
| No string names `Psalm\Testing\assertType`, since Psalm can miss a call made through it | failed |

### Requirements

A fixture can say what it needs. If that does not hold, it is skipped: Psalm does not analyse it, and it does not fail the run.

```php
<?php // Collection::first() with a default

declare(strict_types=1);

// psalm-tester: requires laravel/framework ^13
// psalm-tester: requires ext-redis
```

| Directive | Holds when |
|---|---|
| `requires vendor/package [constraint]` | the package is installed, in a version that satisfies the Composer constraint |
| `requires php <constraint>` | the PHP that runs Psalm satisfies it. The PHP version Psalm analyses for is `phpVersion` in `psalm.xml` |
| `requires ext-name [constraint]` | the extension is loaded, in a version that satisfies the constraint. As in Composer, a version that is no number, such as that of `ext-mysqlnd`, is 0 |
| `requires class Name`, also `interface`, `trait`, `enum` | the autoloader of the project finds it |

A directive is a `//` or `#` line before the first statement (`declare(strict_types=1);` may come first). All directives of a fixture have to hold. A directive that is malformed, comes later or is in `support/` fails. A skipped fixture still fails for a `?` and, when the whole suite runs, for a malformed `// error:` comment. A run in which every fixture of a suite, or every selected one, is skipped is unchecked.

`psalm --test` does not know these directives and analyses every fixture, so run a suite that has them through psalm/tester.

## Commands

`vendor/bin/psalm-tester list` shows all commands, and `--help` the options of one. The command without a name is `run`.

### `run [options] [PATH ...]`

A path is a suite directory, its `psalm.xml`, a fixture, or a directory inside `fixtures/`. A path that selects no fixture is a usage error, and so are filters that match none of the selected fixtures.

| Option | |
|---|---|
| `--filter=PATTERN` | Only the fixtures whose path inside `fixtures/` or [title](#expectations) matches this regular expression, in upper or lower case. With several `--filter`, one of them has to match |
| `--whole-suite` | Analyse the whole suite of each path or filter and only show the given fixtures |
| `--jobs=N` | How many Psalm processes and worker threads run at once. Default: what the cores and the free memory allow |
| `--threads=N` | Worker threads per suite, never more than `--jobs`. Default: the free jobs, for large suites |
| `--memory-limit=SIZE` | Memory of each Psalm process and worker thread, such as `512M` or `8G`. Default: Psalm's own variable [`PSALM_MEMORY_LIMIT`](https://psalm.dev/docs/running_psalm/command_line_usage/#memory-limit), else `4G`. A suite that needs more is unchecked. The limit is not one of the whole run, which can take it once per job. `-1` for no limit |
| `--no-cache` | Run [cold](#cache) |
| `--format=FORMAT` | `text`, [`json`](docs/json-report.md) or `github` (the text and an annotation per mistake). Default: `github` in GitHub Actions, else `text` |
| `--log-junit=FILE` | Also write a JUnit XML report, with one test case per fixture |
| `--psalm=PATH` | The Psalm to run. Default: `vendor/bin/psalm`. A development branch needs an alias such as `7.x-dev`, which tells its major version: from Composer or, in a checkout of Psalm, from its `composer.json` |
| `--plugin=CLASS` | The plugin under test. Default: `extra.psalm.pluginClass` of `composer.json` |
| `-v`, `--verbose` | Also show what passed, the skipped fixtures and the infos |

The verdicts and the JSON report are the same for any `--jobs` and `--threads`.

#### Scoped runs

A fixture, a directory inside `fixtures/` or a `--filter` makes a scoped run of its suite, unless that is every fixture of the suite. It is a run of [`psalm --test` with paths](https://psalm.dev/docs/running_psalm/command_line_usage/#some-of-the-fixtures), as if the other fixtures did not exist. `support/` and the rest of `<projectFiles>` stay, and errors there count.

It leaves out what needs the whole suite: unused code, `ClassMustBeFinal`, unused suppressions and the type coverage. A comment that expects such an issue, and any expectation inside a trait, leaves its fixture unchecked. Use `--whole-suite` for it. Selected fixtures that `psalm.xml` leaves out make the run unchecked.

A run of a whole suite with skipped fixtures writes a copy of `psalm.xml` beside it and removes it at the end. Add `.psalm-tester-*.xml` to `.gitignore`, since a killed run can leave one behind. Such a suite needs its `<projectFiles>` in `psalm.xml` itself, not in a file it includes, with the directories of the skipped fixtures and not their names.

### `bless FIXTURE ... [--local]`

Replaces `assertType('?', $x)` with the type Psalm infers and `// error: ?` with the errors that the comment is about and no other comment takes. It runs the whole suite, prints the diff, writes the files and runs the suite again. `--no-cache`, `--memory-limit`, `--psalm` and `--plugin` work as for `run`.

It writes nothing and exits with 1 when a `?` cannot be filled, when something in the suite was not checked, when a file changed since Psalm read it, and in CI. Agents and some terminals set the variable `CI` on a developer's machine: pass `--local` there.

A `?` that is not filled in fails, in `run` and in `psalm --test`.

### `init [--skills]`

Writes the first suite, see [Quick start](#quick-start). It writes nothing when `tests/psalm/default/` exists.

`--skills` also adds the [agent skill](#using-with-ai-agents), and works in a project that has the suite too. It leaves entries that exist alone, and copies the skills where it cannot link them.

### `init-ci [--force]`

Writes a workflow for GitHub Actions that tests the lowest, the highest and the next versions, see [Continuous integration](#continuous-integration).

### Shell completion

For `bash`, `zsh` and `fish`. Add the line to the configuration of your shell, with the absolute path of a project that has psalm/tester:

```shell
eval "$(/path/to/project/vendor/bin/psalm-tester completion bash)" # ~/.bashrc
eval "$(/path/to/project/vendor/bin/psalm-tester completion zsh)"  # ~/.zshrc, after compinit
/path/to/project/vendor/bin/psalm-tester completion fish | source  # ~/.config/fish/config.fish
```

## Output

The tested versions, everything that is not a pass, then a line per suite.

```text
psalm-tester 0.2.0, Psalm 7.54.0, PHP 8.5.1, 5 suites, 1099 fixtures
With laravel/framework v13.49.0, orchestra/testbench-core v11.8.1, symfony/mime v8.2.2
```

A result holds for these versions only. The second line has the packages that a fixture [requires](#requirements), and the libraries that `composer.json` has in `require-dev` and also limits in `conflict`. The JSON and JUnit reports list all installed packages that `composer.json` requires. A development version has its commit, as in `dev-master@39c83fe`.

A wrong type:

```text
psalm-tester 0.2.0, Psalm 7.54.0, PHP 8.5.1, 1 suite, 2 fixtures

FAIL  tests/psalm/default/fixtures/Count.php
      acme_count() never returns a negative number
  tests/psalm/default/fixtures/Count.php:7:1
    7 | assertType('int', acme_count([1, 2]));
      | ^ expected int, Psalm inferred int<0, max>

tests/psalm/default  1 passed, 1 failed  0.4 s

FAILED: 1 passed, 1 failed. Exit code 2.
```

A missing error:

```text
FAIL  tests/psalm/default/fixtures/Forbidden.php
      Calls of acme_forbidden() are reported
  tests/psalm/default/fixtures/Forbidden.php:5:17
    5 | acme_count([]); // error: AcmeForbiddenCall "must not be called"
      |                 ^ Psalm reported no AcmeForbiddenCall "must not be called" on line 5
```

If the line has that error with another message, the finding says so: `the message differs: expected a part "may not be called", Psalm reported "acme_forbidden() must not be called"`. If the error is an `info` there, it says that too: `Psalm reported AcmeForbiddenCall as info on line 5, and a marker takes errors only`.

An unchecked fixture:

```text
UNCHECKED  tests/psalm/default/fixtures/Early.php
      A call that Psalm never reaches
  tests/psalm/default/fixtures/Early.php:8:1
    8 | assertType('int<0, max>', acme_count([1]));
      | ^ Psalm did not analyze this assertType() call

tests/psalm/default  2 passed, 1 unchecked  0.4 s

NOT CHECKED: 2 passed, 1 unchecked. Exit code 255: what was not checked is not known to pass.
```

A scoped run:

```text
psalm-tester 0.2.0, Psalm 7.54.0, PHP 8.5.1, scoped: 1 of 2 fixtures of tests/psalm/default

tests/psalm/default  1 passed  0.7 s

OK (scoped): 1 passed. 1 fixture was not analysed: run `vendor/bin/psalm-tester run tests/psalm/default` before pushing.
Exit code 0.
```

## Exit codes

| Code | Meaning |
|---|---|
| 0 | Every fixture passes. Skipped fixtures do not count |
| 2 | A mismatch: a wrong type, a missing or an unexpected error, a malformed comment, an unfilled `?`, type coverage below `minTypeCoverage` |
| 255 | Something was not checked, so it is not known to pass: a file or call Psalm did not analyse, a crash, a plugin that was not loaded, a suite without any expectation, a file that changed during the run |
| 1 | A usage error, such as an unknown option or a path that selects no fixture, or a refused `bless`, `init` or `init-ci` |

255 wins over 2, and 2 over 0, across all suites.

## Continuous integration

```shell
vendor/bin/psalm-tester init-ci
```

This writes `.github/workflows/psalm-tester.yml`, unless it exists (`--force` overwrites it). It runs your suites in three jobs:

| Job | What it installs | When |
|---|---|---|
| `lowest` | The lowest PHP and the oldest packages that `composer.json` allows. It fails when you allow a version that your plugin does not work with | Pull requests, every night |
| `highest` | The newest releases, on the newest PHP that all installed packages allow | Pull requests, every night |
| `vimeo/psalm:7.x-dev` | The code of the next Psalm, and the newest releases of the rest. It fails before your users see the problem | Every night, so it blocks no pull request |

The jobs use `composer update`, so a `composer.lock` has no effect on them. To test another version, add an entry to a matrix:

```yaml
          # to `include` of the job psalm-tester: a version between the lowest and the highest
          - versions: Laravel 12
            php: '8.2'
            update: --with=laravel/framework:^12

          # to `package` of the job development: the next release of a library
          - 'laravel/framework:13.x-dev'
```

GitHub tells whoever changed the schedule last when a nightly run fails. In a public repository it stops the schedule after 60 days without activity.

For a package with `"php": "^8.2"` and its code in `src/`, the workflow is:

```yaml
name: Psalm tests

on:
  pull_request: null
  workflow_dispatch: null
  # Every night, since new versions of Psalm and of the libraries come without a commit here
  schedule:
    - cron: '19 3 * * *'
  # Run on push to the main branch as well:
  # push:
  #   branches:
  #     - main

permissions:
  contents: read

jobs:
  # Tests what Psalm reports for the files in tests/psalm/, with the oldest and with the newest versions
  psalm-tester:
    name: psalm-tester (${{ matrix.versions }})
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        include:
          # The oldest versions of PHP and of all packages that composer.json allows
          - versions: lowest
            php: '8.2'
            update: --prefer-lowest
          # The newest releases, on the newest PHP that all installed packages allow
          - versions: highest
            php: '8.6'
            update: ''
    steps:
      - uses: actions/checkout@v7

      - uses: shivammathur/setup-php@v2
        with:
          php-version: ${{ matrix.php }}
          coverage: none

      - name: Install dependencies
        run: composer update --no-interaction --no-progress --prefer-stable ${{ matrix.update }}

      # Psalm's scan cache pays only between runs that change nothing but fixtures, and saves little with many small suites.
      # The nightly runs fill it for pull requests too. Each run saves its own entry, since one of actions/cache never
      # changes:
      # - uses: actions/cache@v6
      #   with:
      #     path: ~/.cache/psalm-tester
      #     key: psalm-tester-${{ runner.os }}-${{ matrix.php }}-${{ hashFiles('composer.lock') }}-${{ hashFiles('composer.json', 'src/**') }}-${{ github.run_id }}
      #     restore-keys: |
      #       psalm-tester-${{ runner.os }}-${{ matrix.php }}-${{ hashFiles('composer.lock') }}-${{ hashFiles('composer.json', 'src/**') }}-
      #       psalm-tester-${{ runner.os }}-${{ matrix.php }}-${{ hashFiles('composer.lock') }}-

      # Under GitHub Actions it annotates the pull request with each mistake.
      #
      # Tips:
      #  - in a build of a release, analyse without a cache: --no-cache
      #  - when the job runs out of memory, run fewer processes at once: --jobs=2
      #  - Composer ends a run after 5 minutes: for a longer one, set the variable COMPOSER_PROCESS_TIMEOUT to 0
      - name: Run psalm-tester
        run: composer exec -- psalm-tester run

  # The same with code that is not released yet, to see what the next release breaks. It does not run for pull requests,
  # so it blocks none
  development:
    name: psalm-tester (${{ matrix.package }})
    if: github.event_name != 'pull_request'
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        # A package and its branch, as Packagist names it. Each one gets a job, so add those of your libraries
        package:
          - 'vimeo/psalm:7.x-dev'
    steps:
      - uses: actions/checkout@v7

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.6'
          coverage: none

      - name: Install dependencies
        run: composer update --no-interaction --no-progress --prefer-stable --with='${{ matrix.package }}'

      - name: Run psalm-tester
        run: composer exec -- psalm-tester run
```

Under GitHub Actions `run` annotates the pull request. For other services, `--log-junit=FILE` writes a report that most of them can show.

Psalm requires some plugins itself, such as `psalm/plugin-laravel ^4.22`. In a checkout of such a plugin, Composer does not know that the branch is version 4, and installs an old Psalm that did not require the plugin yet, or none. The variable `COMPOSER_ROOT_VERSION` tells it. `init-ci` sets it for these plugins, to `4.x-dev` for example. Change it when your branch becomes another major version.

On PHP 8.4 and later, the oldest dependencies of Psalm crash its worker processes. Test the lowest versions on PHP 8.2 or 8.3.

## Cache

psalm/tester keeps Psalm's scan cache between runs, one for each suite. The caches are in `$XDG_CACHE_HOME/psalm-tester` (`~/.cache/psalm-tester` by default), and one is only used again while these stay the same:

- the versions of Psalm and PHP, and the installed packages
- every file of the project, except `vendor/`, `.git`, `node_modules` and the PHP files in `fixtures/`
- the files outside of the project that `composer.json` loads or `psalm.xml` names as stubs

After a change, the first run is cold, the second one fills the cache and is slower, and later ones are warm. The first run leaves only a marker, not a filled scan cache.

A filled cache takes about 50 to 75 MB and 2,700 files for each suite, however small the suite is: most of it is what Psalm reads of `vendor/` and of PHP itself. Any edit in the project outside of `fixtures/` leaves the caches of all suites behind, and the second run after it fills new ones. A run that uses a cache removes the older ones of its suites once nothing has used them for 10 minutes, so edits in quick succession add up until then. Each git worktree has caches of its own. Those of a suite that nobody ran for 30 days go too, and you can delete the directory at any time.

Pass `--no-cache` when filling costs more than it saves:

- With many small suites. The 13 suites of psalm-plugin-phpunit take 2.9 s cold, 5.6 s to fill and 2.7 s warm, see [Speed](#speed).
- While you edit the plugin or `support/` before almost every run.
- In CI, unless the job restores the directory. It is cold there anyway, which is best for most plugins.

A suite also runs cold when psalm/tester cannot know what it depends on: a link that leads nowhere, a plugin file or an autoloader outside of the project, a `classmap` with a wildcard outside of it, more than 20,000 files or 256 MB outside of `vendor/`. `-v` says why. A suite whose `psalm.xml` sets `cacheDirectory` always runs cold, and so does every suite when neither `XDG_CACHE_HOME` nor `HOME` is set.

Psalm scans a changed fixture again, but not the others. If your plugin reads one fixture while Psalm scans another, or a file outside of the project, declare those files with `Psalm\Plugin\PluginFileReadsInterface`: Psalm then keys its caches on them. For anything else, such as an environment variable, pass `--no-cache`.

## Psalm 6

Suites work the same on Psalm 6.24 and later. One suite can run on both majors, and `// psalm-tester: requires vimeo/psalm ^7` limits a fixture to one. What is different on Psalm 6:

- **Code after an error.** Psalm 6 stops at some errors, such as `NullReference`, and skips the rest of the block. That is unchecked (255), also when a comment expects the error. Put such an error at the end of its function, or into a fixture of its own. The rest of the same expression is not analysed either, and nothing tells you: when `$x` is `null`, `$x->go(missing()); // error: NullReference` passes, while Psalm 7 reports `missing()` too. Give such arguments a statement of their own. An `assertType()` in that place is unchecked (255).
- **Taint analysis.** With `runTaintAnalysis="true"`, Psalm 6 does not report unused variables, `foreach` values and parameters, `ComplexFunction` and `ComplexMethod`. A comment that expects one fails, and one that no comment expects stays unseen. Test them in another suite.
- **`assertType()` by another name.** A call through a variable whose text comes from a nowdoc, a concatenation or a string with escape sequences (`"Psalm\x5cTesting\x5cassertType"`) is not seen on Psalm 6, and nothing tells you. Psalm 7 sees it. Call `assertType()` by its name.
- **Fewer issues.** Psalm 6 has no `MissingTypeArguments`, for example. A comment that expects an issue Psalm 6 does not have fails there.
- **No type coverage.** Psalm 6 ignores `minTypeCoverage` in `psalm.xml`.
- **No cache.** `psalm --test` always runs cold.
- **`COMPOSER_VENDOR_DIR`.** Psalm 6 does not look there for the autoloader. psalm/tester still does for the Psalm to run, and for what counts as a package and not as the plugin under test. Pass `--psalm=vendor/bin/psalm` to run the one of the project.
- `loadLibraryPlugins` has no effect, since Psalm 6 has no bundled plugins. `<stubs>` takes files only, no directories.

## Speed

Fastest of several runs with Psalm 7.54.0 on a 16 core M4 that was also doing other work, so read them as proportions:

| Suites | Cold | Filling the cache | Warm |
|---|---|---|---|
| psalm-plugin-mockery: 1 suite, 8 fixtures | 1.7 s | 2.2 s | 0.8 s |
| psalm-plugin-phpunit: 13 suites, 483 fixtures | 2.9 s | 5.6 s | 2.7 s |
| psalm-plugin-laravel: 5 suites, 1,099 fixtures | 9.3 s | 12.5 s | 5.5 s |

- Every suite starts Psalm and boots the plugin once more. Add a fixture to an existing suite when its config fits.
- A run takes at least as long as its slowest suite. Large suites get worker threads, one more per 48 fixtures and at most 8.
- By default a run uses one job per core, but no more than one per GB of free memory. Lower `--jobs` if the machine swaps.
- While you work on one fixture, pass its path or `--filter`.

## Using with AI agents

The package ships an [agent skill](https://agentskills.io), [psalm-tester-write-fixtures](skills/psalm-tester-write-fixtures/SKILL.md). Agents do not look into `vendor/`, so add it to your project, in one of these ways:

- Link it into `.agents/skills/` (Codex, Cursor, Amp and others) and `.claude/skills/` (Claude Code):

    ```shell
    vendor/bin/psalm-tester init --skills
    ```

    By hand:

    ```shell
    mkdir -p .agents/skills .claude/skills
    ln -s ../../vendor/psalm/tester/skills/psalm-tester-write-fixtures .agents/skills/psalm-tester-write-fixtures
    ln -s ../../vendor/psalm/tester/skills/psalm-tester-write-fixtures .claude/skills/psalm-tester-write-fixtures
    ```

- Let [`llm/skills`](https://github.com/roxblnfk/skills) copy it, and update the copy when Composer updates the package:

    ```shell
    composer require --dev llm/skills
    composer skills:init --quick --target=.agents/skills --alias=.claude/skills
    ```

[llms.txt](llms.txt) is an index of the documentation.

## Planned: the type ledger

Version 1.0 will also record the types that Psalm infers in a corpus of plain PHP files, and show which ones a change of the plugin or of Psalm alters ([#1](https://github.com/psalm/psalm-tester/issues/1)). It needs no second pipeline. A flag on `Plan\RunPlan` will ask Psalm for its type report in the same run, a field on `Produce\Evidence` will carry it, and a new module `Ledger` will compare it with the recorded one. Selection, scheduling and evidence are those of `run`, and a type that you pin becomes an `assertType()` call, which `bless` can already write.
