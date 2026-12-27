<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use Psalm\Tester\Suite\SuiteConfig;
use Psalm\Tester\Verdict\PluginUnderTest;
use Symfony\Component\Filesystem\Path;

/**
 * The psalm.xml of a suite without what the project tests: the plugin, and every plugin, stub, scanner and checker that
 * the config names inside of the project. What the tests bring along stays, which is all below the top-level directory
 * of the suite, such as tests/, and so do the plugins of vendor/.
 *
 * @internal
 */
final readonly class ControlConfig
{
    /**
     * @param string $contents the XML
     * @param non-empty-list<string> $removed the classes, and the paths as psalm.xml has them
     */
    private function __construct(
        public string $contents,
        public array $removed,
    ) {}

    /**
     * @param string $root the project directory, real path
     * @param list<string> $vendors the directories of packages, real paths
     * @param array<string, string> $loaded the file of each plugin class that the suite loads as it is
     * @return ?self null when the config names nothing of the project
     * @throws \RuntimeException when psalm.xml does not load
     */
    public static function of(SuiteConfig $config, string $root, array $vendors, ?PluginUnderTest $plugin, array $loaded): ?self
    {
        $document = SuiteConfig::expand($config->path);
        /** @var \DOMElement $psalm expand() has checked it */
        $psalm = $document->documentElement;
        $tests = $root . '/' . explode('/', Path::makeRelative(\dirname($config->path), $root))[0];
        $class = self::key($plugin->class ?? '');
        $files = [];

        foreach ($loaded as $name => $file) {
            $files[self::key($name)] = $file;
        }

        $isOwn = static fn(string $path): bool => str_starts_with($path, $root . '/')
            && array_filter([$tests, ...$vendors], static fn(string $directory): bool => str_starts_with($path . '/', $directory . '/')) === [];
        $isOwnClass = static fn(string $name): bool => ($class !== '' && self::key($name) === $class) || $isOwn($files[self::key($name)] ?? '');
        $isOwnFile = static function (string $path) use ($config, $root, $isOwn, $files, $class): bool {
            $real = $path === '' ? false : realpath(Path::makeAbsolute($path, $config->base($root)));

            return $real !== false && ($isOwn($real) || $real === ($files[$class] ?? null));
        };
        $removed = [];
        $kept = [];

        foreach (iterator_to_array($psalm->getElementsByTagName('*')) as $element) {
            $section = $element->parentNode?->parentNode === $psalm ? (string) $element->parentNode->localName . '/' . $element->localName : '';
            $name = match ($section) {
                'plugins/pluginClass' => $element->getAttribute('class'),
                'plugins/plugin' => $element->getAttribute('filename'),
                'stubs/file', 'stubs/directory' => $element->getAttribute('name'),
                default => '',
            };

            // the extension stays, or Psalm would not analyse its files
            foreach ($section === 'fileExtensions/extension' ? ['scanner', 'checker'] : [] as $attribute) {
                if ($isOwnFile($element->getAttribute($attribute))) {
                    $removed[$element->getAttribute($attribute)] = true;
                    $element->removeAttribute($attribute);
                }
            }

            if ($name !== '' && ($section === 'plugins/pluginClass' ? $isOwnClass($name) : $isOwnFile($name))) {
                $removed[ltrim($name, '\\')] = true;
                self::remove($element);
            } elseif ($section === 'plugins/pluginClass') {
                $kept[self::key($name)] = true;
            }
        }

        // Psalm would load its own copy of the plugin for a library in composer.json: name the others instead
        $psalm->setAttribute('loadLibraryPlugins', 'false');

        foreach (array_keys($loaded) as $name) {
            if ($isOwnClass($name)) {
                $removed[ltrim($name, '\\')] = true;
            } elseif (!isset($kept[self::key($name)])) {
                self::plugins($psalm)->appendChild(self::element($psalm, 'pluginClass'))->setAttribute('class', $name);
            }
        }

        return $removed === [] ? null : new self((string) $document->saveXML(), array_keys($removed));
    }

    /**
     * With its section when that is empty now, which Psalm would refuse.
     */
    private static function remove(\DOMElement $element): void
    {
        $section = $element->parentNode;
        $element->remove();

        if ($section instanceof \DOMElement && $section->childElementCount === 0) {
            $section->remove();
        }
    }

    private static function plugins(\DOMElement $psalm): \DOMElement
    {
        foreach ($psalm->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'plugins') {
                return $child;
            }
        }

        return $psalm->appendChild(self::element($psalm, 'plugins'));
    }

    private static function element(\DOMElement $psalm, string $name): \DOMElement
    {
        /** @var \DOMDocument $document */
        $document = $psalm->ownerDocument;

        return $document->createElementNS($psalm->namespaceURI, $name);
    }

    private static function key(string $class): string
    {
        return strtolower(ltrim($class, '\\'));
    }
}
