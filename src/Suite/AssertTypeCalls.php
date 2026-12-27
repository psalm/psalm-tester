<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * The calls of `Psalm\Testing\assertType()` in a source, found as `psalm --test` finds them (TestRun::checkCalls()).
 *
 * @psalm-type Call = array{line: int, offset: int, placeholder: ?array{offset: int, length: int}}
 */
final class AssertTypeCalls
{
    public const FUNCTION = 'psalm\testing\asserttype';

    /**
     * @return list<Call> `placeholder` is the literal `'?'` given as the expected type
     */
    public static function find(string $contents): array
    {
        $calls = [];

        foreach ((new NodeFinder())->findInstanceOf(self::parse($contents), FuncCall::class) as $call) {
            if (self::name($call)?->toLowerString() === self::FUNCTION) {
                $calls[] = ['line' => $call->getStartLine(), 'offset' => $call->getStartFilePos(), 'placeholder' => self::placeholder($call)];
            }
        }

        return $calls;
    }

    /**
     * The calls written as assertType() that are calls of another function: the import is missing, or it is the one of
     * another tool. Not those of a function that the file declares itself.
     *
     * @return array<int, string> the names of the functions, by line
     */
    public static function others(string $contents): array
    {
        $statements = self::parse($contents);
        $finder = new NodeFinder();
        $own = [];

        foreach ($finder->findInstanceOf($statements, Function_::class) as $function) {
            $own[strtolower((string) $function->namespacedName)] = true;
        }

        $others = [];

        foreach ($finder->findInstanceOf($statements, FuncCall::class) as $call) {
            // under another name it is meant to be another function
            if (!$call->name instanceof Name || strtolower($call->name->getLast()) !== 'asserttype') {
                continue;
            }

            $name = self::name($call) ?? $call->name;

            // PHP looks for a name without a namespace there too
            if ($name->toLowerString() !== self::FUNCTION && !isset($own[$name->toLowerString()]) && !($call->name->isUnqualified() && isset($own[$call->name->toLowerString()]))) {
                $others[$call->getStartLine()] = $name->toString();
            }
        }

        return $others;
    }

    /**
     * @return array<Node>
     */
    private static function parse(string $contents): array
    {
        // it has to be there, if only in an import
        if (stripos($contents, 'assertType') === false) {
            return [];
        }

        // with the statements before and after a syntax error
        $errors = new Collecting();
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($contents, $errors) ?? [];

        return (new NodeTraverser(new NameResolver($errors, ['replaceNodes' => false])))->traverse($statements);
    }

    private static function name(FuncCall $call): ?Name
    {
        /** @var ?Name without an import a call in a namespace has only the second one */
        return $call->name->getAttribute('resolvedName') ?? $call->name->getAttribute('namespacedName');
    }

    /**
     * @return ?array{offset: int, length: int}
     */
    private static function placeholder(FuncCall $call): ?array
    {
        foreach ($call->args as $i => $argument) {
            if ($argument instanceof Arg
                && ($argument->name === null ? $i === 0 : $argument->name->toString() === 'expected')
                && $argument->value instanceof String_ && $argument->value->value === '?'
            ) {
                return ['offset' => $argument->value->getStartFilePos(), 'length' => $argument->value->getEndFilePos() - $argument->value->getStartFilePos() + 1];
            }
        }

        return null;
    }
}
