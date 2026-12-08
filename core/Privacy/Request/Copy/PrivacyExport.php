<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * The archive of one copy of somebody's data, as `privacy_exports` keeps it
 * (chantier RGPD, IT-11) — its state, never its content: the password and
 * the review stay encrypted in the table, and only the build task reads
 * them ({@see PrivacyExportRepository::secretsOf()}).
 */
final class PrivacyExport
{
    /**
     * Hours a copy lives after it was asked for, whatever became of it:
     * long enough to prepare it, download it and pass the password on the
     * same day or the next morning; short enough that an archive nobody
     * fetched does not linger (roadmap IT-11 : « supprimée après
     * téléchargement ou après un délai court »).
     */
    public const LIFETIME_HOURS = 24;

    /**
     * A copy still under way this long after it was asked for was
     * abandoned ({@see isAbandoned()}) — the delay after which the
     * scheduler gives up on a task stuck in processing, too
     * (SchedulerRepository::RECLAIM_AFTER_HOURS).
     */
    public const ABANDONED_AFTER_HOURS = 6;

    /** The failures the build records, by code: a fixed French sentence each, never an exception's message. */
    public const FAILURES = [
        'subject_gone' => 'La fiche ou le compte de cette personne n\'existe plus : '
            . 'la copie n\'a pas pu être préparée.',
        'request_closed' => 'La demande a été clôturée ou modifiée entre-temps : la copie n\'a pas été préparée.',
        'encryption_unavailable' => 'Ce serveur ne sait pas chiffrer une archive ZIP : la copie n\'a pas été préparée, '
            . 'et elle n\'est jamais produite sans chiffrement.',
        'write_failed' => 'L\'archive n\'a pas pu être écrite sur le serveur (espace disque, droits) : '
            . 'rien n\'a été gardé. Réessayez plus tard.',
        'error' => 'Une erreur est survenue pendant la préparation : rien n\'a été gardé. Le journal en dit la cause.',
    ];

    public function __construct(
        public readonly int $id,
        public readonly int $requestId,
        /** Null for a stored value nobody knows any more: read as failed. */
        public readonly ?PrivacyExportStatus $status,
        public readonly ?int $requestedByUserAccountId,
        public readonly string $contentFingerprint,
        public readonly ?string $archiveName,
        public readonly ?string $failure,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $finishedAt,
        public readonly ?\DateTimeImmutable $downloadedAt,
        public readonly \DateTimeImmutable $expiresAt
    ) {
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function isUnderWay(): bool
    {
        return $this->status !== null && $this->status->isUnderWay();
    }

    /**
     * Still waiting or being written {@see ABANDONED_AFTER_HOURS} after it
     * was asked for: a build takes seconds, so nobody is writing it any
     * more — its run died, or its task failed before it claimed the copy.
     * Read as failed, and replaced by the next preparation.
     */
    public function isAbandoned(\DateTimeImmutable $now): bool
    {
        return $this->isUnderWay()
            && $this->createdAt <= $now->sub(new \DateInterval('PT' . self::ABANDONED_AFTER_HOURS . 'H'));
    }

    /** Ready, not expired, and asked for by $userAccountId — the only one who may download it. */
    public function isDownloadableBy(?int $userAccountId, \DateTimeImmutable $now): bool
    {
        return $this->status === PrivacyExportStatus::Ready
            && $this->archiveName !== null
            && $userAccountId !== null
            && $this->requestedByUserAccountId === $userAccountId
            && !$this->isExpired($now);
    }

    public function failureMessage(?\DateTimeImmutable $now = null): ?string
    {
        if ($now !== null && $this->isAbandoned($now)) {
            return self::FAILURES['error'];
        }
        if ($this->status !== PrivacyExportStatus::Failed && $this->status !== null) {
            return null;
        }

        return self::FAILURES[$this->failure ?? 'error'] ?? self::FAILURES['error'];
    }
}
