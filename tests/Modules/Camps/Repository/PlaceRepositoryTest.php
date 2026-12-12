<?php

declare(strict_types=1);

namespace Tests\Modules\Camps\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;
use Modules\Camps\Repository\Camp;
use Modules\Camps\Repository\CampRepository;
use Modules\Camps\Repository\CampsPrivacyRepository;
use Modules\Camps\Repository\Place;
use Modules\Camps\Repository\PlaceRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Camps\CampsTestHelper;

#[\PHPUnit\Framework\Attributes\Group('database')]
class PlaceRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private PlaceRepository $places;
    private CampRepository $camps;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CampsTestHelper::createTables($this->pdo);
        $this->places = new PlaceRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->camps = new CampRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    public function testPlacesAreOrderedByTheirMostRecentStay(): void
    {
        $old = $this->places->create('Ancien', null, null, null, null, null);
        $recent = $this->places->create('Récent', null, null, null, null, null);
        $this->stay($old, '2019-07-19');
        $this->stay($recent, '2025-07-19');

        $names = array_map(static fn(Place $p): string => $p->name, $this->places->findAllVisible());

        // "Recent" means the unit was there recently, not that the row was
        // created recently — which is why this needs the join.
        $this->assertSame(['Récent', 'Ancien'], $names);
    }

    public function testAPlaceWithNoStayYetSortsLastRatherThanDisappearing(): void
    {
        $withStay = $this->places->create('Avec séjour', null, null, null, null, null);
        $this->places->create('Sans séjour', null, null, null, null, null);
        $this->stay($withStay, '2025-07-19');

        $names = array_map(static fn(Place $p): string => $p->name, $this->places->findAllVisible());

        // A place just created has no stay; dropping it here would make it
        // invisible on the only screen that lists places.
        $this->assertSame(['Avec séjour', 'Sans séjour'], $names);
    }

    public function testAYearOnlyStayCountsForRecency(): void
    {
        $dated = $this->places->create('Daté 2020', null, null, null, null, null);
        $yearOnly = $this->places->create('Année 2024', null, null, null, null, null);
        $this->stay($dated, '2020-07-19');
        $this->camps->create($yearOnly, Camp::STAY_GRAND_CAMP, null, null, 2024, Camp::STATUS_CONFIRMED, null, null, null, null, []);

        $names = array_map(static fn(Place $p): string => $p->name, $this->places->findAllVisible());

        $this->assertSame(['Année 2024', 'Daté 2020'], $names);
    }

    public function testArchivedPlacesAreASeparateList(): void
    {
        $live = $this->places->create('Actif', null, null, null, null, null);
        $this->places->archive($this->places->create('Archivé', null, null, null, null, null), true);

        $this->assertSame(['Actif'], array_map(static fn(Place $p): string => $p->name, $this->places->findAllVisible()));
        $this->assertSame(['Archivé'], array_map(static fn(Place $p): string => $p->name, $this->places->findAllVisible(true)));
        $this->assertSame($live, $this->places->findAllVisible()[0]->id);
    }

    /**
     * @dataProvider searchTerms
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('searchTerms')]
    public function testSearchCoversWhatThePlaceholderPromises(string $term, bool $found): void
    {
        $this->places->create('Domaine de Mozet', 'Rue du Tronquoy 4', '5340', 'Mozet', 'Belgique', null);

        $this->assertSame($found, $this->places->search($term) !== [], "searching « {$term} »");
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function searchTerms(): array
    {
        return [
            'by name' => ['Mozet', true],
            'by partial name' => ['omaine', true],
            'by street' => ['Tronquoy', true],
            'by postal code' => ['5340', true],
            'by city' => ['Mozet', true],
            'something else entirely' => ['Vielsalm', false],
        ];
    }

    public function testAnEmptySearchReturnsEverything(): void
    {
        $this->places->create('A', null, null, null, null, null);
        $this->places->create('B', null, null, null, null, null);

        $this->assertCount(2, $this->places->search('   '));
    }

    public function testSearchDoesNotLetWildcardsThrough(): void
    {
        $this->places->create('Domaine de Mozet', null, null, null, null, null);

        // A LIKE wildcard typed into the box must be a literal character,
        // or "%" alone would silently match every place.
        $this->assertSame([], $this->places->search('%'));
        $this->assertSame([], $this->places->search('_ozet'));
    }

    public function testTheStreetIsFoundOnceDecryptedIgnoringCaseAndAccents(): void
    {
        $this->places->create('Le pré', 'Chaussée de Waterloo 12', null, null, null, null);

        $this->assertCount(1, $this->places->search('chaussee de WATERLOO'));
        $this->assertSame([], $this->places->search('_aterloo'), 'a LIKE wildcard is a literal in the address too');
        $this->assertSame([], $this->places->search('Waterloo 13'));
    }

    /**
     * Accents fold by an explicit map, not only through ext-intl's
     * `Normalizer`, which this project does not require: « Œ » is « oe »
     * for `utf8mb4_unicode_ci`, and `Normalizer` does not decompose it.
     */
    public function testTheStreetIsFoundWithoutItsAccentsOrLigatures(): void
    {
        $this->places->create('Le pré', "Rue de l'Œuvre de l'Église 3", null, null, null, null);

        $this->assertCount(1, $this->places->search("l'oeuvre de l'eglise"));
    }

    /**
     * The carry-over's write is refused (a lock wait, here a trigger): the
     * read answers with the address still in the old column, and the next
     * read, once the write goes through, carries it over.
     */
    public function testAReadAnswersFromTheOldColumnWhenTheCarryOverCannotWrite(): void
    {
        $this->pdo->exec('ALTER TABLE camp_places ADD COLUMN address TEXT NULL');
        $id = $this->places->create('Le pré', null, null, null, null, null);
        $this->pdo->prepare('UPDATE camp_places SET address = ? WHERE id = ?')->execute(['Rue du Tronquoy 4', $id]);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_carry_over BEFORE UPDATE OF address_encrypted ON camp_places
             BEGIN SELECT RAISE(ABORT, 'lock wait timeout'); END"
        );
        self::resetCarryOver();

        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address);
        $row = $this->pdo->query('SELECT address, address_encrypted FROM camp_places WHERE id = ' . $id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Rue du Tronquoy 4', $row['address'], 'nothing was carried over');
        $this->assertNull($row['address_encrypted']);

        $this->pdo->exec('DROP TRIGGER refuse_carry_over');

        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address);
        $row = $this->pdo->query('SELECT address, address_encrypted FROM camp_places WHERE id = ' . $id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['address'], 'the next read retried the carry-over');
        $this->assertNotNull($row['address_encrypted']);
    }

    /**
     * A carry-over that could not write (a lock wait) or was rolled back
     * with the caller's transaction leaves the address in the old column
     * only. It is still the place's address: read as « none », the form
     * would show an empty field and the next save would erase it.
     */
    public function testAnAddressLeftInTheOldColumnIsReadNotLost(): void
    {
        $this->pdo->exec('ALTER TABLE camp_places ADD COLUMN address TEXT NULL');
        $id = $this->places->create('Le pré', null, null, null, null, null);
        $this->pdo->prepare('UPDATE camp_places SET address = ? WHERE id = ?')->execute(['Rue du Tronquoy 4', $id]);
        self::resetCarryOver();

        $this->pdo->beginTransaction();
        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address);
        $this->pdo->rollBack();

        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address, 'read from the old column');
        $row = $this->pdo->query('SELECT address, address_encrypted FROM camp_places WHERE id = ' . $id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['address'], 'the rolled-back carry-over was never run again');
        $this->assertNotNull($row['address_encrypted']);

        // And a stale encrypted value never loses to the old column: the
        // encrypted one is the address a save wrote last.
        $this->pdo->prepare('UPDATE camp_places SET address = ? WHERE id = ?')->execute(['Ancienne rue 1', $id]);
        (new \ReflectionProperty(PlaceRepository::class, 'clearAddressesCarriedOver'))->setValue(null, true);
        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address);
    }

    public function testTheStreetAddressIsStoredEncrypted(): void
    {
        $id = $this->places->create('Le pré', 'Chemin du Bois-Haut 12', '5360', 'Hamois', null, null);
        $this->places->update($id, 'Le pré', 'Rue de la Ferme 3', '5360', 'Hamois', null, null);

        $this->assertSame('Rue de la Ferme 3', $this->places->findById($id)?->address);
        $row = $this->pdo->query('SELECT * FROM camp_places WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString('Ferme', (string) $value, $column);
            $this->assertStringNotContainsString('Bois-Haut', (string) $value, $column);
        }

        $this->places->update($id, 'Le pré', null, '5360', 'Hamois', null, null);
        $this->assertNull($this->places->findById($id)?->address);
    }

    /**
     * An upgraded database still has the plaintext column: its value is
     * read, encrypted and emptied, and a later save that clears the address
     * leaves nothing for a later pass to restore.
     */
    public function testAClearAddressOfAnUpgradedDatabaseIsCarriedOverAndEmptied(): void
    {
        $this->pdo->exec('ALTER TABLE camp_places ADD COLUMN address TEXT NULL');
        $id = $this->places->create('Le pré', null, null, null, null, null);
        $this->pdo->prepare('UPDATE camp_places SET address = ?, updated_at = ? WHERE id = ?')
            ->execute(['Rue du Tronquoy 4', '2020-01-01 00:00:00', $id]);
        self::resetCarryOver();

        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address);
        $row = $this->pdo->query('SELECT address, address_encrypted, updated_at FROM camp_places WHERE id = ' . $id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['address']);
        $this->assertNotNull($row['address_encrypted']);
        $this->assertSame('2020-01-01 00:00:00', $row['updated_at']);

        // A stale clear value beside a cleared address is emptied by the
        // save itself, so a later pass cannot bring it back.
        $this->pdo->prepare('UPDATE camp_places SET address = ? WHERE id = ?')->execute(['Rue du Tronquoy 4', $id]);
        $this->places->update($id, 'Le pré', null, null, null, null, null);
        self::resetCarryOver();
        $this->assertNull($this->places->findById($id)?->address);
    }

    protected function tearDown(): void
    {
        self::resetCarryOver();
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(PlaceRepository::class, 'clearAddressesCarriedOver'))->setValue(null, false);
        (new \ReflectionProperty(PlaceRepository::class, 'legacyAddressColumnPresent'))->setValue(null, null);
        (new \ReflectionProperty(PlaceRepository::class, 'clearNamesCarriedOver'))->setValue(null, false);
    }

    /**
     * A place's name is as often as not a family's (« Ferme Zéphyrin »):
     * nothing in the row reads it back, on creation as after a save.
     */
    public function testTheNameIsStoredEncrypted(): void
    {
        $id = $this->places->create('Ferme Zéphyrin', null, '5360', 'Hamois', null, null);
        $this->places->update($id, 'Chez les Quillevère', null, '5360', 'Hamois', null, null);

        $this->assertSame('Chez les Quillevère', $this->places->findById($id)?->name);
        $row = $this->pdo->query('SELECT * FROM camp_places WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['name']);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString('Zéphyrin', (string) $value, $column);
            $this->assertStringNotContainsString('Quillevère', (string) $value, $column);
        }
    }

    /**
     * The summary is written from a prompt that names the place, so it is
     * encrypted at rest like the name (issue #1751): nothing in the row reads
     * it back, and the retired clear column is left empty.
     */
    public function testTheAiSummaryIsStoredEncrypted(): void
    {
        $id = $this->places->create('Ferme Zéphyrin', null, '5360', 'Hamois', null, null);
        $this->places->saveSummary($id, 'La ferme Zéphyrin accueille bien les patrouilles.');

        $this->assertSame('La ferme Zéphyrin accueille bien les patrouilles.', $this->places->findById($id)?->aiSummary);
        $row = $this->pdo->query('SELECT * FROM camp_places WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['ai_summary']);
        $this->assertNotNull($row['ai_summary_encrypted']);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString('accueille', (string) $value, $column);
        }
    }

    /**
     * Correcting new records only: a summary written before the encrypted
     * column existed is still read, and is replaced — its clear copy emptied
     * — the next time it is regenerated.
     */
    public function testAClearSummaryOfAnUpgradedDatabaseIsStillReadThenReplacedOnRegeneration(): void
    {
        $id = $this->places->create('Ferme', null, null, null, null, null);
        $this->pdo->exec("UPDATE camp_places SET ai_summary = 'Ancien résumé en clair.' WHERE id = " . $id);

        $this->assertSame('Ancien résumé en clair.', $this->places->findById($id)?->aiSummary);

        $this->places->saveSummary($id, 'Nouveau résumé.');

        $this->assertSame('Nouveau résumé.', $this->places->findById($id)?->aiSummary);
        $this->assertNull(
            $this->pdo->query('SELECT ai_summary FROM camp_places WHERE id = ' . $id)->fetchColumn() ?: null
        );
    }

    public function testClearingASummaryEmptiesBothColumns(): void
    {
        $id = $this->places->create('Ferme', null, null, null, null, null);
        $this->pdo->exec("UPDATE camp_places SET ai_summary = 'Ancien résumé en clair.' WHERE id = " . $id);
        $this->places->saveSummary($id, 'Nouveau résumé.');
        $this->places->clearSummary($id);

        $row = $this->pdo->query('SELECT * FROM camp_places WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['ai_summary']);
        $this->assertNull($row['ai_summary_encrypted']);
        $this->assertNull($this->places->findById($id)?->aiSummary);
    }

    public function testAnUnreadableSummaryReadsAsNoSummaryRatherThanFailingThePage(): void
    {
        $id = $this->places->create('Ferme', null, null, null, null, null);
        $this->pdo->prepare('UPDATE camp_places SET ai_summary_encrypted = ? WHERE id = ?')
            ->execute([str_repeat('x', 40), $id]);

        $this->assertNull($this->places->findById($id)?->aiSummary);
    }

    /**
     * SQL can no longer sort by the name: the lists sort it once
     * decrypted, case and accents folded as the collation did, after the
     * most recent stay.
     */
    public function testTiedPlacesAndTheMapAreSortedByNameIgnoringCaseAndAccents(): void
    {
        $zebre = $this->places->create('Zèbre', null, null, null, null, null);
        $ete = $this->places->create('Été', null, null, null, null, null);
        $abri = $this->places->create('abri', null, null, null, null, null);
        $visited = $this->places->create('Visité', null, null, null, null, null);
        $this->stay($visited, '2025-07-19');
        foreach ([$zebre, $ete, $abri] as $id) {
            $this->places->setManualCoordinates($id, 50.4, 5.0);
        }

        $names = static fn(array $places): array => array_map(static fn(Place $p): string => $p->name, $places);

        $this->assertSame(['Visité', 'abri', 'Été', 'Zèbre'], $names($this->places->findAllVisible()));
        $this->assertSame(['Visité', 'Été', 'Zèbre'], $names($this->places->search('e')), 'the search sorts the same way');
        $this->assertSame(['abri', 'Été', 'Zèbre'], $names($this->places->findMappable()));
    }

    /**
     * Two names made of digits are compared as text, as `ORDER BY name`
     * compared them: « 10 » before « 2 ». PHP's <=> would compare them as
     * numbers.
     */
    public function testNamesMadeOfDigitsSortAsText(): void
    {
        foreach (['2', '10'] as $name) {
            $id = $this->places->create($name, null, null, null, null, null);
            $this->places->setManualCoordinates($id, 50.4, 5.0);
            $this->stay($id, '2025-07-19');
        }

        $names = static fn(array $places): array => array_map(static fn(Place $p): string => $p->name, $places);

        $this->assertSame(['10', '2'], $names($this->places->findAllVisible()));
        $this->assertSame(['10', '2'], $names($this->places->findMappable()));
    }

    /**
     * A name that no longer decrypts (a key rotated without it, a damaged
     * row) reads « (illisible) » in the RGPD copy, as every other encrypted
     * field of the copy does, rather than failing the person's whole answer;
     * the place's own record still refuses it, so that no placeholder is
     * ever saved over the real name.
     */
    public function testAnUnreadableNameDoesNotFailTheRgpdCopy(): void
    {
        $id = $this->places->create('Ferme Zéphyrin', null, null, null, null, null);
        $this->stay($id, '2025-07-19');
        $this->pdo->exec('UPDATE camp_camps SET booked_by_member_id = 7');
        $this->pdo->prepare('UPDATE camp_places SET name_encrypted = ? WHERE id = ?')
            ->execute(['abîmé', $id]);

        $privacy = new CampsPrivacyRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->assertSame([PrivacyRows::UNREADABLE], array_column($privacy->bookingsOf([7]), 'place'));

        $this->expectException(DecryptionException::class);
        $this->places->findById($id);
    }

    public function testTheNameIsFoundOnceDecryptedIgnoringCaseAndAccents(): void
    {
        $this->places->create('Ferme de l\'Été', null, null, null, null, null);

        $this->assertCount(1, $this->places->search('FERME DE L\'ETE'));
        $this->assertSame([], $this->places->search('_erme'), 'a LIKE wildcard is a literal in the name too');
    }

    /**
     * An upgraded database holds the name in clear: it is read (and
     * found) as long as it is there, a pass rolled back with the caller's
     * transaction is not counted as done, and the next read encrypts and
     * empties it, `updated_at` left alone.
     */
    public function testAClearNameOfAnUpgradedDatabaseIsReadThenCarriedOver(): void
    {
        $this->pdo->prepare('INSERT INTO camp_places (name, created_at, updated_at) VALUES (?, ?, ?)')
            ->execute(['Ferme Ancienne', '2020-01-01 00:00:00', '2020-01-01 00:00:00']);
        $id = (int) $this->pdo->lastInsertId();
        self::resetCarryOver();

        $this->pdo->beginTransaction();
        $this->assertSame('Ferme Ancienne', $this->places->findById($id)?->name);
        $this->pdo->rollBack();

        $this->assertCount(1, $this->places->search('ancienne'));
        $row = $this->pdo->query('SELECT name, name_encrypted, updated_at FROM camp_places WHERE id = ' . $id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['name'], 'the rolled-back carry-over was never run again');
        $this->assertNotNull($row['name_encrypted']);
        $this->assertSame('2020-01-01 00:00:00', $row['updated_at']);
        $this->assertSame('Ferme Ancienne', $this->places->findById($id)?->name);

        // A stale clear name beside an encrypted one is emptied, never
        // carried over it.
        $this->pdo->prepare('UPDATE camp_places SET name = ? WHERE id = ?')->execute(['Ferme Périmée', $id]);
        self::resetCarryOver();
        $this->assertSame('Ferme Ancienne', $this->places->findById($id)?->name);
        $this->assertNull($this->pdo->query('SELECT name FROM camp_places WHERE id = ' . $id)->fetchColumn());
    }

    /**
     * The stays listed by place, the RGPD copy: every query that joins a
     * place to name it decrypts the name the same way.
     */
    public function testAStayIsListedWithItsDecryptedPlaceName(): void
    {
        $id = $this->places->create('Ferme Zéphyrin', null, null, null, null, null);
        $this->stay($id, '2025-07-19');

        $this->assertSame(['Ferme Zéphyrin'], array_column($this->camps->findAllWithPlaceName(), 'place_name'));
    }

    public function testSearchDoesNotReachArchivedPlaces(): void
    {
        $this->places->create('Domaine de Mozet', null, null, null, null, null);
        $this->pdo->exec('UPDATE camp_places SET is_archived = 1');

        $this->assertSame([], $this->places->search('Mozet'));
        $this->assertCount(1, $this->places->search('Mozet', true));
    }

    private function stay(int $placeId, string $endDate): void
    {
        $this->camps->create(
            $placeId, Camp::STAY_GRAND_CAMP, $endDate, $endDate, null,
            Camp::STATUS_CONFIRMED, null, null, null, null, []
        );
    }
}
