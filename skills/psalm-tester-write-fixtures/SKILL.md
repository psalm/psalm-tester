---
name: psalm-tester-write-fixtures
description: 'Write, change or debug fixtures that test what Psalm reports, in a project that uses psalm/tester. Use when adding a test for a Psalm plugin, a stub, a Psalm config or the docblock types of a library, when editing files under tests/psalm/, when asserting an inferred type with assertType() or an expected issue with an "// error:" comment, or when vendor/bin/psalm-tester fails or exits with 255.'
---

# Writing psalm/tester fixtures

A fixture is a PHP file that Psalm analyses and never executes. It says which types and errors Psalm has to find. When this skill and the installed version disagree, the files in `vendor/psalm/tester/docs/` win.

## Steps

1. Pick the suite: a directory `tests/psalm/<suite>/` whose `psalm.xml` already turns on what you test. Create another suite only for another config. If there is none, run `vendor/bin/psalm-tester init`.
2. Write one file per behaviour under `fixtures/`:

    ```php
    <?php // acme_count() never returns a negative number

    declare(strict_types=1);

    namespace Count\NeverNegative;

    use function Psalm\Testing\assertType;

    assertType('int<0, max>', \acme_count([1, 2]));
    \acme_count('x'); // error: InvalidArgument "expects array"
    ```

3. Run it: `vendor/bin/psalm-tester run --format=json tests/psalm/default/fixtures/Count/NeverNegative.php`.
4. Prove that it tests something: `vendor/bin/psalm-tester prove tests/psalm/default/fixtures/Count/NeverNegative.php` runs it with and without the plugin. If it passes both times, add an expectation that fails without the plugin.
5. Run everything once: `vendor/bin/psalm-tester run`. A run with a path or `--filter` leaves out what needs the whole suite.

## Rules

- The comment on the `<?php` line is the title. Say what Psalm has to do, not how.
- Give each fixture that declares something its own namespace, equal to its path. All fixtures of a suite share one symbol table.
- Use only the fixture's own declarations and those in `support/` of the suite.
- `// error: Type` or `// error: Type "part of the message"` at the end of a line expects that error on the line. Alone on a line, it is about the next line of code and the docblock before it. Separate several errors with commas. It must be exactly this form: no `/* */`, no line offsets, one item per error.
- A comment expects errors only, never an issue at `info` level.
- `assertType('T', $x)` compares the exact type. Call it by its name with a literal string.
- Test the negative case too: the similar code that must not be reported. It needs no comment, since any unexpected error fails.
- A fixture that needs a package, PHP version or extension says so before its first statement: `// psalm-tester: requires laravel/framework ^13`.
- A fixture that only shows that something is not reported says so before its first statement: `// psalm-tester: guard <what is not reported>`. Put one that notices the plugin beside it: a guard also passes when the plugin is broken. Never add `guard` only to make `prove` pass.
- Never make a fixture pass with `@psalm-suppress`, a changed `psalm.xml` or a looser text, unless that is what you test.

## Placeholders

Write `assertType('?', $x)` and `// error: ?`, then fill them in:

```shell
vendor/bin/psalm-tester bless --local tests/psalm/default/fixtures/Count/NeverNegative.php
```

`--local` says that this is not a CI run, for environments that set `CI`. Never use it in CI. The result is what Psalm says now: compare each value with what the plugin or stub should do before you keep it.

## Reading the result

| Exit code | Do |
|---|---|
| 0 | Done, if the run had no path and no `--filter`. |
| 2 | Read `problems` of the suite: an error in another file, or the type coverage. Then read `details` of the files with the verdict `fail`: `expected` and `actual`, or `missing_issue` and `unexpected_issue`. Decide whether the code or the expectation is wrong. |
| 255 | Something was not checked. Read `problems` of the suite first, then `details`. Common causes: an `assertType()` in unreachable code, two fixtures that declare the same class, a file outside `<projectFiles>`, a crash, the plugin not loaded, only skipped fixtures. |
| 1 | The command is wrong: stderr says why. |

```shell
vendor/bin/psalm-tester run --format=json | jq -r '.suites[] | .problems[].message, .files[].reasons[]'
```

- `whole_suite_marker`: the fixture expects an issue such as `UnusedClass`, or something in a trait. Run it with `--whole-suite`.
- `Psalm reported X as info on line N`: raise X to an error in the `psalm.xml` of a suite, see the rules above.
- The report format is in `vendor/psalm/tester/docs/json-report.md`, and what comments and `assertType()` accept is in [Psalm's documentation](https://psalm.dev/docs/running_psalm/command_line_usage/#testing-what-psalm-reports).
