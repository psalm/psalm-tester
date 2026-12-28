# JSON report

`vendor/bin/psalm-tester run --format=json` prints one JSON object to stdout. The same run gives the same bytes, whatever the number of processes, so the report has no times. Paths are relative to the working directory when they are inside it.

`version` is raised by a change that breaks a reader. New keys and new `kind` values can appear without one.

There is no report when the command ends with a usage error (exit code 1) or cannot read a file of a suite (255): the reason is on stderr.

```json
{
    "version": 1,
    "exit": 2,
    "versions": {
        "php": "8.5.1",
        "packages": {
            "acme/library": "1.6.15",
            "psalm/tester": "0.2.0",
            "vimeo/psalm": "7.54.0"
        }
    },
    "suites": [
        {
            "suite": "tests/psalm/default",
            "psalm": "7.54.0@86bca4c9fdc5282531ea1d9d13f9b2ce171e2ed8",
            "producer": "native",
            "verdict": "fail",
            "exit": 2,
            "scope": null,
            "problems": [],
            "issues": [
                {
                    "file": "tests/psalm/default/fixtures/Forbidden.php",
                    "line": 5,
                    "column": 1,
                    "severity": "error",
                    "type": "AcmeForbiddenCall",
                    "message": "acme_forbidden() must not be called",
                    "match": "marker"
                }
            ],
            "notes": [],
            "files": [
                {
                    "file": "tests/psalm/default/fixtures/Count.php",
                    "kind": "fixture",
                    "title": "acme_count() never returns a negative number",
                    "description": "",
                    "verdict": "fail",
                    "displayed": true,
                    "reasons": [
                        "tests/psalm/default/fixtures/Count.php:7: expected int, Psalm inferred int<0, max>"
                    ],
                    "notes": [],
                    "details": [
                        {
                            "file": "tests/psalm/default/fixtures/Count.php",
                            "kind": "assert_type",
                            "line": 7,
                            "column": 1,
                            "message": "expected int, Psalm inferred int<0, max>",
                            "verdict": "different",
                            "expected": "int",
                            "actual": "int<0, max>"
                        }
                    ]
                }
            ]
        }
    ]
}
```

## Versions

