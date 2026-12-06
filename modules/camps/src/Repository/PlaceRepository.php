<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Repository;

use Core\Geo\GeoPoint;
use Core\Geo\GeoPointStore;
use Core\Security\EncryptionService;
use Core\Service\TextNormalizerService;
use Modules\Camps\Support;

/**
 * camp_places. Every column is in clear but one: the street address, which
 * can be a private person's home (a field behind a farm, a family's
 * garden) and is therefore personal data, encrypted at rest under
 * ADDRESS_CONTEXT and decrypted only here (see schema.sql). Name, postal
 * code and city stay in clear and are filtered in SQL; the address is
 * matched after decryption (search()).
 *
 * The address used to be a clear `address VARCHAR(255)`. An upgraded
 * installation still carries that column, and carryOverClearAddresses()
 * encrypts and empties it on the first read — the same carry-over as
 * `Modules\Rental\Repository\RentalBookingRepository::adoptLegacyCountryColumn()`,
 * whose docblock explains each clause.
 */
class PlaceRepository
{
    private const ADDRESS_CONTEXT = 'camp_places.address';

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

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    public function findById(int $id): ?Place
    {
        $this->carryOverClearAddresses();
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
        $this->carryOverClearAddresses();
        $stmt = $this->pdo->prepare(
            'SELECT p.*, (SELECT MAX(COALESCE(c.end_date, CONCAT(c.year_only, \'-12-31\')))
                            FROM camp_camps c WHERE c.place_id = p.id) AS last_stay
               FROM camp_places p
              WHERE p.is_archived = ?
              ORDER BY last_stay IS NULL, last_stay DESC, p.name ASC'
        );
        $stmt->execute([$archived ? 1 : 0]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The search behind the main screen: name, postal code and city in
     * SQL, and the street address once decrypted.
     *
     * The address is encrypted at rest, so no SQL can look inside it: the
     * places of the archive state asked for are read once, and those the
     * clear columns did not already match are kept when their decrypted
     * address contains the term, case and accents folded as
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

        $this->carryOverClearAddresses();
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
        $stmt = $this->pdo->prepare(
            'SELECT p.*, (SELECT MAX(COALESCE(c.end_date, CONCAT(c.year_only, \'-12-31\')))
                            FROM camp_camps c WHERE c.place_id = p.id) AS last_stay,
                    (p.name LIKE ? OR p.postal_code LIKE ? OR p.city LIKE ?) AS matched_in_clear
               FROM camp_places p
              WHERE p.is_archived = ?
              ORDER BY last_stay IS NULL, last_stay DESC, p.name ASC'
        );
        $stmt->execute([$like, $like, $like, $archived ? 1 : 0]);

        $needle = self::foldForSearch($term);
        $found = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $place = $this->hydrate($row);
            if (
                (bool) $row['matched_in_clear']
                || str_contains(self::foldForSearch($place->address), $needle)
            ) {
                $found[] = $place;
            }
        }

        return $found;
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
        $this->carryOverClearAddresses();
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
                name, address_encrypted, postal_code, city, country, website_url, created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $now = date('Y-m-d H:i:s');
        $stmt->execute([$name, $this->encryptAddress($address), $postalCode, $city, $country, $websiteUrl, $now, $now]);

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
            $name, $this->encryptAddress($address), $postalCode, $city, $country, $websiteUrl,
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
     * same statement while that column exists. One statement, not two: a
     * chief who CLEARS the address leaves `address_encrypted` NULL, which
     * is what the carry-over reads as « never carried over », and a stale
     * clear address left beside it would be restored by the next pass
     * (RentalBookingRepository::writeBillingIdentity() has the history).
     *
     * @param list<string|int|null> $values
     */
    private function writePlace(array $values, bool $emptyTheRetiredColumn): void
    {
        $this->pdo->prepare(
            'UPDATE camp_places SET name = ?, address_encrypted = ?, postal_code = ?, city = ?, country = ?,
                    website_url = ?, updated_at = ?'
            . ($emptyTheRetiredColumn ? ', address = NULL' : '')
            . ' WHERE id = ?'
        )->execute($values);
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

    /**
     * Encrypts the retired plaintext `camp_places.address`, once per
     * process, emptying each value as it carries it.
     *
     * It no longer appears in schema.sql, so MigrationRunner leaves the
     * column alone, and drops.sql does not drop it either: doing both in one
     * release would race this carry-over. Row by row, because the ciphertext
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
        $this->carryOverClearAddresses();
        $stmt = $this->pdo->prepare(
            'SELECT * FROM camp_places
              WHERE is_archived = 0 AND latitude IS NOT NULL AND longitude IS NOT NULL
              ORDER BY name ASC'
        );
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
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
        $this->carryOverClearAddresses();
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
     * The task passes the place's `updated_at` as read, so an answer for an
     * address changed while the lookup was in flight is not recorded (#1701);
     * the return value says whether it was.
     */
    public function recordGeocoding(
        int $id,
        ?float $latitude,
        ?float $longitude,
        \DateTimeImmutable $at,
        ?string $ifUnchangedSince = null
    ): bool {
        return $this->points()->recordGeocoding(
            $id,
            $latitude !== null && $longitude !== null ? new GeoPoint($latitude, $longitude) : null,
            $at,
            $ifUnchangedSince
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
        $stmt = $this->pdo->prepare(
            'UPDATE camp_places SET ai_summary = ?, ai_summary_generated_at = ?, ai_summary_is_stale = 0 WHERE id = ?'
        );
        $stmt->execute([$summary, date('Y-m-d H:i:s'), $id]);
    }

    public function clearSummary(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE camp_places SET ai_summary = NULL, ai_summary_generated_at = NULL, ai_summary_is_stale = 0 WHERE '
                . 'id = ?'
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
        $this->carryOverClearAddresses();
        $stmt = $this->pdo->prepare(
            'SELECT * FROM camp_places WHERE ai_summary_is_stale = 1 AND is_archived = 0
              ORDER BY id ASC LIMIT ' . max(1, $limit)
        );
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Place
    {
        return new Place(
            id: (int) $row['id'],
            name: (string) $row['name'],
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
            aiSummary: Support::nullableString($row['ai_summary'] ?? null),
            aiSummaryGeneratedAt: Support::nullableString($row['ai_summary_generated_at'] ?? null),
            aiSummaryIsStale: (bool) ($row['ai_summary_is_stale'] ?? false),
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
        );
    }
}
