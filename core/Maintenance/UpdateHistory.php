<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

class UpdateHistory
{
    /** @var string[] */
    public const STATUSES = ['pending', 'backing_up', 'downloading', 'installing', 'migrating', 'completed', 'failed',
        'rolled_back', 'skipped'];

    public function __construct(
        public readonly int $id,
        public readonly string $versionFrom,
        public readonly string $versionTo,
        public readonly string $status,
        public readonly bool $dependenciesChanged,
        public readonly ?string $errorMessage,
        public readonly ?int $backupId,
        public readonly ?int $requestedBy,
        public readonly string $startedAt,
        public readonly ?string $completedAt,
        /**
         * Last sign of life — see UpdateHistoryRepository::isStale(),
         * the only thing that reads it. Null on a row written before the
         * column existed, and on any construction that has no use for it
         * (most tests), which the watchdog reads as "fall back to
         * startedAt" rather than as "no progress".
         */
        public readonly ?string $progressAt = null
    ) {
    }

    /**
     * What the history and the status poll call each status (issue #1869).
     *
     * The values stay the internal ones; only their wording changes. It used
     * to be « En cours (backing_up) » for every running step, which told an
     * administrator nothing they could act on. A queued install says « En
     * attente » and nothing more: why it waits — its artifact, its weekly
     * slot — is not something this row knows.
     */
    public function statusLabel(): string
    {
        return self::labelFor($this->status);
    }

    public static function labelFor(string $status): string
    {
        return match ($status) {
            'pending' => 'En attente',
            'backing_up' => 'Sauvegarde en cours',
            'downloading' => 'Téléchargement',
            'installing' => 'Installation',
            'migrating' => 'Migration en cours',
            'completed' => 'Réussie',
            'failed' => 'Échouée',
            'skipped' => 'Ignorée',
            'rolled_back' => 'Échouée — restaurée automatiquement',
            default => 'En cours',
        };
    }
}
