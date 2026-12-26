<?php

declare(strict_types=1);

namespace Psalm\Tester\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psalm\Tester\Files;
use Psalm\Tester\Tests\RunsSuites;

final class FilesTest extends TestCase
{
    use RunsSuites;

    public function testALinkIsRemovedAndNotWhatItLeadsTo(): void
    {
        $directory = $this->directory();
        self::write($directory, ['mine/a' => '', 'cache/b' => '']);
        symlink($directory . '/mine', $directory . '/link');
        symlink($directory . '/mine', $directory . '/cache/link');

        Files::remove($directory . '/link');
        Files::remove($directory . '/cache');

        self::assertFalse(is_link($directory . '/link'));
        self::assertDirectoryDoesNotExist($directory . '/cache');
        self::assertFileExists($directory . '/mine/a');
    }
}
