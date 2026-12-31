<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Service\TextNormalizerService;

use Core\Service\DateInput;

class UserAccountRepository
{

    /**
     * The value every write of `sessions_valid_from` stores — a SQL
     * expression taking the new stamp twice. **A revocation stamp never moves
     * back**: an account's stamp is the latest of every revocation written for
     * it, so a write dated earlier cannot lower a stamp that a « Déconnecter
     * partout » dated further ahead (see endingStamp()), and with it let a
     * session that stamp had revoked read as valid again (review of #1374).
     * Portable CASE, not GREATEST(): SQLite has no such function.
     */
    private const LATEST_STAMP =
        'CASE WHEN sessions_valid_from IS NOT NULL AND sessions_valid_from > ? THEN sessions_valid_from ELSE ? END';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Find a user account by email.
     * Uses blind index for lookup, decrypts email to verify exact match.
     */
    public function findByEmail(string $email): ?UserAccount
    {
        $blindIndex = $this->encryption->blindIndex(strtolower($email), 'email');

        $stmt = $this->pdo->prepare(
            'SELECT * FROM user_accounts WHERE email_blind_index = ?'
        );
        $stmt->execute([$blindIndex]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        $decryptedEmail = $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email');

        // Verify exact match (blind index collisions are theoretically possible)
        if (strtolower($decryptedEmail) !== strtolower($email)) {
            return null;
        }

        return $this->hydrate($row, $decryptedEmail);
    }

    /**
     * Find a user account by ID.
     */
    public function findById(int $id): ?UserAccount
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM user_accounts WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        $decryptedEmail = $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email');

        return $this->hydrate($row, $decryptedEmail);
    }

