<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\ParserFactory;

/**
 * The stubs that psalm.xml names, as Psalm loads them (Config::loadStubs()). It leaves out what it cannot parse there and
 * says nothing, so a declaration just does not exist. Those that a plugin adds are not known.
 *
 * @psalm-import-type Problem from FixtureHead
 */
final class Stubs
{
    /**
     * @param list<string> $paths absolute paths of files and directories
     * @return array<string, non-empty-list<Problem>> by file
     */
    public static function problems(array $paths, bool $isPsalm6): array
    {
        $problems = [];

        foreach ($paths as $path) {
            $isDirectory = is_dir($path);

            // Psalm 6 passes over directories; what is not there makes Psalm refuse the config
            foreach ($isDirectory ? ($isPsalm6 ? [] : self::in($path)) : [$path] as $file) {
                $problem = self::problem((string) @file_get_contents($file));

                if ($problem !== null) {
                    $problems[$file] = [$problem];
                }
            }
        }

        ksort($problems, SORT_STRING);

        return $problems;
    }

    /**
     * @return ?Problem
     */
    private static function problem(string $contents): ?array
    {
        try {
            $tokens = \PhpToken::tokenize($contents, TOKEN_PARSE);
        } catch (\CompileError) {
            // or a syntax that this PHP does not know yet: Psalm reads stubs with the newest one
            $handler = new Collecting();
            (new ParserFactory())->createForNewestSupportedVersion()->parse($contents, $handler);
            // the parser drops nothing for other errors, such as a modifier written twice
            $error = array_values(array_filter($handler->getErrors(), static fn(Error $error): bool => str_starts_with($error->getRawMessage(), 'Syntax error')))[0] ?? null;

            return $error === null ? null : ['kind' => 'stub_syntax', 'line' => max(1, $error->getStartLine()), 'message' => $error->getRawMessage() . '. Psalm leaves out what it cannot parse in a stub'];
        }

        $hasCode = array_filter($tokens, static fn(\PhpToken $token): bool => $token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) !== [];

        return $hasCode || trim($contents) === '' ? null : ['kind' => 'stub_syntax', 'line' => 1, 'message' => 'This stub has no `<?php`, so all of it is text and declares nothing'];
    }

    /**
     * @return list<string>
     */
    private static function in(string $directory): array
    {
        $files = [];
        /** @var iterable<\SplFileInfo> $found */
        $found = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

        foreach ($found as $file) {
            if (\in_array($file->getExtension(), ['php', 'phpstub'], true)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
