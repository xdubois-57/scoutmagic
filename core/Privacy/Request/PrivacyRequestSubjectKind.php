<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * Who a request is about (chantier RGPD, IT-10): the three starting points
 * {@see \Core\Privacy\PrivacySubjectResolver} knows — a member, an account,
 * an address —, so that the copy and the erasure of IT-11 can build the
 * subject from the request.
 */
enum PrivacyRequestSubjectKind: string
{
    case Member = 'member';
    case Account = 'account';
    case Email = 'email';

    public function label(): string
    {
        return match ($this) {
            self::Member => 'Un membre',
            self::Account => 'Un compte du site',
            self::Email => 'Une adresse e-mail',
        };
    }
}
