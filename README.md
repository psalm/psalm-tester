# psalm/tester

Tests for what [Psalm](https://psalm.dev) reports. You write plain PHP files that say which types Psalm has to infer and which errors it has to find. When a change of your code, of Psalm or of a library breaks that, the test fails.

```php
<?php // map() and first() keep the type of the items

use Acme\TypedList;

use function Psalm\Testing\assertType;

/** @param TypedList<int> $numbers */
function check(TypedList $numbers): void
{
    assertType('int|null', $numbers->first());

    $numbers->map(static fn(string $text): string => $text); // error: InvalidScalarArgument
}
```

Psalm analyses such a file and never executes it.

## Is it for you?

| You maintain | Your tests answer | Guide |
|---|---|---|
| **A library or framework** with generics or other docblock types | Do my users get the types that I promise? | [Test the types of a library](docs/testing-libraries.md) |
| **A Psalm plugin** | Does it report what it should, stay silent where it should, and infer the right types? | [Test a Psalm plugin](docs/testing-plugins.md) |
| **Stubs** for the code of others | Does Psalm understand that code with my stubs? | [Test stubs](docs/testing-stubs-and-configs.md#stubs) |
| **A Psalm config** that projects share | Does it forbid and allow the right code? | [Test a config](docs/testing-stubs-and-configs.md#a-config) |

It is not the tool to find errors in your application, which is what `vendor/bin/psalm` does, nor to test what code does when it runs.

## Quick start

1. Install it and create the first suite. `init` writes a `psalm.xml` and an example into `tests/psalm/default/`. If your package is a plugin or has a `stubs/` directory, the `psalm.xml` loads them.

    ```shell
    composer require --dev psalm/tester
    vendor/bin/psalm-tester init
    ```

2. Write a fixture, here `tests/psalm/default/fixtures/Count.php`. Put a `?` where you want to see what Psalm says.

    ```php
    <?php // acme_count() never returns a negative number

    declare(strict_types=1);

    use function Psalm\Testing\assertType;

    assertType('?', acme_count([1, 2]));
    acme_count('x'); // error: ?
    ```

3. Fill it in, and review the diff. It is what Psalm says today, which may be wrong.

    ```shell
    vendor/bin/psalm-tester bless tests/psalm/default/fixtures/Count.php
    ```

    ```diff
    -assertType('?', acme_count([1, 2]));
    +assertType('int<0, max>', acme_count([1, 2]));
    -acme_count('x'); // error: ?
    +acme_count('x'); // error: InvalidArgument "Argument 1 of acme_count expects array<array-key, mixed>, but 'x' provided"
    ```

4. Run all suites. When a type changes, you see where and how:

    ```shell
    vendor/bin/psalm-tester run
    ```

    ```text
    FAIL  tests/psalm/default/fixtures/Count.php
          acme_count() never returns a negative number
      tests/psalm/default/fixtures/Count.php:7:1
        7 | assertType('int<0, max>', acme_count([1, 2]));
          | ^ expected int<0, max>, Psalm inferred int

    tests/psalm/default  1 passed, 1 failed  0.4 s

    FAILED: 1 passed, 1 failed. Exit code 2.
    ```

5. Let CI do it with the lowest and the highest versions that you support, and every night with the next Psalm. This writes a workflow for GitHub Actions:

    ```shell
    vendor/bin/psalm-tester init-ci
    ```

## What a green run means

Psalm itself checks the expectations, with [`psalm --test`](https://psalm.dev/docs/running_psalm/command_line_usage/#testing-what-psalm-reports). psalm/tester finds the suites, runs them beside each other, skips fixtures whose [requirements](docs/fixtures.md#requirements) do not hold, and reports.

- Every expected type and error is there, and no other error.
- A run does not pass when it knows that something was not checked: code that Psalm never reached, a crash, a plugin that was not loaded. It ends with [exit code](docs/results.md#exit-codes) 255, and not with 0.
- It holds for the versions of Psalm, PHP and the libraries that the report names.

## Documentation

**Guides**

- [Test the types of a library](docs/testing-libraries.md), also with existing type tests for PHPStan
- [Test a Psalm plugin](docs/testing-plugins.md)
- [Test stubs or a Psalm config](docs/testing-stubs-and-configs.md)
- [Do the tests notice the plugin?](docs/prove.md) Find those that would also pass without it, with `prove`
- [Continuous integration](docs/continuous-integration.md)
- [Using with AI agents](docs/ai-agents.md)
- [Upgrading from alies-dev/psalm-tester](UPGRADING.md)

**Reference**

- [Fixtures](docs/fixtures.md): `// error:` comments, `assertType()`, titles and `requires`
- [Suites](docs/suites.md): the directories, `psalm.xml`, namespaces and shared declarations
- [Commands](docs/commands.md): `run`, `bless`, `prove`, `init`, `init-ci` and their options
- [Results](docs/results.md): how to read the output, and the exit codes
- [JSON report](docs/json-report.md)
- [Performance](docs/performance.md): speed and the cache
- [Psalm 6](docs/psalm-6.md): what is different there

[Changelog](CHANGELOG.md)

## Requirements

- PHP 8.2 or later.
- Psalm 6.24 or later, or 7.55 or later: the first versions with all of `psalm --test` that psalm/tester needs.
- Linux or macOS with `ext-posix`. The package installs without it, as on Windows, but runs no suite there.
- `ext-pcntl` is optional. Without it there are no worker threads, and after Ctrl+C the Psalm processes go on to their end and temporary files stay.
