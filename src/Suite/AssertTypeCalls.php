<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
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

        // it has to be there, if only in an import
        foreach (stripos($contents, 'assertType') === false ? [] : self::functionCalls($contents) as $call) {
            /** @var ?Name $name without an import a call in a namespace has only the second one */
            $name = $call->name->getAttribute('resolvedName') ?? $call->name->getAttribute('namespacedName');

            if ($name?->toLowerString() === self::FUNCTION) {
                $calls[] = ['line' => $call->getStartLine(), 'offset' => $call->getStartFilePos(), 'placeholder' => self::placeholder($call)];
            }
        }

        return $calls;
    }

    /**
     * @return list<FuncCall> of any function, whose name has its full name as an attribute
     */
    public static function functionCalls(string $contents): array
    {
        // with the statements before and after a syntax error
        $errors = new Collecting();
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($contents, $errors) ?? [];
        $traverser = new NodeTraverser(new NameResolver($errors, ['replaceNodes' => false]));

        return array_values((new NodeFinder())->findInstanceOf($traverser->traverse($statements), FuncCall::class));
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
