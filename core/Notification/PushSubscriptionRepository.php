<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Config\AppClock;
use Core\Security\EncryptionService;

class PushSubscriptionRepository
{
    /**
     * A device is dropped for non-expiry failures (network errors, 5xx,
     * 429, etc.) only when the current streak holds at least this many of
     * them AND its first one is FAILURE_SPAN_DAYS old (issue #2187): a
     * count alone drops every working device during a short outage, since a
     * busy group sends that many messages in minutes. A 404/410 deletes it
     * immediately, whatever the streak.
     */
    public const FAILURE_THRESHOLD = 10;

    /** How old the first failure of a streak must be before it can cost the device. */
    public const FAILURE_SPAN_DAYS = 7;

    /**
     * The blind-index purpose of the recipient tag every push payload
     * carries (recipientTag(), SECURITY.md §19). Its own domain: the tag
     * of an account can never be confused with, or linked to, any index
     * this application stores.
     */
    private const RECIPIENT_TAG_PURPOSE = 'push_recipient';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * @return PushSubscription[]
     */
    public function findByUserAccountId(int $userAccountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM push_subscriptions WHERE user_account_id = ?');
        $stmt->execute([$userAccountId]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every account that has at least one subscribed device, in one query
     * and without decrypting anything — what a type that must leave the
     * site asks to tell « push is on » from « push can actually arrive »
     * (issue #1579), for every candidate at once rather than one lookup
     * per account.
     *
     * @return array<int, true> user_account_id => true
     */
    public function findUserAccountIdsWithSubscription(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT user_account_id FROM push_subscriptions');
        $ids = [];
        foreach ($stmt !== false ? $stmt->fetchAll(\PDO::FETCH_COLUMN) : [] as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    /** Whether this one account has at least one subscribed device. */
    public function hasAnyForUser(int $userAccountId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM push_subscriptions WHERE user_account_id = ? LIMIT 1');
        $stmt->execute([$userAccountId]);

        return $stmt->fetchColumn() !== false;
    }

    public function findById(int $id): ?PushSubscription
    {
        $stmt = $this->pdo->prepare('SELECT * FROM push_subscriptions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function findByEndpoint(int $userAccountId, string $endpoint): ?PushSubscription
    {
        $blindIndex = $this->encryption->blindIndex($endpoint, 'push_endpoint');
        $stmt = $this->pdo->prepare(
            'SELECT * FROM push_subscriptions WHERE user_account_id = ? AND endpoint_blind_index = ?'
        );
        $stmt->execute([$userAccountId, $blindIndex]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function create(
        int $userAccountId,
        string $endpoint,
        string $authKey,
        string $p256dhKey,
        ?string $deviceLabel = null
    ): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO push_subscriptions (user_account_id, endpoint, endpoint_blind_index, auth_key, p256dh_key, '
                . 'device_label)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userAccountId,
            $this->encryption->encrypt($endpoint, 'push_subscriptions.endpoint'),
            $this->encryption->blindIndex($endpoint, 'push_endpoint'),
            $this->encryption->encrypt($authKey, 'push_subscriptions.auth_key'),
            $this->encryption->encrypt($p256dhKey, 'push_subscriptions.p256dh_key'),
            $deviceLabel,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return bool whether a row was actually removed — false when another
     *         request had already taken it away
     */
    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM push_subscriptions WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    public function deleteByEndpoint(int $userAccountId, string $endpoint): void
    {
        $blindIndex = $this->encryption->blindIndex($endpoint, 'push_endpoint');
        $stmt = $this->pdo->prepare(
            'DELETE FROM push_subscriptions WHERE user_account_id = ? AND endpoint_blind_index = ?'
        );
        $stmt->execute([$userAccountId, $blindIndex]);
    }

    /**
     * Forgets a device whoever it was registered for (issue #1123): one
     * endpoint is one device, and a device belongs to the account signed
     * in on it now, never to the one before. Used on logout and before a
     * new registration of the same endpoint.
     *
     * @return int how many rows were removed
     */
    public function deleteAllByEndpoint(string $endpoint): int
    {
        $blindIndex = $this->encryption->blindIndex($endpoint, 'push_endpoint');
        $stmt = $this->pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint_blind_index = ?');
        $stmt->execute([$blindIndex]);

        return $stmt->rowCount();
    }

    /**
     * Keeps this account's $keep most recently registered devices and
     * removes the others — NotificationService::subscribe()'s ceiling
     * (issue #1529). Newest by id: a re-registration of the same endpoint
     * is a new row, so a device in use counts as new again.
     *
     * Two statements and no lock, and still safe when two subscriptions of
     * one account arrive together. Each request inserts first and trims
     * after, so whichever trims last has seen both inserts and leaves
     * exactly $keep rows. An earlier trim working from an older threshold
     * only removes rows older than the $keep-th newest at that moment —
     * rows a later threshold, only ever higher since ids only grow, removes
     * anyway. A count-then-delete would race instead: two requests both
     * reading « 10 » both evict, or both reading « 9 » neither does.
     *
     * The offset is bound as an integer, not through execute(): execute()
     * binds every value as a string, which the site's native prepares
     * accept after a LIMIT but which a connection with emulated prepares
     * turns into a quoted literal that MySQL and MariaDB refuse.
     * PushSubscriptionCapOnMysqlTest runs it on the production engine.
     *
     * @return int how many rows were removed
     */
    public function deleteAllButNewest(int $userAccountId, int $keep): int
    {
        $offset = max(1, $keep) - 1;
        $stmt = $this->pdo->prepare(
            'SELECT id FROM push_subscriptions WHERE user_account_id = ? ORDER BY id DESC LIMIT 1 OFFSET ?'
        );
        $stmt->bindValue(1, $userAccountId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $oldestKept = $stmt->fetchColumn();
        if ($oldestKept === false) {
            return 0;
        }

        $stmt = $this->pdo->prepare('DELETE FROM push_subscriptions WHERE user_account_id = ? AND id < ?');
        $stmt->execute([$userAccountId, (int) $oldestKept]);

        return $stmt->rowCount();
    }

    /**
     * The opaque tag naming the account a push payload is meant for, and
     * the same tag the page hands the service worker for the account
     * signed in on the device (base.html.twig, public/sw.js). The worker
     * shows a payload's text only when the two agree, so a device that
     * changed hands since it subscribed never displays the previous
     * account's notifications (SECURITY.md §19).
     *
     * An HMAC under the application's blind-index key, never the id
     * itself: the payload crosses a third-party push service and the
     * page source is readable by anyone at the screen.
     *
     * It also covers the account's sessions_valid_from, the stamp every
     * server-side revocation writes — « Déconnecter partout », a password
     * change or reset, a deactivation (UserAccountRepository). The tag
     * changes with it, so a device whose session was revoked elsewhere,
     * and which will never load a page to learn so, stops matching on the
     * next push; the tab that stays signed in stores the new tag on its
     * next page.
     */
    public function recipientTag(int $userAccountId): string
    {
        $stmt = $this->pdo->prepare('SELECT sessions_valid_from FROM user_accounts WHERE id = ?');
        $stmt->execute([$userAccountId]);
        $validFrom = $stmt->fetchColumn();
        $stamp = is_string($validFrom) ? $validFrom : '';

        return $this->encryption->blindIndex($userAccountId . '|' . $stamp, self::RECIPIENT_TAG_PURPOSE);
    }

    /**
     * @return int how many rows were removed
     */
    public function deleteAllForUser(int $userAccountId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM push_subscriptions WHERE user_account_id = ?');
        $stmt->execute([$userAccountId]);

        return $stmt->rowCount();
    }

    /**
     * A push actually reached the endpoint — resets the failure streak.
     */
    public function recordSuccess(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE push_subscriptions SET last_success_at = ?, failure_count = 0, first_failure_at = NULL WHERE id = ?'
        );
        $stmt->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);
    }

    /**
     * A non-expiry failure (network error, 5xx, ...) — bumps the streak,
     * and drops the subscription once the streak is both long enough
     * (FAILURE_THRESHOLD) and old enough (FAILURE_SPAN_DAYS). A 404/410
     * (subscription gone) is NOT routed through this — that's an immediate
     * delete() from the caller, no threshold involved.
     *
     * A row with no first_failure_at starts a streak of one, whatever its
     * counter says: that is how a counter left by a previous version, which
     * kept no date, begins again. failure_count is assigned first because
     * MySQL and MariaDB apply the assignments left to right, and it must
     * read the date as it was.
     *
     * @return bool whether this call removed the subscription — false when
     *         it stays, and also when another request took it away first
     *         (so a caller counting removals does not have to read the
     *         table again)
     */
    public function recordFailure(int $id, ?\DateTimeImmutable $now = null): bool
    {
        $now ??= AppClock::now();

        $stmt = $this->pdo->prepare(
            'UPDATE push_subscriptions SET
                 failure_count = CASE WHEN first_failure_at IS NULL THEN 1 ELSE failure_count + 1 END,
                 first_failure_at = COALESCE(first_failure_at, ?)
             WHERE id = ?'
        );
        $stmt->execute([$now->format('Y-m-d H:i:s'), $id]);

        // One statement, so a success recorded in between (which resets
        // both columns) keeps the device.
        $stmt = $this->pdo->prepare(
            'DELETE FROM push_subscriptions WHERE id = ? AND failure_count >= ? AND first_failure_at <= ?'
        );
        $stmt->execute([
            $id,
            self::FAILURE_THRESHOLD,
            $now->modify('-' . self::FAILURE_SPAN_DAYS . ' days')->format('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): PushSubscription
    {
        return new PushSubscription(
            id: (int) $row['id'],
            userAccountId: (int) $row['user_account_id'],
            endpoint: $this->encryption->decrypt($this->readBlob($row['endpoint']), 'push_subscriptions.endpoint'),
            authKey: $this->encryption->decrypt($this->readBlob($row['auth_key']), 'push_subscriptions.auth_key'),
            p256dhKey: $this->encryption->decrypt($this->readBlob($row['p256dh_key']), 'push_subscriptions.p256dh_key'),
            deviceLabel: $row['device_label'] !== null ? (string) $row['device_label'] : null,
            createdAt: (string) $row['created_at'],
            lastSuccessAt: $row['last_success_at'] !== null ? (string) $row['last_success_at'] : null,
            failureCount: (int) $row['failure_count'],
            endpointBlindIndex: (string) $row['endpoint_blind_index']
        );
    }

    private function readBlob(mixed $value): string
    {
        return is_resource($value) ? (string) stream_get_contents($value) : (string) $value;
    }
}
