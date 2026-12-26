---
name: psalm-tester-migrate
description: 'Migrate the tests of a Psalm plugin, stub package or config to psalm/tester fixtures. Use when a repository tests Psalm with Behat or Codeception .feature files (weirdan/codeception-psalm-module), with .phpt files of alies-dev/psalm-tester, or with PHPUnit tests that call Psalm, and the user asks to convert, port or replace them.'
---

# Migrating to psalm/tester

Read the whole guide before you change anything, and follow it: `vendor/psalm/tester/docs/migrating.md`, or https://github.com/psalm/psalm-tester/blob/main/docs/migrating.md if the package is not installed yet. It has the conversion rules for each source, the pitfalls and the verification protocol. The suites, directives and commands are in `vendor/psalm/tester/README.md`.

What must not happen:

- **The old suite is removed before the protocol is complete.** It is the only evidence of what the tests checked. Run it first and keep its results.
- **Expectations come from `bless` alone.** They come from the old tests. `bless` records what Psalm says today, also when that is wrong.
- **A test disappears silently.** The numbers of old tests and fixtures match, or each difference has a reason in the pull request.
- **A green run is taken as proof.** The suite also has to fail without the plugin, on each planted failure, and on each mutation that the old suite catches.

Large suites (more than about 50 tests): write a throwaway script for the mechanical part, convert the rest by hand, and commit the two separately, so that a reviewer can tell them apart.

Finish with the results that the guide lists for the pull request. State what you did not run.
