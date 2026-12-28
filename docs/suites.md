# Suites

A suite is a directory with a `psalm.xml` and `fixtures/`. Without paths, `run` takes every `tests/psalm/*/psalm.xml`.

```text
tests/psalm/default/psalm.xml        # loads the plugin or the stubs under test
tests/psalm/default/fixtures/**.php  # one test per file
tests/psalm/default/support/**.php   # optional declarations that fixtures share
```

```xml
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="false" loadLibraryPlugins="false" xmlns="https://getpsalm.org/schema/config">
    <plugins>
        <pluginClass class="Acme\PsalmPlugin\Plugin"/>
    </plugins>
    <projectFiles>
        <directory name="fixtures"/>
        <!-- <directory name="support"/> when there is one -->
        <ignoreFiles>
            <directory name="../../../vendor"/>
        </ignoreFiles>
    </projectFiles>
</psalm>
```

- **One suite per config.** Psalm analyses all fixtures of a suite in one run. Another error level, PHP version or plugin setting needs another suite. Suites can share parts of `psalm.xml` with XInclude. `psalm.xml` cannot be a symbolic link.
- **`errorLevel` left out means 2.** Then Psalm reports the issues of level 1, such as `MixedAssignment`, as infos, which no comment can expect.
- **Psalm runs in the directory of `psalm.xml`**, unless that sets `resolveFromConfigFile="false"`. Relative paths start there and not in the root of the project, also those in the configuration of a plugin.
- **One namespace per fixture**, if it declares anything. Two fixtures that declare the same class give a `DuplicateClass`, and one of them is not checked.
- **A fixture uses its own declarations and `support/`**, never another fixture's. A [scoped run](commands.md#scoped-runs) leaves the others out. If `support/` declares functions, set `allFunctionsGlobal="true"`, or Psalm reports them as undefined.
- **`loadLibraryPlugins="false"`** keeps Psalm from [enabling its bundled plugins](https://psalm.dev/docs/running_psalm/configuration/#loadlibraryplugins) for the libraries in your `composer.json`. Without it, the suite can depend on plugins that `psalm.xml` does not name.

What goes into `fixtures/` is in [Fixtures](fixtures.md).
