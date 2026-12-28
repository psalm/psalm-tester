# Psalm 6

Suites work the same on Psalm 6.24 and later. One suite can run on both majors, and `// psalm-tester: requires vimeo/psalm ^7` limits a fixture to one. What is different on Psalm 6:

- **Code after an error.** Psalm 6 stops at some errors, such as `NullReference`, and skips the rest of the block. That is unchecked (255), also when a comment expects the error. Put such an error at the end of its function, or into a fixture of its own. The rest of the same expression is not analysed either, and nothing tells you: when `$x` is `null`, `$x->go(missing()); // error: NullReference` passes, while Psalm 7 reports `missing()` too. Give such arguments a statement of their own. An `assertType()` in that place is unchecked (255).
- **Taint analysis.** With `runTaintAnalysis="true"`, Psalm 6 does not report unused variables, `foreach` values and parameters, `ComplexFunction` and `ComplexMethod`. A comment that expects one fails, and one that no comment expects stays unseen. Test them in another suite.
- **`assertType()` by another name.** A call through a variable whose text comes from a nowdoc, a concatenation or a string with escape sequences (`"Psalm\x5cTesting\x5cassertType"`) is not seen on Psalm 6, and nothing tells you. Psalm 7 sees it. Call `assertType()` by its name.
- **Fewer issues.** Psalm 6 has no `MissingTypeArguments`, for example. A comment that expects an issue Psalm 6 does not have fails there.
- **No type coverage.** Psalm 6 ignores `minTypeCoverage` in `psalm.xml`.
- **No cache.** `psalm --test` always runs cold.
- **`COMPOSER_VENDOR_DIR`.** Psalm 6 does not look there for the autoloader. psalm/tester still does for the Psalm to run, and for what counts as a package and not as the plugin under test. Pass `--psalm=vendor/bin/psalm` to run the one of the project.
- `loadLibraryPlugins` has no effect, since Psalm 6 has no bundled plugins. `<stubs>` takes files only, no directories.
