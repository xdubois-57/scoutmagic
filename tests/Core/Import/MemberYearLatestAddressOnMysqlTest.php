<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Import;

use Core\Import\MemberYearRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Which Desk address a member's mail goes to, on the engine production runs
 * (issue #1543): the one on the member's LATEST record, by the scout year's
 * start date, read even when that record carries none.
 *
 * What the engine decides here and SQLite does not: the ordering of the
 * real `scout_years.start_date` DATE column, the NULL `email_blind_index`
 * of a record Desk left without an address, and the singular query's
 * `ORDER BY … LIMIT 1` against the batched query's one ordered pass —
 * which must give the same answer member by member.
 */
#[Group('database')]
final class MemberYearLatestAddressOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private MemberYearRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->repository = new MemberYearRepository($this->pdo);
    }

    public function testTheLatestRecordDecidesEvenWithoutAnAddress(): void
    {
        $older = $this->year('2024-2025', '2024-09-01');
        $current = $this->year('2025-2026', '2025-09-01');
        // Inserted newest first, so neither query can lean on insertion order.
        $removed = $this->member('R1', [$current => null, $older => 'removed']);
        $kept = $this->member('K1', [$older => 'left']);
        $replaced = $this->member('P1', [$current => 'new', $older => 'old']);

        $this->assertNull($this->repository->findMostRecentEmailBlindIndexForMember($removed), 'removed by Desk');
        $this->assertSame('left', $this->repository->findMostRecentEmailBlindIndexForMember($kept), 'left the unit');
        $this->assertSame('new', $this->repository->findMostRecentEmailBlindIndexForMember($replaced), 'replaced');

        // Keyed by member, in no promised order: the engine returns rows of
        // equal start dates as it likes.
        $batched = $this->repository->findMostRecentEmailBlindIndexesForMembers([$removed, $kept, $replaced]);
        ksort($batched);
        $expected = [$kept => 'left', $replaced => 'new'];
        ksort($expected);
        $this->assertSame($expected, $batched, 'the batched twin answers as the singular query does');
    }

    private function year(string $label, string $start): int
    {
        $end = (string) ((int) substr($start, 0, 4) + 1) . '-08-31';
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute([$label, $start, $end]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<int, string|null> $blindIndexByYear scout year id => blind index
     */
    private function member(string $deskId, array $blindIndexByYear): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare(
            'INSERT INTO member_years
                 (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($blindIndexByYear as $yearId => $blindIndex) {
            $insert->execute([$memberId, $yearId, 'x', 'y', $blindIndex]);
        }

        return $memberId;
    }
}
