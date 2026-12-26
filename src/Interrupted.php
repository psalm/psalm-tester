<?php

declare(strict_types=1);

namespace Psalm\Tester;

/**
 * SIGINT or SIGTERM ended a run. Its processes and files are gone.
 *
 * @api
 */
final class Interrupted extends \Exception
{
    public function __construct(public readonly int $signal)
    {
        parent::__construct('The run was interrupted.');
    }
}