| Key | Value |
|---|---|
| `php` | The PHP that ran Psalm |
| `packages` | The installed versions by package name: Psalm, what `composer.json` requires, also for development, and what a fixture [requires](fixtures.md#requirements). A development version has its commit: `dev-master@39c83fe`. For a package that another one replaces or provides, it is the version that the other one names |

## Suites

| Key | Value |
|---|---|
| `suite` | The suite directory |
| `psalm` | The version that analysed the suite, `null` when the run left no evidence |
| `producer` | `native`: the evidence comes from `psalm --test` |
| `verdict` | `pass`, `fail` or `unchecked` |
| `exit` | The [exit code](results.md#exit-codes) of this suite. The one at the top is the worst of all suites |
| `scope` | `null` for the whole suite. For a scoped run `{"fixtures": selected, "analysed": selected and not skipped, "total": all of the suite}` |
| `problems` | Reasons that belong to no fixture: `verdict`, `kind`, `file` (or `null`), `line` (or `null`), `message` |
| `issues` | Every issue Psalm found, sorted by place. `severity` is `error` or `info`, as Psalm found it |
| `notes` | Texts: infos outside the files of the suite |
| `files` | The selected fixtures, then the support files, each sorted by path |

`match` says what became of an issue:

| `match` | |
|---|---|
| `marker` | An `// error:` comment expects it |
| `unexpected` | In a fixture or support file, and no comment expects it. An `info` does not fail |
| `outside` | In no file of the suite. An `error` fails the suite |

Kinds of `problems`:

| `kind` | |
|---|---|
| `no_evidence` | Psalm crashed, refused the config or left a report that contradicts itself, or every selected fixture is skipped |
| `changed` | A file of the suite changed during the run |
| `plugin_not_loaded` | The plugin under test was not loaded, or not from this project |
| `no_control` | No fixture that runs has an expectation |
| `policy` | A policy failed the run, such as `minTypeCoverage` |
| `left_out_yet_analysed` | A skipped or unselected fixture was analysed |
| `issue_outside`, `unchecked_outside` | An error, or something unchecked, in a file that is not the suite's or not selected, or behind a link that Psalm does not follow |

A problem in the source of such a file has one of the kinds that `details` uses for it, such as `assert_type_in_string`.

## Files

| Key | Value |
|---|---|
| `kind` | `fixture` or `support` |
| `title`, `description` | From the comments at the top of the file, `""` when there are none |
| `verdict` | `pass`, `fail`, `unchecked` or `skipped` |
| `displayed` | `false` for the fixtures that `--whole-suite` with a path or a filter does not show |
| `reasons`, `notes` | Texts: why it does not pass, and infos |
| `details` | The same as data: `file`, `kind`, `line` (or `null`), `column` (or `null`), `message`, and the keys below |

| `kind` of a detail | More keys |
|---|---|
| `assert_type` | `verdict` (`different`, or `invalid` when a type cannot be compared), `expected`, `actual` |
| `placeholder_assert_type` | `verdict` (`placeholder`), `expected`, `actual` |
| `assert_type_conflict`: one call, analysed with different types | `actual`, a list |
| `assert_type_not_analysed` | |
| `code_not_analysed`: Psalm 6 skipped the code after an error | |
| `assert_type_in_string` | |
| `missing_issue` | `type`, `text` (or `null`), `expected_line`: the line that has to have the error, while `line` is the line of the comment |
| `unexpected_issue`, `unexpected_info` | `type`, `issue_message` |
| `malformed_marker`, `placeholder_marker` | |
| `whole_suite_marker`: a scoped run cannot check it | |
| `malformed_directive`, `requires_in_support`, `guard_in_support` | |
| `skipped` | |
| `not_analysed` | |
| `nothing_proved`: see the `problems` of the suite | |

## Examples

```shell
# what does not pass
vendor/bin/psalm-tester run --format=json | jq -r '.suites[] | .problems[].message, .files[].reasons[]'

# the fixtures that pass
vendor/bin/psalm-tester run --format=json | jq -r '.suites[].files[] | select(.kind == "fixture" and .verdict == "pass") | .file'
```

## `prove`

`vendor/bin/psalm-tester prove --format=json` prints an object of its own, with its own `version`:

| Key | |
|---|---|
| `version`, `exit`, `psalm` | 1, the exit code and the version of Psalm |
| `since` | The option, or null |
| `suites` | Those that were run. With `--since`, only suites with a new, changed or moved fixture |

Each suite:

| Key | |
|---|---|
| `suite`, `exit` | Its directory, and the exit code it stands for |
| `verdict` | Of the run with the plugin: `pass`, `fail` or `unchecked` |
| `removed` | What the run without the plugin left out: classes, and paths as `psalm.xml` has them |
| `green_without` | Whether the whole suite passes without the plugin |
| `problem` | Why the two runs cannot be compared, such as a crash without the plugin with what Psalm printed, or null |

Each entry of its `fixtures`, without the skipped ones:

| Key | |
|---|---|
| `file`, `title` | As above |
| `effect` | `noticed`, `guard`, `holds_anyway`, `no_expectation`, or `unknown`: it does not pass, or Psalm did not analyse all of it without the plugin |
| `counts` | false for a fixture that is older than `--since` |
| `guard` | `reason` and `line` of the directive, or null |
| `without` | What is wrong without the plugin: `line`, `kind` and `message` of each mistake |

With `--isolation`, each suite has an object `isolation`, else null:

| Key | |
|---|---|
| `runs` | How many times Psalm ran for it |
| `problem` | Why not all is known, or null |
| `units` | The fixtures that are one test in several files and stayed together |
| `leaks` | The fixtures that depend on others: `file`, `together` (beside all others) and `apart` (without some of them), each with `verdict` and `reason`. `apart.alone` is false when `apart` is from a run with a part of the others. `causes` is the smallest set found that changes the verdict, empty when nobody looked |
