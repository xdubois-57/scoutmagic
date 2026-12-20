<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\File\EncryptedFileStorageService;
use Core\File\FileAccessGuard;
use Core\File\FilePublicIds;
use Core\File\FileRecord;
use Core\File\PdfRasterizer;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\DeskImportFileOwnershipChecker;
use Core\Journal\JournalService;
use Core\Photo\ImageVariantService;
use Core\Security\AuthSession;
use Twig\Environment;

class FileController extends AbstractController
{
    /**
     * Why a file is refused, in French. The guard answers the same
     * 403 for a file that does not exist and for one this visitor may
     * not have — deliberately, so a refusal never maps out which ids
     * exist — and this sentence keeps that property: it describes the
     * visitor's access, never the file.
     */
    private const NO_ACCESS_MESSAGE = "Ce fichier n'est pas accessible avec votre compte.";

    /** A file whose row exists and whose bytes do not (#847). */
    private const FILE_GONE = "Ce fichier n'est plus sur le serveur.";

    private ?JournalService $journalService = null;

    public function __construct(
        protected Environment $twig,
        private FileAccessGuard $fileAccessGuard,
        private string $storagePath,
        private EncryptedFileStorageService $encryptedFileStorageService,
        private ImageVariantService $imageVariantService
    ) {
    }

    public function setJournalService(JournalService $journalService): void
    {
        $this->journalService = $journalService;
    }

