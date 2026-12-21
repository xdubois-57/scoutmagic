<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Repository;

use Core\Database\LikePattern;
use Core\Geo\GeoPoint;
use Core\Geo\GeoPointStore;
use Core\Security\EncryptionService;
use Core\Service\TextNormalizerService;
use Modules\Camps\Support;

/**
 * camp_places. Two columns are encrypted at rest and decrypted only here
 * (see schema.sql): the street address, which can be a private person's
 * home (a field behind a farm, a family's garden), under ADDRESS_CONTEXT,
 * and the place's name, which is as often as not that person's name
 * (« Ferme Dupont », « Chez les Martin »), under NAME_CONTEXT. Postal code
 * and city stay in clear and are filtered in SQL; the name and the address
 * are matched after decryption (search()), and the lists are sorted by
 * name in PHP — a unit has tens of places, not tens of thousands.
 *
 * Both used to be clear columns. An upgraded installation still carries
 * them, and carryOverClearColumns() encrypts and empties them on the first
 * read — the same carry-over as
 * `Modules\Rental\Repository\RentalBookingRepository::adoptLegacyCountryColumn()`,
 * whose docblock explains each clause. `name` was NOT NULL without a
 * default, so it stays declared, nullable and never written (schema.sql).
 */
class PlaceRepository
{
    private const ADDRESS_CONTEXT = 'camp_places.address';

    /** The context of `name_encrypted`: the retired column's own name. */
    public const NAME_CONTEXT = 'camp_places.name';

    /** The context of `ai_summary_encrypted`: the clear column's own name. */
    private const SUMMARY_CONTEXT = 'camp_places.ai_summary';

    /** The retired plaintext name, still declared (nullable) in schema.sql. */
    private const LEGACY_NAME_COLUMN = 'name';

    /** The retired plaintext column. */
    private const LEGACY_ADDRESS_COLUMN = 'address';

    /**
     * Whether carryOverClearAddresses() has nothing left to do in this
     * process. Static: several instances are built per request, and the
     * carry-over is a property of the database.
     */
    private static bool $clearAddressesCarriedOver = false;

    /**
     * Whether `camp_places.address` is still there at all — null until a
     * probe has answered. Only this says whether a statement may still
     * NAME the column.
     */
    private static ?bool $legacyAddressColumnPresent = null;

