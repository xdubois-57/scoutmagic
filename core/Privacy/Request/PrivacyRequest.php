<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * A data-subject request received by another channel — a letter, an
 * e-mail, a word at the local — and filed by a superadmin (chantier RGPD,
 * IT-10). Decrypted: only {@see PrivacyRequestRepository} builds one, and
 * only Configuration › RGPD › Demandes shows it.
 *
 * The person is named twice, on purpose: by the record it points at (a
 * member, an account — gone once they are erased) and by the words noted
 * at its reception ({@see $subjectLabel}), which stay, encrypted, for the
 * three years the request proves the unit answered (decision D5).
 */
final class PrivacyRequest
{
    /**
     * Years a closed request is kept after its closing, then erased with
     * its notes by the retention purge (Core\Privacy\Retention\RetentionPurge).
     * Fixed, with no setting: the proof the unit answered, for as long as a
     * complaint about the answer can reasonably come.
     */
    public const RETENTION_YEARS = 3;

    /** The free-text fields: key => French label. Their keys are what the journal may name. */
    public const TEXT_FIELDS = [
        'requester' => 'Demandeur, s\'il n\'est pas la personne concernée',
        'details' => 'Contenu de la demande',
    ];

    public function __construct(
        public readonly int $id,
        /** Null for a stored value the list no longer knows, shown as unknown. */
        public readonly ?PrivacyRequestType $type,
        /** Null for a stored value the list no longer knows, read as open. */
        public readonly ?PrivacyRequestStatus $status,
        public readonly ?PrivacyRequestSubjectKind $subjectKind,
        public readonly ?int $subjectMemberId,
        public readonly ?int $subjectUserAccountId,
        /** The person as noted at reception: a name, an address. */
        public readonly string $subjectLabel,
        public readonly string $requester,
        public readonly string $details,
        public readonly \DateTimeImmutable $receivedOn,
        public readonly ?\DateTimeImmutable $extensionNotifiedOn,
        public readonly ?\DateTimeImmutable $closedAt,
        /** Grows by one at every change of the request: what a form posts back to prove it is not stale. */
        public readonly int $revision,
        public readonly \DateTimeImmutable $createdAt
    ) {
    }

    /**
     * Whether the deadline still runs. A status nobody knows any more is
     * read as open: it is watched, never forgotten.
     */
    public function isOpen(): bool
    {
        return $this->status === null || !$this->status->isClosed();
    }

    public function initialDeadline(): \DateTimeImmutable
    {
        return PrivacyRequestDeadline::initial($this->receivedOn);
    }

    public function dueOn(): \DateTimeImmutable
    {
        return PrivacyRequestDeadline::due($this->receivedOn, $this->extensionNotifiedOn);
    }

    public function isOverdue(\DateTimeImmutable $today): bool
    {
        return $this->isOpen() && PrivacyRequestDeadline::isOverdue($this->dueOn(), $today);
    }

    public function isApproaching(\DateTimeImmutable $today): bool
    {
        return $this->isOpen() && PrivacyRequestDeadline::isApproaching($this->dueOn(), $today);
    }

    /** A rectification is done in the existing screens and in Desk: the site offers no tool of its own. */
    public function isRectification(): bool
    {
        return $this->type === PrivacyRequestType::Rectification;
    }
}