    /**
     * GET /files/{id} — serve a file through the access guard.
     *
     * @param array<string, string> $params
     */
    public function serve(Request $request, array $params): Response
    {
        $id = $this->fileIdFromSegment((string) ($params['file'] ?? ''));

        if ($id <= 0) {
            return (new Response('Not Found', 404));
        }

        $file = $this->fileAccessGuard->check($id);

        if ($file === null) {
            $this->journalService?->log(
                'core',
                'file_access_denied',
                'security',
                'Accès à un fichier refusé',
                ['file_id' => $id, 'ip' => $_SERVER['REMOTE_ADDR'] ?? ''],
                AuthSession::getUserAccountId()
            );
            return $this->forbidden(self::NO_ACCESS_MESSAGE, $request);
        }

        $this->journalOwnerScopedAccess($file);

        // A kept Desk CSV is the second, and only other, successful access
        // this journals — a deliberate extension of the owner-scoped rule
        // above (SECURITY.md §13). The reason is the file itself: names,
        // dates of birth, addresses, telephone numbers, e-mail addresses,
        // formation level and handicap for the whole unit, in clear, in
        // one document. Nothing else on this disk is that concentrated, so
        // who took a copy, and when, is worth knowing. The entry carries
        // the file id and the import id — never a line of its content.
        if ($file->ownerType === DeskImportFileOwnershipChecker::OWNER_TYPE) {
            $this->journalService?->log(
                'core',
                'desk_import_file_downloaded',
                'security',
                'Fichier CSV d\'un import Desk téléchargé',
                ['file_id' => $id, 'import_journal_id' => $file->ownerId],
                AuthSession::getUserAccountId()
            );
        }

        // **An image is inline for an `<img>`, and never for a navigation.**
        //
        // The bug this answers is only visible in the installed app. The
        // manifest declares `display: standalone` with `scope: /`
        // (Controller\PwaController), so the window has no address bar and
        // no back button, and every URL of this site stays inside it. A
        // link to a file is a NAVIGATION: the window leaves the
        // application and lands on the file, and on iOS there is then
        // nothing left to press. « Aucun moyen de revenir sauf tuer
        // l'application » — reported exactly like that.
        //
        // `Sec-Fetch-Dest` is what tells the two apart, and no caller has
        // to remember anything: `document` is the browser saying « this is
        // a top-level navigation », `image` that an `<img>` is fetching it.
        // A download does not move the window, so answering `attachment`
        // to a navigation is what makes the app impossible to strand —
        // whatever template linked it, today or tomorrow.
        //
        // Safari sends this header from 16.4; older ones are covered by
        // the `download` attribute the shared link partial emits
        // (partials/file_link.html.twig). Two independent guards, because
        // this failure mode ends with the user force-quitting the app.
        $isImage = str_starts_with($file->mimeType, 'image/');
        $isNavigation = $request->getServer('HTTP_SEC_FETCH_DEST') === 'document';
        $disposition = $isImage && !$isNavigation
            ? 'inline'
            : 'attachment; filename="' . addslashes($file->originalName) . '"';

        $cacheControl = $this->isSharedCacheable($file)
            ? 'public, max-age=86400'
            : 'private, no-cache';

        // A file id's content is immutable (a re-upload always mints a new
        // id — see variant() below), so the id and size are a complete
        // validator: a matching If-None-Match saves re-reading, decrypting
        // and re-sending the whole file. Without this, the 'private,
        // no-cache' answer above forced a FULL re-download of every
        // non-public document on every revisit — no-cache means
        // revalidate, and there was nothing to revalidate against.
        // Deliberately AFTER the guard and the access journals: a
        // revalidation confirms the client holds the content, so it is an
        // access like any other.
        $etag = '"f' . $file->id . '-' . $file->sizeBytes . '"';
        $ifNoneMatch = $request->getServer('HTTP_IF_NONE_MATCH');
        // mod_deflate (DeflateAlterETag AddSuffix, the default) rewrites
        // the ETag it compressed to `…-gzip"`, and the browser replays
        // exactly that — a strict comparison would then never match for
        // any content type the .htaccess deflates (SVG among them).
        if (is_string($ifNoneMatch)) {
            $ifNoneMatch = str_replace('-gzip"', '"', $ifNoneMatch);
        }
        if (is_string($ifNoneMatch) && $ifNoneMatch === $etag) {
            return $this->withIndexingRule(
                (new Response('', 304))
                    ->setHeader('ETag', $etag)
                    ->setHeader('Cache-Control', $cacheControl),
                $file
            );
        }

        if ($file->encrypted) {
            // An AES-256-GCM blob authenticates the whole file against a single
            // tag, so it cannot be streamed — the plaintext must exist whole in
            // memory at least once. Cap the ciphertext size up front so one
            // request can't be made to buffer an unbounded amount (audit M10).
            // Upload limits keep real encrypted files well under this.
            $cipherPath = $this->storagePath . '/' . $file->relativePath;
            $cipherSize = @filesize($cipherPath);
            if ($cipherSize !== false && $cipherSize > self::MAX_ENCRYPTED_SERVE_BYTES) {
                return (new Response('Payload Too Large', 413));
            }

            try {
                $content = $this->encryptedFileStorageService->retrieve($file->id);
            } catch (\RuntimeException) {
                return (new Response(self::FILE_GONE, 404))
                    ->setHeader('Content-Type', 'text/plain; charset=UTF-8');
            }

            return $this->withIndexingRule(
                (new Response($content))
                    ->setHeader('Content-Type', $file->mimeType)
                    ->setHeader('Content-Disposition', $disposition)
                    ->setHeader('Cache-Control', $cacheControl)
                    ->setHeader('ETag', $etag)
                    ->setHeader('Content-Length', (string) strlen($content)),
                $file
            );
        }

        // Non-encrypted: stream straight off disk (readfile at send() time)
        // rather than reading the whole file into a PHP string (audit M10).
        $filePath = $this->storagePath . '/' . $file->relativePath;
        if (!file_exists($filePath)) {
            // A row whose file is gone — a backup's archive a restore
            // brought the row of back (#847), a file removed by hand. Said
            // in French, for whoever followed a link without the page's
            // own check.
            return (new Response(self::FILE_GONE, 404))
                ->setHeader('Content-Type', 'text/plain; charset=UTF-8');
        }

        return $this->withIndexingRule(
            (new Response())
                ->setBodyFile($filePath)
                ->setHeader('Content-Type', $file->mimeType)
                ->setHeader('Content-Disposition', $disposition)
                ->setHeader('Cache-Control', $cacheControl)
                ->setHeader('ETag', $etag)
                ->setHeader('Content-Length', (string) filesize($filePath)),
            $file
        );
    }

