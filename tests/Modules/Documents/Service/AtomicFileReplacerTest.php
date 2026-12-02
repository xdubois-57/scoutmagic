<?php

declare(strict_types=1);

namespace Tests\Modules\Documents\Service;

use Modules\Documents\Service\AtomicFileReplacer;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Documents\DocumentsTestHelper;

/**
 * A file's bytes are replaced whole or not at all (issue #1243).
 */
final class AtomicFileReplacerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = DocumentsTestHelper::storage();
    }

    protected function tearDown(): void
    {
        DocumentsTestHelper::removeTree($this->directory);
    }

    public function testTheFileHoldsTheNewBytesAndNothingIsLeftBesideIt(): void
    {
        $path = $this->directory . '/doc.pdf';
        file_put_contents($path, 'ancien contenu, plus long que le nouveau');
        $before = scandir($this->directory);

        $this->assertTrue(AtomicFileReplacer::replace($path, 'nouveau'));

        $this->assertSame('nouveau', file_get_contents($path));
        $this->assertSame($before, scandir($this->directory), 'no temporary file is left');
    }

    public function testALargerReplacementIsWrittenWhole(): void
    {
        $path = $this->directory . '/doc.pdf';
        file_put_contents($path, 'court');
        $larger = str_repeat('x', 100000);

        $this->assertTrue(AtomicFileReplacer::replace($path, $larger));

        $this->assertSame($larger, file_get_contents($path));
    }

    public function testAReplacementThatCannotBeRenamedIntoPlaceLeavesTheTargetAndNoTemporaryFile(): void
    {
        // A directory where the file should be: the rename is refused.
        $path = $this->directory . '/doc.pdf';
        mkdir($path);
        file_put_contents($path . '/inside.txt', 'untouched');
        $before = scandir($this->directory);

        $this->assertFalse(AtomicFileReplacer::replace($path, 'nouveau'));

        $this->assertSame('untouched', file_get_contents($path . '/inside.txt'));
        $this->assertSame($before, scandir($this->directory), 'the temporary file was removed');
    }
}
