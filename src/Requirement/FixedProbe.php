<?php

declare(strict_types=1);

namespace Psalm\Tester\Requirement;

/**
 * Answers from a list: for tests, and for callers of Tester that know the environment.
 *
 * @api
 */
final readonly class FixedProbe implements RequirementProbe
{
    /**
     * @param array<string, null|string|Requirement> $answers by Requirement::key(), as RequirementProbe gives them
     */
    public function __construct(private array $answers) {}

    #[\Override]
    public function answer(array $requirements): array
    {
        $answers = [];

        foreach ($requirements as $key => $requirement) {
            if (!\array_key_exists($requirement->key(), $this->answers)) {
                throw new \RuntimeException(\sprintf('There is no answer to `requires %s`.', trim($requirement->key())));
            }

            $answers[$key] = $this->answers[$requirement->key()];
        }

        return $answers;
    }
}
