<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Tester\Suite\Stubs;
use Psalm\Tester\Tests\RunsSuites;

final class StubsTest extends TestCase
{
    use RunsSuites;

    /**
     * Psalm takes any file that the config names, and those of a directory that end in .php or .phpstub; Psalm 6 takes none.
     */
    public function testTheFilesThatPsalmLoads(): void
    {
        $directory = $this->directory();
        $broken = "<?php\nfunction a(): int {\n";
        self::write($directory, ['named.stub' => $broken, 'types/A.php' => $broken, 'types/more/B.phpstub' => $broken, 'types/controller.stub' => '<?php class {{ class }} {}', 'types/README.md' => 'text']);
        $paths = [$directory . '/types', $directory . '/named.stub'];

        self::assertSame([$directory . '/named.stub', $directory . '/types/A.php', $directory . '/types/more/B.phpstub'], array_keys(Stubs::problems($paths, false)));
        self::assertSame([$directory . '/named.stub'], array_keys(Stubs::problems($paths, true)));
    }

    #[TestWith(["<?php\n\nfunction a(): int {\n", 'Syntax error, unexpected EOF. Psalm leaves out what it cannot parse in a stub', 4])]
    #[TestWith(["function a(): int {}\n", 'This stub has no `<?php`, so all of it is text and declares nothing', 1])]
    #[TestWith(["<?php\nfinal final class A { public public function a(): void; }\n", null])]
    #[TestWith(["<?php\nclass A { public string \$a { get; set; } public private(set) int \$b; }\n", null])]
    #[TestWith(["\n", null])]
    public function testWhatPsalmCannotRead(string $contents, ?string $message, int $line = 0): void
    {
        $directory = $this->directory();
        self::write($directory, ['a.phpstub' => $contents]);
        $problems = Stubs::problems([$directory . '/a.phpstub'], false);

        self::assertSame($message === null ? [] : [$directory . '/a.phpstub' => [['kind' => 'stub_syntax', 'line' => $line, 'message' => $message]]], $problems);
    }
}
