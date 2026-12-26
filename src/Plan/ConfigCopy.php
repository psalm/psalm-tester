<?php

declare(strict_types=1);

namespace Psalm\Tester\Plan;

use Psalm\Tester\Suite\SuiteConfig;
use Symfony\Component\Filesystem\Path;

/**
 * The suite's psalm.xml for one run: without the files the run leaves out. It lies beside psalm.xml, since
 * Psalm reads relative paths from there. XIncludes are expanded, since the changed section can come from an included file. Nothing is added before the original content;
 * locate() maps a line of the copy to where it was written.
 */
final readonly class ConfigCopy
{
    private const XML = 'http://www.w3.org/XML/1998/namespace';

    /**
     * @param string $path of the copy, as Psalm reports it
     * @param string $source the suite's psalm.xml
     * @param list<array{int, string, int}> $lines per element of the copy, in document order: its line, then the file and line it was written at
     */
    private function __construct(
        public string $path,
        public string $source,
        private array $lines,
    ) {}

    /**
     * Where a copy of $config goes: a new name beside it.
     */
    public static function pathBeside(string $config): string
    {
        return \dirname($config) . '/.psalm-tester-' . \bin2hex(\random_bytes(6)) . '.xml';
    }

    /**
     * @param string $path from pathBeside()
     * @param string $root the directory Psalm runs in
     * @throws \RuntimeException why there is no copy
     */
    public static function write(RunPlan $plan, string $path, string $root): self
    {
        $source = $plan->suite->config->path;

        // The copy keeps the xml:base attributes the files have; the expansion that tells which file an element comes
        // from adds its own, so it is a second document.
        try {
            $document = SuiteConfig::expand($source);
            $located = SuiteConfig::expand($source, true);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(\sprintf('%s %s.', $source, $e->getMessage()), previous: $e);
        }

        $origins = self::origins($document, $located, $source);

        if ($plan->excludesFiles()) {
            self::narrow($document, $plan, $plan->suite->config->base($root));
        }

        $xml = $document->saveXML();

        if ($xml === false) {
            throw new \RuntimeException(\sprintf('Failed to copy %s.', $source));
        }

        // DOMDocument writes a declaration the original may not have
        if (!\str_starts_with(\ltrim((string) \file_get_contents($source), "\u{FEFF}"), '<?xml')) {
            $xml = \substr($xml, (int) \strpos($xml, "\n") + 1);
        }

        if (@\file_put_contents($path, $xml) !== \strlen($xml)) {
            throw new \RuntimeException(\sprintf('Failed to write %s, a copy of %s for this run.', $path, $source));
        }

        return new self((string) \realpath($path), $source, self::lines($document, $path, $origins));
    }

    /**
     * What Psalm printed about the copy as a text about psalm.xml, or the included file the line comes from.
     */
    public function relocateText(string $text): string
    {
        if (!\str_contains($text, $this->path)) {
            return $text;
        }

        $text = (string) \preg_replace_callback('/Error on line (\d+)/', function (array $match): string {
            [$file, $line] = $this->locate($this->path, (int) $match[1]);

            return 'Error on line ' . $line . ($file === $this->source ? '' : ' of ' . $file);
        }, $text);

        return \str_replace($this->path, $this->source, $text);
    }

    /**
     * Where a position Psalm reported was written: one in the copy maps to the last element that starts on or before
     * that line.
     *
     * @return array{string, int} file and line
     */
    public function locate(string $file, int $line): array
    {
        if ($file !== $this->path) {
            return [$file, $line];
        }

        $at = [$this->source, $line];

        foreach ($this->lines as [$copyLine, $origin, $originLine]) {
            if ($copyLine > $line) {
                break;
            }

            $at = [$origin, $originLine + $line - $copyLine];
        }

        return $at;
    }

    /**
     * @return array<int, array{\DOMElement, string, int}> by object id: the element (so that the id stays its own), its file and line
     */
    private static function origins(\DOMDocument $document, \DOMDocument $located, string $source): array
    {
        $origins = [];
        /** @var array<int, array{\DOMElement, string}> $files the file of each element of $located, by object id */
        $files = [];
        $elements = $document->getElementsByTagName('*');

        foreach ($located->getElementsByTagName('*') as $index => $node) {
            $element = $elements->item($index);

            if ($element === null) {
                continue;
            }

            $parent = $node->parentNode;
            // an xml:base only the expansion has starts an included file
            $file = $node->hasAttributeNS(self::XML, 'base') && $node->getAttributeNS(self::XML, 'base') !== $element->getAttributeNS(self::XML, 'base')
                ? self::file($node->baseURI ?? '', $source)
                : ($parent instanceof \DOMElement ? $files[\spl_object_id($parent)][1] ?? $source : $source);
            $files[\spl_object_id($node)] = [$node, $file];
            $origins[\spl_object_id($element)] = [$element, $file, $node->getLineNo()];
        }

        return $origins;
    }

    /**
     * @param string $path of the document as it is written
     * @param array<int, array{\DOMElement, string, int}> $origins
     * @return list<array{int, string, int}>
     */
    private static function lines(\DOMDocument $document, string $path, array $origins): array
    {
        $copy = new \DOMDocument();
        $copy->load($path);
        $copied = $copy->getElementsByTagName('*');
        $lines = [];

        foreach ($document->getElementsByTagName('*') as $index => $element) {
            $origin = $origins[\spl_object_id($element)] ?? null;
            $line = $copied->item($index)?->getLineNo();

            if ($origin !== null && $line !== null) {
                $lines[] = [$line, $origin[1], $origin[2]];
            }
        }

        return $lines;
    }

    /**
     * Makes the project what the config and the run have in common: each path keeps its attributes, and nothing joins
     * the project that the config leaves out.
     *
     * @param string $base what the paths of the config are relative to
     * @throws \RuntimeException when the config names the files in a way that cannot be narrowed
     */
    private static function narrow(\DOMDocument $document, RunPlan $plan, string $base): void
    {
        $project = self::section($document, 'projectFiles');
        $omitted = $plan->skipped + $plan->unselected;
        $wanted = \array_fill_keys([...$plan->fixtures, ...$plan->suite->support], true);
        $isEmpty = true;

        foreach (\iterator_to_array($project->childNodes) as $child) {
            if (!$child instanceof \DOMElement || ($child->localName !== 'directory' && $child->localName !== 'file')) {
                continue;
            }

            // Psalm analyses a <file> also when <ignoreFiles> names it
            $paths = $child->localName === 'directory'
                ? ($plan->isScoped() ? self::directories($child->getAttribute('name'), $base, $plan->suite->directory) : null)
                : self::files($child->getAttribute('name'), $base, $plan->isScoped() ? $wanted : null, $omitted);

            if ($paths === null) {
                $isEmpty = false;

                continue;
            }

            foreach ($paths as $path) {
                $isEmpty = false;
                $copy = $child->cloneNode(true);
                \assert($copy instanceof \DOMElement);
                $copy->setAttribute('name', $path);
                $project->insertBefore($copy, $child);
            }

            $project->removeChild($child);
        }

        if ($isEmpty) {
            throw new \RuntimeException('None of the selected files is in <projectFiles> of psalm.xml, so Psalm would not analyse them.');
        }

        $ignore = self::firstChild($project, 'ignoreFiles') ?? self::append($document, $project, 'ignoreFiles', []);

        foreach (\array_keys($omitted) as $file) {
            if (isset($plan->skipped[$file]) && !\str_starts_with($file, $plan->suite->directory . '/')) {
                throw new \RuntimeException(\sprintf('A fixture whose requirement does not hold is a link to %s, and Psalm cannot leave a linked file out: copy it.', $file));
            }

            self::append($document, $ignore, 'file', ['name' => $file]);
        }
    }

    /**
     * What a `<directory>` of the project has in common with fixtures/ and support/.
     *
     * @return ?list<string> null when it lies in them, or when it is not there, which Psalm reports
     * @throws \RuntimeException
     */
    private static function directories(string $name, string $base, string $suite): ?array
    {
        // a wildcard for any depth means nothing at the end, as in Psalm
        $path = Path::makeAbsolute((string) \preg_replace('~(?:/\*\*)+/?$~', '', $name), $base);

        if (\str_contains($path, '**')) {
            throw self::cannotNarrow('directory', $name);
        }

        $found = \str_contains($path, '*') ? \glob($path, \GLOB_ONLYDIR) : [$path];
        $directories = \array_values(\array_filter(\array_map('realpath', $found === false ? [] : $found)));
        $common = [];
        $isInside = $directories !== [];

        foreach ($directories as $directory) {
            foreach ([$suite . '/fixtures', $suite . '/support'] as $own) {
                if (\str_starts_with($directory . '/', $own . '/')) {
                    $common[] = $directory;

                    continue 2;
                }
            }

            $isInside = false;

            foreach ([$suite . '/fixtures', $suite . '/support'] as $own) {
                if (\str_starts_with($own . '/', $directory . '/') && \is_dir($own)) {
                    $common[] = $own;
                }
            }
        }

        return $isInside || $directories === [] ? null : $common;
    }

    /**
     * The files that a `<file>` of the project names and the run does not leave out.
     *
     * @param ?array<string, true> $wanted the only files of a scoped run, by path
     * @param array<string, mixed> $omitted by path
     * @return ?list<string> null for all of them, or when there is none, which Psalm reports
     * @throws \RuntimeException
     */
    private static function files(string $name, string $base, ?array $wanted, array $omitted): ?array
    {
        $path = Path::makeAbsolute($name, $base);

        if (\str_contains($name, '**')) {
            foreach (\array_keys($omitted) as $file) {
                if ($wanted !== null || \fnmatch(\str_replace('**/', '*', $path), $file)) {
                    throw self::cannotNarrow('file', $name);
                }
            }

            return null;
        }

        $files = \str_contains($name, '*') ? \glob($path) : [$path];
        $files = \array_values(\array_filter(\array_map('realpath', $files === false ? [] : $files)));
        $left = \array_values(\array_filter($files, static fn(string $file): bool => $wanted === null ? !isset($omitted[$file]) : isset($wanted[$file])));

        return $files === $left ? null : $left;
    }

    private static function cannotNarrow(string $element, string $name): \RuntimeException
    {
        return new \RuntimeException(\sprintf('psalm.xml names <%s name="%s"/>, of which no part can be left out: name directories without `**`, or run the whole suite.', $element, $name));
    }

    /**
     * The section of that name Psalm reads, which is the first, or a new one.
     */
    private static function section(\DOMDocument $document, string $name): \DOMElement
    {
        $root = $document->documentElement ?? throw new \LogicException('a loaded document has a root');

        return self::firstChild($root, $name) ?? self::append($document, $root, $name, []);
    }

    private static function firstChild(\DOMElement $parent, string $name): ?\DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $attributes
     */
    private static function append(\DOMDocument $document, \DOMElement $parent, string $name, array $attributes): \DOMElement
    {
        $namespace = $parent->namespaceURI;
        $element = $namespace === null ? $document->createElement($name) : $document->createElementNS($namespace, $name);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }

        $parent->appendChild($element);

        return $element;
    }

    private static function file(string $uri, string $source): string
    {
        if ($uri === '') {
            return $source;
        }

        $path = \str_starts_with($uri, 'file://') ? \rawurldecode(\substr($uri, 7)) : $uri;
        $real = \realpath($path);

        return $real === false ? $path : $real;
    }
}
