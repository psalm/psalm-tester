# Results

The tested versions, everything that is not a pass, then a line per suite.

```text
psalm-tester 0.2.0, Psalm 7.54.0, PHP 8.5.1, 5 suites, 1099 fixtures
With laravel/framework v13.49.0, orchestra/testbench-core v11.8.1, symfony/mime v8.2.2
```

A result holds for these versions only. The second line has the packages that a fixture [requires](fixtures.md#requirements), and the libraries that `composer.json` has in `require-dev` and also limits in `conflict`. The JSON and JUnit reports list all installed packages that `composer.json` requires. A development version has its commit, as in `dev-master@39c83fe`.

## A wrong type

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

## A missing error

```text
FAIL  tests/psalm/default/fixtures/Forbidden.php
      Calls of acme_forbidden() are reported
  tests/psalm/default/fixtures/Forbidden.php:5:17
    5 | acme_count([]); // error: AcmeForbiddenCall "must not be called"
      |                 ^ Psalm reported no AcmeForbiddenCall "must not be called" on line 5
```

If the line has that error with another message, the finding says so: `the message differs: expected a part "may not be called", Psalm reported "acme_forbidden() must not be called"`. If the error is an `info` there, it says that too: `Psalm reported AcmeForbiddenCall as info on line 5, and a marker takes errors only`.

## An unchecked fixture

```text
UNCHECKED  tests/psalm/default/fixtures/Early.php
      A call that Psalm never reaches
  tests/psalm/default/fixtures/Early.php:8:1
    8 | assertType('int<0, max>', acme_count([1]));
      | ^ Psalm did not analyze this assertType() call

tests/psalm/default  2 passed, 1 unchecked  0.4 s

NOT CHECKED: 2 passed, 1 unchecked. Exit code 255: what was not checked is not known to pass.
```

## A scoped run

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
| 2 | A mismatch: a wrong type, a missing or an unexpected error, a malformed comment or `requires` directive, an unfilled `?`, type coverage below `minTypeCoverage` |
| 255 | Something was not checked, so it is not known to pass: a file or call Psalm did not analyse, a crash, a plugin that was not loaded, a suite without any expectation, a file that changed during the run |
| 1 | A usage error, such as an unknown option or a path that selects no fixture, or a refused `bless`, `init` or `init-ci` |

With 2, there is a mistake in the source: in the fixture, or in the plugin, stub or config that it tests. The message says which line to look at. With 255, there was something that Psalm did not get to, so nothing is known about it. Find out why first, since the fixture itself may be right.

255 wins over 2, and 2 over 0, across all suites.
