<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What an erasure does to one kind of row (docs/privacy/inventory.md, « Sort
 * à l'effacement »).
 */
enum ErasureAction: string
{
    /** The rows go. */
    case Delete = 'delete';

    /** The link to the person goes; the rest stays (an amount, a date). */
    case Anonymise = 'anonymise';

    /** The rows stay, for a stated reason and until a stated date. */
    case Keep = 'keep';

    public function label(): string
    {
        return match ($this) {
            self::Delete => 'Supprimé',
            self::Anonymise => 'Anonymisé',
            self::Keep => 'Conservé',
        };
    }
}
