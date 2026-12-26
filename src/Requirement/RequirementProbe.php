<?php

declare(strict_types=1);

namespace Psalm\Tester\Requirement;

interface RequirementProbe
{
    /**
     * @param array<string, Requirement> $requirements
     * @return array<string, ?string> for each key of $requirements why it does not hold, null when it does
     * @throws \RuntimeException when there is no answer to every requirement
     */
    public function answer(array $requirements): array;
}
