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
 * addresses (`close_notify_email_encrypted`, found by its blind index).
 * Comments and votes are anonymous by construction: nothing ties them to
 * anybody.
 */
class RetroPrivacyRepository
{
    private PrivacyRows $rows;

    private NotifyAddressCarryOver $notifyAddress;

    public function __construct(private readonly \PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
        $this->notifyAddress = new NotifyAddressCarryOver($pdo, $encryption);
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
        return $this->rows->execute(
            'UPDATE retro_boards SET created_by = NULL WHERE created_by IN ({in})',
            $accountIds
        );
    }

    /**
     * The boards whose closing notice goes to one of $addresses.
     *
     * By blind index, once the plaintext column an upgraded installation
     * may still carry has been carried over — and, should that carry-over
     * have failed for this request, by reading what is left of that column
     * too: an RGPD copy or erasure must not miss an address because it is
     * still in clear.
     *
     * @param list<string> $addresses normalised
     * @return list<array{id: int, title: string}>
     */
    public function notifiedBoardsOf(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }

        // The clear column FIRST. A carry-over only moves a value forward —
        // its blind index is written and its clear value emptied in one
        // UPDATE — so a row still in clear when this read runs is found
        // here, and one carried over before it is found by its index
        // below. Read the other way round, a row carried over between the
        // two reads would be in neither.
        $found = [];
        $wanted = array_fill_keys(array_map(
            static fn(string $address): string => EncryptionService::normalizeEmailForIndex($address),
            $addresses
        ), true);
        $legacy = $this->notifyAddress->readLegacy(function (): array {
            $statement = $this->pdo->query(
                "SELECT id, title, close_notify_email FROM retro_boards
                 WHERE close_notify_email IS NOT NULL AND close_notify_email <> '' ORDER BY id"
            );

            return $statement === false ? [] : array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
        });
        foreach ($legacy as $row) {
            if (isset($wanted[EncryptionService::normalizeEmailForIndex((string) $row['close_notify_email'])])) {
                $found[(int) $row['id']] = ['id' => (int) $row['id'], 'title' => (string) $row['title']];
            }
        }

        $indexes = array_values(array_unique(array_map(
            fn(string $address): string => $this->notifyAddress->blindIndex($address),
            $addresses
        )));
        foreach ($this->rows->fetchAll(
            'SELECT id, title FROM retro_boards WHERE close_notify_email_blind_index IN ({in}) ORDER BY id',
            $indexes
        ) as $row) {
            $found[(int) $row['id']] = ['id' => (int) $row['id'], 'title' => (string) $row['title']];
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * Erases the closing address of these boards — the encrypted one, its
     * blind index, and the plaintext column while it still exists.
     *
     * @param list<int> $boardIds
     */
    public function clearNotifyAddresses(array $boardIds): int
    {
        $cleared = 0;
        $this->notifyAddress->write(function (bool $emptyTheRetiredColumn) use ($boardIds, &$cleared): void {
            $cleared = $this->rows->execute(
                'UPDATE retro_boards SET close_notify_email_encrypted = NULL, close_notify_email_blind_index = NULL'
                . ($emptyTheRetiredColumn ? ', close_notify_email = NULL' : '')
                . ' WHERE id IN ({in})',
                $boardIds
            );
        });

        return $cleared;
    }
}
