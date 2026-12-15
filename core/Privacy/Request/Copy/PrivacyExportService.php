<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

use Core\Database\AdvisoryLock;
use Core\Journal\JournalService;
use Core\Maintenance\BackupPasswords;
use Core\Privacy\PersonalDataReport;
use Core\Privacy\PrivacyOrchestrator;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler;
use Core\Privacy\Request\Copy\Task\PurgePrivacyExportsHandler;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Request\PrivacyRequestSubjects;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;

/**
 * The copy of a person's data that answers an access or portability request
 * (chantier RGPD, IT-11), from the review to the download:
 *
 * 1. {@see report()} — what the site holds on the person, through the RGPD
 *    contract's capability 2 ({@see PrivacyOrchestrator::export()}), for
 *    the review screen, with its {@see PersonalDataFingerprint};
 * 2. {@see prepare()} — the data read again, refused unless its fingerprint
 *    is the one the page showed; the superadmin's decisions (blocks, lines
 *    and files discarded, passages masked) applied to it at once, and the
 *    resulting {@see ReviewedCopy} kept encrypted in `privacy_exports` with
 *    a generated password until the build; the build queued as a core
 *    task. The password is answered to be shown once, and never again;
 * 3. {@see build()} — the task: the encrypted ZIP written from the
 *    reviewed copy ({@see PrivacyExportArchive}) — never from a fresh
 *    reading, which would hold whatever arrived since unreviewed — and the
 *    password and the copy erased from the row;
 * 4. {@see download()} — once, by the account that asked for it, while the
 *    request is open and before {@see PrivacyExport::LIFETIME_HOURS}; the
 *    file is moved aside, streamed and deleted;
 * 5. {@see discard()}, the request's closing and {@see purge()} — the row
 *    and its archive go; nothing outlives the request.
 *
 * Journal: `privacy_export_prepared` and `privacy_export_downloaded`
 * (security), `privacy_export_failed`, `privacy_export_discarded` and
 * `privacy_exports_purged` — the request's id, the copy's id, counts and a
 * failure code. Never a name, an address, a passage or a password.
 */
class PrivacyExportService
{
    /** The reference of the purge's one chain. */
    public const PURGE_REFERENCE = 'expiry';

