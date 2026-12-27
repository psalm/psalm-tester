<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Plugin;

use Psalm\CodeLocation;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * example_answer() returns 42, a call to example_forbidden() is an error, one to example_crash() crashes Psalm, one to
 * example_endless() takes all memory, and one to example_rewrite() changes the analysed file.
 */
final class Hooks implements FunctionReturnTypeProviderInterface, AfterFunctionCallAnalysisInterface
{
    #[\Override]
    public static function getFunctionIds(): array
    {
        return ['example_answer'];
    }

    #[\Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        return Type::getInt(false, 42);
    }

    #[\Override]
    public static function afterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
    {
        $source = $event->getStatementsSource();

        switch ($event->getFunctionId()) {
            case 'example_crash':
                throw new \RuntimeException('The example plugin crashes on example_crash().');
            case 'example_exit':
                echo '[]';
                exit(0);
            case 'example_endless':
                for ($all = [];; $all[] = str_repeat('x', 1_000_000));

            case 'example_rewrite':
                file_put_contents($source->getFilePath(), "\n", FILE_APPEND);

                break;
            case 'example_forbidden':
                IssueBuffer::maybeAdd(
                    new ExampleForbiddenCall('example_forbidden() must not be called', new CodeLocation($source, $event->getExpr())),
                    $source->getSuppressedIssues(),
                );
        }
    }
}
