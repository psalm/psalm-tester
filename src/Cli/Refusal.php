<?php

declare(strict_types=1);

namespace Psalm\Tester\Cli;

/**
 * A command that does not do what it was asked, and has changed nothing.
 *
 * @internal
 */
final class Refusal extends \Exception {}
