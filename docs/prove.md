# Do the tests notice the plugin?

Would your tests notice if the plugin did nothing? A green suite does not say: Psalm may report the same without the plugin. `prove` runs each suite a second time without it and lists the fixtures that pass both times.

```text
$ vendor/bin/psalm-tester prove
psalm-tester 0.2.0, Psalm 7.54.0, prove: 1 suite, 4 fixtures

HOLDS ANYWAY  tests/psalm/default: 1 fixture whose expectations hold without the plugin
  fixtures/Lengths.php  The length of a list

tests/psalm/default  2 noticed, 1 guarding, 1 hold anyway

1 fixture would also pass if the plugin did nothing. Do one of these for each:
- add an expectation that fails without the plugin;
- when it is there to show that something is not reported, say so in it: // psalm-tester: guard;
- delete it, when it only tests Psalm.

NOT PROVEN: 2 of 4 fixtures notice the plugin, 1 guard. Exit code 2.
```

Of each fixture that passes, it says one of these:

| | Without the plugin |
|---|---|
| noticed | Psalm analyses all of it, and it does not pass: the plugin makes the difference |
| guard | It passes, and says that this is its purpose |
| holds anyway | It passes, and all its expectations are met |
| no expectation | It passes, since it expects no errors and Psalm reports none |

## Guards

Some fixtures show that code is *not* reported, and pass without the plugin by their nature. Say so before the first statement, with a reason if you like. If such a fixture notices the plugin one day, it still passes.

```php
<?php // A mock may be passed where the class is expected
// psalm-tester: guard no InvalidArgument for a mock
```

A guard says nothing about whether your code runs: it also passes when the handler is broken or never registered. Put a fixture that notices the handler beside it.

## What is left out

The second run reads a copy of `psalm.xml` without the plugin under test and what else it names of your project: stubs, plugin files, and the `scanner` and `checker` of file extensions. What lies in the top-level directory of the suite, such as `tests/`, stays, and so do the plugins of `vendor/`, also those that Psalm enables by itself. In a package without a plugin, the stubs are what is tested. Nothing else differs: both runs have one thread and no cache. When nothing is left out, or Psalm does not analyse all of a fixture without the plugin, the answer is not known (255).

## Options

```shell
vendor/bin/psalm-tester prove [options] [PATH ...]
```

| Option | |
|---|---|
| `--since=COMMIT` | Of the fixtures, only those that are new, changed or moved since the branch left this commit or branch can fail the command. An error of the suite itself, such as one in `support/`, still does |
| `--format=json` | [What each fixture does without the plugin](json-report.md#prove), for programs |
| `-v` | Also list the guards, and do not cut lists after 10 fixtures |

The paths, `--filter`, `--jobs`, `--memory-limit`, `--psalm` and `--plugin` are those of `run`. `prove` takes two to three times as long as `run --no-cache`.

## In CI

Use `--since` for pull requests. An existing suite can start with it as it is: git knows which fixtures are old, so there is no list of exceptions. It needs the history, which `actions/checkout` fetches with `fetch-depth: 0`.

```yaml
- run: vendor/bin/psalm-tester prove --since="origin/$GITHUB_BASE_REF"
```

Exit codes: 0 when each fixture notices the plugin or is a guard, 2 when one does not or fails, 255 when it is not known, as after a crash without the plugin, and 1 for a usage error.

## Limits

- One expectation that fails without the plugin is enough for "noticed". The others of that fixture may hold anyway.
- "Noticed" is about the plugin as a whole, not about one handler.
- If Psalm crashes without the plugin, for example since a helper of the tests uses its classes, the suite needs the plugin to run at all. `prove` prints the crash and ends with 255, since nothing is known about any fixture.
