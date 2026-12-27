<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Journal\JournalService;

/**
 * Gives a member a secondary e-mail address that came from another site —
 * the addresses of the old site's members, brought over by the data
 * migration module (issue #1766) — already confirmed, and sends nothing.
 *
 * Secondary addresses are a core capability, so this is the core's own
 * small door for it rather than an `Api\` contract of some module, next to
 * {@see MemberEmailService}, whose rules it keeps and whose side effects it
 * leaves out:
 *
 * - **kept**: the address is normalised (trimmed, lower-cased) and must be
 *   a valid address; a member holds one row per address, whatever its
 *   status; the member's current Desk address is never added as a
 *   secondary one; at most {@see MemberEmailService::MAX_MANUAL_EMAILS}
 *   self-added addresses per member;
 * - **left out**: the confirmation link and its token, the e-mail that
 *   goes with it, the security alert #1531 sends to the member's other
 *   addresses when one is added by hand, and the DNS check of the domain —
 *   an import makes no network request.
 *
 * The address is `valid` from the start, with `confirmed_at` set to the
 * moment of the import: it receives the member's messages and signs in as
 * them at once. That is a decision of the maintainer, who vouches for the
 * old site; this class has nothing to say about whether an address is
 * worth trusting, and {@see rejectionReason()} is not a security check. The
 * journal line is at level `security` for the same reason an address
 * added by hand is (it is a way in), and never carries the address.
 */
class ImportedMemberEmailWriter
{
    /** A mailbox is at most 254 characters (RFC 5321). */
    public const MAX_ADDRESS_LENGTH = 254;

    public const REASON_INVALID = 'Adresse e-mail invalide';
    public const REASON_PRIMARY = 'Déjà l\'adresse principale du membre (Desk)';
    public const REASON_TOO_MANY = 'Plus de 5 adresses secondaires pour ce membre';

    /**
     * The labels above are short report lines; {@see MemberEmailException}
     * is user-facing, so what it carries is a full French sentence.
     */
    private const SENTENCES = [
        self::REASON_INVALID => 'Cette adresse e-mail est invalide.',
        self::REASON_PRIMARY => "Cette adresse est déjà l'adresse principale du membre.",
        self::REASON_TOO_MANY => "Ce membre a atteint le nombre maximum d'adresses e-mail secondaires.",
    ];

    public function __construct(
        private MemberEmailRepository $emails,
        private JournalService $journal
    ) {
    }

    /**
     * The address as the site stores and compares it — spaces removed
     * around it, lower case — or null when it is not an address at all (or
     * is longer than a mailbox can be).
     */
    public function normalize(string $address): ?string
    {
        $normalized = strtolower(trim($address));
        if ($normalized === '' || strlen($normalized) > self::MAX_ADDRESS_LENGTH) {
            return null;
        }

        return filter_var($normalized, FILTER_VALIDATE_EMAIL) === false ? null : $normalized;
    }

    /** Whether this is the Desk address on the member's latest record. */
    public function isPrimaryAddress(int $memberId, string $normalized): bool
    {
        return $this->emails->isCurrentDeskAddress($memberId, $normalized);
    }

    /** The keyed fingerprint an importer may keep of a normalised address, never the address. */
    public function addressKey(string $normalized): string
    {
        return $this->emails->addressKey($normalized);
    }

    /** Whether the member already has this address, in any status and from any source. */
    public function hasAddress(int $memberId, string $normalized): bool
    {
        return $this->emails->findByMemberAndEmail($memberId, $normalized) !== null;
    }

    /**
     * How many self-added (secondary) addresses the member has, whatever
     * their status. One standing at the current Desk address is that address
     * and takes no place under the cap, as in addEmail() (issue #2143).
     */
    public function secondaryCount(int $memberId): int
    {
        return count(array_filter(
            $this->emails->findByMember($memberId),
            fn (MemberEmail $row): bool => $row->source === MemberEmail::SOURCE_MANUAL
                && !$this->isPrimaryAddress($memberId, $row->email)
        ));
    }

    /**
     * Why this address cannot be added now, or null: the rules of
     * {@see MemberEmailService::addEmail()} except « already there », which
     * is not a refusal for an import but a line « déjà présente » the
     * caller reads with {@see hasAddress()} first.
     *
     * @param int $alsoAdded addresses the caller is about to add to the
     *        member in the same run, that the database does not hold yet
     *        (the analysis writes nothing)
     */
    public function rejectionReason(int $memberId, string $normalized, int $alsoAdded = 0): ?string
    {
        if ($this->normalize($normalized) !== $normalized) {
            return self::REASON_INVALID;
        }
        if ($this->isPrimaryAddress($memberId, $normalized)) {
            return self::REASON_PRIMARY;
        }
        if ($this->secondaryCount($memberId) + $alsoAdded >= MemberEmailService::MAX_MANUAL_EMAILS) {
            return self::REASON_TOO_MANY;
        }

        return null;
    }

    /**
     * Adds the address, confirmed, and returns the new row's id — or null
     * when the member already has it, which is then left exactly as it is
     * (never confirmed, never reactivated).
     *
     * @param \DateTimeImmutable|null $addedAt when the old site recorded it;
     *        a missing or future instant is the moment of the import. Shown
     *        as the date it was added.
     * @throws MemberEmailException when {@see rejectionReason()} says no
     */
    public function write(
        int $memberId,
        string $address,
        ?\DateTimeImmutable $addedAt,
        ?int $actorId,
        ?\DateTimeImmutable $now = null
    ): ?int {
        $normalized = $this->normalize($address)
            ?? throw new MemberEmailException(self::SENTENCES[self::REASON_INVALID]);
        if ($this->hasAddress($memberId, $normalized)) {
            return null;
        }
        $reason = $this->rejectionReason($memberId, $normalized);
        if ($reason !== null) {
            throw new MemberEmailException(self::SENTENCES[$reason]);
        }

        $now ??= new \DateTimeImmutable();
        $created = $addedAt !== null && $addedAt <= $now
            ? $addedAt->setTimezone($now->getTimezone())
            : $now;

        $id = $this->emails->createConfirmed($memberId, $normalized, $created, $now);

        // The row's id, a number; never the address, which is personal data
        // (SECURITY.md §11). Journalled with the row, inside the caller's
        // transaction if there is one.
        $this->journal->log(
            'core',
            'member_email_imported',
            'security',
            'Adresse email secondaire importée, confirmée sans lien',
            ['member_id' => $memberId, 'member_email_id' => $id],
            $actorId
        );

        return $id;
    }
}
