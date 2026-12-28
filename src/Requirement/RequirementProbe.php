<?php

declare(strict_types=1);

namespace Psalm\Tester\Requirement;

interface RequirementProbe
{
    /**
     * @param array<string, Requirement> $requirements
     * @return array<string, null|string|Requirement> for each key of $requirements why it does not hold, null when it does, or the requirement that would hold when the name is of another kind
     * @throws \RuntimeException when there is no answer to every requirement
     */
    public function answer(array $requirements): array;
}
