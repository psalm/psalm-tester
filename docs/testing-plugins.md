# Test a Psalm plugin

A plugin reports issues, changes the types that Psalm infers, or removes false errors. Each of these is a fixture.

## The suite

`vendor/bin/psalm-tester init` writes `tests/psalm/default/psalm.xml`. It loads the class that `composer.json` names in `extra.psalm.pluginClass`:

```xml
<plugins>
    <pluginClass class="Acme\PsalmPlugin\Plugin"/>
</plugins>
```

A run is [unchecked](results.md#exit-codes) when that plugin was not loaded, or was loaded from `vendor/` and not from your checkout. So a suite cannot be green because of another copy of your plugin.

## An issue is reported

```php
<?php // Calls of acme_forbidden() are reported

namespace Forbidden;

\acme_forbidden(); // error: AcmeForbiddenCall "must not be called"
```

The text is a part of the message. Leave it out if the message does not matter.

## An issue is not reported

A plugin that reports too much is as bad as one that reports too little. Any error without a comment fails, so code without comments is a test:

```php
<?php // A function with a similar name is allowed

namespace SimilarName;

function acme_forbidden(): void {}

acme_forbidden();
```

Such a fixture also passes when the plugin does nothing. Put one beside it that fails then, and mark this one as a [guard](prove.md#guards).

## A type is inferred

```php
<?php // acme_count() never returns a negative number

namespace Count;

use function Psalm\Testing\assertType;

assertType('int<0, max>', \acme_count([1, 2]));
```

## Settings of the plugin

Psalm analyses a [suite](suites.md) with one config. Test each setting that matters in a suite of its own, such as `tests/psalm/strict/`.

## Versions of the library

If your plugin supports several versions of a library, a fixture can [say which one it needs](fixtures.md#requirements). It is skipped with the others:

```php
// psalm-tester: requires laravel/framework ^13
```

[`init-ci`](continuous-integration.md) writes a workflow that runs the suites with the lowest and the highest versions, and every night with the next Psalm.

## Does the fixture test the plugin?

Psalm may report the same without your plugin. [`prove`](prove.md) runs the suites with and without it, and lists the fixtures that pass both times:

```shell
vendor/bin/psalm-tester prove
```

## Next

- [Fixtures](fixtures.md): all rules for comments and `assertType()`.
- [Suites](suites.md): namespaces, shared declarations, `loadLibraryPlugins`.
- [Upgrading from alies-dev/psalm-tester](../UPGRADING.md)
