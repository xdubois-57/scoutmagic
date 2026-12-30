<?php

declare(strict_types=1);

namespace Tests\Core\Member\Household;

use Core\Member\AddressNormalizer;
use Core\Member\FeeEstimationRepository;
use Core\Member\Household\HouseholdRepository;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Which household a member is in (issue #2211): the one at their
 * « Domicile », the secondary address only when there is no usable one.
 * HouseholdRepositoryOnMysqlTest runs the same cases on the production
 * engine.
 */
#[Group('database')]
class HouseholdRepositoryTest extends TestCase
{
    private const HOME = ['Rue de la Station', '5', '1000'];
    private const OTHER = ['Avenue du Parc', '12', '1050'];

    private \PDO $pdo;
    private EncryptionService $encryption;
    private HouseholdRepository $repository;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = $this->database();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new HouseholdRepository($this->pdo, $this->encryption);

        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
            ->execute(['2031-2032', '2031-09-01', '2032-08-31']);
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
    }

    protected function database(): \PDO
    {
        return DatabaseTestHelper::createTestDatabase();
    }

    public function testADomicileAlonePutsTheMemberThere(): void
    {
        $member = $this->member(['Domicile' => self::HOME]);

        $this->assertHouseholds([$this->key(self::HOME) => [$member]]);
    }

    public function testTwoDifferentAddressesPutTheMemberAtTheDomicileOnly(): void
    {
        // The secondary row is written first: the rule reads the type, not the order.
        $member = $this->member(['Adresse secondaire' => self::OTHER, 'Domicile' => self::HOME]);

        $this->assertHouseholds([$this->key(self::HOME) => [$member]]);
        $this->assertSame([], $this->repository->findMembersAtAddress($this->key(self::OTHER), $this->scoutYearId));
    }

    public function testTheSameAddressTwiceCountsTheMemberOnce(): void
    {
        $member = $this->member(['Domicile' => self::HOME, 'Adresse secondaire' => self::HOME]);

        $this->assertHouseholds([$this->key(self::HOME) => [$member]]);
    }

    public function testASecondaryAddressAloneDecides(): void
    {
        $member = $this->member(['Adresse secondaire' => self::OTHER]);

        $this->assertHouseholds([$this->key(self::OTHER) => [$member]]);
    }

    public function testAnUnusableDomicileLeavesTheSecondaryAddressToDecide(): void
    {
        $member = $this->member(['Domicile' => null, 'Adresse secondaire' => self::OTHER]);

        $this->assertHouseholds([$this->key(self::OTHER) => [$member]]);
        $this->assertSame([], $this->repository->findMemberYearIdsWithoutUsableAddress($this->scoutYearId));
    }

    public function testAMemberWithNoUsableAddressIsInNoHousehold(): void
    {
        $without = $this->member([]);
        $unusable = $this->member(['Domicile' => null, 'Adresse secondaire' => null]);

        $this->assertHouseholds([]);
        $this->assertEqualsCanonicalizing(
            [$without, $unusable],
            $this->repository->findMemberYearIdsWithoutUsableAddress($this->scoutYearId)
        );
    }

    public function testTwoBrothersSharingBothAddressesAreOneHouseholdOfTwo(): void
    {
        $first = $this->member(['Domicile' => self::HOME, 'Adresse secondaire' => self::OTHER]);
        $second = $this->member(['Domicile' => self::HOME, 'Adresse secondaire' => self::OTHER]);

        $this->assertHouseholds([$this->key(self::HOME) => [$first, $second]]);
    }

    /** The estimate of a registration request counts the same people as the check. */
    public function testTheProjectedCountReadsTheSameRule(): void
    {
        $this->member(['Domicile' => self::HOME, 'Adresse secondaire' => self::OTHER]);
        $this->member(['Domicile' => null, 'Adresse secondaire' => self::OTHER]);
        $estimation = new FeeEstimationRepository($this->pdo, $this->encryption);

        $this->assertSame(1, $estimation->countProjectedHouseholdMembers($this->key(self::HOME), $this->scoutYearId));
        $this->assertSame(1, $estimation->countProjectedHouseholdMembers($this->key(self::OTHER), $this->scoutYearId));
    }

    /**
     * Both reads of the repository give this same answer.
     *
     * @param array<string, int[]> $expected blind index => member_year ids
     */
    private function assertHouseholds(array $expected): void
    {
        $found = [];
        foreach ($this->repository->findHouseholdsForYear($this->scoutYearId) as $key => $household) {
            $found[$key] = $household->memberYearIds();
        }
        $this->assertEquals($expected, $found);

        foreach ($expected as $key => $ids) {
            $this->assertSame($ids, array_map(
                static fn($member): int => $member->memberYearId,
                $this->repository->findMembersAtAddress($key, $this->scoutYearId)
            ));
        }
    }

    /** @param array{string, string, string} $address */
    private function key(array $address): string
    {
        return $this->encryption->blindIndex(
            AddressNormalizer::normalize($address[0], $address[1], null, $address[2]),
            'address'
        );
    }

    /**
     * @param array<string, ?array{string, string, string}> $addresses Desk type => address, null when unusable
     * @return int member_year id
     */
    private function member(array $addresses): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([uniqid('', true)]);
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted)
             VALUES (?, ?, ?, ?)'
        )->execute([(int) $this->pdo->lastInsertId(), $this->scoutYearId, 'enc', 'enc']);
        $memberYearId = (int) $this->pdo->lastInsertId();

        foreach ($addresses as $type => $address) {
            $this->pdo->prepare(
                'INSERT INTO member_addresses (member_year_id, address_type, address_normalized_blind_index)
                 VALUES (?, ?, ?)'
            )->execute([$memberYearId, $type, $address === null ? null : $this->key($address)]);
        }

        return $memberYearId;
    }
}
