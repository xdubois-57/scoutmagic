<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * The right a data subject exercises (GDPR articles 15 to 21), as the
 * request is filed (chantier RGPD, IT-10). Closed: the journal records the
 * value, and a free string would be twenty spellings of « effacement ».
 */
enum PrivacyRequestType: string
{
    case Access = 'access';
    case Erasure = 'erasure';
    case Rectification = 'rectification';
    case Objection = 'objection';
    case Restriction = 'restriction';
    case Portability = 'portability';

    public function label(): string
    {
        return match ($this) {
            self::Access => 'Accès',
            self::Erasure => 'Effacement',
            self::Rectification => 'Rectification',
            self::Objection => 'Opposition',
            self::Restriction => 'Limitation',
            self::Portability => 'Portabilité',
        };
    }

    public function article(): string
    {
        return match ($this) {
            self::Access => 'article 15',
            self::Rectification => 'article 16',
            self::Erasure => 'article 17',
            self::Restriction => 'article 18',
            self::Portability => 'article 20',
            self::Objection => 'article 21',
        };
    }
}
