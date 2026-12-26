<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Installation;
use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Project;

/**
 * The plugin a project tests. Psalm 7 enables its own plugins for some libraries, so a class of that name in the run
 * can come from vendor/ and say nothing about the code of the project.
 */
final readonly class PluginUnderTest
{
    /**
     * @param ?string $file the real path the project's autoloader maps the class to
     */
    public function __construct(
        public string $class,
        public ?string $file,
        public bool $isInProject,
    ) {}

    /**
     * @param ?string $class null for the one composer.json names
     * @return ?self null for a package that is no plugin: stubs or a config
     */
    public static function of(Project $project, ?string $class = null): ?self
    {
        $class ??= $project->pluginClass();

        if ($class === null) {
            return null;
        }

        $installation = Installation::at($project->vendorDirectory());
        $file = $installation?->fileOf($class);

        return new self(
            \ltrim($class, '\\'),
            $file,
            $file !== null && $installation !== null
                && \str_starts_with($file, $project->root . '/')
                && !\str_starts_with($file, $installation->vendor . '/'),
        );
    }

    /**
     * Why the run is not about this plugin.
     */
    public function problem(Receipt $receipt): ?string
    {
        $loaded = \array_map(static fn(string $class): string => \strtolower(\ltrim($class, '\\')), $receipt->plugins);

        return match (true) {
            !\in_array(\strtolower($this->class), $loaded, true) => \sprintf('The plugin under test, %s, was not loaded: add it to <plugins> of psalm.xml.', $this->class),
            $this->file === null => \sprintf('The autoloader of the project does not find the plugin under test, %s.', $this->class),
            !$this->isInProject => \sprintf('The plugin under test, %s, was loaded from %s, which is not the code of this project.', $this->class, $this->file),
            default => null,
        };
    }
}
