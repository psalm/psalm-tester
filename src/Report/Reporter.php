<?php

declare(strict_types=1);

namespace Psalm\Tester\Report;

use Psalm\Tester\RunResult;

interface Reporter
{
    public function render(RunResult $result): string;
}
