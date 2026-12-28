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
     * @param ?string $file the real path of the working copy, null when composer.json does not say where it is
     * @param string $root the project directory
     * @param list<string> $vendors the directories of packages, real paths
     */
    public function __construct(
        public string $class,
        public ?string $file,
        private string $root,
        private array $vendors,
    ) {}

    /**
     * @param ?string $class null for the one composer.json names
     * @param list<string> $autoloadFiles those Psalm loads
     * @return ?self null for a package that is no plugin: stubs or a config
     * @throws \InvalidArgumentException
     */
    public static function of(Project $project, ?string $class, array $autoloadFiles): ?self
    {
        $isNamed = $class !== null;
        $class = ltrim($class ?? $project->pluginClass() ?? '', '\\');

        if ($isNamed && $class === '') {
            throw new \InvalidArgumentException('The plugin under test needs the name of a class.');
        }

        if ($class === '' && $project->type() !== 'psalm-plugin') {
            return null;
        }

        return new self($class, $class === '' ? null : $project->fileOf($class), $project->root, self::vendors($project, $autoloadFiles));
    }

    /**
     * The directories of packages, real paths.
     *
     * @param list<string> $autoloadFiles those Psalm loads
     * @return list<string>
     */
    public static function vendors(Project $project, array $autoloadFiles): array
    {
        // each autoloader lies in a vendor directory, also in one that COMPOSER_VENDOR_DIR names
        $vendors = array_map(static fn(string $path): string => (string) realpath($path), [...array_map('dirname', $autoloadFiles), $project->vendorDirectory()]);

        return array_values(array_filter($vendors));
    }

    /**
     * Why the run is not about this plugin.
     */
    public function problem(Receipt $receipt): ?string
    {
        if ($this->class === '') {
            return 'composer.json has the type psalm-plugin and no extra.psalm.pluginClass, so there is no telling whether the plugin was loaded: name its class there, or pass --plugin.';
        }

        $file = array_change_key_case($receipt->pluginFiles)[strtolower($this->class)] ?? null;

        return match (true) {
            $file === null => \sprintf('The plugin under test, %s, was not loaded: add it to <plugins> of psalm.xml.', $this->class),
            !$this->isWorkingCopy($file) => \sprintf('The plugin under test, %s, was loaded from %s, which is not the code of this project.', $this->class, $file),
            default => null,
        };
    }

    private function isWorkingCopy(string $file): bool
    {
        foreach ($this->vendors as $vendor) {
            if (str_starts_with($file, $vendor . '/')) {
                return false;
            }
        }

        return $this->file === null ? str_starts_with($file, $this->root . '/') : $file === $this->file;
    }
}