    /**
     * The file the address segment names, or 0 for none (issue #1109).
     *
     * The segment is the file's opaque public id (Core\File\FilePublicIds):
     * an unknown or malformed one — a sequential id included, which no
     * longer names anything — is 0, answered 404 before the guard, so a
     * malformed value costs no query. Everything after this — the guard,
     * the journal, which keeps logging the numeric id and never the public
     * one — is unchanged.
     */
    private function fileIdFromSegment(string $segment): int
    {
        if (!FilePublicIds::isWellFormed($segment)) {
            return 0;
        }

        return $this->fileAccessGuard->fileIdForPublicId($segment) ?? 0;
    }

    /**
     * Owner-scoped files (member page private documents, §8.3) are the only
     * ones journaled on successful access — every other `/files/{id}` hit
     * (public assets, ordinary role-gated content) would be pure noise here.
     * Identifiers only, never personal data.
     *
     * **Two entries, at two levels, and the distinction is the point.** A
     * family reading its own document is ordinary traffic (`info`). A member
     * of the Staff d'Unité opening a document that belongs to somebody else
     * is the bypass `FileAccessGuard::check()` grants them
     * (`FileAccessGuard::STAFF_BYPASS_ROLE`), and it is the whole
     * compensation for the ownership wall that was withdrawn to allow it:
     * `security` level, so it surfaces in the journal's own filtering rather
     * than sitting among a thousand ordinary reads. A staff opening logged
     * as `info` would be a bypass with no trace anybody looks at.
     */
    private function journalOwnerScopedAccess(\Core\File\FileRecord $file): void
    {
        if ($file->ownerMemberId === null) {
            return;
        }

        $isStaffBypass = $this->fileAccessGuard->isStaffBypass($file);

        $this->journalService?->log(
            'core',
            $isStaffBypass ? 'member_document_opened_by_staff' : 'owner_scoped_file_accessed',
            $isStaffBypass ? 'security' : 'info',
            $isStaffBypass
                ? 'Document privé d\'un membre ouvert par le Staff d\'Unité'
                : 'Document privé d\'un membre consulté',
            ['file_id' => $file->id, 'owner_member_id' => $file->ownerMemberId],
            AuthSession::getUserAccountId()
        );
    }

    /**
     * Ceiling on a single encrypted-file serve (audit M10). Encrypted files
     * are receipts/documents, capped far lower at upload (finance 15 MB,
     * section documents 20 MB); this is a safety bound on the memory one
     * request can force, since a GCM blob cannot be streamed.
     */
    private const MAX_ENCRYPTED_SERVE_BYTES = \Core\File\EncryptedFileStorageService::MAX_SERVABLE_BYTES;

