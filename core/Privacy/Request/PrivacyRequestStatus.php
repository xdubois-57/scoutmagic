<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * Where a data-subject request stands (chantier RGPD, IT-10). Two are
 * open — the deadline runs, and an attention point watches it —, three
 * closed: the moment of closing is recorded, and the request is erased
 * three years later (docs/privacy/inventory.md, decision D5).
 */
enum PrivacyRequestStatus: string
{
    case Received = 'received';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Refused = 'refused';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Reçue',
            self::InProgress => 'En cours',
            self::Completed => 'Traitée',
            self::Refused => 'Refusée',
            self::Withdrawn => 'Retirée par la personne',
        };
    }

    public function isClosed(): bool
    {
        return match ($this) {
            self::Received, self::InProgress => false,
            self::Completed, self::Refused, self::Withdrawn => true,
        };
    }

    /**
     * The open values, for a query that must read no closed request.
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        $values = [];
        foreach (self::cases() as $status) {
            if (!$status->isClosed()) {
                $values[] = $status->value;
            }
        }

        return $values;
    }
}
