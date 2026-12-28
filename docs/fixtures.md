# Fixtures

A fixture is a PHP file that Psalm analyses and never executes. It says which types and errors Psalm has to find.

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

## Rules of psalm/tester

psalm/tester adds rules that `psalm --test` does not have. Each one only makes a run stricter:

| Rule | Otherwise |
|---|---|
| The plugin under test was loaded, from the code of this project and not from `vendor/`, also when `COMPOSER_VENDOR_DIR` names another directory. It is `extra.psalm.pluginClass` of `composer.json`, or `--plugin=CLASS`. A package without one (stubs, a config) skips this rule, unless its `type` is `psalm-plugin` | unchecked |
| At least one fixture of the suite that is not skipped has an expectation: an `// error:` comment or a call of `assertType()` | unchecked |
| No file of the suite changed during the run | unchecked |
| No expectation is outside of PHP code, where Psalm does not see it: in a file without `<?php`, after `?>` or after `__halt_compiler();` | failed |
| No fixture calls a function in `PHPStan\Testing\`, such as `assertType()`. Psalm checks nothing there. For a function that it does not know, its own `UndefinedFunction` is the only message | failed |
| No string names `Psalm\Testing\assertType`, since Psalm can miss a call made through it | failed |

A run fails for what cannot be right. What may be on purpose is only a note, and does not change the exit code. Notes stand under `NOTE` before the last line, and are warnings in GitHub Actions. They name what looks like an expectation and was not checked:

- A comment that Psalm takes for prose, such as `// a string, error: InvalidArgument` or `// expect: InvalidArgument`.
- A PHP file with an expectation that is no fixture and that no `psalm.xml` of the run names: beside `fixtures/`, with an extension such as `.inc` or, in a run of all suites, in a directory without a `psalm.xml` or a level too deep. A file that ends in `.php.dist` is left alone. A [scoped run](commands.md#scoped-runs) does not look for such files.

## Requirements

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
| `requires class Name`, also `interface`, `trait`, `enum` | the autoloader of the project finds it, and it is of that kind |

A directive is a `//` or `#` line before the first statement (`declare(strict_types=1);` may come first). All directives of a fixture have to hold. A directive that is malformed, comes later or is in `support/` fails. So does a version such as `8.3` or `<=8.3`: Composer reads it as 8.3.0, which does not hold on 8.3.1. Write `8.3.*` or `<8.4`. A name of another kind fails too, such as `requires class` for an interface or an enum. If a package changed the kind, require its version instead. A skipped fixture still fails for a `?` and, when the whole suite runs, for a malformed `// error:` comment. A run in which every fixture of a suite, or every selected one, is skipped is unchecked.

`psalm --test` does not know these directives and analyses every fixture, so run a suite that has them through psalm/tester.