    /**
     * First and last name for a batch of account ids, in one query.
     *
     * Exists so a page listing many accounts (a group feed signs every
     * post with its author's real name) resolves them all at once instead
     * of one findById() per row. Returns only the two name fields — never
     * the email — and decrypts here, inside the Repository, like every
     * other encrypted read (SECURITY.md §5). An id with no account is
     * simply absent from the result.
     *
     * @param int[] $ids
     * @return array<int, array{first_name: ?string, last_name: ?string}>
     */
    public function findNamesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, first_name_encrypted, last_name_encrypted FROM user_accounts WHERE id IN ({$placeholders})"
        );
        $stmt->execute($ids);

        $names = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['id']] = [
                'first_name' => $row['first_name_encrypted'] !== null
                    ? $this->encryption->decrypt($row['first_name_encrypted'], 'user_accounts.first_name') : null,
                'last_name' => $row['last_name_encrypted'] !== null
                    ? $this->encryption->decrypt($row['last_name_encrypted'], 'user_accounts.last_name') : null,
            ];
        }

        return $names;
    }

    /**
     * The email blind index of each of these accounts — the batched twin
     * of findByBlindIndex() read the other way round, and the join key
     * between an account and the member_years rows that share its address
     * (Core\Import\MemberYearRepository::findMemberIdsByEmailBlindIndexes()).
     *
     * A blind index, never an address: nothing on this path decrypts an
     * email, exactly as Core\Security\RoleResolver and
     * Modules\Groups\Service\GroupRecipientResolver already avoid doing.
     * Batched because the caller has a whole page of authors at once and
     * one query per author is the N+1 those callers exist to avoid.
     *
     * @param int[] $ids
     * @return array<int, string> account id => email blind index
     */
    public function findEmailBlindIndexesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, email_blind_index FROM user_accounts WHERE id IN ({$placeholders})"
        );
        $stmt->execute($ids);

        $indexes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $indexes[(int) $row['id']] = (string) $row['email_blind_index'];
        }

        return $indexes;
    }

    /**
     * The account behind each of these blind indexes — the batched twin of
     * findByBlindIndex(), for a caller holding a set of them rather than
     * one. Ids only: a caller that also needs the names asks
     * findNamesByIds() for exactly the ids this returned.
     *
     * @param string[] $blindIndexes
     * @return array<string, int> blind index => account id
     */
    public function findIdsByBlindIndexes(array $blindIndexes): array
    {
        $blindIndexes = array_values(array_unique(array_filter(
            $blindIndexes,
            static fn(string $i): bool => $i !== ''
        )));
        if ($blindIndexes === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($blindIndexes), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, email_blind_index FROM user_accounts WHERE email_blind_index IN ({$placeholders})"
        );
        $stmt->execute($blindIndexes);

        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $ids[(string) $row['email_blind_index']] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * The ids among $ids whose account is active — the ones a notification
     * can still reach (dispatch() drops a deactivated account silently), in
     * the order given.
     *
     * @param int[] $ids
     * @return list<int>
     */
    public function findActiveIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id FROM user_accounts WHERE id IN ({$placeholders}) AND is_active = 1");
        $stmt->execute($ids);
        $active = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        return array_values(array_filter($ids, static fn(int $id): bool => in_array($id, $active, true)));
    }

    /**
     * Find the first super-admin account (by id), for system-generated
     * alerts that need a human to notify but have no more specific
     * recipient (e.g. a scheduled task failure — see Core\Scheduler\TaskContext).
     */
    /**
     * Every account id — the broad candidate list for a notification
     * type whose audience is "every identified member" (e.g. a new
     * calendar event). dispatch() itself re-checks each recipient's
     * current role against the type's role_min, so passing every account
     * here is safe: recipients below the floor are silently dropped.
     *
     * @return int[]
     */
    public function findAllIds(): array
    {
        $stmt = $this->pdo->query('SELECT id FROM user_accounts ORDER BY id ASC');
        \assert($stmt !== false);

        return array_map(static fn(array $row) => (int) $row['id'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Everyone who sees every section: the cadres of the years concerned,
     * and the super-administrators — by the Desk address of each cadre's
     * record ONLY.
     *
     * Not who is NOTIFIED (#2015): a cadre who signs in by a confirmed
     * secondary address is missing here. A notification asks
     * Core\Member\SectionAccountRepository::cadreAccountIds(). This list is
     * for a direct business e-mail sent to the Desk record's addresses
     * (the SOS admin alert), which keeps its recipients.
     *
     * @param int[] $scoutYearIds
     * @param list<string> $roles the confirmed function roles that count as "sees everything"
     * @return int[]
     */
    public function findStaffAndSuperAdminIds(array $scoutYearIds, array $roles = ['chief', 'admin']): array
    {
        $ids = [];

        if ($scoutYearIds !== [] && $roles !== []) {
            $placeholders = implode(',', array_fill(0, count($scoutYearIds), '?'));
            $rolePlaceholders = implode(',', array_fill(0, count($roles), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT DISTINCT ua.id
                 FROM user_accounts ua
                 JOIN member_years my ON my.email_blind_index = ua.email_blind_index
                 JOIN member_functions mf ON mf.member_year_id = my.id
                 JOIN functions f ON f.id = mf.function_id
                 WHERE my.scout_year_id IN ({$placeholders})
                   AND my.is_active = 1
                   AND ua.is_active = 1
                   AND f.role IN ({$rolePlaceholders})"
            );
            $stmt->execute([...array_map('intval', $scoutYearIds), ...$roles]);
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        }

        // Active accounts only, in both halves (issue #1537): a deactivated
        // account cannot log in, and must not go on being told about the unit.
        $superAdmins = $this->pdo->query('SELECT id FROM user_accounts WHERE is_super_admin = 1 AND is_active = 1');
        \assert($superAdmins !== false);

        return array_values(array_unique([
            ...$ids,
            ...array_map(static fn (array $row): int => (int) $row['id'], $superAdmins->fetchAll(\PDO::FETCH_ASSOC)),
        ]));
    }

    public function findFirstSuperAdmin(): ?UserAccount
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM user_accounts WHERE is_super_admin = 1 ORDER BY id ASC LIMIT 1'
        );
        $row = $stmt !== false ? $stmt->fetch() : false;

        if ($row === false) {
            return null;
        }

        $decryptedEmail = $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email');

        return $this->hydrate($row, $decryptedEmail);
    }

    /**
     * Every account carrying is_super_admin, oldest first — the list
     * Configuration > Comptes superadmin shows.
     *
     * Returns UserAccount objects, so the address is decrypted here in
     * the Repository like every other encrypted read (SECURITY.md §5),
     * and the page gets created_at alongside because it is one of the
     * four things it displays.
     *
     * @return array<int, array{account: UserAccount, created_at: ?string}>
     */
    public function findSuperAdmins(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM user_accounts WHERE is_super_admin = 1 ORDER BY id ASC'
        );
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];

        $accounts = [];
        foreach ($rows as $row) {
            $accounts[] = [
                'account' => $this->hydrate(
                    $row,
                    $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email')
                ),
                'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
            ];
        }

        return $accounts;
    }

    /**
     * The active accounts whose name or address contains $query, accents
     * and case aside — for a superadmin who picks somebody's account (issue
     * #2201). Every column searched is encrypted, so all of them are read
     * and decrypted here: a unit's few hundred accounts, on a typed search.
     *
     * @return list<UserAccount> by name, at most $limit
     */
    public function searchActive(string $query, int $limit): array
    {
        // placeKey(), not fold(): fold() keeps a-z only, and a name written
        // in another alphabet would never be found.
        $needle = TextNormalizerService::placeKey($query);
        if ($needle === '') {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT * FROM user_accounts WHERE is_active = 1');
        $stmt->execute();

        $found = [];
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $account = $this->hydrate(
                $row,
                $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email')
            );
            $name = $account->firstName . ' ' . $account->lastName . ' ' . $account->firstName;
            if (str_contains(TextNormalizerService::placeKey($name . ' ' . $account->email), $needle)) {
                $found[] = $account;
            }
        }
        $order = static fn (UserAccount $account): array => [
            TextNormalizerService::placeKey($account->lastName . ' ' . $account->firstName),
            $account->email,
        ];
        usort($found, static fn (UserAccount $a, UserAccount $b): int => $order($a) <=> $order($b));

        return array_slice($found, 0, $limit);
    }

    /**
     * How many super admins can actually administer the site right now —
     * `is_super_admin` AND `is_active` — ignoring $exceptId.
     *
     * This is the question behind "you cannot remove the last super
     * admin": what matters is not how many rows carry the flag but how
     * many of them can still get in. A deactivated super admin is refused
     * by every login path, so counting one would let the site be left
     * with no usable administrative access at all — which is precisely
     * the situation the refusal exists to prevent.
     */
    public function countUsableSuperAdminsExcept(int $exceptId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM user_accounts WHERE is_super_admin = 1 AND is_active = 1 AND id <> ?'
        );
        $stmt->execute([$exceptId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Set the flag on an existing account. Idempotent: an account that
     * already carries it is simply left carrying it, which is what makes
     * "add an address that is already a super admin" produce no duplicate
     * rather than an error.
     */
    public function grantSuperAdmin(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * Clear the flag — the flag ONLY, never the row. user_accounts holds
     * the password, the passkeys and the notification preferences, and is
     * referenced by event_log, scheduled_actions and files.created_by
     * among others: a chef d'unité who keeps a legitimate Desk access
     * must not lose their credentials because someone withdrew a
     * superadmin right they also happened to have.
     */
    public function revokeSuperAdmin(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE user_accounts SET is_super_admin = 0 WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * Whether at least one account's address opens with this repository's
     * keys — how `/setup` tells this site's database from another's (issue
     * #2138). The address itself goes nowhere.
     */
    public function holdsAnAddressTheseKeysOpen(): bool
    {
        $stmt = $this->pdo->query('SELECT email_encrypted FROM user_accounts');
        while ($stmt !== false && ($email = $stmt->fetchColumn()) !== false) {
            try {
                $this->encryption->decrypt((string) $email, 'user_accounts.email');
                $stmt->closeCursor();

                return true;
            } catch (DecryptionException) {
                // Another site's row, or a damaged one: the next may open.
            }
        }

        return false;
    }

    /**
     * Find a user account by email blind index.
     */
    public function findByBlindIndex(string $blindIndex): ?UserAccount
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM user_accounts WHERE email_blind_index = ?'
        );
        $stmt->execute([$blindIndex]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        $decryptedEmail = $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email');

        return $this->hydrate($row, $decryptedEmail);
    }

    /**
     * Create a new user account. Encrypts email, computes blind index.
     * Returns the created account with its ID.
     */
    public function create(string $email, bool $isSuperAdmin = false): UserAccount
    {
        $normalizedEmail = strtolower($email);
        $encryptedEmail = $this->encryption->encrypt($normalizedEmail, 'user_accounts.email');
        $blindIndex = $this->encryption->blindIndex($normalizedEmail, 'email');

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, is_super_admin) VALUES (?, ?, ?)'
        );
        $stmt->execute([$encryptedEmail, $blindIndex, $isSuperAdmin ? 1 : 0]);

        $id = (int) $this->pdo->lastInsertId();

        return new UserAccount(
            id: $id,
            email: $normalizedEmail,
            firstName: null,
            lastName: null,
            passwordHash: null,
            isSuperAdmin: $isSuperAdmin,
            lastLoginAt: null
        );
    }

    /**
     * Re-key, or create, the one super-admin account named by
     * `secrets['admin_email']` — the repair `public/index.php` runs when
     * that address can no longer be found in the database.
     *
     * It used to be `DELETE FROM user_accounts WHERE is_super_admin = TRUE`
     * followed by a fresh create(). With a single super admin that was
     * merely blunt; with several it is destructive, because the trigger is
     * not "the admin row is broken" but "the lookup missed" — and the
     * lookup misses for the whole table at once when the blind-index key
     * changes. One key problem would therefore have wiped every other
     * super admin, silently, on whatever request happened to run next.
     *
     * So: find the row that really is this address by decrypting the
     * super-admin rows one by one (the blind index is exactly what cannot
     * be trusted here), and rewrite that row's encrypted email and blind
     * index with the current keys. A row that cannot be decrypted at all
     * is skipped rather than deleted — it may be someone else's, and this
     * code cannot tell. When no row matches, the account is created.
     *
     * Nothing is ever deleted: `user_accounts` carries passwords,
     * passkeys and notification preferences, and is referenced by
     * `event_log`, `scheduled_actions` and `files.created_by` among
     * others. A chef d'unité who also holds a legitimate Desk access must
     * not lose their credentials to a repair aimed at someone else.
     */
    public function repairSuperAdmin(string $email): UserAccount
    {
        // strtolower(), exactly as create() and findByEmail() spell it:
        // a repair whose blind index disagrees with the lookup that
        // triggered it would repair the same account on every request.
        $normalizedEmail = strtolower($email);

        $stmt = $this->pdo->query('SELECT * FROM user_accounts WHERE is_super_admin = 1 ORDER BY id ASC');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];

        foreach ($rows as $row) {
            try {
                $decryptedEmail = $this->encryption->decrypt($row['email_encrypted'], 'user_accounts.email');
            } catch (\Throwable) {
                // Unreadable with the current key: it may belong to someone
                // else entirely, so it is left exactly as it is.
                continue;
            }

            if (strtolower($decryptedEmail) !== $normalizedEmail) {
                continue;
            }

            $update = $this->pdo->prepare(
                'UPDATE user_accounts SET email_encrypted = ?, email_blind_index = ?, is_super_admin = 1 WHERE id = ?'
            );
            $update->execute([
                $this->encryption->encrypt($normalizedEmail, 'user_accounts.email'),
                $this->encryption->blindIndex($normalizedEmail, 'email'),
                (int) $row['id'],
            ]);

            return $this->hydrate($row, $normalizedEmail);
        }

        return $this->create($normalizedEmail, true);
    }

    /**
     * Update last_login_at for the given user.
     */
    public function updateLastLogin(int $id): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET last_login_at = ? WHERE id = ?'
        );
        $stmt->execute([$now, $id]);
    }

    /**
     * Update profile (first name and last name), encrypted at rest.
     */
    /**
     * Both names are mandatory (Core\Security\ProfileCompletionGate), which
     * is why neither parameter is nullable any more: the columns stay
     * nullable for the accounts that predate the rule, and nothing may add
     * to them. Whether a name is ACCEPTABLE — non-empty once trimmed — is
     * the caller's question, asked in the two places a person types one.
     */
    public function updateProfile(int $id, string $firstName, string $lastName): void
    {
        $encFirstName = $this->encryption->encrypt($firstName, 'user_accounts.first_name');
        $encLastName = $this->encryption->encrypt($lastName, 'user_accounts.last_name');

        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET first_name_encrypted = ?, last_name_encrypted = ? WHERE id = ?'
        );
        $stmt->execute([$encFirstName, $encLastName, $id]);
    }

    /**
     * Update the password hash for a user — always also stamps
     * password_changed_at (initial set, account-page change, or a
     * password-reset link all count), shown on the account page.
     *
     * The same write also bumps sessions_valid_from, which revokes every
     * session already issued for this account (Core\Security\
     * SessionRevalidator). Changing a password has to end the sessions an
     * attacker may already be sitting in, otherwise a reset "recovers" an
     * account that stays compromised. The caller doing a self-service
     * change re-stamps its OWN session afterwards (AuthSession::
     * refreshIssuedAt()) so the member isn't logged out of the tab they
     * just used; a reset link deliberately doesn't, and ends every session
     * including the one that requested it.
     *
     * Stamped from PHP rather than CURRENT_TIMESTAMP so it is directly
     * comparable to the PHP-side login timestamp held in the session, and
     * so it works identically on the SQLite test database (same convention
     * as Core\Security\MagicLinkRepository). The stamp itself is
     * endingStamp() — this write keeps no session; password_changed_at is the
     * time shown on the page.
     */
    public function updatePasswordHash(int $id, string $passwordHash): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stamp = self::endingStamp();
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET password_hash = ?, password_changed_at = ?, sessions_valid_from = '
                . self::LATEST_STAMP . ' WHERE id = ?'
        );
        $stmt->execute([$passwordHash, $now, $stamp, $stamp, $id]);
    }

    /**
     * updatePasswordHash() for a request that came from a SESSION — « Mon
     * compte » setting or changing the password — and that must not land if
     * that session has been revoked since the request started.
     *
     * « Déconnecter partout » stamps sessions_valid_from, then removes the
     * password. A request that authenticated just before the stamp, passed
     * its checks and writes just after would otherwise leave its password on
     * an account the holder had just wiped (review of #1374). The condition
     * is the one SessionRevalidator applies — a session issued BEFORE the
     * stamp is revoked, one issued at or after it is not, and one with no
     * issue time at all cannot be shown to be newer — but evaluated by the
     * write itself, under its row lock, so either the write goes first and
     * the sign-out removes its password, or the sign-out goes first and the
     * write is refused.
     *
     * @param int|null $sessionIssuedAt AuthSession::getIssuedAt()
     * @return int|null the stamp of the write (keepingTabStamp()) — the one
     *         the writing session must be re-issued AT, never later (see
     *         AuthSession::refreshIssuedAt()) — or null when the password was
     *         not written
     */
    public function updatePasswordHashFromSession(int $id, string $passwordHash, ?int $sessionIssuedAt): ?int
    {
        if ($sessionIssuedAt === null) {
            return null;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stampedAt = self::keepingTabStamp();
        $stamp = $stampedAt->format('Y-m-d H:i:s');
        $issuedAt = (new \DateTimeImmutable('@' . $sessionIssuedAt))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts
                SET password_hash = ?, password_changed_at = ?, sessions_valid_from = ' . self::LATEST_STAMP . '
              WHERE id = ? AND (sessions_valid_from IS NULL OR sessions_valid_from <= ?)'
        );
        $stmt->execute([$passwordHash, $now, $stamp, $stamp, $id, $issuedAt]);

        return $stmt->rowCount() > 0 ? $stampedAt->getTimestamp() : null;
    }

    /**
     * Withdraw an account's access: is_active goes to false AND
     * sessions_valid_from is stamped (endingStamp()), in one write.
     *
     * The flag alone would only close the door for the NEXT login. A
     * session already open carries a 30-day cookie and would keep working
     * until it expired, which is not what "deactivate" means to whoever
     * clicked it. SessionRevalidator re-reads sessions_valid_from on every
     * request, so the stamp drops that session on the very next click.
     * (The revalidator also re-runs the login gate itself, so this is
     * belt and braces — deliberately, since the two protect against
     * different mistakes.)
     *
     * Stamped from PHP rather than CURRENT_TIMESTAMP, for the same reason
     * updatePasswordHash() does: comparability with the PHP-side login
     * timestamp held in the session, and identical behaviour on the SQLite
     * test database.
     *
     * The row itself is never deleted — see the is_active column comment.
     */
    public function deactivate(int $id): void
    {
        $stamp = self::endingStamp();
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET is_active = 0, sessions_valid_from = ' . self::LATEST_STAMP . ' WHERE id = ?'
        );
        $stmt->execute([$stamp, $stamp, $id]);
    }

    /**
     * End every session already issued for this account, and nothing
     * else — « Déconnecter partout » on « Mon compte » (issue #1115). The
     * same sessions_valid_from stamp updatePasswordHash() and deactivate()
     * write, without changing the password or the account's state;
     * SessionRevalidator drops each of those sessions on its next click.
     */
    public function revokeSessions(int $id): void
    {
        $stamp = self::endingStamp();
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET sessions_valid_from = ' . self::LATEST_STAMP . ' WHERE id = ?'
        );
        $stmt->execute([$stamp, $stamp, $id]);
    }

    /**
     * The stamp of the one write that keeps a session: a password change from
     * « Mon compte », whose tab is re-issued AT it. The NEXT second, not this
     * one (issue #2099).
     *
     * SessionRevalidator reads a session as revoked only when it was issued
     * strictly BEFORE the stamp, and both have the resolution of a second:
     * stamped « now », a session opened in the very second of the write
     * survived it.
     */
    private static function keepingTabStamp(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('+1 second');
    }

    /**
     * The stamp of a write that ends EVERY session — a password reset or
     * removal, a deactivation, « Déconnecter partout »: one second further
     * than keepingTabStamp().
     *
     * A tab that changed the password in the same second was re-issued at
     * that stamp, so these have to be dated strictly later to end it (review
     * of #1374 for the sign-out, of #2099 for the reset). What they can catch
     * beyond the sessions they are meant for are sign-ins made in the next
     * two seconds — a password manager that submits by itself can be that
     * quick; signing in once more works.
     */
    private static function endingStamp(): string
    {
        return (new \DateTimeImmutable('+2 seconds'))->format('Y-m-d H:i:s');
    }

    /**
     * Take the password away — « Déconnecter partout » on « Mon compte »
     * (issue #1257). The account keeps its row and its e-mail login link;
     * only the secret goes, so a password somebody else chose stops opening
     * the account while the holder is never locked out.
     *
     * Also stamps sessions_valid_from, like every write that changes the
     * credentials behind existing sessions (see updatePasswordHash()), and
     * clears password_changed_at, which only describes a password that
     * exists.
     *
     * @return bool whether a password was actually there to remove; an
     *         account without one is left untouched, stamp included
     */
    public function clearPassword(int $id): bool
    {
        $now = self::endingStamp();
        // One conditional statement rather than « read hasPassword(), then
        // clear »: whether a password was there, and its removal, are decided
        // by the same write under the same row lock, so a password written by
        // another request cannot slip in between the two (review of #1374).
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts
                SET password_hash = NULL, password_changed_at = NULL, sessions_valid_from = ' . self::LATEST_STAMP . '
              WHERE id = ? AND password_hash IS NOT NULL'
        );
        $stmt->execute([$now, $now, $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * The accounts DetachedCredentialsService has to look at: those that
     * hold a password, a passkey, a live device credential, an
     * authenticator app or a connexion renforcée chosen (issue #2261), and
     * those it marked earlier. Never a super-admin, whose access depends
     * on no member (issue #2043).
     *
     * @return list<array{id: int, email_blind_index: string, unreferenced_since: string|null}>
     */
    public function findHoldingCredentials(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.email_blind_index, u.unreferenced_since
               FROM user_accounts u
              WHERE u.is_super_admin = 0
                AND (u.password_hash IS NOT NULL
                     OR u.unreferenced_since IS NOT NULL
                     OR u.strong_auth_chosen_at IS NOT NULL
                     OR EXISTS (SELECT 1 FROM account_totp_secrets t WHERE t.user_account_id = u.id)
                     OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_account_id = u.id)
                     OR EXISTS (SELECT 1 FROM device_credentials d
                                 WHERE d.user_account_id = u.id AND d.revoked_at IS NULL))
              ORDER BY u.id'
        );
        $stmt->execute();

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'email_blind_index' => (string) $row['email_blind_index'],
            'unreferenced_since' => $row['unreferenced_since'] === null ? null : (string) $row['unreferenced_since'],
        ], array_values($stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    /**
     * A mark set before the account became super-admin says nothing about
     * the day it stops being one: the delay starts again from there.
     */
    public function clearUnreferencedSinceOfSuperAdmins(): void
    {
        $this->pdo->prepare(
            'UPDATE user_accounts SET unreferenced_since = NULL
              WHERE is_super_admin = 1 AND unreferenced_since IS NOT NULL'
        )->execute();
    }

    /** Forgets every mark: each delay starts over at the next look. */
    public function clearUnreferencedSince(): void
    {
        $this->pdo->prepare(
            'UPDATE user_accounts SET unreferenced_since = NULL WHERE unreferenced_since IS NOT NULL'
        )->execute();
    }

    /**
     * Holds the account's row until the caller's transaction ends, and says
     * whether it is still no super-admin's — read now, not when a list of
     * accounts was made. SQLite has no FOR UPDATE and serialises its writers
     * itself.
     */
    public function lockUnlessSuperAdmin(int $id): bool
    {
        $lock = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare('SELECT is_super_admin FROM user_accounts WHERE id = ?' . $lock);
        $stmt->execute([$id]);
        $isSuperAdmin = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $isSuperAdmin !== false && !(bool) $isSuperAdmin;
    }

    /** Since when no member carries this account's address; null when one does. */
    public function setUnreferencedSince(int $id, ?\DateTimeImmutable $since): void
    {
        $stmt = $this->pdo->prepare('UPDATE user_accounts SET unreferenced_since = ? WHERE id = ?');
        $stmt->execute([$since?->format('Y-m-d H:i:s'), $id]);
    }

    /**
     * Give the access back. Deliberately does NOT touch
     * sessions_valid_from: the sessions that stamp revoked are gone for
     * good, and re-stamping it on the way back in would revoke sessions
     * issued since, for no reason.
     */
    public function reactivate(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE user_accounts SET is_active = 1 WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * The account's opaque WebAuthn user handle (32 bytes), or null while
     * it has none — see WebAuthnService::userHandle(). Null too for an
     * account that does not exist.
     */
    public function findWebAuthnUserHandle(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT webauthn_user_handle FROM user_accounts WHERE id = ?');
        $stmt->execute([$id]);
        $handle = $stmt->fetchColumn();

        return is_string($handle) && $handle !== '' ? $handle : null;
    }

    /**
     * Store $handle as the account's WebAuthn user handle unless it already
     * has one, and return whichever is stored afterwards — so two requests
     * racing to mint one agree on the first. Null when the account does not
     * exist. A handle is never replaced: every passkey registered under it
     * would be orphaned on its authenticator.
     */
    public function claimWebAuthnUserHandle(int $id, string $handle): ?string
    {
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET webauthn_user_handle = ? WHERE id = ? AND webauthn_user_handle IS NULL'
        );
        $stmt->execute([$handle, $id]);

        return $this->findWebAuthnUserHandle($id);
    }

    /**
     * Check if a user has a password set.
     */
    public function hasPassword(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT password_hash FROM user_accounts WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false && $row['password_hash'] !== null;
    }

    /**
     * Hydrate a UserAccount from a database row.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row, string $decryptedEmail): UserAccount
    {
        $firstName = null;
        if (!empty($row['first_name_encrypted'])) {
            $firstName = $this->encryption->decrypt($row['first_name_encrypted'], 'user_accounts.first_name');
        }

        $lastName = null;
        if (!empty($row['last_name_encrypted'])) {
            $lastName = $this->encryption->decrypt($row['last_name_encrypted'], 'user_accounts.last_name');
        }

        $lastLoginAt = null;
        if (!empty($row['last_login_at'])) {
            $lastLoginAt = DateInput::requireFromStorage((string) $row['last_login_at'], 'last_login_at');
        }

        $passwordChangedAt = null;
        if (!empty($row['password_changed_at'])) {
            $passwordChangedAt = DateInput::requireFromStorage(
                (string) $row['password_changed_at'],
                'password_changed_at'
            );
        }

        $sessionsValidFrom = null;
        if (!empty($row['sessions_valid_from'])) {
            $sessionsValidFrom = DateInput::requireFromStorage(
                (string) $row['sessions_valid_from'],
                'sessions_valid_from'
            );
        }

        return new UserAccount(
            id: (int) $row['id'],
            email: $decryptedEmail,
            firstName: $firstName,
            lastName: $lastName,
            passwordHash: $row['password_hash'] ?? null,
            isSuperAdmin: (bool) $row['is_super_admin'],
            lastLoginAt: $lastLoginAt,
            isActive: (bool) ($row['is_active'] ?? true),
            passwordChangedAt: $passwordChangedAt,
            sessionsValidFrom: $sessionsValidFrom,
            quietHoursStart: $row['quiet_hours_start'] ?? null,
            quietHoursEnd: $row['quiet_hours_end'] ?? null,
            notificationDiscretion: (bool) ($row['notification_discretion'] ?? false)
        );
    }

    /**
     * Updates the account-level Web Push overrides (Configuration >
     * Notifications preferences page, "Mon compte") —
     * Core\Notification\NotificationService reads these back to compute a
     * push's effective quiet-hours window and whether to substitute a
     * generic title/body (discretion mode). $quietHoursStart/$quietHoursEnd
     * are both null together ("follow the global default") or both set
     * ("HH:MM" strings) — never independently null, enforced by the
     * caller (Core\Http\Controller\AccountController).
     */
    public function updateNotificationSettings(
        int $id,
        ?string $quietHoursStart,
        ?string $quietHoursEnd,
        bool $discretion
    ): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET quiet_hours_start = ?, quiet_hours_end = ?, notification_discretion = ? WHERE '
                . 'id = ?'
        );
        $stmt->execute([$quietHoursStart, $quietHoursEnd, $discretion ? 1 : 0, $id]);
    }
}
