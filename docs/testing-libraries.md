# Test the types of a library

Your docblocks promise types: generics, conditional return types, `@psalm-assert`. Unit tests do not notice when a promise breaks, since PHP ignores docblocks. The users of your library notice. With psalm/tester you write down what Psalm has to infer for them. You need no plugin and no Psalm knowledge beyond the types themselves.

## Example

```php
/** @template T */
final class TypedList
{
    /** @param list<T> $items */
    public function __construct(private array $items) {}

    /**
     * @template R
     * @param callable(T): R $callback
     * @return self<R>
     */
    public function map(callable $callback): self { /* ... */ }

    /**
     * @template D
     * @param D $default
     * @return T|D
     */
    public function first(mixed $default = null): mixed { /* ... */ }
}
```

1. Create the suite:

    ```shell
    composer require --dev psalm/tester
    vendor/bin/psalm-tester init
    ```

    Psalm finds your classes through the autoloader of Composer, so `psalm.xml` does not have to name `src/`.

2. Replace `tests/psalm/default/fixtures/Example.php` with a file that uses the library as its users do, here `TypedList.php`:

    ```php
    <?php // map() and first() keep the type of the items

    declare(strict_types=1);

    namespace TypedListTest;

    use Acme\TypedList;

    use function Psalm\Testing\assertType;

    /** @param TypedList<int> $numbers */
    function check(TypedList $numbers): void
    {
        assertType('TypedList<bool>', $numbers->map(static fn(int $number): bool => $number > 1));
        assertType('int|null', $numbers->first());
        assertType("int|'none'", $numbers->first('none'));

        $numbers->map(static fn(string $text): string => $text); // error: InvalidScalarArgument
    }
    ```

    The last line is a test too: Psalm has to reject a wrong use of the library. If you do not know a type yet, write `?` and let [`bless`](commands.md#bless) fill it in.

3. Run it with `vendor/bin/psalm-tester run`. When somebody changes `@return T|D` to `@return mixed`, it fails:

    ```text
    FAIL  tests/psalm/default/fixtures/TypedList.php
          map() and first() keep the type of the items
      tests/psalm/default/fixtures/TypedList.php:15:5
        15 |     assertType('int|null', $numbers->first());
           |     ^ expected int|null, Psalm inferred mixed
    ```

## What to test

- Generic classes: what goes in comes out, also after `map()`, `filter()` and in a subclass.
- Conditional return types: one assertion for each branch.
- Assertions such as `@psalm-assert`: the type of the variable after the call.
- Wrong uses that Psalm has to report, and right ones that it must not report. Any error without a comment fails the fixture.

## What it does not test

- **Your own code.** A fixture shows what callers see. Errors inside `src/` are not reported here. Analyse `src/` with `vendor/bin/psalm` as usual.
- **The truth of a docblock.** Callers get the declared type, also when the method returns something else. Your unit tests and the analysis of `src/` find that.
- **Other analysers.** The result holds for Psalm.

## Coming from PHPStan's `assertType()`

Frameworks such as Laravel keep [type tests for PHPStan](https://github.com/laravel/framework/tree/13.x/types). Such a file works here after you change the import:

```diff
-use function PHPStan\Testing\assertType;
+use function Psalm\Testing\assertType;
```

A file that still calls the function of PHPStan fails, since Psalm would check none of its types.

Copy the files into `fixtures/` and expect some of them to fail at first:

- PHPStan and Psalm write some types differently. `HasOne<Address, $this(User)>` is a type for PHPStan only.
- With `errorLevel="1"` Psalm also reports the style of the tests, such as a closure without types. Raise `errorLevel` in the `psalm.xml` of the suite if you do not care.
- What remains is the interesting part: Psalm infers another type than PHPStan, so one group of your users gets a worse one.

One file cannot serve both tools, since each one checks only its own function.
