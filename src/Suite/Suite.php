<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * A suite directory: psalm.xml, fixtures/ (one test per file) and the optional support/. The files come
 * from disk, whatever Psalm visits, and are listed as `psalm --test` lists them (real paths).
 */
final readonly class Suite
{
    /**
     * @param string $directory real path
     * @param list<string> $fixtures real paths, sorted
     * @param list<string> $support real paths, sorted
     * @param list<string> $links linked directories and dead links in fixtures/ and support/, which nobody follows
     */
    public function __construct(
        public string $directory,
        public SuiteConfig $config,
        public array $fixtures,
        public array $support,
        public array $links = [],
    ) {}

    /**
     * @throws \InvalidArgumentException when $directory is not a suite
     */
    public static function load(string $directory): self
    {
        $real = \realpath($directory);

        if ($real === false || !self::isSuite($real)) {
            throw new \InvalidArgumentException(\sprintf('%s is not a suite: it needs psalm.xml and fixtures/.', $directory));
        }

        if (\is_link($real . '/psalm.xml')) {
            throw new \InvalidArgumentException(\sprintf('%s/psalm.xml is a link, and Psalm looks for fixtures/ beside the file it leads to. Make it a file: it can take shared parts from another one with XInclude.', $real));
        }

        $config = SuiteConfig::read($real . '/psalm.xml');

        [$fixtures, $links] = self::files($real . '/fixtures', $config->extensions);
        [$support, $linksInSupport] = self::files($real . '/support', $config->extensions);

        return new self($real, $config, $fixtures, $support, [...$links, ...$linksInSupport]);
    }

    public static function isSuite(string $directory): bool
    {
        return \is_file($directory . '/psalm.xml') && \is_dir($directory . '/fixtures');
    }

    /**
     * @param list<lowercase-string> $extensions
     * @return array{list<string>, list<string>} the files and the links
     */
    private static function files(string $directory, array $extensions): array
    {
        if (!\is_dir($directory)) {
            return [[], []];
        }

        $files = [];
        $links = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            // any case: Psalm leaves out Foo.PHP, which then is unchecked rather than overlooked
            if ($file->isFile() && \in_array(\strtolower($file->getExtension()), $extensions, true)) {
                $files[] = (string) $file->getRealPath();
            } elseif ($file->isLink() && !$file->isFile()) {
                $links[] = $file->getPathname();
            }
        }

        \sort($files, \SORT_STRING);
        \sort($links, \SORT_STRING);

        return [$files, $links];
    }
}