    /**
     * GET /files/{id}/thumbnail — a JPEG rendering of a PDF's first page,
     * so a grid of receipts can show a real preview instead of a generic
     * icon (module spec follow-up). Only PDFs need this: images already
     * work fine as their own thumbnail via serve(). Never cached
     * server-side (Task\ExtractReceiptDataHandler doesn't persist a
     * rasterized copy either) — cheap enough on demand, and the response
     * itself is cacheable long-term since a given file id's content never
     * changes (replace() always creates a new attachment/file id).
     *
     * @param array<string, string> $params
     */
    public function thumbnail(Request $request, array $params): Response
    {
        $id = $this->fileIdFromSegment((string) ($params['file'] ?? ''));

        if ($id <= 0) {
            return (new Response('Not Found', 404));
        }

        $file = $this->fileAccessGuard->check($id);
        if ($file === null) {
            return $this->forbidden(self::NO_ACCESS_MESSAGE, $request);
        }

        if ($file->mimeType !== 'application/pdf') {
            return (new Response('Unsupported Media Type', 415));
        }

        // Rendering a thumbnail runs Imagick/Ghostscript, and this route is
        // role_min public, so an uncached endpoint is a repeatable CPU/RSS
        // sink (audit M8). Cache the JPEG on disk keyed by the (immutable —
        // replace() mints a new id) file id, so repeated hits serve a static
        // file. Only for NON-encrypted files: caching an encrypted file's
        // thumbnail as plaintext would defeat encryption-at-rest, and an
        // encrypted file is never anonymously reachable anyway (FileAccessGuard
        // gates it to intendant+), so its render cost is bounded by authorised
        // users rather than the public.
        $cachePath = \Core\File\PdfThumbnailCache::pathFor($this->storagePath, $file->id);
        if (!$file->encrypted && is_file($cachePath)) {
            $cached = file_get_contents($cachePath);
            if ($cached !== false && $cached !== '') {
                return $this->withIndexingRule(
                    $this->jpegThumbnailResponse($cached, $this->isSharedCacheable($file)),
                    $file
                );
            }
        }

        if ($file->encrypted) {
            try {
                $content = $this->encryptedFileStorageService->retrieve($file->id);
            } catch (\RuntimeException) {
                return (new Response(self::FILE_GONE, 404))
                    ->setHeader('Content-Type', 'text/plain; charset=UTF-8');
            }
        } else {
            $filePath = $this->storagePath . '/' . $file->relativePath;
            $content = file_exists($filePath) ? file_get_contents($filePath) : false;
            if ($content === false) {
                return (new Response('Not Found', 404));
            }
        }

        // Drawn under a time limit (issue #1901): a PDF built to keep Ghostscript
        // busy ends as a 404 within seconds, and does not hold a worker.
        $thumbnail = (new PdfRasterizer($this->journalService))->firstPageToJpeg($content, ['file_id' => $file->id]);
        if ($thumbnail === null) {
            return (new Response('Not Found', 404));
        }

        // Read again, not the record loaded before rendering: the
        // background migration (issue #1733) may have encrypted the file
        // and swept its derivatives meanwhile.
        if (!$file->encrypted && !$this->encryptedFileStorageService->isStoredEncrypted($file->id)) {
            $this->writeThumbnailCache($cachePath, $thumbnail);
        }

        return $this->withIndexingRule(
            $this->jpegThumbnailResponse($thumbnail, $this->isSharedCacheable($file)),
            $file
        );
    }

    /**
     * Whether a shared cache (a proxy, a CDN) may keep this response and
     * hand it to anybody. Only when `role_min` is the WHOLE rule: a file
     * with an owner — `owner_member_id`, or an `owner_type` whose checker
     * answers per request (an unlisted shared document is `public` yet
     * served only to a session that came through its address) — is
     * `public` in role only, and a shared cache that kept it would serve
     * it without ever asking FileAccessGuard again.
     */
    private function isSharedCacheable(FileRecord $file): bool
    {
        return $file->roleMin === 'public'
            && $file->ownerType === null
            && $file->ownerMemberId === null;
    }

