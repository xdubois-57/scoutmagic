<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\File\EncryptedFileStorageService;
use Core\File\FileAccessGuard;
use Core\File\FileIndexingPolicyInterface;
use Core\File\FileOwnershipCheckerInterface;
use Core\File\FileRepository;
use Core\Http\Controller\FileController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Photo\ImageVariantProcessor;
use Core\Photo\ImageVariantService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[\PHPUnit\Framework\Attributes\Group('database')]
class FileControllerTest extends TestCase
{
    /**
     * The site's own 403 page, stubbed: a refused file answers it now
     * rather than the bare word "Forbidden" (issue #347), and a test
     * environment that cannot render it would report the refusal as a
     * Twig error.
     *
     * @var array<string, string>
     */
    private const REFUSAL_TEMPLATE = ['errors/403.html.twig' => 'Accès refusé : {{ message }}'];

    private \PDO $pdo;
    private FileRepository $fileRepository;
    private FileController $controller;
    private string $storagePath;
    private ImageVariantService $imageVariantService;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            relative_path TEXT NOT NULL,
            original_name TEXT NOT NULL,
            mime_type TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            module_id TEXT,
            role_min TEXT NOT NULL DEFAULT "public",
            custom_resolver TEXT,
            encrypted INTEGER NOT NULL DEFAULT 0,
            owner_member_id INTEGER,
            owner_type TEXT,
            owner_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by INTEGER,
            public_id TEXT UNIQUE
        )');
        $this->pdo->exec('CREATE TABLE event_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            logged_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            user_account_id INTEGER,
            ip_address TEXT,
            category TEXT NOT NULL,
            event_type TEXT NOT NULL,
            level TEXT NOT NULL DEFAULT "info",
            description TEXT NOT NULL,
            context TEXT
        )');
        $this->fileRepository = new FileRepository($this->pdo);
        $this->storagePath = sys_get_temp_dir() . '/file_controller_test_' . uniqid();

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $guard = new FileAccessGuard($this->fileRepository, Role::INTENDANT);
        $storage = new EncryptedFileStorageService($this->fileRepository, $encryption, $this->storagePath);
        $this->imageVariantService = new ImageVariantService($this->fileRepository, new ImageVariantProcessor(), $this->storagePath);

        $this->controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, $storage, $this->imageVariantService);
    }

    public function testThumbnailReturns403WhenAccessDenied(): void
    {
        $id = $this->fileRepository->create('a.pdf', 'a.pdf', 'application/pdf', 100, 'admin', null, null);

        $response = $this->controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testThumbnailReturns404ForUnknownFile(): void
    {
        $response = $this->controller->thumbnail(
            new Request('GET', '/files/x/thumbnail', [], [], [], []),
            ['file' => str_repeat('U', 22)]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testThumbnailReturns415ForNonPdfMimeType(): void
    {
        $id = $this->fileRepository->create('a.jpg', 'a.jpg', 'image/jpeg', 100, 'intendant', null, null);

        $response = $this->controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(415, $response->getStatusCode());
    }

    public function testThumbnailReturns404WhenRasterizationFails(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $storage = new EncryptedFileStorageService($this->fileRepository, $encryption, $this->storagePath);
        $fileId = $storage->store('not a real pdf', 'application/pdf', 'a.pdf', 'test', 'intendant');

        $response = $this->controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($fileId)]);

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * Member page §5 requirement: successful access to an owner-scoped
     * file (member_documents) is journaled — member_id reference only, no
     * personal data.
     */
    /**
     * A row whose bytes are gone — a backup a restore brought back (#847) —
     * answers in French, not « Not Found ».
     */
    public function testAFileWhoseBytesAreGoneIsSaidInFrench(): void
    {
        $id = $this->fileRepository->create('absent.zip', 'absent.zip', 'application/zip', 10, 'intendant', null, null);

        $response = $this->controller->serve($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame("Ce fichier n'est plus sur le serveur.", $response->getBody());
        $this->assertSame('text/plain; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
    }

    /**
     * The same for an encrypted file: its blob deleted from the disk, or
     * one that no longer decrypts (a key rotated without it, a corrupted
     * copy), answers the French sentence rather than a raw 500.
     */
    public function testAnEncryptedFileWhoseBlobIsGoneOrUnreadableIsSaidInFrench(): void
    {
        $storage = new EncryptedFileStorageService(
            $this->fileRepository,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->storagePath
        );
        $gone = $storage->store('%PDF-1.4 contenu', 'application/pdf', 'a.pdf', 'test', 'intendant');
        unlink($this->storagePath . '/' . $this->fileRepository->findById($gone)?->relativePath);
        $corrupt = $storage->store('%PDF-1.4 contenu', 'application/pdf', 'b.pdf', 'test', 'intendant');
        file_put_contents(
            $this->storagePath . '/' . $this->fileRepository->findById($corrupt)?->relativePath,
            str_repeat('x', 64)
        );

        foreach ([$gone, $corrupt] as $id) {
            foreach (['serve', 'thumbnail'] as $action) {
                $response = $this->controller->{$action}($this->fileRequest(), ['file' => $this->segmentOf($id)]);

                $this->assertSame(404, $response->getStatusCode(), $action);
                $this->assertSame("Ce fichier n'est plus sur le serveur.", $response->getBody(), $action);
                $this->assertSame(
                    'text/plain; charset=UTF-8',
                    $response->getHeaders()['Content-Type'] ?? null,
                    $action
                );
            }
        }
    }

    public function testServeJournalsAccessToAnOwnerScopedFile(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::IDENTIFIED, [42]);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $journalRepo = new JournalRepository($this->pdo);
        $controller->setJournalService(new JournalService($journalRepo));

        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/doc.pdf', 'content');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_member_id) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute(['doc.pdf', 'doc.pdf', 'application/pdf', 7, 'identified', 42]);
        $id = (int) $this->pdo->lastInsertId();

        $response = $controller->serve($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(200, $response->getStatusCode());
        $stmt = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'owner_scoped_file_accessed'");
        $entries = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $context = json_decode($entries[0]['context'], true);
        $this->assertSame(42, $context['owner_member_id']);
        $this->assertSame($id, $context['file_id']);
    }

    /**
     * The Staff d'Unité opening somebody else's private document writes a
     * DIFFERENT entry, at `security` level.
     *
     * This is the whole compensation for the ownership wall that was
     * withdrawn to let them in (ARCHITECTURE.md §8.3, SECURITY.md §6):
     * logged as `info`, a staff opening would sit among a thousand ordinary
     * family reads and nobody would ever pick it out. Identifiers only,
     * exactly like the ordinary entry.
     */
    public function testServeJournalsAStaffOpeningAsASecurityEvent(): void
    {
        // Admin, and linked to nobody: the bypass, not ownership.
        $guard = new FileAccessGuard($this->fileRepository, Role::ADMIN, []);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $controller->setJournalService(new JournalService(new JournalRepository($this->pdo)));

        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/doc.pdf', 'content');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_member_id) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute(['doc.pdf', 'doc.pdf', 'application/pdf', 7, 'identified', 42]);
        $id = (int) $this->pdo->lastInsertId();

        $response = $controller->serve($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(200, $response->getStatusCode());

        $entries = $this->pdo
            ->query("SELECT * FROM event_log WHERE event_type = 'member_document_opened_by_staff'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $this->assertSame('security', $entries[0]['level']);

        $context = json_decode((string) $entries[0]['context'], true);
        $this->assertSame(42, $context['owner_member_id']);
        $this->assertSame($id, $context['file_id']);

        // And not ALSO as the ordinary entry: one access, one line.
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'owner_scoped_file_accessed'")->fetchColumn()
        );
    }

    public function testServeDoesNotJournalAccessToAnOrdinaryFile(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $journalRepo = new JournalRepository($this->pdo);
        $controller->setJournalService(new JournalService($journalRepo));

        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/pic.jpg', 'content');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['pic.jpg', 'pic.jpg', 'image/jpeg', 7, 'public']);
        $id = (int) $this->pdo->lastInsertId();

        $response = $controller->serve($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(200, $response->getStatusCode());
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'owner_scoped_file_accessed'");
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    /**
     * A shared cache may keep a file only when role_min is the whole rule.
     * One with an owner_type is public in role only — its checker answers
     * per request — and a proxy that kept it would serve it to anybody.
     */
    public function testAPublicFileWithAnOwnerIsNeverSharedCacheable(): void
    {
        $checker = new class implements FileOwnershipCheckerInterface {
            public function supports(string $ownerType): bool
            {
                return $ownerType === 'granted';
            }

            public function isAllowed(int $ownerId, Role $currentRole, array $linkedMemberIds): bool
            {
                return true;
            }
        };
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC, [], [$checker]);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);

        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/plain.pdf', 'content');
        file_put_contents($this->storagePath . '/owned.pdf', 'content');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_type, owner_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute(['plain.pdf', 'plain.pdf', 'application/pdf', 7, 'public', null, null]);
        $plain = (int) $this->pdo->lastInsertId();
        $stmt->execute(['owned.pdf', 'owned.pdf', 'application/pdf', 7, 'public', 'granted', 1]);
        $owned = (int) $this->pdo->lastInsertId();

        $plainResponse = $controller->serve($this->fileRequest(), ['file' => $this->segmentOf($plain)]);
        $ownedResponse = $controller->serve($this->fileRequest(), ['file' => $this->segmentOf($owned)]);

        $this->assertSame('public, max-age=86400', $plainResponse->getHeaders()['Cache-Control']);
        $this->assertSame(200, $ownedResponse->getStatusCode());
        $this->assertSame('private, no-cache', $ownedResponse->getHeaders()['Cache-Control']);
    }

    // --- X-Robots-Tag on the response a crawler ends on (#516) ---

    /**
     * **The redirect's `noindex` is not the file's.**
     *
     * A « Lien direct » document is reached through `/documents/{slug}`,
     * which redirects here carrying `X-Robots-Tag: noindex` — and a
     * search engine applies the indexing rule to the response it ENDS on.
     * A crawler that knew the address and kept the session cookie across
     * the hop met a file that said nothing, and could keep it.
     *
     * Both files below are `public` in role and reachable; only the owner
     * type's own checker knows that one of them must not be indexed, and
     * the core never reads its table to find out.
     */
    public function testAFileWhoseOwnerRefusesIndexingCarriesTheHeader(): void
    {
        [$controller, $refused, $allowed] = $this->indexingFixture();

        $refusedResponse = $controller->serve(
            $this->fileRequest(),
            ['file' => $this->segmentOf($refused)]
        );
        $allowedResponse = $controller->serve(
            $this->fileRequest(),
            ['file' => $this->segmentOf($allowed)]
        );

        $this->assertSame(200, $refusedResponse->getStatusCode());
        $this->assertSame('noindex', $refusedResponse->getHeaders()['X-Robots-Tag'] ?? null);
        $this->assertSame(200, $allowedResponse->getStatusCode());
        $this->assertArrayNotHasKey(
            'X-Robots-Tag',
            $allowedResponse->getHeaders(),
            'a file nobody objects to was withdrawn from every search'
        );
    }

    /**
     * **The 304 carries it too**, and that is not belt-and-braces: a
     * revalidation is precisely what a crawler holding the bytes already
     * sends, and an answer without the header lets it keep them.
     */
    public function testARevalidationOfAnUnindexableFileCarriesTheHeader(): void
    {
        [$controller, $refused] = $this->indexingFixture();

        $first = $controller->serve(
            $this->fileRequest(),
            ['file' => $this->segmentOf($refused)]
        );
        $etag = $first->getHeaders()['ETag'];

        $revalidation = new Request('GET', "/files/{$refused}", [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
        $response = $controller->serve($revalidation, ['file' => $this->segmentOf($refused)]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('noindex', $response->getHeaders()['X-Robots-Tag'] ?? null);
    }

    /**
     * Two files, one owner type each, and a controller wired with a
     * checker that allows both and objects to one.
     *
     * @return array{0: FileController, 1: int, 2: int}
     */
    private function indexingFixture(): array
    {
        $checker = new class implements FileOwnershipCheckerInterface, FileIndexingPolicyInterface {
            public function supports(string $ownerType): bool
            {
                return $ownerType === 'document';
            }

            public function isAllowed(int $ownerId, Role $currentRole, array $linkedMemberIds): bool
            {
                return true;
            }

            public function isIndexable(int $ownerId): bool
            {
                return $ownerId !== 1;
            }
        };
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC, [], [$checker]);
        $controller = new FileController(
            new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)),
            $guard,
            $this->storagePath,
            new EncryptedFileStorageService(
                $this->fileRepository,
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                $this->storagePath
            ),
            $this->imageVariantService
        );

        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/unlisted.pdf', 'content');
        file_put_contents($this->storagePath . '/listed.pdf', 'content');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_type, owner_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute(['unlisted.pdf', 'unlisted.pdf', 'application/pdf', 7, 'public', 'document', 1]);
        $refused = (int) $this->pdo->lastInsertId();
        $stmt->execute(['listed.pdf', 'listed.pdf', 'application/pdf', 7, 'public', 'document', 2]);
        $allowed = (int) $this->pdo->lastInsertId();

        return [$controller, $refused, $allowed];
    }

    // --- thumbnail caching (audit M8) & streaming (audit M10) ---

    private const BLANK_PDF = "%PDF-1.4\n"
        . "1 0 obj<< /Type /Catalog /Pages 2 0 R >>endobj\n"
        . "2 0 obj<< /Type /Pages /Kids [3 0 R] /Count 1 >>endobj\n"
        . "3 0 obj<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] >>endobj\n"
        . "trailer<< /Size 4 /Root 1 0 R >>\n%%EOF";

    public function testThumbnailCachesTheRenderedJpegForANonEncryptedFile(): void
    {
        if (!class_exists(\Imagick::class)) {
            $this->markTestSkipped('imagick extension not available.');
        }

        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/doc.pdf', self::BLANK_PDF);
        $id = $this->fileRepository->create('doc.pdf', 'doc.pdf', 'application/pdf', strlen(self::BLANK_PDF), 'public', null, null);

        $first = $this->controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($id)]);
        $this->assertSame(200, $first->getStatusCode());

        $cachePath = \Core\File\PdfThumbnailCache::pathFor($this->storagePath, $id);
        $this->assertFileExists($cachePath, 'the rendered thumbnail must be cached to disk');

        // Delete the source PDF: a second call must still succeed, proving it
        // served the cached JPEG rather than re-rasterizing.
        unlink($this->storagePath . '/doc.pdf');
        $second = $this->controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($id)]);
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame($first->getBody(), $second->getBody());
    }

    /**
     * Issue #1901: the thumbnail of a PDF is drawn in a web request, so a PDF
     * built to keep Ghostscript busy used to hold a PHP worker for as long as
     * the drawing lasted. It is now a 404 within the rasterizer's limit, and
     * nothing is cached for it.
     */
    public function testThumbnailOfAPdfThatKeepsGhostscriptBusyIsA404WithinTheLimit(): void
    {
        if (!(new \Core\File\PdfRasterizer())->isBounded()) {
            $this->markTestSkipped('imagick, Ghostscript and a working timeout are required.');
        }

        $pdf = \Tests\Support\FanOutPdf::build(40);
        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/piege.pdf', $pdf);
        $id = $this->fileRepository->create('piege.pdf', 'piege.pdf', 'application/pdf', strlen($pdf), 'public', null, null);

        $started = microtime(true);
        $response = $this->controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertLessThan(
            \Core\File\PdfRasterizer::TIMEOUT_SECONDS + 8,
            microtime(true) - $started,
            'abandoned at the rasterizer\'s limit, not waited for'
        );
        $this->assertFileDoesNotExist(\Core\File\PdfThumbnailCache::pathFor($this->storagePath, $id));
    }

    public function testThumbnailDoesNotCacheAnEncryptedFileAsPlaintext(): void
    {
        if (!class_exists(\Imagick::class)) {
            $this->markTestSkipped('imagick extension not available.');
        }

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $storage = new EncryptedFileStorageService($this->fileRepository, $encryption, $this->storagePath);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), new FileAccessGuard($this->fileRepository, Role::PUBLIC), $this->storagePath, $storage, $this->imageVariantService);

        $fileId = $storage->store(self::BLANK_PDF, 'application/pdf', 'doc.pdf', 'documents', 'public', null, null);
        $response = $controller->thumbnail($this->fileRequest(), ['file' => $this->segmentOf($fileId)]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFileDoesNotExist(
            \Core\File\PdfThumbnailCache::pathFor($this->storagePath, $fileId),
            'an encrypted file must never have a plaintext thumbnail cached'
        );
        // Under no name at all: tied to one spelling of the cache path,
        // this assertion went vacuous the day the path changed (#1342).
        $this->assertSame(
            [],
            glob($this->storagePath . '/' . \Core\File\PdfThumbnailCache::SUBDIRECTORY . '/*') ?: [],
            'no thumbnail of any name may be cached for an encrypted file'
        );
    }

    public function testServeStreamsANonEncryptedFileInsteadOfBuffering(): void
    {
        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/pic.jpg', 'the-file-bytes');
        $id = $this->fileRepository->create('pic.jpg', 'pic.jpg', 'image/jpeg', 14, 'public', null, null);

        $response = $this->controller->serve($this->fileRequest(), ['file' => $this->segmentOf($id)]);

        $this->assertSame(200, $response->getStatusCode());
        // Streamed from disk: the response points at the file rather than
        // holding its bytes in memory (audit M10) — getBody() still
        // answers with the file's content for callers that ask.
        $this->assertSame($this->storagePath . '/pic.jpg', $response->getBodyFilePath());
        $this->assertSame('the-file-bytes', $response->getBody());
        $this->assertSame('14', $response->getHeaders()['Content-Length']);
    }

    // --- variant() ---

    private function jpegBytes(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        return $bytes;
    }

    private function storeFileWithVariant(string $roleMin, ?int $ownerMemberId = null): int
    {
        $dir = $this->storagePath . '/core/member_photos';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . '/abc123.jpg', $this->jpegBytes(400, 400));

        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, owner_member_id) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute(['core/member_photos/abc123.jpg', 'photo.jpg', 'image/jpeg', 100, $roleMin, $ownerMemberId]);
        $id = (int) $this->pdo->lastInsertId();

        $this->imageVariantService->generate($id, 'thumb');

        return $id;
    }

    public function testVariantServesTheGeneratedDerivative(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('public');

        $response = $controller->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/webp', $response->getHeaders()['Content-Type']);
        $this->assertStringContainsString('immutable', $response->getHeaders()['Cache-Control']);
    }

    /**
     * A derivative is plaintext: once its file is encrypted at rest (issue
     * #1733), a rendition left on disk is never served.
     */
    public function testVariantOfAnEncryptedFileIsNotFound(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('public');
        $this->fileRepository->markEncrypted($id, 10);

        $response = $controller->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb']);

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * DoD boundary: a role below the file's role_min is denied — same
     * 403 as serve().
     */
    public function testVariantReturns403ForARoleBelowRoleMin(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::IDENTIFIED);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('admin');

        $response = $controller->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb']);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * DoD boundary: an owner-scoped file the session isn't linked to is
     * denied even when the role floor alone would pass.
     */
    public function testVariantReturns403ForAnOwnerScopedFileTheSessionDoesNotOwn(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::IDENTIFIED, [999]);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('identified', 42);

        $response = $controller->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb']);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * Issue #1108, end to end through the controller: the same person's
     * photo answers 403 for its original and 200 for its thumbnail to an
     * account with no link to the child, and 200 for both to a parent
     * linked to them. The refusal is journalled like any other.
     */
    public function testAPersonPhotoGivesAStrangerTheThumbnailAndNotTheOriginal(): void
    {
        $id = $this->storeFileWithVariant('identified');
        $this->fileRepository->updateOwner($id, \Core\Photo\PersonPhotoOwnershipChecker::OWNER_MEMBER, 42);

        $stranger = $this->photoController([7]);
        $this->assertSame(
            403,
            $stranger->serve($this->fileRequest(), ['file' => $this->segmentOf($id)])->getStatusCode()
        );
        $this->assertSame(
            200,
            $stranger->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb'])
                ->getStatusCode()
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'file_access_denied'")
                ->fetchColumn()
        );

        $parent = $this->photoController([7, 42]);
        $this->assertSame(
            200,
            $parent->serve($this->fileRequest(), ['file' => $this->segmentOf($id)])->getStatusCode()
        );
    }

    /** @param array<int, int> $linkedMemberIds */
    private function photoController(array $linkedMemberIds): FileController
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::IDENTIFIED, $linkedMemberIds, [
            \Core\Photo\PersonPhotoOwnershipChecker::forMemberPhotos(),
            \Core\Photo\PersonPhotoOwnershipChecker::forAccountPhotos(3),
        ]);
        $controller = new FileController(
            new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)),
            $guard,
            $this->storagePath,
            new EncryptedFileStorageService(
                $this->fileRepository,
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                $this->storagePath
            ),
            $this->imageVariantService
        );
        $controller->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );

        return $controller;
    }

    public function testVariantAllowsAnOwnerScopedFileTheSessionDoesOwn(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::IDENTIFIED, [42]);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('identified', 42);

        $response = $controller->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb']);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testVariantReturns404ForAnUnknownVariantNameAndNeverTouchesTheFilesystem(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('public');

        $response = $controller->variant(
            $this->fileRequest(),
            ['file' => $this->segmentOf($id), 'variant' => 'original']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * A path-traversal attempt in {variant} must 404 without ever being
     * used to build a filesystem path — the fixed-vocabulary check runs
     * before FileAccessGuard is even consulted.
     */
    public function testVariantReturns404ForAPathTraversalAttempt(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);
        $id = $this->storeFileWithVariant('public');

        $response = $controller->variant(
            new Request('GET', "/files/{$id}/../../../etc/passwd", [], [], [], []),
            ['file' => $this->segmentOf($id), 'variant' => '../../../etc/passwd']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testVariantReturns404WhenTheDerivativeWasNeverGenerated(): void
    {
        $guard = new FileAccessGuard($this->fileRepository, Role::PUBLIC);
        $controller = new FileController(new Environment(new ArrayLoader(self::REFUSAL_TEMPLATE)), $guard, $this->storagePath, new EncryptedFileStorageService($this->fileRepository, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath), $this->imageVariantService);

        $dir = $this->storagePath . '/core/member_photos';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . '/nogen.jpg', $this->jpegBytes(400, 400));
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['core/member_photos/nogen.jpg', 'photo.jpg', 'image/jpeg', 100, 'public']);
        $id = (int) $this->pdo->lastInsertId();

        $response = $controller->variant($this->fileRequest(), ['file' => $this->segmentOf($id), 'variant' => 'thumb']);

        $this->assertSame(404, $response->getStatusCode());
    }

    // ── L'application installée ne doit jamais pouvoir être piégée ──────

    /**
     * An image fetched by an `<img>` still renders in place.
     *
     * The whole reason the rule below is written on `Sec-Fetch-Dest`
     * rather than on the mime type: a thumbnail, an avatar and a logo are
     * all `<img src="/files/…">`, and answering `attachment` to those
     * would replace every picture on the site with a download.
     */
    public function testAnImageFetchedByAnImgTagStaysInline(): void
    {
        $id = $this->seedImage();

        $response = $this->controller->serve(
            new Request('GET', "/files/{$id}", [], [], [], ['HTTP_SEC_FETCH_DEST' => 'image']),
            ['file' => $this->segmentOf($id)]
        );

        $this->assertSame('inline', $response->getHeaders()['Content-Disposition'] ?? null);
    }

    /**
     * The bug, and the guard that ends it.
     *
     * The manifest declares `display: standalone` with `scope: /`, so the
     * installed app's window has no address bar and no back button and
     * every URL of this site stays inside it. An image answered `inline`
     * to a NAVIGATION therefore replaces the application, and on iOS
     * nothing is left to press: « aucun moyen de revenir sauf tuer
     * l'application ».
     *
     * A download does not move the window. Answering `attachment` to a
     * navigation is what makes the app impossible to strand — whatever
     * template wrote the link, today or tomorrow.
     */
    public function testAnImageOpenedAsANavigationIsDownloadedRatherThanShownInPlace(): void
    {
        $id = $this->seedImage();

        $response = $this->controller->serve(
            new Request('GET', "/files/{$id}", [], [], [], ['HTTP_SEC_FETCH_DEST' => 'document']),
            ['file' => $this->segmentOf($id)]
        );

        $this->assertStringStartsWith(
            'attachment;',
            (string) ($response->getHeaders()['Content-Disposition'] ?? ''),
            'a navigation to an image is answered inline: in the installed app that replaces the '
            . 'window and leaves no way back'
        );
        $this->assertStringContainsString('photo.png', (string) $response->getHeaders()['Content-Disposition']);
    }

    /**
     * A browser too old to send the header keeps what it always had.
     *
     * Safari sends `Sec-Fetch-Dest` from 16.4, and the ones before it are
     * covered by the `download` attribute the templates now carry
     * (tests/Core/View/UxConventionsTest). Silently downgrading every
     * `<img>` on those browsers to a download would be trading a rare
     * failure for a constant one.
     */
    public function testWithoutTheHeaderAnImageBehavesExactlyAsBefore(): void
    {
        $id = $this->seedImage();

        $response = $this->controller->serve(
            $this->fileRequest(),
            ['file' => $this->segmentOf($id)]
        );

        $this->assertSame('inline', $response->getHeaders()['Content-Disposition'] ?? null);
    }

    public function testANonImageIsAnAttachmentWhicheverWayItWasAskedFor(): void
    {
        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/doc.pdf', 'content');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['doc.pdf', 'contrat.pdf', 'application/pdf', 7, 'public']);
        $id = (int) $this->pdo->lastInsertId();

        foreach (['document', 'image', ''] as $dest) {
            $response = $this->controller->serve(
                new Request('GET', "/files/{$id}", [], [], [], $dest === '' ? [] : ['HTTP_SEC_FETCH_DEST' => $dest]),
                ['file' => $this->segmentOf($id)]
            );

            $this->assertStringStartsWith(
                'attachment;',
                (string) ($response->getHeaders()['Content-Disposition'] ?? '')
            );
        }
    }

    /**
     * Issue #1109: the file is served under its opaque public id, through
     * the same guard.
     */
    public function testServeAnswersTheOpaqueAddress(): void
    {
        $id = $this->seedImage();
        $this->pdo->prepare('UPDATE files SET public_id = ? WHERE id = ?')->execute([str_repeat('A', 22), $id]);
        $controller = $this->publicController();

        $response = $controller->serve(new Request('GET', '/files/x', [], [], [], []), ['file' => str_repeat('A', 22)]);

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * An unknown or malformed opaque id is a 404 before the guard: nothing
     * is journalled as a refusal, and no guess reaches a file.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function segmentsThatNameNoFile(): iterable
    {
        yield 'an unknown public id' => [str_repeat('Z', 22)];
        yield 'a malformed value' => ['abc.def'];
        yield 'a public id one character short' => [str_repeat('A', 21)];
        yield 'the sequential id' => ['1'];
        yield 'a number followed by letters' => ['1abc'];
        yield 'a negative number' => ['-1'];
        yield 'zero' => ['0'];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('segmentsThatNameNoFile')]
    public function testASegmentThatNamesNoFileIsA404(string $segment): void
    {
        $id = $this->seedImage();
        $this->pdo->prepare('UPDATE files SET public_id = ? WHERE id = ?')->execute([str_repeat('A', 22), $id]);
        $controller = $this->publicController();
        $controller->setJournalService(new JournalService(new JournalRepository($this->pdo)));

        $serve = $controller->serve(new Request('GET', '/files/x', [], [], [], []), ['file' => $segment]);
        $variant = $controller->variant(
            new Request('GET', '/files/x/md', [], [], [], []),
            ['file' => $segment, 'variant' => 'md']
        );
        $thumbnail = $controller->thumbnail(
            new Request('GET', '/files/x/thumbnail', [], [], [], []),
            ['file' => $segment]
        );

        $this->assertSame([404, 404, 404], [
            $serve->getStatusCode(),
            $variant->getStatusCode(),
            $thumbnail->getStatusCode(),
        ]);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }

    /**
     * A refusal on the opaque address journals the numeric id, never the
     * public one: the journal must not become a list of working addresses.
     */
    public function testARefusalOnTheOpaqueAddressJournalsTheNumericIdOnly(): void
    {
        $id = $this->fileRepository->create('secret.pdf', 'secret.pdf', 'application/pdf', 1, 'superadmin', null, null);
        $public = (string) $this->fileRepository->findById($id)?->publicId;
        $this->controller->setJournalService(new JournalService(new JournalRepository($this->pdo)));

        $response = $this->controller->serve(new Request('GET', '/files/x', [], [], [], []), ['file' => $public]);

        $this->assertSame(403, $response->getStatusCode());
        $context = (string) $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'file_access_denied'")
            ->fetchColumn();
        $this->assertSame($id, json_decode($context, true)['file_id']);
        $this->assertStringNotContainsString($public, $context);
    }

    /**
     * Issue #1109: the sequential address names nothing any more — a 404,
     * like any other segment that is not a public id, so counting reaches
     * no file.
     */
    public function testTheSequentialAddressNamesNothing(): void
    {
        $id = $this->seedImage();
        $this->segmentOf($id);

        $response = $this->publicController()->serve(
            new Request('GET', '/files/' . $id, [], [], [], []),
            ['file' => (string) $id]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * The address segment of file $id: its public id, minted here for a row
     * a test inserted by hand.
     */
    private function fileRequest(): Request
    {
        return new Request('GET', '/files/x', [], [], [], []);
    }

    private function segmentOf(int $id): string
    {
        $this->fileRepository->backfillPublicIds();

        return (string) $this->fileRepository->findById($id)?->publicId;
    }

    private function publicController(): FileController
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        return new FileController(
            \Tests\TestTwig::withTemplates(self::REFUSAL_TEMPLATE),
            new FileAccessGuard($this->fileRepository, Role::PUBLIC),
            $this->storagePath,
            new EncryptedFileStorageService($this->fileRepository, $encryption, $this->storagePath),
            $this->imageVariantService
        );
    }

    private function seedImage(): int
    {
        mkdir($this->storagePath, 0755, true);
        file_put_contents($this->storagePath . '/photo.png', 'not really a png');
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['photo.png', 'photo.png', 'image/png', 16, 'public']);

        return (int) $this->pdo->lastInsertId();
    }
}
