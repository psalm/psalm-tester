<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use Symfony\Component\Filesystem\Path;

/**
 * What the tester reads from a suite's psalm.xml. Psalm validates the file; one that does not load keeps the
 * defaults here, and Psalm reports it.
 */
final readonly class SuiteConfig
{
    private const XINCLUDE = 'http://www.w3.org/2001/XInclude';

    // libxml's XML_PARSE_NOBASEFIX, which PHP does not name: no xml:base on included elements
    private const NO_BASE_FIX = 1 << 18;

    /**
     * @param string $path psalm.xml in the suite directory
     * @param string $contents with the XIncludes expanded
     * @param non-empty-list<lowercase-string> $extensions of the files Psalm analyses, without the dot
     * @param bool $setsCacheDirectory the config chooses where Psalm keeps its cache
     * @param list<string> $code the files the config has Psalm run: the autoloader, plugins, scanners and checkers
     * @param list<string> $stubs files and directories
     * @param bool $isBase the paths of the config are relative to it, not to the directory Psalm runs in
     */
    public function __construct(
        public string $path,
        public string $contents,
        public array $extensions = ['php'],
        public bool $setsCacheDirectory = false,
        public array $code = [],
        public array $stubs = [],
        public bool $isBase = true,
    ) {}

    public static function read(string $path): self
    {
        $contents = (string) @file_get_contents($path);

        try {
            $document = self::expand($path);
        } catch (\RuntimeException) {
            return new self($path, $contents);
        }

        $root = $document->documentElement;
        $extensions = [];
        $code = [$root?->getAttribute('autoloader') ?? ''];
        $stubs = [];

        foreach (self::children($root, 'fileExtensions', 'extension') as $extension) {
            $extensions[] = strtolower(ltrim($extension->getAttribute('name'), '.'));
            $code[] = $extension->getAttribute('scanner');
            $code[] = $extension->getAttribute('checker');
        }

        foreach (self::children($root, 'plugins', 'plugin') as $plugin) {
            $code[] = $plugin->getAttribute('filename');
        }

        foreach (['file', 'directory'] as $kind) {
            foreach (self::children($root, 'stubs', $kind) as $stub) {
                $stubs[] = $stub->getAttribute('name');
            }
        }

        return new self(
            $path,
            (string) $document->saveXML(),
            $extensions === [] ? ['php'] : $extensions,
            $root !== null && $root->hasAttribute('cacheDirectory'),
            array_values(array_filter($code, static fn(string $file): bool => $file !== '')),
            $stubs,
            \in_array($root?->getAttribute('resolveFromConfigFile') ?? '', ['', 'true', '1'], true),
        );
    }

    /**
     * What the paths of the config are relative to.
     *
     * @param string $root the directory Psalm runs in
     */
    public function base(string $root): string
    {
        return $this->isBase ? \dirname($this->path) : $root;
    }

    /**
     * @param string $root the directory Psalm runs in
     * @return list<string> the files and directories of $stubs as absolute paths
     */
    public function stubFiles(string $root): array
    {
        return array_map(fn(string $stub): string => Path::makeAbsolute($stub, $this->base($root)), $this->stubs);
    }

    /**
     * The XML file with its XIncludes expanded as Psalm expands them: warnings (an include with a fallback)
     * pass, errors do not.
     *
     * @throws \RuntimeException why there is no document, to follow the file's name: "does not load"
     */
    public static function expand(string $path): \DOMDocument
    {
        $document = new \DOMDocument();
        $internalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            if (!$document->load($path, LIBXML_NONET) || $document->documentElement === null) {
                throw new \RuntimeException('does not load');
            }

            if ($document->getElementsByTagNameNS(self::XINCLUDE, 'include')->length > 0) {
                $document->xinclude(LIBXML_NOWARNING | LIBXML_NONET | self::NO_BASE_FIX);

                foreach (libxml_get_errors() as $error) {
                    if ($error->level >= LIBXML_ERR_ERROR) {
                        throw new \RuntimeException('has XIncludes that do not expand: ' . trim($error->message));
                    }
                }
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    /**
     * @return iterable<\DOMElement>
     */
    private static function children(?\DOMElement $root, string $section, string $name): iterable
    {
        foreach ($root === null ? [] : $root->childNodes as $parent) {
            if ($parent instanceof \DOMElement && $parent->localName === $section) {
                foreach ($parent->childNodes as $child) {
                    if ($child instanceof \DOMElement && $child->localName === $name) {
                        yield $child;
                    }
                }
            }
        }
    }
}