    /**
     * `X-Robots-Tag: noindex` when the file's owner type says so (#516).
     *
     * **The response the crawler ends on is the one that has to say it.**
     * A « Lien direct » document is reached through `/documents/{slug}`,
     * which redirects here carrying the header — and a search engine
     * applies the indexing rule to the final response, not to the
     * redirect. Before this, a crawler that knew the address and kept the
     * session cookie across the hop met a file that said nothing.
     *
     * Applied to every response that carries content, the 304 included: a
     * revalidation is what a crawler that already holds the bytes sends,
     * and an answer without the header would let it keep them.
     *
     * The core still reads no module table — {@see FileAccessGuard}'s
     * registry is asked, and only a checker with an opinion answers.
     */
    private function withIndexingRule(Response $response, FileRecord $file): Response
    {
        if (!$this->fileAccessGuard->isIndexable($file)) {
            $response->setHeader('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    private function jpegThumbnailResponse(string $bytes, bool $sharedCacheable): Response
    {
        $cacheControl = $sharedCacheable ? 'public, max-age=604800' : 'private, max-age=604800';

        return (new Response($bytes))
            ->setHeader('Content-Type', 'image/jpeg')
            ->setHeader('Cache-Control', $cacheControl)
            ->setHeader('Content-Length', (string) strlen($bytes));
    }

    /**
     * Best-effort: an unwritable cache directory (a hosting quirk) must never
     * fail the request — the thumbnail was already rendered, so a cache-write
     * failure just means the next hit re-renders. Written via a temp file +
     * rename so a concurrent reader never sees a half-written JPEG.
     */
    private function writeThumbnailCache(string $cachePath, string $bytes): void
    {
        $dir = dirname($cachePath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $cachePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $cachePath)) {
            @unlink($tmp);
        }
    }

    /**
     * GET /files/{id}/{variant} — a pre-generated derivative (Core\Photo\
     * ImageVariantService) of one of the core photo contexts, resolved
     * through the exact same guard/owner-scoping/journal path as serve()
     * — this is a rendition of the same file, not a second access path
     * (SECURITY.md §6). {variant} is validated against the fixed
     * vocabulary before it is ever used to build a filesystem path —
     * anything else is 404, and the filesystem is never touched for it.
     * No on-demand generation and no fallback to the original: a missing
     * derivative is 404, exactly like a missing PDF thumbnail above.
     *
     * @param array<string, string> $params
     */
    public function variant(Request $request, array $params): Response
    {
        $id = $this->fileIdFromSegment((string) ($params['file'] ?? ''));
        $variant = (string) ($params['variant'] ?? '');

        if ($id <= 0 || !ImageVariantService::isValidVariant($variant)) {
            return new Response('Not Found', 404);
        }

        // Named, because a reduced rendition can have a wider audience than
        // the original (issue #1108: a person's photo).
        $file = $this->fileAccessGuard->check($id, $variant);

        if ($file === null) {
            $this->journalService?->log(
                'core',
                'file_access_denied',
                'security',
                'Accès à un fichier refusé',
                ['file_id' => $id, 'ip' => $_SERVER['REMOTE_ADDR'] ?? ''],
                AuthSession::getUserAccountId()
            );
            return $this->forbidden(self::NO_ACCESS_MESSAGE, $request);
        }

        $this->journalOwnerScopedAccess($file);

        // A derivative is plaintext, and an encrypted file never has one:
        // ImageVariantService::generate() refuses it, and one made before
        // the file was encrypted (issue #1733) is removed with the
        // migration — and never served, should one be left.
        if ($file->encrypted) {
            return new Response('Not Found', 404);
        }

        $path = $this->imageVariantService->resolvePath($file->relativePath, $variant);
        if ($path === null) {
            return new Response('Not Found', 404);
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return new Response('Not Found', 404);
        }

        // Immutable: a given file id's derivative never changes in place —
        // a re-upload always creates a new file id (see the module's own
        // "no on-demand regeneration" rule), so the URL itself only ever
        // serves one set of bytes.
        $cacheControl = $this->isSharedCacheable($file)
            ? 'public, max-age=31536000, immutable'
            : 'private, max-age=31536000, immutable';

        return $this->withIndexingRule(
            (new Response($content))
                ->setHeader('Content-Type', 'image/webp')
                ->setHeader('Cache-Control', $cacheControl)
                ->setHeader('Content-Length', (string) strlen($content)),
            $file
        );
    }
}