    /** The same as $clearAddressesCarriedOver, for the name. */
    private static bool $clearNamesCarriedOver = false;

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    public function findById(int $id): ?Place
    {
        $this->carryOverClearColumns();
        $stmt = $this->pdo->prepare('SELECT * FROM camp_places WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Every live place, most recently visited first.
     *
     * The ordering is the one the roadmap asks for and it needs the join:
     * a place is "recent" because of when the unit last stayed there, not
     * when its row was created. A place with no stay at all (just created,
     * or every stay deleted before this module forbade that) sorts last
     * rather than dropping out — MAX() of nothing is NULL, and a NULL that
     * silently removed a place from the only screen listing places would
     * be a place nobody could find again.
     *
     * @return Place[]
     */
    public function findAllVisible(bool $archived = false): array
    {
        $this->carryOverClearColumns();
        $stmt = $this->pdo->prepare(
            'SELECT p.*, (SELECT MAX(COALESCE(c.end_date, CONCAT(c.year_only, \'-12-31\')))
                            FROM camp_camps c WHERE c.place_id = p.id) AS last_stay
               FROM camp_places p
              WHERE p.is_archived = ?'
        );
        $stmt->execute([$archived ? 1 : 0]);

        return $this->byLastStayThenName($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The order of the main list: most recently visited first, never
     * visited last, then by name — in PHP, because the name is encrypted.
     * The name compares case and accents folded, as `utf8mb4_unicode_ci`
     * compared the clear column, and the id settles a tie so the order is
     * the same on every load.
     *
     * @param list<array<string, mixed>> $rows each with its `last_stay`
     * @param (\Closure(Place, array<string, mixed>): bool)|null $keep
     * @return Place[]
     */
    private function byLastStayThenName(array $rows, ?\Closure $keep = null): array
    {
        $entries = [];
        foreach ($rows as $row) {
            $place = $this->hydrate($row);
            if ($keep !== null && !$keep($place, $row)) {
                continue;
            }
            $lastStay = $row['last_stay'] ?? null;
            $entries[] = [
                'place' => $place,
                'last_stay' => $lastStay === null ? null : (string) $lastStay,
                'name' => self::foldForSearch($place->name),
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            if (($a['last_stay'] === null) !== ($b['last_stay'] === null)) {
                return $a['last_stay'] === null ? 1 : -1;
            }

            // strcmp(), not <=>: PHP compares two numeric strings as
            // numbers, and « 10 » must sort before « 2 » as it did in SQL.
            return strcmp((string) $b['last_stay'], (string) $a['last_stay'])
                ?: strcmp($a['name'], $b['name'])
                ?: $a['place']->id <=> $b['place']->id;
        });

        return array_column($entries, 'place');
    }

    /**
     * @param Place[] $places
     * @return Place[]
     */
    private static function byName(array $places): array
    {
        usort($places, static fn(Place $a, Place $b): int => strcmp(
            self::foldForSearch($a->name),
            self::foldForSearch($b->name)
        ) ?: $a->id <=> $b->id);

        return $places;
    }

    /**
     * The search behind the main screen: postal code and city in SQL, and
     * the name and the street address once decrypted.
     *
     * Both are encrypted at rest, so no SQL can look inside them: the
     * places of the archive state asked for are read once, and those the
     * clear columns did not already match are kept when their decrypted
     * name or address contains the term, case and accents folded as
     * `utf8mb4_unicode_ci` folds the clear columns. A unit has tens of
     * places, not tens of thousands, and the search runs when the form is
     * sent, not on every keystroke.
     *
     * Deliberately NOT the booking person or the contacts: those would mean
     * decrypting every camp and every contact of the installation, for a
     * match nobody can index. The placeholder promises only what this
     * returns.
     *
     * @return Place[]
     */
    public function search(string $term, bool $archived = false): array
    {
        $term = trim($term);
        if ($term === '') {
            return $this->findAllVisible($archived);
        }

        $this->carryOverClearColumns();
        $like = LikePattern::contains($term);
        $stmt = $this->pdo->prepare(
            'SELECT p.*, (SELECT MAX(COALESCE(c.end_date, CONCAT(c.year_only, \'-12-31\')))
                            FROM camp_camps c WHERE c.place_id = p.id) AS last_stay,
                    (p.postal_code LIKE ?' . LikePattern::ESCAPE . ' OR p.city LIKE ?' . LikePattern::ESCAPE . ')
                        AS matched_in_clear
               FROM camp_places p
              WHERE p.is_archived = ?'
        );
        $stmt->execute([$like, $like, $archived ? 1 : 0]);

        $needle = self::foldForSearch($term);

        return $this->byLastStayThenName(
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
            static fn(Place $place, array $row): bool => (bool) $row['matched_in_clear']
                || str_contains(self::foldForSearch($place->name), $needle)
                || str_contains(self::foldForSearch($place->address), $needle)
        );
    }

    /**
     * Lower case and without accents, punctuation kept: what
     * `utf8mb4_unicode_ci` ignores in a LIKE, and nothing more — « _ozet »
     * must not find « Mozet » here any more than it does in SQL. The accents
     * go with or without ext-intl (TextNormalizerService::withoutAccents()).
     */
    private static function foldForSearch(?string $value): string
    {
        return TextNormalizerService::withoutAccents(mb_strtolower((string) $value, 'UTF-8'));
    }

    /**
     * @param int[] $ids
     * @return Place[]
     */
    public function findByIds(array $ids): array
    {
        $this->carryOverClearColumns();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM camp_places WHERE id IN ({$placeholders})");
        $stmt->execute($ids);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function create(
        string $name,
        ?string $address,
        ?string $postalCode,
        ?string $city,
        ?string $country,
        ?string $websiteUrl
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO camp_places (
                name_encrypted, address_encrypted, postal_code, city, country, website_url, created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $now = date('Y-m-d H:i:s');
        $stmt->execute([
            $this->encryptName($name), $this->encryptAddress($address), $postalCode, $city, $country, $websiteUrl,
            $now, $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(
        int $id,
        string $name,
        ?string $address,
        ?string $postalCode,
        ?string $city,
        ?string $country,
        ?string $websiteUrl
    ): void {
        $values = [
            $this->encryptName($name), $this->encryptAddress($address), $postalCode, $city, $country, $websiteUrl,
            date('Y-m-d H:i:s'), $id,
        ];

        if (self::$legacyAddressColumnPresent === false) {
            $this->writePlace($values, false);

            return;
        }

        try {
            $this->writePlace($values, true);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, self::LEGACY_ADDRESS_COLUMN)) {
                throw $e;
            }

            self::$legacyAddressColumnPresent = false;
            $this->writePlace($values, false);
        }
    }

    /**
     * The place's own fields, emptying the retired plaintext address in the
     * same statement while that column exists, and the retired plaintext
     * name always (it stays declared). One statement, not two: a chief who
     * CLEARS the address leaves `address_encrypted` NULL, which is what the
     * carry-over reads as « never carried over », and a stale clear address
     * left beside it would be restored by the next pass
     * (RentalBookingRepository::writeBillingIdentity() has the history).
     *
     * @param list<string|int|null> $values
     */
    private function writePlace(array $values, bool $emptyTheRetiredColumn): void
    {
        $this->pdo->prepare(
            'UPDATE camp_places SET name_encrypted = ?, name = NULL, address_encrypted = ?, postal_code = ?,
                    city = ?, country = ?, website_url = ?, updated_at = ?'
            . ($emptyTheRetiredColumn ? ', address = NULL' : '')
            . ' WHERE id = ?'
        )->execute($values);
    }

    private function encryptName(string $name): string
    {
        return $this->encryption->encrypt($name, self::NAME_CONTEXT);
    }

    /**
     * The name of a place from a row that joined `camp_places`: its
     * `name_encrypted` decrypted, otherwise what the retired `name` still
     * holds (a carry-over that failed or was rolled back leaves it there),
     * otherwise ''. Public and static for the queries of this module that
     * join a place to name it (CampRepository, CampsPrivacyRepository):
     * they select both columns and read them here, so that no reader of
     * the name decrypts it under another context or misses a name not yet
     * carried over.
     */
    public static function nameFrom(EncryptionService $encryption, mixed $encrypted, mixed $clear): string
    {
        if ($encrypted !== null && $encrypted !== '') {
            return $encryption->decrypt((string) $encrypted, self::NAME_CONTEXT);
        }

        return is_string($clear) ? $clear : '';
    }

    private function encryptAddress(?string $address): ?string
    {
        return $address !== null && $address !== ''
            ? $this->encryption->encrypt($address, self::ADDRESS_CONTEXT)
            : null;
    }

    /**
     * The address of a `camp_places` row read with `SELECT *`: the
     * encrypted one when there is one, otherwise what the retired column
     * still holds. A carry-over that failed (a lock wait) or was rolled back
     * leaves the address there only; reading it as « no address » would
     * show an empty field on the place's form, and the next save would
     * erase the address for good.
     *
     * @param array<string, mixed> $row
     */
    private function addressOf(array $row): ?string
    {
        $address = $this->decryptAddress($row['address_encrypted'] ?? null);
        if ($address !== null) {
            return $address;
        }

        $clear = $row[self::LEGACY_ADDRESS_COLUMN] ?? null;
        $clear = is_string($clear) ? trim($clear) : '';

        return $clear !== '' ? $clear : null;
    }

    private function decryptAddress(mixed $encrypted): ?string
    {
        return $encrypted !== null && $encrypted !== ''
            ? Support::nullableString($this->encryption->decrypt((string) $encrypted, self::ADDRESS_CONTEXT))
            : null;
    }

    /** Both carry-overs a read of `camp_places` relies on. */
    private function carryOverClearColumns(): void
    {
        $this->carryOverClearAddresses();
        $this->carryOverClearNames();
    }

    /**
     * Encrypts the retired plaintext `camp_places.name`, once per process,
     * emptying each value as it carries it — carryOverClearAddresses()
     * clause for clause, below. The column stays declared (it was NOT NULL
     * without a default, and an undeclared one would refuse every new
     * place), so it is there on every migrated database; should a later
     * release drop it, the probe's « unknown column » ends the carry-over
     * as it does for the address.
     */
    private function carryOverClearNames(): void
    {
        if (self::$clearNamesCarriedOver) {
            return;
        }

        try {
            $rows = $this->pdo->query(
                'SELECT id, name, name_encrypted IS NOT NULL AS stale
                   FROM camp_places WHERE name IS NOT NULL AND name <> \'\''
            );
            if ($rows === false) {
                return;
            }
            $legacy = $rows->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (self::saysTheColumnIsGone($e, self::LEGACY_NAME_COLUMN)) {
                self::$clearNamesCarriedOver = true;
            }

            return;
        }

        try {
            $write = $this->pdo->prepare(
                'UPDATE camp_places
                    SET name_encrypted = ?, name = NULL, updated_at = updated_at
                  WHERE id = ? AND name = ? AND name_encrypted IS NULL'
            );

            // A clear name beside one a save already encrypted is stale:
            // it goes too, so that no name stays in clear on disk — by id,
            // as the SELECT found it, so that a pass with nothing left to do
            // is that one SELECT and writes, and locks, nothing — the flag
            // lives in the process, so every request makes that pass, and an
            // UPDATE over the whole table would lock every place each time.
            $erase = $this->pdo->prepare(
                'UPDATE camp_places SET name = NULL, updated_at = updated_at
                  WHERE id = ? AND name_encrypted IS NOT NULL'
            );

            foreach ($legacy as $row) {
                if ((bool) $row['stale']) {
                    $erase->execute([(int) $row['id']]);

                    continue;
                }
                $clear = (string) $row['name'];
                $write->execute([$this->encryptName($clear), (int) $row['id'], $clear]);
            }
        } catch (\PDOException) {
            return;
        }

        if (!$this->pdo->inTransaction()) {
            self::$clearNamesCarriedOver = true;
        }
    }

    /**
     * Encrypts the retired plaintext `camp_places.address`, once per
     * process, emptying each value as it carries it.
     *
     * It no longer appears in schema.sql, and drops.sql drops it only once
     * it is empty (`DROP EMPTY COLUMN`, issue #1736): an earlier drop would race
     * this carry-over. Row by row, because the ciphertext
     * is PHP's to produce; each UPDATE names the clear value it carries and
     * requires `address_encrypted` to be empty, so a concurrent pass or a
     * chief's save in between turns it into a no-op rather than a revert;
     * `updated_at = updated_at` keeps the timestamp still (a database built
     * by hand with `ON UPDATE CURRENT_TIMESTAMP` would move it otherwise,
     * and GeocodePlacesHandler reads it to discard a stale lookup). A
     * failure records nothing and the next request starts over; nothing
     * here ever throws, because carrying the column over is incidental to
     * what the caller asked for.
     */
    private function carryOverClearAddresses(): void
    {
        if (self::$clearAddressesCarriedOver) {
            return;
        }

        try {
            $rows = $this->pdo->query(
                'SELECT id, address FROM camp_places WHERE address IS NOT NULL AND address <> \'\''
            );
            if ($rows === false) {
                return;
            }
            $legacy = $rows->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, self::LEGACY_ADDRESS_COLUMN)) {
                return;
            }

            // A fresh install, or one already carried over and dropped.
            self::$legacyAddressColumnPresent = false;
            self::$clearAddressesCarriedOver = true;

            return;
        }

        self::$legacyAddressColumnPresent = true;

        try {
            $write = $this->pdo->prepare(
                'UPDATE camp_places
                    SET address_encrypted = ?, address = NULL, updated_at = updated_at
                  WHERE id = ? AND address = ? AND address_encrypted IS NULL'
            );

            foreach ($legacy as $row) {
                $clear = (string) $row['address'];
                $write->execute([$this->encryptAddress(trim($clear)), (int) $row['id'], $clear]);
            }

            // A clear value beside an address a save already wrote is stale
            // by definition — the guard above leaves it alone so as not to
            // revert the save — and nothing reads it: it goes too, so that
            // no address stays in clear on disk.
            $this->pdo->exec(
                'UPDATE camp_places SET address = NULL, updated_at = updated_at
                  WHERE address IS NOT NULL AND address_encrypted IS NOT NULL'
            );
        } catch (\PDOException) {
            // An error naming `address_encrypted` (a half-applied schema)
            // says nothing about the old column: record nothing.
            return;
        }

        // Inside the caller's transaction, a rollback would undo these
        // writes: the flag waits for a pass that is not part of one.
        if (!$this->pdo->inTransaction()) {
            self::$clearAddressesCarriedOver = true;
        }
    }

    /**
     * Does this failure mean THIS column is not there? MySQL answers
     * SQLSTATE 42S22 (« Unknown column »), SQLite « no such column ». The
     * word boundary matters: `address` is a prefix of `address_encrypted`,
     * and `\b` does not match before `_`.
     */
    private static function saysTheColumnIsGone(\PDOException $failure, string $column): bool
    {
        $message = $failure->getMessage();

        $missing = $failure->getCode() === '42S22'
            || stripos($message, 'no such column') !== false
            || stripos($message, 'unknown column') !== false;

        return $missing && preg_match('/\b' . preg_quote($column, '/') . '\b/i', $message) === 1;
    }

    /**
     * Every live place that has a point — what the map shows. Places
     * without coordinates simply do not appear, and the map says so
     * underneath rather than pretending the unit has never camped
     * anywhere else.
     *
     * @return Place[]
     */
    public function findMappable(): array
    {
        $this->carryOverClearColumns();
        $stmt = $this->pdo->prepare(
            'SELECT * FROM camp_places
              WHERE is_archived = 0 AND latitude IS NOT NULL AND longitude IS NOT NULL'
        );
        $stmt->execute();

        // By name, in PHP: the name is encrypted.
        return self::byName(array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    /**
     * The next place worth geocoding: never one whose coordinates a human
     * set or corrected, never one already tried, and oldest first so a
     * backlog drains in a predictable order.
     *
     * Returns ONE, because that is how the one-request-per-second rule of
     * Nominatim's usage policy is expressed in a scheduler that has no
     * rate limiting of its own.
     */
    public function findNextToGeocode(): ?Place
    {
        $this->carryOverClearColumns();
        $stmt = $this->pdo->prepare(
            'SELECT * FROM camp_places
              WHERE coordinates_are_manual = 0
                AND geocoded_at IS NULL
                AND is_archived = 0
              ORDER BY id ASC
              LIMIT 1'
        );
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function countPendingGeocoding(): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM camp_places
              WHERE coordinates_are_manual = 0 AND geocoded_at IS NULL AND is_archived = 0'
        );
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * Records the RESULT of a geocoding attempt, including a failed one —
     * see Core\Geo\GeoPointStore, which owns the rule: the attempt is
     * stamped either way, a failure leaves an existing point alone, and a
     * manually-placed point is never touched.
     *
     * The task passes the place's `updated_at` and `geocoding_revision` as
     * read, so an answer for an address changed while the lookup was in
     * flight is not recorded (#1701, #1911); the return value says whether
     * it was.
     */
    public function recordGeocoding(
        int $id,
        ?float $latitude,
        ?float $longitude,
        \DateTimeImmutable $at,
        ?string $ifUnchangedSince = null,
        ?int $ifRevision = null
    ): bool {
        return $this->points()->recordGeocoding(
            $id,
            $latitude !== null && $longitude !== null ? new GeoPoint($latitude, $longitude) : null,
            $at,
            $ifUnchangedSince,
            $ifRevision
        );
    }

    /**
     * Puts an automatically-geocoded place back in the queue.
     *
     * `geocoded_at` means "we have tried this address", so it has to be
     * cleared when the address itself changes — otherwise a place
     * corrected from "Rue du Tronquoy" to "Rue du Tronquoy 4" keeps the
     * pin the old, vaguer address produced, for ever, and the map quietly
     * shows the wrong field. A hand-placed point stays out of the queue.
     */
    public function clearGeocoding(int $id): void
    {
        $this->points()->forgetGeocoding($id);
    }

    /**
     * The one-off reprise of issue #1491 (public/index.php, gated by the
     * `camps_unplaced_places_requeued` setting): every automatic place whose
     * last geocoding found nothing goes back in the queue once, since an
     * outage used to be stamped exactly like an unknown address — see
     * Core\Geo\GeoPointStore::requeuePointless().
     */
    public function requeuePlacesWithoutPoint(): void
    {
        $this->points()->requeuePointless();
    }

    /**
     * Coordinates a human typed. Sets coordinates_are_manual — from here
     * on, automatic geocoding leaves this place alone, until a human
     * releases the point (releaseCoordinates()).
     */
    public function setManualCoordinates(int $id, ?float $latitude, ?float $longitude): void
    {
        $this->points()->setManual(
            $id,
            $latitude !== null && $longitude !== null ? new GeoPoint($latitude, $longitude) : null,
            new \DateTimeImmutable()
        );
    }

    /**
     * « Réinitialiser » (#1678): the point given back to the address — the
     * lock lifted, the point the form found for the address being saved,
     * or none and the place back in the geocoding queue. See
     * Core\Geo\GeoPointStore::release().
     */
    public function releaseCoordinates(int $id, ?float $latitude, ?float $longitude): void
    {
        $this->points()->release(
            $id,
            $latitude !== null && $longitude !== null ? new GeoPoint($latitude, $longitude) : null,
            new \DateTimeImmutable()
        );
    }

    /**
     * Takes another place's point during a merge, preserving whether a
     * human had placed it: a manual pin that became automatic on the way
     * over would be re-geocoded on the next task run, silently undoing
     * the very correction somebody made.
     */
    public function copyCoordinates(int $id, float $latitude, float $longitude, bool $manual): void
    {
        $this->points()->copy($id, new GeoPoint($latitude, $longitude), $manual, new \DateTimeImmutable());
    }

    /**
     * The four point columns of camp_places, written under the core's
     * manual-lock rule.
     */
    private function points(): GeoPointStore
    {
        return new GeoPointStore($this->pdo, 'camp_places');
    }

    /**
     * Archiving hides a place from every normal screen and from search.
     * Never a deletion: deleting a place would take its stays' history
     * with it, and the history is the module.
     */
    public function archive(int $id, bool $archived): void
    {
        $stmt = $this->pdo->prepare('UPDATE camp_places SET is_archived = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$archived ? 1 : 0, date('Y-m-d H:i:s'), $id]);
    }

    public function saveSummary(int $id, string $summary): void
    {
        // Encrypted, and the retired clear column emptied in the same
        // statement: a place whose summary was written before this column
        // existed loses its clear copy the moment it is regenerated.
        $stmt = $this->pdo->prepare(
            'UPDATE camp_places SET ai_summary_encrypted = ?, ai_summary = NULL, ai_summary_generated_at = ?,
                    ai_summary_is_stale = 0 WHERE id = ?'
        );
        $stmt->execute([
            $this->encryption->encrypt($summary, self::SUMMARY_CONTEXT),
            date('Y-m-d H:i:s'),
            $id,
        ]);
    }

    public function clearSummary(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE camp_places SET ai_summary = NULL, ai_summary_encrypted = NULL, ai_summary_generated_at = NULL,
                    ai_summary_is_stale = 0 WHERE id = ?'
        );
        $stmt->execute([$id]);
    }

    /**
     * Marks a place's summary out of date. Called whenever one of its
     * stays or reviews changes — cheap, idempotent, and the only thing
     * that happens synchronously: the regeneration itself is a daily
     * task, never a web request.
     */
    public function markSummaryStale(int $id): void
    {
        $this->pdo->prepare('UPDATE camp_places SET ai_summary_is_stale = 1 WHERE id = ?')->execute([$id]);
    }

    /**
     * @return Place[]
     */
    public function findStaleSummaries(int $limit): array
    {
        $this->carryOverClearColumns();
        $stmt = $this->pdo->prepare(
            'SELECT * FROM camp_places WHERE ai_summary_is_stale = 1 AND is_archived = 0
              ORDER BY id ASC LIMIT ' . max(1, $limit)
        );
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The summary of a place: `ai_summary_encrypted` decrypted, otherwise
     * what the retired clear `ai_summary` still holds for a summary written
     * before it existed. An unreadable ciphertext reads as no summary — the
     * place is simply summarised again — rather than taking the page down.
     *
     * @param array<string, mixed> $row
     */
    private function summaryOf(array $row): ?string
    {
        $encrypted = $row['ai_summary_encrypted'] ?? null;
        if ($encrypted === null) {
            return Support::nullableString($row['ai_summary'] ?? null);
        }

        try {
            return Support::nullableString($this->encryption->decrypt((string) $encrypted, self::SUMMARY_CONTEXT));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Place
    {
        return new Place(
            id: (int) $row['id'],
            name: self::nameFrom(
                $this->encryption,
                $row['name_encrypted'] ?? null,
                $row[self::LEGACY_NAME_COLUMN] ?? null
            ),
            address: $this->addressOf($row),
            postalCode: Support::nullableString($row['postal_code']),
            city: Support::nullableString($row['city']),
            country: Support::nullableString($row['country']),
            websiteUrl: Support::nullableString($row['website_url']),
            isArchived: (bool) $row['is_archived'],
            latitude: $row['latitude'] !== null ? (float) $row['latitude'] : null,
            longitude: $row['longitude'] !== null ? (float) $row['longitude'] : null,
            coordinatesAreManual: (bool) ($row['coordinates_are_manual'] ?? false),
            geocodedAt: Support::nullableString($row['geocoded_at'] ?? null),
            aiSummary: $this->summaryOf($row),
            aiSummaryGeneratedAt: Support::nullableString($row['ai_summary_generated_at'] ?? null),
            aiSummaryIsStale: (bool) ($row['ai_summary_is_stale'] ?? false),
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
            geocodingRevision: (int) ($row['geocoding_revision'] ?? 0),
        );
    }
}
