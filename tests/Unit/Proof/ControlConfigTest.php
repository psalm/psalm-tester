<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit\Proof;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Project;
use Psalm\Tester\Proof\ControlConfig;
use Psalm\Tester\Suite\SuiteConfig;
use Psalm\Tester\Tests\RunsSuites;
use Psalm\Tester\Verdict\PluginUnderTest;

final class ControlConfigTest extends TestCase
{
    use RunsSuites;

    /**
     * @param array<string, string> $loaded the file of each plugin class, in the project
     * @param ?list<string> $removed null when there is nothing to remove
     */
    #[DataProvider('provideWhatTheProjectTestsIsLeftOutCases')]
    public function testWhatTheProjectTestsIsLeftOut(string $xml, array $loaded, ?array $removed, string $left = ''): void
    {
        $root = $this->directory();
        self::write($root, [
            'composer.json' => '{}',
            'src/Plugin.php' => '',
            'src/Scanner.php' => '',
            'stubs/a.phpstub' => '',
            'vendor/b/Plugin.php' => '',
            'vendor/b/b.phpstub' => '',
            'tests/Helper.php' => '',
            'tests/c.phpstub' => '',
            'tests/psalm/plugins.xml' => '<plugins xmlns="https://getpsalm.org/schema/config"><pluginClass class="Acme\Plugin"/></plugins>',
            'tests/psalm/default/psalm.xml' => '<psalm xmlns="https://getpsalm.org/schema/config" xmlns:xi="http://www.w3.org/2001/XInclude">' . $xml . '</psalm>',
        ]);
        $control = ControlConfig::of(
            SuiteConfig::read($root . '/tests/psalm/default/psalm.xml'),
            $root,
            [$root . '/vendor'],
            PluginUnderTest::of(new Project($root), 'Acme\Plugin', [$root . '/vendor/autoload.php']),
            array_map(static fn(string $file): string => $root . '/' . $file, $loaded),
        );

        self::assertSame($removed, $control?->removed);

        if ($control !== null) {
            $document = new \DOMDocument();
            $document->loadXML($control->contents);
            $psalm = $document->documentElement;
            self::assertNotNull($psalm);
            self::assertSame('false', $psalm->getAttribute('loadLibraryPlugins'));
            self::assertSame($left, implode(' ', array_map(
                static fn(\DOMElement $element): string => $element->getAttribute('class') . $element->getAttribute('filename') . $element->getAttribute('name'),
                array_values(array_filter(iterator_to_array($psalm->getElementsByTagName('*')), static fn(\DOMNode $node): bool => $node instanceof \DOMElement && $node->attributes->length > 0)),
            )));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: ?list<string>, 3?: string}>
     */
    public static function provideWhatTheProjectTestsIsLeftOutCases(): iterable
    {
        $plugin = ['Acme\Plugin' => 'src/Plugin.php'];

        yield 'the plugin with its settings' => ['<plugins><pluginClass class="\acme\plugin"><strict value="1"/></pluginClass></plugins>', $plugin, ['acme\plugin', 'Acme\Plugin']];
        yield 'the plugin as a file' => ['<plugins><plugin filename="../../../src/Plugin.php"/></plugins>', $plugin, ['../../../src/Plugin.php', 'Acme\Plugin']];
        yield 'not what the tests and packages bring along' => [
            '<plugins><plugin filename="../../Helper.php"/><pluginClass class="Acme\Plugin"/><pluginClass class="B\Plugin"/></plugins><stubs><file name="../../c.phpstub"/><file name="../../../vendor/b/b.phpstub"/></stubs>',
            [...$plugin, 'B\Plugin' => 'vendor/b/Plugin.php'],
            ['Acme\Plugin'],
            '../../Helper.php B\Plugin ../../c.phpstub ../../../vendor/b/b.phpstub',
        ];
        yield 'the extension it scans' => [
            '<fileExtensions><extension name=".php"/><extension name=".twig" scanner="../../../src/Scanner.php"/></fileExtensions><plugins><pluginClass class="Acme\Plugin"/></plugins>',
            $plugin,
            ['../../../src/Scanner.php', 'Acme\Plugin'],
            '.php .twig',
        ];
        yield 'its stubs' => ['<stubs><file name="../../../stubs/a.phpstub"/><directory name="../../../stubs"/></stubs>', [], ['../../../stubs/a.phpstub', '../../../stubs']];
        yield 'a config that comes from another file' => ['<xi:include href="../plugins.xml"/>', $plugin, ['Acme\Plugin']];
        yield 'plugins that Psalm loads by itself: the others get a name' => ['', [...$plugin, 'B\Plugin' => 'vendor/b/Plugin.php'], ['Acme\Plugin'], 'B\Plugin'];
        yield 'nothing' => ['<plugins><pluginClass class="B\Plugin"/></plugins>', ['B\Plugin' => 'vendor/b/Plugin.php'], null];
    }
}
