<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Repository;

use Core\Security\CapabilityToken;
use Core\Service\DateInput;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;

/**
 * One row per user_account, holding the bearer token for their personal ICS
 * feed. Regeneration replaces the token in place — the old link stops
 * matching immediately (real revocation, no history kept).
 *
 * The token is a long-lived bearer credential that must stay re-displayable
 * (the feed URL lives in the user's calendar app), so it is encrypted at
 * rest with a blind index for lookup — same pattern as user_accounts.email,
 * and unlike single-use credentials (magic links, resets) which are hashed.
 */
class CalendarPersonalTokenRepository
{
    private const ENCRYPTION_CONTEXT = 'calendar_personal_tokens.token';
    private const BLIND_INDEX_PURPOSE = 'calendar_personal_token';

    /**
     * How far apart the first and the last recorded fetch of the current
     * link must be for an agenda to be presumed subscribed to it (#1867).
     *
     * Six hours, because the two cases it must tell apart sit on either side
     * of it: somebody who opens the link to look, or downloads it twice while
     * setting it up, does so within minutes; every common agenda refreshes a
     * subscription at least daily (Apple and Outlook every few hours, Google
     * every half day to a day), so a real subscription crosses it within a
     * day or two. A longer span would only delay the card for real
     * subscribers; a shorter one would let a hesitant set-up count. It stays a presumption: two downloads made by
     * hand six hours apart look exactly the same.
     */
    public const PRESUMED_SUBSCRIPTION_SECONDS = 6 * 3600;

    /**
     * The least time between two recorded fetches. An agenda polling every
     * few minutes writes once an hour at most until the presumption holds,
     * and never after it.
     */
    public const FETCH_RECORDING_INTERVAL_SECONDS = 3600;

    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * The fetch columns hold UTC instants, never the application's wall
     * clock: in Europe/Brussels the hour before the autumn change happens
     * twice, and a naive local value could not tell a span of six hours
     * from one of five across it.
     */
    public const FETCH_TIMEZONE = 'UTC';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    public function findTokenByUserAccountId(int $userAccountId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT token_encrypted FROM calendar_personal_tokens WHERE user_account_id = ?');
        $stmt->execute([$userAccountId]);
        $encrypted = $stmt->fetchColumn();

        return $encrypted !== false
            ? $this->encryption->decrypt((string) $encrypted, self::ENCRYPTION_CONTEXT)
            : null;
    }

    public function findUserAccountIdByToken(string $token): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT user_account_id, token_encrypted FROM calendar_personal_tokens WHERE token_blind_index = ?'
        );
        $stmt->execute([$this->encryption->blindIndex($token, self::BLIND_INDEX_PURPOSE)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        // Verify exact match (blind index collisions are theoretically possible).
        try {
            $stored = $this->encryption->decrypt((string) $row['token_encrypted'], self::ENCRYPTION_CONTEXT);
        } catch (DecryptionException) {
            return null;
        }

        return CapabilityToken::equalsConstantTime($stored, $token) ? (int) $row['user_account_id'] : null;
    }

    /**
     * Insert-or-replace the token for a user account.
     */
    public function setToken(int $userAccountId, string $token): void
    {
        $encrypted = $this->encryption->encrypt($token, self::ENCRYPTION_CONTEXT);
        $blindIndex = $this->encryption->blindIndex($token, self::BLIND_INDEX_PURPOSE);

        $existing = $this->findTokenByUserAccountId($userAccountId);
        if ($existing === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO calendar_personal_tokens (user_account_id, token_encrypted, token_blind_index) VALUES '
                    . '(?, ?, ?)'
            );
            $stmt->execute([$userAccountId, $encrypted, $blindIndex]);
            return;
        }

        // A new link has been fetched by nobody yet: what was observed of the
        // old one says nothing about the new one (#1867).
        $stmt = $this->pdo->prepare(
            'UPDATE calendar_personal_tokens SET token_encrypted = ?, token_blind_index = ?, '
                . 'first_fetched_at = NULL, last_fetched_at = NULL WHERE user_account_id = ?'
        );
        $stmt->execute([$encrypted, $blindIndex, $userAccountId]);
    }

    /**
     * Note that the feed of this account's link was served (#1867).
     *
     * The caller has already matched $token to $userAccountId exactly
     * (findUserAccountIdByToken()). Every write is still bound to the
     * token's blind index as well as to the account, so a fetch of a link
     * replaced in the meantime marks nothing — the row now holds another
     * token. Each write is conditional on what was read (the first fetch
     * only while there is none, the last one only while it is the value
     * seen), so two simultaneous fetches never move the first fetch nor the
     * last one backwards: the loser simply writes nothing, the winner having
     * recorded the same fact.
     */
    public function recordFeedFetch(int $userAccountId, string $token, \DateTimeImmutable $now): void
    {
        $blindIndex = $this->encryption->blindIndex($token, self::BLIND_INDEX_PURPOSE);
        $stmt = $this->pdo->prepare(
            'SELECT first_fetched_at, last_fetched_at FROM calendar_personal_tokens '
                . 'WHERE user_account_id = ? AND token_blind_index = ?'
        );
        $stmt->execute([$userAccountId, $blindIndex]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }

        $at = $now->setTimezone(new \DateTimeZone(self::FETCH_TIMEZONE))->format(self::DATETIME_FORMAT);
        $first = self::parse($row['first_fetched_at']);
        $last = self::parse($row['last_fetched_at']);
        if ($first === null || $last === null) {
            $this->pdo->prepare(
                'UPDATE calendar_personal_tokens SET first_fetched_at = ?, last_fetched_at = ? '
                    . 'WHERE user_account_id = ? AND token_blind_index = ? AND first_fetched_at IS NULL'
            )->execute([$at, $at, $userAccountId, $blindIndex]);
            return;
        }

        if (
            self::presumesSubscription($first, $last)
            || $now->getTimestamp() - $last->getTimestamp() < self::FETCH_RECORDING_INTERVAL_SECONDS
        ) {
            return;
        }

        $this->pdo->prepare(
            'UPDATE calendar_personal_tokens SET last_fetched_at = ? '
                . 'WHERE user_account_id = ? AND token_blind_index = ? AND last_fetched_at = ?'
        )->execute([$at, $userAccountId, $blindIndex, (string) $row['last_fetched_at']]);
    }

    /**
     * Whether the account's current link has been fetched the way a
     * subscribed agenda fetches it (#1867) — a presumption, never a proof
     * that an agenda still is subscribed, or ever displayed anything.
     */
    public function isSubscriptionPresumed(int $userAccountId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT first_fetched_at, last_fetched_at FROM calendar_personal_tokens WHERE user_account_id = ?'
        );
        $stmt->execute([$userAccountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }

        $first = self::parse($row['first_fetched_at']);
        $last = self::parse($row['last_fetched_at']);

        return $first !== null && $last !== null && self::presumesSubscription($first, $last);
    }

    private static function presumesSubscription(\DateTimeImmutable $first, \DateTimeImmutable $last): bool
    {
        return $last->getTimestamp() - $first->getTimestamp() >= self::PRESUMED_SUBSCRIPTION_SECONDS;
    }

    private static function parse(mixed $value): ?\DateTimeImmutable
    {
        return is_string($value) ? DateInput::fromStorage($value, new \DateTimeZone(self::FETCH_TIMEZONE)) : null;
    }
}
