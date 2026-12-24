<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\FileManifest;
use Core\Maintenance\UpdateException;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1938: the list of files a version ships decides what an update may
 * delete, so what it refuses to list or to delete matters as much as what it
 * does.
 */
final class FileManifestTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/file_manifest_' . uniqid();
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    private function put(string $path, string $content = 'x'): void
    {
        @mkdir(dirname($this->root . '/' . $path), 0755, true);
        file_put_contents($this->root . '/' . $path, $content);
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir($dir . '/' . $entry) && !is_link($dir . '/' . $entry)
                ? $this->remove($dir . '/' . $entry)
                : unlink($dir . '/' . $entry);
        }
        rmdir($dir);
    }

    public function testBuildListsCodeFilesButNeverTheSitesOwnTrees(): void
    {
        $this->put('core/App.php');
        $this->put('public/index.php');
        $this->put('storage/keys/master.key');
        $this->put('config/app.php');
        $this->put('VERSION', '1.0.0');
        $this->put(FileManifest::PATH, 'old');

        $this->assertSame(['core/App.php', 'public/index.php'], array_keys(FileManifest::build($this->root)));
    }

    public function testSerializedManifestRoundTrips(): void
    {
        $this->put('core/App.php', 'a');
        $files = FileManifest::build($this->root);

        $this->assertSame($files, FileManifest::parse(FileManifest::serialize($files)));
        $this->assertSame(hash('sha256', 'a'), $files['core/App.php']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function corruptManifests(): array
    {
        $hash = str_repeat('a', 64);

        return [
            'no header' => [$hash . "  core/a.php\n"],
            'bad hash' => ["scoutmagic-files-v1\nzz  core/a.php\n"],
            'traversal' => ["scoutmagic-files-v1\n" . $hash . "  core/../../etc/passwd\n"],
            'absolute' => ["scoutmagic-files-v1\n" . $hash . "  /etc/passwd\n"],
            'storage' => ["scoutmagic-files-v1\n" . $hash . "  storage/keys/master.key\n"],
            'config' => ["scoutmagic-files-v1\n" . $hash . "  config/app.php\n"],
            'version file' => ["scoutmagic-files-v1\n" . $hash . "  VERSION\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corruptManifests')]
    public function testACorruptOrDangerousManifestIsRejectedWhole(string $text): void
    {
        $this->assertNull(FileManifest::parse($text));
    }

    public function testReadReturnsNullWithoutAManifestOrWithACorruptOne(): void
    {
        $this->assertNull(FileManifest::read($this->root));
        $this->put(FileManifest::PATH, 'garbage');
        $this->assertNull(FileManifest::read($this->root));
    }

    public function testProblemsNamesMissingAlteredAndUnlistedFiles(): void
    {
        $this->put('core/a.php', 'a');
        $this->put('core/b.php', 'b');
        $manifest = FileManifest::build($this->root);

        $this->assertSame([], FileManifest::problems($this->root, $manifest));

        unlink($this->root . '/core/a.php');
        $this->put('core/b.php', 'tampered');
        $this->put('public/extra.php');

        $this->assertSame(
            ['core/a.php', 'core/b.php', 'public/extra.php'],
            FileManifest::problems($this->root, $manifest)
        );
    }

    public function testRemovedFilesIsWhatTheOldListHadAndTheNewOneLacks(): void
    {
        $old = ['core/a.php' => 'h1', 'core/b.php' => 'h2'];
        $new = ['core/b.php' => 'changed', 'core/c.php' => 'h3'];

        $this->assertSame(['core/a.php'], FileManifest::removedFiles($old, $new));
    }

    public function testPruneDeletesFilesAndTheDirectoriesTheyLeaveEmptyButNeverATopLevelOne(): void
    {
        $this->put('modules/old/schema.sql');
        $this->put('modules/old/sub/deep.php');
        $this->put('modules/kept/module.json');
        $this->put('public/gone.php');

        $removed = FileManifest::prune(
            $this->root,
            ['modules/old/schema.sql', 'modules/old/sub/deep.php', 'public/gone.php']
        );

        $this->assertSame(3, $removed);
        $this->assertDirectoryDoesNotExist($this->root . '/modules/old');
        $this->assertFileExists($this->root . '/modules/kept/module.json');
        $this->assertDirectoryExists($this->root . '/public');
    }

    public function testPruneNeverTouchesStorageConfigVersionOrAnythingOutsideTheRoot(): void
    {
        $this->put('storage/keys/master.key');
        $this->put('config/app.php');
        $this->put('VERSION', '1');
        file_put_contents(dirname($this->root) . '/outside_' . basename($this->root), 'x');

        $removed = FileManifest::prune($this->root, [
            'storage/keys/master.key',
            'config/app.php',
            'VERSION',
            '../outside_' . basename($this->root),
            'core/../storage/keys/master.key',
        ]);

        $this->assertSame(0, $removed);
        $this->assertFileExists($this->root . '/storage/keys/master.key');
        $this->assertFileExists($this->root . '/config/app.php');
        $this->assertFileExists($this->root . '/VERSION');
        $this->assertFileExists(dirname($this->root) . '/outside_' . basename($this->root));
        unlink(dirname($this->root) . '/outside_' . basename($this->root));
    }

    public function testPruneFailsLoudlyWhenAFileCannotBeRemoved(): void
    {
        $this->put('core/locked/a.php');
        chmod($this->root . '/core/locked', 0555);
        if (is_writable($this->root . '/core/locked')) {
            chmod($this->root . '/core/locked', 0755);
            $this->markTestSkipped('Running as a user who can write anywhere.');
        }

        try {
            $this->expectException(UpdateException::class);
            FileManifest::prune($this->root, ['core/locked/a.php']);
        } finally {
            chmod($this->root . '/core/locked', 0755);
        }
    }

    /** Issue #2044: only paths under the trees named, never a root file. */
    public function testUnderKeepsOnlyThePathsInsideTheTreesNamed(): void
    {
        $this->assertSame(
            ['core/a.php', 'public/b.php'],
            FileManifest::under(
                ['core/a.php', 'vendor/c.php', 'public/b.php', 'composer.lock', 'corex/d.php'],
                ['core', 'public']
            )
        );
    }
}
