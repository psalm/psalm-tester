# psalm/tester

Test kit for Psalm plugins, stubs and configs. Fixtures are plain PHP files: expected errors are `// error:` comments and expected types are `Psalm\Testing\assertType()` calls, checked by [`psalm --test`](https://github.com/vimeo/psalm/blob/master/docs/running_psalm/command_line_usage.md).

Work in progress: the first release will be 0.1.0. It needs Psalm 7.51 or later. Support for Psalm 6 is planned for 0.2, with a backport of `psalm --test`.

```text
tests/psalm/default/psalm.xml        # loads the plugin, its stubs, and lists fixtures/ and support/ in <projectFiles>
tests/psalm/default/fixtures/**.php  # one test per file
tests/psalm/default/support/**.php   # optional shared declarations
```

```php
<?php // acme_count() never returns a negative number

use function Psalm\Testing\assertType;

assertType('int<0, max>', acme_count([1, 2]));
acme_forbidden(); // error: AcmeForbiddenCall "must not be called"
```

```shell
vendor/bin/psalm-tester run                                         # every tests/psalm/*/psalm.xml
vendor/bin/psalm-tester run tests/psalm/default/fixtures/Count.php  # only this fixture, with support/
vendor/bin/psalm-tester run --help
```

| Exit code | Meaning |
|---|---|
| 0 | Every fixture passes. Skipped fixtures do not count. |
| 2 | A mismatch: a wrong type, a missing or unexpected error, a comment that only looks like a marker. |
| 255 | Something was not checked, so it is not known to pass: a file or call Psalm did not analyse, a crash, a plugin that was not loaded from this project, a suite without any expectation, a file that changed during the run. |
| 1 | A usage error. |

A fixture that needs a certain environment says so before its first statement, and is skipped elsewhere: `// psalm-tester: requires laravel/framework ^13`, `requires php ^8.4`, `requires ext-redis`, or `requires class|interface|trait|enum Name`.

The second run after a change of the plugin fills Psalm's scan cache in `$XDG_CACHE_HOME/psalm-tester` (`~/.cache/psalm-tester`), and later runs use it until the plugin, the config or the installed packages change. `--no-cache` runs cold.
