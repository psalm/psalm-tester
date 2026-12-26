<?php

declare(strict_types=1);

/*
 * Fixtures that get another verdict from alies-dev/psalm-tester 1.0 than from psalm/tester, by package, and why.
 */

return [
    'psalm/plugin-laravel' => [
        'tests/psalm/default/fixtures/Support/FluentDynamicCallTest.php' => 'Psalm resolves the type variables of a new object to what it holds by now (Witness.php), the prior polyfill prints the type as it was created',
    ],
];
