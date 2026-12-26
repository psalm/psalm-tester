<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    // run as a program
    ->ignoreErrorsOnPackage('vimeo/psalm', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // the signature of a Psalm plugin
    ->ignoreErrorsOnExtensionAndPath('ext-simplexml', __DIR__ . '/tests/Plugin/Plugin.php', [ErrorType::SHADOW_DEPENDENCY])
    // suites, which Psalm analyses
    ->addPathToExclude(__DIR__ . '/tests/Suites')
    // optional: the code asks function_exists() first
    ->ignoreErrorsOnExtensionAndPath('ext-pcntl', __DIR__ . '/src/Produce/PsalmProcesses.php', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensionAndPath('ext-pcntl', __DIR__ . '/tests/EndToEnd/RunTest.php', [ErrorType::SHADOW_DEPENDENCY]);
