<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Restore;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;

/**
 * « Une restauration interrompue n'a pas pu être annulée » (issue #2139).
 *
 * Read from the record {@see RestoreInProgress} keeps on the disk when the
 * rollback of an interrupted restore failed: the database may be half one
 * date, half the other, and the one way back — the safety copy taken just
 * before — is listed nowhere, its row being in the database the restore
 * replaced. So the point says where its files are, and never that the
 * site is intact. Superadmins only: they alone can restore, and the paths
 * are of no use to anyone else. One file read, nothing from the database.
 */
final class InterruptedRestoreAttentionProvider implements AttentionPointProvider
{
    public function __construct(private readonly string $storagePath)
    {
    }

    public function sourceLabel(): string
    {
        return 'Cœur';
    }

    /** @return AttentionPoint[] */
    public function collect(int $scoutYearId): array
    {
        $record = (new RestoreInProgress($this->storagePath))->failedRollback();
        if ($record === null) {
            return [];
        }

        $copies = self::copyLocation($record, $this->storagePath);
        $where = $copies === ''
            ? 'L\'emplacement de la copie de sécurité n\'a pas été retrouvé.'
            : 'La copie de sécurité prise juste avant se trouve dans ' . $copies . ', depuis la racine du site.';

        return [new AttentionPoint(
            title: 'Une restauration interrompue n\'a pas pu être annulée : le site est peut-être incomplet',
            why: 'La restauration s\'est arrêtée avant la fin et le retour automatique à l\'état d\'avant a échoué. '
                . $where . ' Remettez-la en place à la main ou avec l\'aide de votre hébergeur.',
            actionLabel: 'Lire l\'aide',
            actionUrl: '/aide/restaurer',
            severity: AttentionPoint::SEVERITY_URGENT,
            roleMin: 'superadmin'
        )];
    }

    /**
     * The safety copy's two files, from the site root, or '' when the
     * record names none.
     *
     * @param array<string, mixed> $record
     */
    public static function copyLocation(array $record, string $storagePath): string
    {
        $root = dirname($storagePath) . '/';
        $copies = [];
        foreach ([$record['safety_zip'] ?? null, $record['safety_db_dump'] ?? null] as $path) {
            if (is_string($path) && $path !== '') {
                $copies[] = str_starts_with($path, $root) ? substr($path, strlen($root)) : basename($path);
            }
        }

        return implode(' et ', $copies);
    }
}