    /** The build runs at the scheduler's next pass. */
    private const BUILD_DELAY_SECONDS = 0;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly PrivacyOrchestrator $privacy,
        private readonly PrivacyRequestRepository $requests,
        private readonly PrivacyExportRepository $exports,
        private readonly PrivacyExportArchive $archive,
        private readonly PrivacyRequestSubjects $subjects,
        private readonly JournalService $journal,
        private readonly SchedulerService $scheduler,
        private readonly string $unitName
    ) {
    }

    /**
     * Everything from the one context both the page and the task are given
     * — the orchestrator is never built anywhere else (PrivacyContractIsKeptTest).
     */
    public static function fromContext(TaskContext $context): self
    {
        $pdo = $context->connection->getPdo();
        $siteName = $context->settings->get('site_name');

        return new self(
            $pdo,
            $context->privacy(),
            new PrivacyRequestRepository($pdo, $context->encryption),
            new PrivacyExportRepository($pdo, $context->encryption),
            new PrivacyExportArchive($context->storagePath, $context->encryption),
            new PrivacyRequestSubjects(
                new PrivacySubjectResolver(new PrivacySubjectRepository($pdo, $context->encryption))
            ),
            $context->journal,
            SchedulerService::forPdo($pdo),
            is_string($siteName) && trim($siteName) !== '' ? trim($siteName) : 'Unité scoute'
        );
    }

    /** Whether this host can encrypt an archive at all: the page says so before anything is reviewed. */
    public function encryptionSupported(): bool
    {
        return $this->archive->encryptionSupported();
    }

    /**
     * What the site holds on the person the request names, as the review
     * screen shows it; null when the record the request names is gone.
     */
    public function report(PrivacyRequest $request): ?PersonalDataReport
    {
        $subject = $this->subjects->subjectOf($request);

        return $subject === null ? null : $this->privacy->export($subject);
    }

    public function current(int $requestId): ?PrivacyExport
    {
        return $this->exports->findByRequest($requestId);
    }

    /**
     * Queues the copy of request $requestId as the review decided, and
     * answers its password — the only time it is ever given.
     *
     * Refused, nothing kept, when the host cannot encrypt, another
     * preparation of this request holds the lock, the request is closed or
     * of another type, the person is gone, a copy is already under way,
     * the data no longer match $fingerprint — the review the page showed —,
     * or the form arrived cut short ({@see PrivacyExportReview::COMPLETE_FIELD}).
     * A previous copy, ready or not, is replaced: its archive is deleted.
     *
     * @param array<string, mixed> $form the review form
     * @throws PrivacyExportException
     */
    public function prepare(
        int $requestId,
        string $fingerprint,
        array $form,
        ?int $actorUserId,
        \DateTimeImmutable $now
    ): string
    {
        if (!$this->archive->encryptionSupported()) {
            throw PrivacyExportException::encryptionUnavailable();
        }
        $lock = 'privacy_export:' . $requestId;
        if (!AdvisoryLock::acquire($this->pdo, $lock)) {
            throw new PrivacyExportException(
                'Une autre préparation de la copie de cette demande est en cours : rien n\'a été fait. '
                    . 'Rechargez la page dans un instant.'
            );
        }
        try {
            $request = $this->openCopyRequest($requestId);
            $subject = $this->subjects->subjectOf($request)
                ?? throw new PrivacyExportException(
                    'La fiche ou le compte que cette demande désigne n\'existe plus : '
                        . 'aucune copie ne peut être préparée.'
                );
            $report = $this->privacy->export($subject);
            if (!hash_equals(PersonalDataFingerprint::of($requestId, $report), $fingerprint)) {
                throw PrivacyExportException::stale();
            }
            if (($form[PrivacyExportReview::COMPLETE_FIELD] ?? null) !== '1') {
                // Cut short by max_input_vars: the choices past the cut are lost.
                throw PrivacyExportException::incompleteReview();
            }
            // Applied now, to the very data the page showed: the archive is
            // written from this, so whatever reaches the person's record
            // before the task runs — a notification, a login — neither
            // slips in unreviewed nor undoes the review.
            $copy = PrivacyExportReview::fromForm($form, $report)->apply($report);
            $password = BackupPasswords::generate();

            $replaced = $this->exports->atomically(function () use (
                $requestId,
                $fingerprint,
                $copy,
                $password,
                $actorUserId,
                $now
            ): ?string {
                $locked = $this->requests->findForUpdate($requestId);
                if ($locked === null || !$locked->isOpen() || !PrivacyRequestSubjects::allowsCopy($locked)) {
                    throw new PrivacyExportException(
                        'Cette demande a été clôturée ou modifiée entre-temps : aucune copie n\'a été préparée.'
                    );
                }
                $previous = $this->exports->findByRequest($requestId, true);
                // An abandoned one is replaced like any other: nobody is
                // writing it (PrivacyExport::isAbandoned()).
                if ($previous !== null && $previous->isUnderWay() && !$previous->isAbandoned($now)) {
                    throw new PrivacyExportException(
                        'Une copie de cette demande est déjà en préparation : attendez qu\'elle soit prête, ou '
                            . 'supprimez-la, avant d\'en préparer une autre.'
                    );
                }
                $replaced = $previous !== null ? $this->exports->deleteForRequest($requestId) : null;
                $exportId = $this->exports->create(
                    $requestId,
                    $actorUserId,
                    $fingerprint,
                    $copy->toJson(),
                    $password,
                    $now
                );
                $this->scheduler->schedule(
                    'core',
                    BuildPrivacyExportHandler::TASK_KEY,
                    SchedulerService::secondsFromNow(self::BUILD_DELAY_SECONDS, $now),
                    ['export_id' => $exportId],
                    'privacy_export:' . $exportId,
                    $actorUserId
                );

                return $replaced;
            });
        } finally {
            AdvisoryLock::release($this->pdo, $lock);
        }

        $this->archive->delete($replaced);
        $this->armPurge($now);

        return $password;
    }

    /**
     * Writes the archive of copy $exportId — the build task. A copy that
     * cannot be written is recorded as failed, with a code its page
     * explains, and nothing of it is kept on the disk. Never throws.
     */
    public function build(int $exportId, \DateTimeImmutable $now): void
    {
        $export = $this->exports->find($exportId);
        if ($export === null) {
            // Discarded or replaced.
            return;
        }
        if (!$this->exports->claimForBuild($exportId)) {
            // Claimed by another run — or by one that died writing it, whose
            // task the scheduler hands back after
            // SchedulerRepository::RECLAIM_AFTER_HOURS: that copy is
            // recorded as failed here, at best. Nothing depends on it: an
            // abandoned copy already reads as failed and is replaced by the
            // next preparation (PrivacyExport::isAbandoned()), and the purge
            // deletes it at its expiry.
            if ($export->status === PrivacyExportStatus::Building && $export->isAbandoned($now)) {
                $this->fail($export, null, 'error', null, $now);
            }

            return;
        }
        $name = null;
        try {
            $secrets = $this->exports->secretsOf($exportId) ?? throw new PrivacyExportBuildException('error');
            $request = $this->requests->find($export->requestId);
            if ($request === null || !$request->isOpen() || !PrivacyRequestSubjects::allowsCopy($request)) {
                throw new PrivacyExportBuildException('request_closed');
            }
            if ($this->subjects->subjectOf($request) === null) {
                throw new PrivacyExportBuildException('subject_gone');
            }
            // The copy as it was reviewed, never a fresh reading: see
            // prepare().
            $copy = ReviewedCopy::fromJson($secrets['copy']);
            $name = $this->archive->write($copy, [
                'unit' => $this->unitName,
                'subject' => $request->subjectLabel,
                'received_on' => $request->receivedOn,
                'prepared_at' => $now,
            ], $secrets['password']);
            unset($secrets);

            $ready = $this->requests->atomically(function () use (
                $exportId,
                $export,
                $request,
                $name,
                $copy,
                $now
            ): bool {
                if (!$this->exports->markReady($exportId, $name, $now)) {
                    return false;
                }
                $this->requests->addNote($request->id, sprintf(
                    'Copie des données préparée : %d partie(s) du site, %d fichier(s)%s. Elle peut être téléchargée '
                        . 'une seule fois, jusqu\'au %s.',
                    count($copy->modules),
                    $copy->fileCount(),
                    $copy->altered ? ', des informations sur d\'autres personnes retirées ou masquées' : '',
                    // The deadline the copy has had since it was asked for.
                    $export->expiresAt->format('d/m/Y à H:i')
                ), $now);

                return true;
            });
            if (!$ready) {
                // Discarded or replaced while it was written.
                $this->archive->delete($name);

                return;
            }
        } catch (PrivacyExportBuildException $e) {
            $this->fail($export, $name, $e->failure, null, $now);

            return;
        } catch (\Throwable $e) {
            $this->fail($export, $name, 'error', $e::class, $now);

            return;
        }

        // The copy is ready and its file written, together: what follows
        // can no longer fail the build — the row and the file stay as they
        // agree, whatever the journal does.
        try {
            $this->journal->log(
                'core',
                'privacy_export_prepared',
                'security',
                'Copie des données d\'une demande RGPD préparée',
                [
                    'request_id' => $request->id,
                    'export_id' => $exportId,
                    'modules' => count($copy->modules),
                    'files' => $copy->fileCount(),
                    'altered' => $copy->altered,
                    'unanswered' => count($copy->unanswered),
                ],
                $export->requestedByUserAccountId
            );
        } catch (\Throwable) {
            // The database refused the line: it says so in its own logs.
        }
        $this->armPurge($now);
    }

    /**
     * The path of the archive to stream — moved aside under a name nobody
     * knows, for the caller to send and delete. Once: the copy is then
     * marked downloaded, and its archive name forgotten.
     *
     * @throws PrivacyExportException
     */
    public function download(int $requestId, int $actorUserId, \DateTimeImmutable $now): string
    {
        return $this->beginDownload($requestId, $actorUserId, $now)->claim();
    }

    /**
     * The copy cleared for download, and nothing spent (issue #1748): its
     * archive stays where it is, named by the copy, until
     * {@see PrivacyExportDownload::claim()} — which the caller makes only
     * once the transfer is certain to leave. In the installed application
     * the answer passes a decision made AFTER the controller returns
     * (Core\File\Held\InstalledAppFileInterceptor refuses a file over 64 Mio
     * or a session already holding 20); a copy claimed before it was a copy
     * lost to a refusal, and the only recourse was to prepare another.
     *
     * @throws PrivacyExportException
     */
    public function beginDownload(int $requestId, int $actorUserId, \DateTimeImmutable $now): PrivacyExportDownload
    {
        $request = $this->openCopyRequest($requestId);
        $export = $this->exports->findByRequest($requestId);
        if ($export === null || !$export->isDownloadableBy($actorUserId, $now) || $export->archiveName === null) {
            throw new PrivacyExportException(
                'Cette copie ne peut pas être téléchargée : elle n\'est pas prête, elle a déjà été téléchargée, elle a '
                    . 'expiré, ou elle a été préparée par un autre compte. Préparez-en une nouvelle si nécessaire.'
            );
        }
        $name = $export->archiveName;
        // Dated now, while the copy still names it: from the claim on, no
        // copy names the file, and the purge spares only the files younger
        // than an hour (PrivacyExportArchive::sweep()) — the archive is one
        // until it has been sent.
        if (!$this->archive->refresh($name)) {
            // Not claimed: the copy stays to download once the file can be
            // reached, or to prepare again.
            throw new PrivacyExportException(
                'Le fichier de cette copie n\'a pas pu être préparé pour l\'envoi : rien n\'a été téléchargé. '
                    . 'Réessayez dans un instant ; si cela se répète, préparez une nouvelle copie.'
            );
        }
        $path = $this->archive->pathOf($name);
        if ($path === null) {
            throw new PrivacyExportException(
                'Le fichier de cette copie n\'est plus sur le serveur : préparez-en une nouvelle.'
            );
        }

        return new PrivacyExportDownload(
            $path,
            fn(): string => $this->claimDownload($request, $export, $name, $actorUserId, $now)
        );
    }

    /**
     * The single-use step of a download: the copy marked downloaded and its
     * archive name forgotten, in one transaction, then the archive moved
     * aside for sending.
     *
     * @throws PrivacyExportException
     */
    private function claimDownload(
        PrivacyRequest $request,
        PrivacyExport $export,
        string $name,
        int $actorUserId,
        \DateTimeImmutable $now
    ): string {
        $claimed = $this->requests->atomically(function () use ($export, $name, $actorUserId, $request, $now): bool {
            if (!$this->exports->claimDownload($export->id, $name, $actorUserId, $now)) {
                return false;
            }
            $this->requests->addNote(
                $request->id,
                'Copie des données téléchargée. Le fichier a été supprimé du serveur.',
                $now
            );
            // In the claim's transaction: a line that cannot be written
            // leaves the copy to download, rather than spent and unsent.
            $this->journal->log(
                'core',
                'privacy_export_downloaded',
                'security',
                'Copie des données d\'une demande RGPD téléchargée',
                ['request_id' => $request->id, 'export_id' => $export->id],
                $actorUserId
            );

            return true;
        });
        if (!$claimed) {
            throw new PrivacyExportException(
                'Cette copie vient d\'être téléchargée ou supprimée : elle ne peut l\'être qu\'une fois. '
                    . 'Préparez-en une nouvelle si nécessaire.'
            );
        }
        $path = $this->archive->takeForSending($name)
            ?? throw new PrivacyExportException(
                'Le fichier de cette copie n\'est plus sur le serveur : préparez-en une nouvelle.'
            );

        return $path;
    }

    /** Deletes the copy of a request, whatever its state, and its archive. True when there was one. */
    public function discard(int $requestId, ?int $actorUserId): bool
    {
        $existed = false;
        $name = $this->exports->atomically(function () use ($requestId, &$existed): ?string {
            $existed = $this->exports->findByRequest($requestId, true) !== null;

            return $existed ? $this->exports->deleteForRequest($requestId) : null;
        });
        $this->archive->delete($name);
        if ($existed) {
            $this->journal->log(
                'core',
                'privacy_export_discarded',
                'info',
                'Copie des données d\'une demande RGPD supprimée',
                ['request_id' => $requestId],
                $actorUserId
            );
        }

        return $existed;
    }

    /**
     * The state of the copy of a request, for the page that waits for it:
     * no name, no path, no fingerprint.
     *
     * @return array{status: string, label: string, ready: bool, under_way: bool, failure: string|null}
     */
    public function status(int $requestId, ?int $actorUserId, \DateTimeImmutable $now): array
    {
        return self::statusOf($this->exports->findByRequest($requestId), $actorUserId, $now);
    }

    /**
     * {@see status()} of a copy already read: a page that shows the copy
     * and its state reads it once, so the two never disagree.
     *
     * @return array{status: string, label: string, ready: bool, under_way: bool, failure: string|null}
     */
    public static function statusOf(?PrivacyExport $export, ?int $actorUserId, \DateTimeImmutable $now): array
    {
        if ($export === null || $export->isExpired($now)) {
            return [
                'status' => 'none',
                'label' => 'Aucune copie',
                'ready' => false,
                'under_way' => false,
                'failure' => null,
            ];
        }
        // An abandoned copy reads as failed: the page stops waiting for it
        // and offers a new preparation, which replaces it.
        $abandoned = $export->isAbandoned($now);
        $status = $abandoned ? PrivacyExportStatus::Failed : ($export->status ?? PrivacyExportStatus::Failed);

        return [
            'status' => $status->value,
            'label' => $status->label(),
            'ready' => $export->isDownloadableBy($actorUserId, $now),
            'under_way' => $export->isUnderWay() && !$abandoned,
            'failure' => $export->failureMessage($now),
        ];
    }

    /**
     * Deletes the copies past their lifetime and their archives, then every
     * file of the directory no copy names — the purge task, and the daily
     * retention pass.
     *
     * @return array{deleted: int, swept: int}
     */
    public function purge(\DateTimeImmutable $now): array
    {
        $expired = $this->exports->atomically(fn (): array => $this->exports->deleteExpired($now));
        foreach ($expired['archives'] as $name) {
            $this->archive->delete($name);
        }
        $swept = $this->archive->sweep($this->exports->liveArchiveNames(), $now);
        if ($expired['deleted'] > 0 || $swept > 0) {
            $this->journal->log(
                'core',
                'privacy_exports_purged',
                'info',
                'Copies des données expirées supprimées',
                ['deleted' => $expired['deleted'], 'files' => $swept]
            );
        }

        return ['deleted' => $expired['deleted'], 'swept' => $swept];
    }

    /** When the purge should next run: at the earliest expiry, else in a day. */
    public function nextPurgeDelay(\DateTimeImmutable $now): int
    {
        $next = $this->exports->nextExpiry();
        if ($next === null) {
            return PurgePrivacyExportsHandler::INTERVAL_SECONDS;
        }

        return max(
            60,
            min(PurgePrivacyExportsHandler::INTERVAL_SECONDS, $next->getTimestamp() - $now->getTimestamp() + 60)
        );
    }

    /** @throws PrivacyExportException */
    private function openCopyRequest(int $requestId): PrivacyRequest
    {
        $request = $this->requests->find($requestId)
            ?? throw new PrivacyExportException('Cette demande n\'existe plus.');
        if (!$request->isOpen()) {
            throw new PrivacyExportException(
                'Cette demande est clôturée : sa copie des données n\'est plus disponible.'
            );
        }
        if (!PrivacyRequestSubjects::allowsCopy($request)) {
            throw new PrivacyExportException(
                'Une copie des données ne se prépare que pour une demande d\'accès ou de portabilité.'
            );
        }

        return $request;
    }

    private function fail(
        PrivacyExport $export,
        ?string $name,
        string $failure,
        ?string $errorClass,
        \DateTimeImmutable $now
    ): void
    {
        $this->archive->delete($name);
        try {
            $this->exports->markFailed($export->id, $failure, $now);
        } catch (\Throwable) {
            // The row keeps its secrets until the purge deletes it at its expiry.
        }
        $context = ['request_id' => $export->requestId, 'export_id' => $export->id, 'failure' => $failure];
        if ($errorClass !== null) {
            $context['error_class'] = $errorClass;
        }
        $this->journal->log(
            'core',
            'privacy_export_failed',
            $failure === 'request_closed' ? 'warning' : 'error',
            'La copie des données d\'une demande RGPD n\'a pas pu être préparée',
            $context,
            $export->requestedByUserAccountId
        );
    }

    private function armPurge(\DateTimeImmutable $now): void
    {
        try {
            $this->scheduler->expedite(
                'core',
                PurgePrivacyExportsHandler::TASK_KEY,
                self::PURGE_REFERENCE,
                $this->nextPurgeDelay($now)
            );
        } catch (\Throwable) {
            // The daily chain seeded at bootstrap runs it anyway.
        }
    }
}
