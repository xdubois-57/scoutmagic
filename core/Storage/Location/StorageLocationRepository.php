<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location;

use Core\Security\EncryptionService;
use Core\Storage\Location\Config\LocationConfig;

/**
 * The `storage_locations` table.
 *
 * Two things are true of this class and of nothing else in the codebase,
 * and both are deliberate:
 *
 * - **It is the only reader of the secret.** {@see getSecret()} decrypts;
 *   {@see StorageLocation} carries `secretConfigured` and nothing more.
 *   A DTO that could hold a credential is a credential that reaches a
 *   template, a JSON body or a support package the first time somebody
 *   dumps an object while debugging.
 * - **It is where the uniqueness of the default is enforced**, in
 *   {@see setDefault()}, inside a transaction. A `CHECK` or a trigger for
 *   « at most one TRUE row » has no clean, portable expression in this
 *   schema style, and two defaults — or none — is a state a read must
 *   never observe.
 */
class StorageLocationRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * @return list<StorageLocation>
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM storage_locations ORDER BY id ASC');
        if ($stmt === false) {
            return [];
        }

        return array_values(array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function findById(int $id): ?StorageLocation
    {
        $stmt = $this->pdo->prepare('SELECT * FROM storage_locations WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * The location and its stored secret as ciphertext, from ONE read of
     * the row (#1542 review). The ciphertext is the version a blank-secret
     * save checked its destination against: {@see update()} writes only
     * while the row still holds it, and {@see decryptSecret()} turns it
     * into the secret a probe may use, never a newer one.
     *
     * @return array{0: StorageLocation, 1: ?string}|null
     */
    public function findWithSecretCiphertext(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM storage_locations WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [$this->hydrate($row), self::ciphertextOf($row['secret_encrypted'] ?? null)];
    }

    /**
     * @throws \Core\Security\DecryptionException when this build cannot read it
     */
    public function decryptSecret(#[\SensitiveParameter] string $ciphertext): string
    {
        return $this->encryption->decrypt($ciphertext, 'storage_locations.secret');
    }

    public function findByLabel(string $label): ?StorageLocation
    {
        $stmt = $this->pdo->prepare('SELECT * FROM storage_locations WHERE label = ?');
        $stmt->execute([$label]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * The decrypted secret, for {@see Backend\StorageBackendFactory} only —
     * never exposed on the DTO, which carries `secretConfigured: bool`.
     *
     * **Throws when the row will not decrypt**, and that is the point:
     * the factory builds a backend that is about to act on real data, so
     * a secret this build cannot read has to stop it rather than be
     * quietly read as « none configured ». A screen that merely DISPLAYS
     * the record wants the opposite answer and asks
     * {@see getSecretForDisplay()} for it.
     *
     * @throws \Core\Security\DecryptionException when the stored secret
     *         cannot be decrypted with this build's master key
     */
    public function getSecret(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT secret_encrypted FROM storage_locations WHERE id = ?');
        $stmt->execute([$id]);
        // Read as a row rather than through fetchColumn(): a BLOB comes
        // back as a stream resource on some drivers and as a string on
        // others, and fetchColumn()'s declared `string|false` hides the
        // first case from static analysis — which is how the resource
        // branch below reads as dead code while being the one that runs.
        $row = $stmt->fetch(\PDO::FETCH_NUM);
        $encrypted = self::ciphertextOf(is_array($row) ? ($row[0] ?? null) : null);

        return $encrypted === null ? null : $this->encryption->decrypt($encrypted, 'storage_locations.secret');
    }

    /** A BLOB column as a string, or null for none. */
    private static function ciphertextOf(mixed $value): ?string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The same secret, but « unreadable » answers as « not there ».
     *
     * **A configuration screen must open even when the row is beyond
     * repair — especially then.** A master key replaced without
     * re-encrypting, a row written by a newer build: the record stops
     * decrypting, and the only screens carrying « Déraccorder », the one
     * action that clears it, are the ones that would have to render it.
     * Letting {@see \Core\Security\DecryptionException} out of a page
     * context turns those into a 500 — {@see \Core\Http\FrontController}
     * classifies `\PDOException` and rethrows everything else — so the
     * screen somebody opened to fix the location is the screen the broken
     * location takes down.
     *
     * Null rather than an exception puts the tolerance where
     * {@see Config\GoogleDriveSecret::fromStorage()} already promises it:
     * that method is documented never to throw for exactly this case, and
     * it could not keep the promise, because the decrypt happens here, one
     * frame before it is reached.
     *
     * Never for a backend about to move bytes. {@see getSecret()} is that
     * caller, and it still throws.
     */
    public function getSecretForDisplay(int $id): ?string
    {
        try {
            return $this->getSecret($id);
        } catch (\Core\Security\DecryptionException) {
            return null;
        }
    }

    /**
     * The very first location ever created — any type, any caller —
     * becomes the default automatically. Every later one starts non-default
     * until an administrator explicitly promotes it.
     */
    public function create(
        StorageLocationType $type,
        string $label,
        LocationConfig $config,
        ?string $secret
    ): int {
        // Counted and inserted in one transaction, and the count takes a
        // WRITE lock. Two callers creating different locations on an
        // empty installation would otherwise both see zero rows and both
        // insert `is_default = 1` — the UNIQUE index on the label does
        // not catch it, because their labels differ, and two defaults is
        // a state every read of this table is written never to see.
        //
        // A transaction alone would not be enough either: under
        // REPEATABLE READ a plain SELECT reads a snapshot and takes no
        // lock at all, so both would still count zero and both insert.
        // `FOR UPDATE` fixes that, but NOT by making the second caller
        // queue behind the first — that reading is wrong and was believed
        // here once. On an empty table the clause takes a gap lock on the
        // supremum, and gap locks are purely inhibitive: two transactions
        // hold the same one quite happily. What they inhibit is the
        // INSERT, whose insert-intention lock DOES conflict with the
        // other's gap lock. So the two collide at the insert and InnoDB
        // resolves it — a deadlock (1213), or a lock-wait timeout (1205)
        // — instead of letting both write a default.
        //
        // Which means the loser here dies rather than losing gracefully,
        // and StorageLocationService::ensureDefaultExists() is where that
        // is turned back into « adopt what the winner created ». Its list
        // of race outcomes and this comment have to stay in agreement.
        //
        // SQLite, which some of the tests run on, has no `FOR UPDATE` and
        // needs none — it serialises writers itself — so the clause is
        // added only for the engines that have it.
        $this->pdo->beginTransaction();
        try {
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM storage_locations' . $this->forUpdate());
            $count->execute();
            $isFirst = (int) $count->fetchColumn() === 0;

            $stmt = $this->pdo->prepare(
                'INSERT INTO storage_locations (type, label, is_default, config, secret_encrypted, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $type->value,
                $label,
                $isFirst ? 1 : 0,
                self::encodeConfig($config),
                $secret !== null && $secret !== ''
                    ? $this->encryption->encrypt($secret, 'storage_locations.secret')
                    : null,
                date('Y-m-d H:i:s'),
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();

            return $id;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * $secret null or empty keeps the existing one unchanged — the « leave
     * blank to keep » convention every credential field in this codebase
     * uses, and the reason an administrator can correct a bucket name
     * without re-typing a key they do not have in front of them.
     *
     * With $guarded, a kept secret is kept only while the row still holds
     * $seenCiphertext (#1542 review): another save that moved the location
     * to a new server wrote a new secret, and this one, checked against
     * the old row, must not pair its destination with that secret. Returns
     * false, writing nothing, when the row changed in between.
     */
    public function update(
        int $id,
        string $label,
        LocationConfig $config,
        ?string $secret,
        bool $guarded = false,
        ?string $seenCiphertext = null
    ): bool {
        if ($secret !== null && $secret !== '') {
            // Saving is the administrator having looked at the location,
            // which is all a restore's note asks for (#832).
            $stmt = $this->pdo->prepare(
                'UPDATE storage_locations SET label = ?, config = ?, secret_encrypted = ?, reconciliation_note = NULL
                 WHERE id = ?'
            );
            $stmt->execute([
                $label,
                self::encodeConfig($config),
                $this->encryption->encrypt($secret, 'storage_locations.secret'),
                $id,
            ]);

            return true;
        }

        if (!$guarded) {
            $stmt = $this->pdo->prepare(
                'UPDATE storage_locations SET label = ?, config = ?, reconciliation_note = NULL WHERE id = ?'
            );
            $stmt->execute([$label, self::encodeConfig($config), $id]);

            return true;
        }

        $unchanged = $seenCiphertext === null ? 'secret_encrypted IS NULL' : 'secret_encrypted = ?';
        $guard = $seenCiphertext === null ? [] : [$seenCiphertext];
        $stmt = $this->pdo->prepare(
            'UPDATE storage_locations SET label = ?, config = ?, reconciliation_note = NULL
              WHERE id = ? AND ' . $unchanged
        );
        $stmt->execute([$label, self::encodeConfig($config), $id, ...$guard]);
        if ($stmt->rowCount() > 0) {
            return true;
        }
        // MySQL counts changed rows, not matched ones: a save that changes
        // nothing reports 0 too. Still holding the secret seen means that.
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM storage_locations WHERE id = ? AND ' . $unchanged);
        $check->execute([$id, ...$guard]);

        return (int) $check->fetchColumn() > 0;
    }

    /**
     * The configuration alone — no label, no secret, and the restore's
     * note left where it is: for what the site itself learns about a
     * location, never for an administrator's save.
     */
    /**
     * Replaces the config of $id with $new only if the stored config still
     * reads as $seen — so a write built from a snapshot taken before a slow
     * network call never undoes a reconnection, a new folder or new
     * credentials saved meanwhile. The UPDATE matches the stored text
     * itself, which closes the window between the read and the write.
     * Returns whether the row was replaced.
     */
    public function replaceConfigIfUnchanged(int $id, LocationConfig $seen, LocationConfig $new): bool
    {
        $stmt = $this->pdo->prepare('SELECT type, config FROM storage_locations WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }
        $type = StorageLocationType::tryFrom((string) $row['type']);
        $stored = (string) ($row['config'] ?? '{}');
        $raw = json_decode($stored, true);
        if ($type === null || $type->configFromArray(is_array($raw) ? $raw : [])->toArray() !== $seen->toArray()) {
            return false;
        }

        $update = $this->pdo->prepare('UPDATE storage_locations SET config = ? WHERE id = ? AND config = ?');
        $update->execute([self::encodeConfig($new), $id, $stored]);

        return $update->rowCount() > 0;
    }

    /**
     * Promotes $id to the sole default, demoting whichever held it before
     * — in a transaction, so a read in between never observes zero or two.
     */
    public function setDefault(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE storage_locations SET is_default = 0')->execute();
            $stmt = $this->pdo->prepare('UPDATE storage_locations SET is_default = 1 WHERE id = ?');
            $stmt->execute([$id]);

            // Promoted nothing, having demoted everything. An id that
            // matches no row would otherwise leave the installation with
            // ZERO defaults — the other half of the state this
            // transaction exists to prevent, and the easier one to miss
            // because the statement itself succeeds.
            if ($stmt->rowCount() === 0 && $this->findByIdWithin($id) === null) {
                throw new StorageLocationException(
                    'Cet emplacement de stockage n\'existe plus — la page a peut-être été rouverte après sa '
                        . 'suppression.'
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Does this row exist, read inside the open transaction?
     *
     * `rowCount()` alone cannot answer: MySQL reports zero affected rows
     * for an UPDATE that matched a row already holding the value, so a
     * re-promotion of the current default is indistinguishable from an id
     * that matches nothing.
     */
    private function findByIdWithin(int $id): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM storage_locations WHERE id = ?');
        $stmt->execute([$id]);
        $found = $stmt->fetchColumn();

        return $found === false ? null : (int) $found;
    }

    /**
     * The current default, falling back to the first created when none is
     * flagged — never null while at least one location exists.
     */
    public function findDefault(): ?StorageLocation
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM storage_locations WHERE is_default = 1 ORDER BY id ASC LIMIT 1'
        );
        $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
        if ($row !== false) {
            return $this->hydrate($row);
        }

        $stmt = $this->pdo->query('SELECT * FROM storage_locations ORDER BY id ASC LIMIT 1');
        $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Removes a location and, when it was the default, hands that flag to
     * the survivor that was already going to receive the files anyway.
     *
     * **Deleting the default used to leave the table with none**, which is
     * half of the state this class exists to keep unobservable (see the
     * docblock above) and the half that is easy to miss, because nothing
     * breaks: {@see findDefault()} falls back to the lowest id, so
     * consumers keep writing somewhere sensible and
     * {@see StorageLocationService::ensureDefaultExists()} sees a non-null
     * answer and repairs nothing. What an administrator saw was a
     * configuration page where NO location is marked « Défaut » while new
     * albums quietly landed on one of them.
     *
     * The successor is the lowest id — **the same row `findDefault()` was
     * already resolving to**. So this promotion decides nothing on the
     * administrator's behalf that was not already decided; it only makes
     * the recorded flag agree with where the bytes actually go. That is
     * also why the deletion is not simply refused: refusing would forbid
     * an operation that is safe, to protect an invariant that costs one
     * UPDATE to keep.
     *
     * Deleting the last location leaves the table empty, and that is a
     * legitimate state: `ensureDefaultExists()` recreates the default on
     * the next request, exactly as on a fresh install.
     */
    public function delete(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $wasDefault = $this->isDefaultWithin($id);

            $stmt = $this->pdo->prepare('DELETE FROM storage_locations WHERE id = ?');
            $stmt->execute([$id]);

            if ($wasDefault) {
                // The derived table is not decoration: this UPDATE reads
                // the table it writes, which MySQL 8 refuses (error 1093)
                // unless the subquery is wrapped. MariaDB accepts both
                // spellings, so the stricter one is the one written.
                $this->pdo->prepare(
                    'UPDATE storage_locations SET is_default = 1
                     WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM storage_locations) AS successor)'
                )->execute();
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * Whether this row carries the default flag — read inside the open
     * transaction, and **locked**.
     *
     * A plain `SELECT` would not do, for the reason {@see create()}'s own
     * docblock gives: under REPEATABLE READ it reads a snapshot and takes
     * no lock, so a concurrent transaction could delete or re-flag this
     * row between the read and the promotion that depends on it. Two
     * concurrent deletions could then agree that neither needs to promote
     * anybody, and leave the table with no default at all — the very state
     * this class exists to keep unobservable.
     *
     * {@see setDefault()}'s own read needs no such clause: it runs after
     * that method's blanket `UPDATE … SET is_default = 0`, which has
     * already taken an exclusive lock on every row of the table in the
     * same transaction. This one has no preceding write to inherit from.
     */
    private function isDefaultWithin(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT is_default FROM storage_locations WHERE id = ?' . $this->forUpdate()
        );
        $stmt->execute([$id]);
        $flag = $stmt->fetchColumn();

        return $flag !== false && (int) $flag === 1;
    }

    /**
     * ` FOR UPDATE`, or nothing on SQLite.
     *
     * SQLite has no such clause and needs none — it serialises writers
     * itself. Every other engine this runs on needs it wherever a read
     * decides what a later write in the same transaction will do.
     */
    private function forUpdate(): string
    {
        return $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }

    public function recordCheckResult(int $id, bool $ok, ?string $error): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE storage_locations SET last_checked_at = ?, last_check_ok = ?, last_check_error = ? WHERE id = ?'
        );
        $stmt->execute([date('Y-m-d H:i:s'), $ok ? 1 : 0, $error, $id]);
    }

    /**
     * Refuses rather than substituting `{}`.
     *
     * An empty record does not read as « this failed to encode »; it
     * reads as a location configured with nothing, which resolves to the
     * default folder for a local one and loses the endpoint and the
     * bucket for an object store. Silently writing it turns an encoding
     * failure into a location pointing somewhere else entirely.
     *
     * @throws \JsonException
     */
    private static function encodeConfig(LocationConfig $config): string
    {
        return json_encode(
            $config->toArray(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): StorageLocation
    {
        $type = StorageLocationType::tryFrom((string) $row['type']);
        if ($type === null) {
            // A row written by a newer version of the site, read by an
            // older one. Refusing is the honest answer: pretending it is a
            // local folder would point a consumer at the wrong disk.
            throw new StorageLocationException(sprintf(
                "L'emplacement « %s » utilise un type de stockage que cette version du site ne connaît pas.",
                (string) $row['label']
            ));
        }

        $raw = json_decode((string) ($row['config'] ?? '{}'), true);

        return new StorageLocation(
            id: (int) $row['id'],
            type: $type,
            label: (string) $row['label'],
            isDefault: (bool) $row['is_default'],
            config: $type->configFromArray(is_array($raw) ? $raw : []),
            secretConfigured: $row['secret_encrypted'] !== null,
            lastCheckedAt: $row['last_checked_at'] !== null ? (string) $row['last_checked_at'] : null,
            lastCheckOk: $row['last_check_ok'] !== null ? (bool) $row['last_check_ok'] : null,
            lastCheckError: $row['last_check_error'] !== null ? (string) $row['last_check_error'] : null,
            createdAt: (string) $row['created_at'],
            reconciliationNote: isset($row['reconciliation_note']) ? (string) $row['reconciliation_note'] : null
        );
    }
}
