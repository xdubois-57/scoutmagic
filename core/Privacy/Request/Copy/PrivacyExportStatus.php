<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * Where the archive of a copy stands (`privacy_exports.status`, chantier
 * RGPD IT-11). Only `ready` has a file on disk; `pending` and `building`
 * still hold the encrypted password and review, which every other status
 * has emptied.
 */
enum PrivacyExportStatus: string
{
    case Pending = 'pending';
    case Building = 'building';
    case Ready = 'ready';
    case Failed = 'failed';
    case Downloaded = 'downloaded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente de préparation',
            self::Building => 'En préparation',
            self::Ready => 'Prête à télécharger',
            self::Failed => 'Échec de la préparation',
            self::Downloaded => 'Téléchargée',
        };
    }

    /** Queued or being written: a new copy waits for it. */
    public function isUnderWay(): bool
    {
        return $this === self::Pending || $this === self::Building;
    }
}
