# Test stubs or a Psalm config

Neither needs a plugin. A suite loads the stubs or the config as your users do, and the fixtures say what Psalm makes of them.

## Stubs

`vendor/bin/psalm-tester init` finds the files in `stubs/` and names them in the `psalm.xml` of the first suite:

```xml
<stubs>
    <file name="../../../stubs/client.phpstub"/>
</stubs>
```

For a stub that says that `Client::get()` returns `string|null`, where the library says `mixed`:

```php
<?php // Client::get() returns a string or null

declare(strict_types=1);

namespace Get;

use Vendor\Client;

use function Psalm\Testing\assertType;

function check(Client $client): void
{
    assertType('string|null', $client->get('name'));
}
```

- Install the library with `require-dev`, so that Psalm combines the stub with the real class as it does for your users.
- If the stubs hold for some versions of the library only, use [`requires`](fixtures.md#requirements).
- psalm/tester does not compare a stub with the library. A stub that says `string` for a method that returns an integer passes its test.

## A config

A shared config, such as the coding rules of a company, is a file that projects include in their `psalm.xml`. Test it in the same way, with a suite that includes it:

```xml
<?xml version="1.0"?>
<!-- config/rules.xml -->
<forbiddenFunctions xmlns="https://getpsalm.org/schema/config">
    <function name="sleep"/>
</forbiddenFunctions>
```

```xml
<?xml version="1.0"?>
<!-- tests/psalm/default/psalm.xml -->
<psalm
    errorLevel="1"
    findUnusedCode="false"
    loadLibraryPlugins="false"
    xmlns="https://getpsalm.org/schema/config"
    xmlns:xi="http://www.w3.org/2001/XInclude"
>
    <projectFiles>
        <directory name="fixtures"/>
    </projectFiles>
    <xi:include href="../../../config/rules.xml"/>
</psalm>
```

```php
<?php // sleep() is forbidden, usleep() is not

declare(strict_types=1);

sleep(1); // error: ForbiddenCode "sleep"
usleep(1);
```

A comment expects an error. An issue that the config reports as `info` does not match one, and does not fail a fixture either.

## Next

- [Fixtures](fixtures.md): all rules for comments and `assertType()`.
- [Suites](suites.md): one suite per config, and how suites share parts of it.
