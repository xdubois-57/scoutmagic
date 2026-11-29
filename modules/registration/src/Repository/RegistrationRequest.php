<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

/**
 * A decrypted registration request — assembled only inside
 * RegistrationRequestRepository (SECURITY.md §5: encryption confined to
 * the Repository layer), never touched again by a Service/Controller for
 * its own decryption.
 */
final class RegistrationRequest
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_WITHDRAWN = 'withdrawn';
    public const STATUS_ENCODED = 'encoded';

    /**
     * @var array<int, string>
     */
    public const FINAL_STATUSES = [self::STATUS_ENCODED, self::STATUS_REFUSED, self::STATUS_WITHDRAWN];

    /**
     * The two answers to « déjà membre d'une autre unité Les Scouts ? ».
     * `null` is a third state and never one of these: the question was
     * not asked at all (schema.sql).
     */
    public const PREVIOUS_UNIT_NO = 'no';
    public const PREVIOUS_UNIT_YES = 'yes';

    /**
     * Why a refused request was refused (issue #843, D6) — « Pas de
     * place » or « Autre ». `null` is a refusal without a known reason,
     * and any request that is not refused.
     */
    public const REFUSAL_NO_ROOM = 'no_room';
    public const REFUSAL_OTHER = 'other';

    /**
     * @var array<string, string>
     */
    public const REFUSAL_REASON_LABELS = [
        self::REFUSAL_NO_ROOM => 'Pas de place',
        self::REFUSAL_OTHER => 'Autre',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'En attente',
        self::STATUS_ACCEPTED => 'Acceptée',
        self::STATUS_REFUSED => 'Refusée',
        self::STATUS_WITHDRAWN => 'Retirée',
        self::STATUS_ENCODED => 'Encodée dans Desk',
    ];

    public function __construct(
        public readonly int $id,
        public readonly int $scoutYearId,
        public readonly string $parentName,
        public readonly string $childLastName,
        public readonly string $childFirstName,
        public readonly string $gender,
        public readonly string $birthDate,
        public readonly string $street,
        public readonly string $number,
        public readonly string $postalCode,
        public readonly string $city,
        public readonly string $email,
        public readonly string $phone1,
        public readonly ?string $phone2,
        public readonly ?string $remarks,
        public readonly ?int $desiredSectionId,
        public readonly string $status,
        public readonly \DateTimeImmutable $receivedAt,
        public readonly ?int $intendedSectionId = null,
        public readonly ?int $feeCategoryId = null,
        public readonly ?string $internalNotes = null,
        public readonly ?int $linkedMemberId = null,
        // When the e-mail of the decision this request holds NOW first went
        // out — the acceptance for an accepted or encoded request, the
        // refusal for a refused one — or null (issue #843, IT-05, R3). An
        // earlier decision's e-mail never counts, and a resend never moves
        // the date. Filled by RegistrationRequestRepository from
        // registration_decision_emails, never stored on the request.
        public readonly ?\DateTimeImmutable $decisionEmailSentAt = null,
        public readonly ?\DateTimeImmutable $finalAt = null,
        // Issue #331. `null` means the question was never put — not that
        // the family answered « non » — and `previousUnitName` is only
        // ever set alongside PREVIOUS_UNIT_YES.
        public readonly ?string $previousUnitAnswer = null,
        public readonly ?string $previousUnitName = null,
        // Issue #843, D6: one of the REFUSAL_* constants while the request
        // is refused with a known reason, null otherwise.
        public readonly ?string $refusalReason = null,
        // Chantier #1142, D2: the decision this request holds NOW was told
        // to the family by the old site it was imported from — a current
        // `communicated_elsewhere` row of registration_decision_emails. No
        // e-mail of this site went out, and none is owed: the family sees
        // the decision as if one had.
        public readonly bool $decisionCommunicatedElsewhere = false,
        // Issue #1456: when the last decision on this request was taken,
        // and by which account — null with a date for a decision the site
        // took itself (the automatic acceptance). Both null when no
        // decision was recorded (see schema.sql).
        public readonly ?\DateTimeImmutable $decidedAt = null,
        public readonly ?int $decidedByUserAccountId = null
    ) {
    }

    /**
     * Whether the last recorded decision was taken by the site itself
     * rather than by a member of the staff — a date with no account
     * (issue #1456). False when no decision is recorded at all.
     */
    public function lastDecisionIsAutomatic(): bool
    {
        return $this->decidedAt !== null && $this->decidedByUserAccountId === null;
    }

    /**
     * Whether the family may see the decision this request holds now: an
     * e-mail of it went out (R3), or the old site the request was imported
     * from told them (D2). Meaningless for a request holding no decision.
     */
    public function decisionIsCommunicated(): bool
    {
        return $this->decisionEmailSentAt !== null || $this->decisionCommunicatedElsewhere;
    }

    /**
     * Whether this family declared a past or present membership in
     * another unit of the federation — the case whose Desk encoding
     * procedure differs (issue #331).
     */
    public function hasPreviousUnit(): bool
    {
        return $this->previousUnitAnswer === self::PREVIOUS_UNIT_YES;
    }

    public function birthYear(): ?int
    {
        if (preg_match('/(\d{4})-\d{2}-\d{2}/', $this->birthDate, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * The first send of this request's acceptance e-mail, when acceptance
     * is its current decision — what the fiche and the request list show
     * under « Acceptation ». Null for a request that is not accepted.
     */
    public function acceptedEmailSentAt(): ?\DateTimeImmutable
    {
        return DecisionEmail::decisionForStatus($this->status) === DecisionEmail::DECISION_ACCEPTED
            ? $this->decisionEmailSentAt
            : null;
    }

    /**
     * The same for a refusal.
     */
    public function refusedEmailSentAt(): ?\DateTimeImmutable
    {
        return DecisionEmail::decisionForStatus($this->status) === DecisionEmail::DECISION_REFUSED
            ? $this->decisionEmailSentAt
            : null;
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }

    /**
     * How a status reads to a chef d'unité. Here rather than in each
     * consumer because there were already two copies of this table — the
     * spreadsheet export's and the status badge's — and a third would
     * have been the one that drifts.
     *
     * Falls back to the raw value rather than to an empty string: a
     * status nobody has worded yet should be visible, not invisible.
     */
    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /**
     * « Pas de place » / « Autre » for a refused request whose reason is
     * known, null otherwise — what the fiche shows beside « Refusée », and
     * only there: a family never sees why (issue #843 D6).
     */
    public function refusalReasonLabel(): ?string
    {
        if ($this->status !== self::STATUS_REFUSED || $this->refusalReason === null) {
            return null;
        }

        return self::REFUSAL_REASON_LABELS[$this->refusalReason] ?? null;
    }
}
