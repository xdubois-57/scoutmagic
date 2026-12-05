<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the retrospectives hold on one person, for its RGPD provider
 * (docs/privacy/inventory.md, « retro »): the boards an account created,
 * and the boards whose closing notice goes to one of the person's
 * addresses (`close_notify_email`, a plain address compared normalised).
 * Comments and votes are anonymous by construction: nothing ties them to
 * anybody.
 */
class RetroPrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(private readonly \PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{title: string, board_date: string}>
     */
    public function boardsOf(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'title' => (string) $row['title'],
            'board_date' => (string) $row['board_date'],
        ], $this->rows->fetchAll(
            'SELECT title, board_date FROM retro_boards WHERE created_by IN ({in}) ORDER BY board_date, id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function unlinkBoardsOf(array $accountIds): int
    {
        return $this->rows->execute('UPDATE retro_boards SET created_by = NULL WHERE created_by IN ({in})', $accountIds);
    }

    /**
     * The boards whose closing notice goes to one of $addresses.
     *
     * @param list<string> $addresses normalised
     * @return list<array{id: int, title: string}>
     */
    public function notifiedBoardsOf(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }
        $wanted = array_fill_keys($addresses, true);
        $statement = $this->pdo->query(
            "SELECT id, title, close_notify_email FROM retro_boards
             WHERE close_notify_email IS NOT NULL AND close_notify_email <> '' ORDER BY id"
        );
        $found = [];
        foreach ($statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (isset($wanted[EncryptionService::normalizeEmailForIndex((string) $row['close_notify_email'])])) {
                $found[] = ['id' => (int) $row['id'], 'title' => (string) $row['title']];
            }
        }

        return $found;
    }

    /** @param list<int> $boardIds */
    public function clearNotifyAddresses(array $boardIds): int
    {
        return $this->rows->execute('UPDATE retro_boards SET close_notify_email = NULL WHERE id IN ({in})', $boardIds);
    }
}
