<?php

declare(strict_types=1);

$_ = example_forbidden(); // error: ExampleForbiddenCall "must not be called"

// error: ExampleForbiddenCall
$_ = example_forbidden(
);
