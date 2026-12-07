<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the carpools hold on one account, for its RGPD provider
 * (docs/privacy/inventory.md, « covoiturage »): the rides it offers, the
 * seats it asked for, and the carpools it opened.
 *
 * A seat request hangs off its offer (`ON DELETE CASCADE`): deleting the
 * person's offer takes the requests OTHER families made on it, which are
 * therefore counted on their own.
 */
class CovoituragePrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{date: string, direction: string, departure_time: string, endpoint: string, seats: int,
     *     name: ?string, phone: ?string, note: ?string}>
     */
    public function offersOf(array $accountIds): array
    {
        return array_map(fn(array $row): array => [
            'date' => (string) ($row['direction'] === 'return'
                ? ($row['return_date'] ?? $row['outbound_date'])
                : $row['outbound_date']),
            'direction' => (string) $row['direction'],
            'departure_time' => (string) $row['departure_time'],
            'endpoint' => (string) $row['endpoint'],
            'seats' => (int) $row['seats'],
            'name' => $this->rows->decrypt($row['driver_name_encrypted'], 'carpool_offers.driver_name'),
            'phone' => $this->rows->decrypt($row['phone_encrypted'], 'carpool_offers.phone'),
            'note' => $this->rows->decrypt($row['note_encrypted'], 'carpool_offers.note'),
        ], $this->rows->fetchAll(
            'SELECT o.*, c.outbound_date, c.return_date FROM carpool_offers o JOIN carpools c ON c.id = o.carpool_id
             WHERE o.driver_user_account_id IN ({in}) ORDER BY c.outbound_date, o.id',
            $accountIds
        ));
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{date: string, status: string, name: ?string, passengers: ?string, count: int, phone: ?string}>
     */
    public function requestsOf(array $accountIds): array
    {
        return array_map(fn(array $row): array => [
            'date' => (string) $row['outbound_date'],
            'status' => (string) $row['status'],
            'name' => $this->rows->decrypt($row['requester_name_encrypted'], 'carpool_requests.requester_name'),
            'passengers' => $this->rows->decrypt($row['passenger_names_encrypted'], 'carpool_requests.passenger_names'),
            'count' => (int) $row['passenger_count'],
            'phone' => $this->rows->decrypt($row['phone_encrypted'], 'carpool_requests.phone'),
        ], $this->rows->fetchAll(
            'SELECT r.*, c.outbound_date FROM carpool_requests r JOIN carpool_offers o ON o.id = r.offer_id
             JOIN carpools c ON c.id = o.carpool_id
             WHERE r.requester_user_account_id IN ({in}) ORDER BY c.outbound_date, r.id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function countOwnRowsOf(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM carpool_offers WHERE driver_user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->count(
            'SELECT COUNT(*) FROM carpool_requests WHERE requester_user_account_id IN ({in})',
            $accountIds
        );
    }

    /**
     * The requests other accounts made on the person's offers.
     *
     * @param list<int> $accountIds
     */
    public function countOthersRequestsOn(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM carpool_requests r JOIN carpool_offers o ON o.id = r.offer_id
             WHERE o.driver_user_account_id IN ({in}) AND r.requester_user_account_id NOT IN ({in})',
            $accountIds
        );
    }

    /**
     * The person's requests first, then their offers — whose cascade takes
     * the others' requests on them.
     *
     * @param list<int> $accountIds
     */
    public function deleteOwnRowsOf(array $accountIds): int
    {
        $deleted = $this->rows->execute(
            'DELETE FROM carpool_requests WHERE requester_user_account_id IN ({in})',
            $accountIds
        );
        $deleted += $this->countOthersRequestsOn($accountIds);
        $this->rows->execute(
            'DELETE r FROM carpool_requests r JOIN carpool_offers o ON o.id = r.offer_id'
                . ' WHERE o.driver_user_account_id IN ({in})',
            $accountIds
        );

        return $deleted + $this->rows->execute(
            'DELETE FROM carpool_offers WHERE driver_user_account_id IN ({in})',
            $accountIds
        );
    }

    /** @param list<int> $accountIds */
    public function countCarpoolsOpenedBy(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM carpools WHERE created_by_user_account_id IN ({in})',
            $accountIds
        );
    }

    /** @param list<int> $accountIds */
    public function unlinkCarpoolsOpenedBy(array $accountIds): int
    {
        return $this->rows->execute(
            'UPDATE carpools SET created_by_user_account_id = NULL WHERE created_by_user_account_id IN ({in})',
            $accountIds
        );
    }
}
