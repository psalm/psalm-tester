<?php

declare(strict_types=1);

namespace Psalm\Tester\Proof;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\NameContext;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * The fixtures that are one test in several files: a directory below fixtures/, such as X with X/code.php and
 * X/tests/Helper.php, whose files all hang together, because one names a class or function that another declares. Apart,
 * they would only show that the declaration is missing.
 *
 * Files that name each other in a directory with others too, or directly in fixtures/, are no unit: that may well be an
 * accident.
 *
 * @internal
 */
final class Units
{
    /** No test has more files, and a directory of a topic has */
    private const FILES = 20;

    /**
     * @param list<string> $fixtures absolute paths, sorted
     * @param array<string, string> $contents by path
     * @param string $root the fixtures/ directory
     * @return list<non-empty-list<string>> in the order of $fixtures
     */
    public static function of(array $fixtures, array $contents, string $root): array
    {
        /** @var array<string, list<string>> $directories the files in each, however deep */
        $directories = [];

        foreach ($fixtures as $file) {
            for ($directory = \dirname($file); str_starts_with($directory, $root . '/'); $directory = \dirname($directory)) {
                $directories[$directory][] = $file;
            }
        }

        // the outer ones first
        ksort($directories, SORT_STRING);
        $names = [];
        $units = [];
        $unitOf = [];

        foreach ($directories as $files) {
            if (\count($files) < 2 || \count($files) > self::FILES || isset($unitOf[$files[0]])) {
                continue;
            }

            foreach ($files as $file) {
                $names[$file] ??= self::names($contents[$file] ?? '');
            }

            if (self::hangTogether(array_map(static fn(string $file): array => $names[$file], $files))) {
                $unitOf += array_fill_keys($files, $files[0]);
            }
        }

        foreach ($fixtures as $file) {
            $units[$unitOf[$file] ?? $file][] = $file;
        }

        return array_values($units);
    }

    /**
     * @param non-empty-list<array{array<string, true>, array<string, true>}> $files the names each declares and uses
     */
    private static function hangTogether(array $files): bool
    {
        $reached = [array_shift($files)];

        for ($i = 0; isset($reached[$i]); ++$i) {
            [$declared, $used] = $reached[$i];

            foreach ($files as $j => [$itsDeclared, $itsUsed]) {
                if (array_intersect_key($declared, $itsUsed) !== [] || array_intersect_key($itsDeclared, $used) !== []) {
                    $reached[] = $files[$j];
                    unset($files[$j]);
                }
            }
        }

        return $files === [];
    }

    /**
     * @return array{array<string, true>, array<string, true>} the names a source declares, and those it uses and does not
     *     declare, those of classes also in strings and docblocks; `name()` for a function
     */
    private static function names(string $contents): array
    {
        $errors = new Collecting();
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($contents, $errors) ?? [];
        $resolver = new NameResolver($errors, ['replaceNodes' => false]);
        $collector = new class ($resolver->getNameContext()) extends NodeVisitorAbstract {
            /** @var array<string, true> */
            public array $declared = [];

            /** @var array<string, true> */
            public array $used = [];

            public function __construct(private readonly NameContext $context) {}

            #[\Override]
            public function enterNode(Node $node): null
            {
                if ($node instanceof ClassLike && !($node instanceof Class_ && $node->isAnonymous())) {
                    $this->declared[(string) $node->namespacedName] = true;
                } elseif ($node instanceof Function_) {
                    $this->declared[(string) $node->namespacedName . '()'] = true;
                } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
                    // without an import it can be the function of the namespace or the global one
                    foreach (['resolvedName', 'namespacedName'] as $attribute) {
                        /** @var ?Name $name */
                        $name = $node->name->getAttribute($attribute);
                        $this->used[($name ?? $node->name)->toString() . '()'] = true;
                    }

                    $this->used[$node->name->toString() . '()'] = true;
                } elseif ($node instanceof Name) {
                    /** @var Name $name */
                    $name = $node->getAttribute('resolvedName') ?? $node;
                    $this->used[$name->toString()] = true;
                }

                if ($node instanceof String_) {
                    $this->used[ltrim(explode('::', $node->value)[0], '\\')] = true;
                }

                // what follows a tag, such as `@var Helper` or `@dataProvider Helper::provide`: prose has the same words
                preg_match_all('/@[\w-]+[^\S\n]+([^\n]*)/', (string) $node->getDocComment()?->getText(), $tags);
                preg_match_all('/(\\\?[A-Za-z_][\w\\\]*)(::)?/', implode("\n", $tags[1]), $words, PREG_SET_ORDER);

                foreach ($words as $match) {
                    $word = trim($match[1], '\\');

                    // PHPUnit reads a name before `::` without the namespace
                    if (isset($match[2])) {
                        $this->used[$word] = true;
                    }

                    $this->used[(string) $this->context->getResolvedClassName($match[1][0] === '\\' ? new FullyQualified($word) : new Name($word))] = true;
                }

                return null;
            }
        };
        (new NodeTraverser($resolver, $collector))->traverse($statements);

        return [$collector->declared, array_diff_key($collector->used, $collector->declared)];
    }
}
