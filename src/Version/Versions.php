<?php

declare(strict_types=1);

namespace Psalm\Tester\Version;

use Psalm\Tester\Installation;
use Psalm\Tester\Plan\RunPlan;
use Psalm\Tester\Project;

/**
 * What a run is about: a pass says something about these versions only.
 *
 * @psalm-import-type Package from Installation
 */
final readonly class Versions
{
    /**
     * @param string $php that runs Psalm
     * @param array<string, string> $packages by name, sorted: Psalm, those of $named and what composer.json requires
     * @param list<string> $named those of $packages, without Psalm, that the results depend on: what a fixture requires,
     *     and the libraries of the project
     */
    public function __construct(
        public string $php,
        public array $packages,
        public array $named = [],
    ) {}

    /**
     * @param array<string, Package> $installed
     * @param string $psalm the version of the Psalm that analysed, whose package is in $installed if Composer knows it
     * @param non-empty-list<RunPlan> $plans
     */
    public static function of(Project $project, array $installed, string $psalm, array $plans): self
    {
        $names = $project->libraries();

        foreach ($plans as $plan) {
            foreach ($plan->selection->fixtures as $fixture) {
                foreach ($plan->heads[$fixture]->requirements ?? [] as $requirement) {
                    $names[] = $requirement->name;
                }
            }
        }

        $packages = array_intersect_key($installed, array_flip(['vimeo/psalm', ...$names, ...$project->dependencies()]));
        $versions = array_map(self::describe(...), $packages) + ['vimeo/psalm' => $psalm];
        ksort($versions);
        $named = array_diff(array_keys(array_intersect_key($versions, array_flip($names))), ['vimeo/psalm']);

        return new self(PHP_VERSION, $versions, array_values($named));
    }

    /**
     * @param Package $package
     */
    private static function describe(array $package): string
    {
        $version = $package['pretty_version'] ?? null;

        if ($version === null) {
            // another package replaces or provides it, in these versions
            return implode(' || ', [...$package['replaced'] ?? [], ...$package['provided'] ?? []]);
        }

        $reference = $package['reference'] ?? null;
        $isBranch = str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');

        // a branch is another one tomorrow
        return $isBranch && $reference !== null ? $version . '@' . substr($reference, 0, 7) : $version;
    }
}
