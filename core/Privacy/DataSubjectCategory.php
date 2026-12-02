<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Whose data a processing touches — the four kinds of people
 * docs/privacy/inventory.md tells apart (M, C, A, T).
 *
 * Closed on purpose: the notice (IT-05) and the register (IT-08) group and
 * word these, so a module maps onto them rather than inventing its own.
 */
enum DataSubjectCategory: string
{
    /** M — a member, animé or animateur, with a Desk record. */
    case Member = 'member';

    /** C — whoever holds an account: a parent, a member, an animateur. */
    case AccountHolder = 'account_holder';

    /** A — an animateur or staff member acting (author, decider). */
    case Staff = 'staff';

    /** T — somebody with neither record nor account: a renter, a sender, an applicant. */
    case ThirdParty = 'third_party';

    public function label(): string
    {
        return match ($this) {
            self::Member => 'Membres (animés et animateurs)',
            self::AccountHolder => 'Titulaires d\'un compte (parents, membres, animateurs)',
            self::Staff => 'Animateurs et staff, dans leur rôle',
            self::ThirdParty => 'Personnes extérieures à l\'unité',
        };
    }
}
