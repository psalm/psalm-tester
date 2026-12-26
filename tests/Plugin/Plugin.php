<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Plugin;

use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

/**
 * The plugin under test of the example suites.
 */
final class Plugin implements PluginEntryPointInterface
{
    #[\Override]
    public function __invoke(RegistrationInterface $registration, ?\SimpleXMLElement $config = null): void
    {
        // registration takes loaded classes only
        \class_exists(Hooks::class);
        $registration->registerHooksFromClass(Hooks::class);
    }
}
