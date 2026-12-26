<?php

declare(strict_types=1);

namespace Psalm\Tester\Verdict;

use Psalm\Tester\Produce\Receipt;
use Psalm\Tester\Project;

/**
 * The plugin a project tests. Psalm 7 enables its own plugins for some libraries, so a class of that name in the run
 * can come from vendor/ and say nothing about the code of the project.
 */
final readonly class PluginUnderTest
{
    /**
     * @param string $class '' for a plugin that composer.json does not name
     * @param ?string $file the real path Psalm loads the class from
     * @param bool $isInProject that file is the working copy
     * @param ?string $failure why there is no answer about the file
     */
    public function __construct(
        public string $class,
        public ?string $file,
        public bool $isInProject,
        public ?string $failure = null,
    ) {}

    /**
     * @param ?string $class null for the one composer.json names
     * @param list<string> $autoloadFiles those Psalm loads
     * @param \Closure(string): ?string $fileOf the file Psalm loaded a class from, null when it found none; throws a RuntimeException without an answer
     * @return ?self null for a package that is no plugin: stubs or a config
     */
    public static function of(Project $project, ?string $class, array $autoloadFiles, \Closure $fileOf): ?self
    {
        $class = \ltrim($class ?? $project->pluginClass() ?? '', '\\');

        if ($class === '') {
            return $project->type() === 'psalm-plugin' ? new self('', null, false) : null;
        }

        try {
            $file = $fileOf($class);
        } catch (\RuntimeException $e) {
            return new self($class, null, false, $e->getMessage());
        }

        $file = $file === null ? null : (string) \realpath($file);

        return new self($class, $file, $file !== null && self::isWorkingCopy($project, $class, $file, $autoloadFiles));
    }

    /**
     * Why the run is not about this plugin.
     */
    public function problem(Receipt $receipt): ?string
    {
        $loaded = \array_map(static fn(string $class): string => \strtolower(\ltrim($class, '\\')), $receipt->plugins);

        return match (true) {
            $this->class === '' => 'composer.json has the type psalm-plugin and no extra.psalm.pluginClass, so there is no telling whether the plugin was loaded: name its class there, or pass --plugin.',
            !\in_array(\strtolower($this->class), $loaded, true) => \sprintf('The plugin under test, %s, was not loaded: add it to <plugins> of psalm.xml.', $this->class),
            $this->failure !== null => \sprintf('The file Psalm loads the plugin under test, %s, from could not be found out %s', $this->class, $this->failure),
            $this->file === null => \sprintf('The autoloader of the project does not find the plugin under test, %s.', $this->class),
            !$this->isInProject => \sprintf('The plugin under test, %s, was loaded from %s, which is not the code of this project.', $this->class, $this->file),
            default => null,
        };
    }

    /**
     * @param list<string> $autoloadFiles
     */
    private static function isWorkingCopy(Project $project, string $class, string $file, array $autoloadFiles): bool
    {
        // each lies in a vendor directory, also one that COMPOSER_VENDOR_DIR names
        foreach ([...\array_map('dirname', $autoloadFiles), $project->vendorDirectory()] as $vendor) {
            if (\str_starts_with($file, (string) \realpath($vendor) . '/')) {
                return false;
            }
        }

        $expected = $project->fileOf($class);

        return $expected === null ? \str_starts_with($file, $project->root . '/') : $file === $expected;
    }
}
