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
| `--isolation=groups`, `--isolation=alone` | Also ask whether each fixture stands [on its own](#on-its-own) |
| `--format=json` | [What each fixture does without the plugin](json-report.md#prove), for programs |
| `-v` | Also list the guards, and do not cut lists after 10 fixtures |

The paths, `--filter`, `--jobs`, `--memory-limit`, `--psalm` and `--plugin` are those of `run`. `prove` takes two to three times as long as `run --no-cache`.

## In CI

Use `--since` for pull requests. An existing suite can start with it as it is: git knows which fixtures are old, so there is no list of exceptions. It needs the history, which `actions/checkout` fetches with `fetch-depth: 0`.

```yaml
- run: vendor/bin/psalm-tester prove --since="origin/$GITHUB_BASE_REF"
```

Exit codes: 0 when each fixture notices the plugin or is a guard, 2 when one does not, fails or depends on others, 255 when it is not known, as after a crash without the plugin, and 1 for a usage error.

## Limits

- One expectation that fails without the plugin is enough for "noticed". The others of that fixture may hold anyway.
- "Noticed" is about the plugin as a whole, not about one handler.
- If Psalm crashes without the plugin, for example since a helper of the tests uses its classes, the suite needs the plugin to run at all. `prove` prints the crash and ends with 255, since nothing is known about any fixture.

## On its own

Psalm analyses all fixtures of a suite as one program, so one fixture can change what it reports for another. A fixture then passes, or fails, only because of its neighbour: they declare the same class, use the same session key in a taint analysis, or your plugin keeps something in a static property. `prove --isolation=groups` finds them:

```text
LEAK  tests/psalm/default/fixtures/Orders.php
  It passes beside the other fixtures and fails alone: line 8: expected 5, Psalm inferred mixed
  Because of tests/psalm/default/fixtures/Items.php
```

It runs the suite in groups and compares each verdict with that beside all others. Up to 12 fixtures run alone. More are split so that every two are apart at least once, 24 runs for 500 fixtures. For the first five leaks of a suite it then searches for the cause. With four real plugins this took 3 to 15 times as long as `run --no-cache`, the most for the largest one, so it suits a nightly job. With `--since`, a leak counts when the fixture that depends on others is new, or depends on a new one.

What it does not see:

- A fixture that several others influence in the same way, when each of its groups has one of them. The more there are, and the smaller the suite, the likelier that is. `--isolation=alone` finds them too, with a run of Psalm for each fixture.
- What only a run of the whole suite reports, such as `UnusedClass` or `ClassMustBeFinal`.
- An influence that changes a type or a message, but no verdict.
- The order of the files, worker threads and the cache: these runs have one thread and no cache.

One test in several files stays together: a directory below `fixtures/` with at most 20 files that all use each other's classes or functions, in code or in a docblock tag, such as `Helper/code.php` and `Helper/tests/Helper.php`. Leaks between them are not looked for: `isolation.units` of the JSON report lists them.
