<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Security\EncryptionService;

/**
 * Which mailbox provider really hosts a recipient domain — the cache
 * behind `mail_domain_providers` (roadmap IT-07, issue #422).
 *
 * **This class never resolves anything**, and that is the whole reason it
 * lives in `Transport`: the send path reads it, and the send path must
 * never wait on a DNS query — a resolver that hangs would hold every
 * message of a mailing behind it. It reads what a scheduled task
 * (`Core\Mail\Feedback\Seed\Task\ResolveMailboxProvidersHandler`) found,
 * and at most writes down that a domain exists so that task knows to ask.
 * `Tests\Core\Mail\Transport\SendPathResolvesNothingTest` holds the line.
 *
 * **Domains, never addresses** (SECURITY.md §11). One row stands for every
 * family on that domain, and nothing here counts them or names them.
 *
 * **And the domain is encrypted, with a blind index** (SECURITY.md §5).
 * « dupont-famille.be » names a family as plainly as an address does, so
 * it is stored the way every field that identifies a person is: AES-256-GCM
 * in `domain_encrypted`, and every exact-match question — the uniqueness,
 * each `WHERE` — asked of `domain_blind_index` instead. Nothing can join on
 * it in SQL any more, which is why `SeedCopyRepository` folds its results
 * in PHP through {@see providerOf()}. `provider` stays in clear: it is a
 * provider key (`gmail.com`), never a family's.
 */
class MailboxProviderRepository
{
    /**
     * How many domains may be noted.
     *
     * The cache is read whole into memory the first time a mailing asks
     * (below), so an unbounded one would turn a lookup into a payload. A
     * unit writes to a few hundred domains; past this ceiling a new domain
     * is simply not attributed, which is what happened to every domain
     * before this table existed.
     */
    public const MAXIMUM = 5000;

    /**
     * How stale a domain's `noted_at` may get before a send refreshes it.
     *
     * Monthly rather than on every send: the column only feeds a retention
     * counted in months, and a write per message would put a database
     * write on every mailing for a date nobody reads to the day.
     */
    public const NOTE_REFRESH_DAYS = 30;

    private const CONTEXT = 'mail_domain_providers.domain';

    /**
     * Its own purpose: a domain is never compared with an address, a seed
     * box or a run stamp, so it shares a key with none of them.
     */
    private const BLIND_INDEX_PURPOSE = 'mail_domain';

    /**
     * The whole cache, read once per instance: domain => [provider, noted_at].
     *
     * Once, because the send path asks on every message of a mailing and
     * a query per message would cost more than the reordering it serves.
     * Stale within one process is harmless — the task resolves once a day.
     *
     * @var array<string, array{provider: ?string, noted_at: string, resolved_at: ?string}>|null
     */
    private ?array $known = null;

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    /**
     * The provider this domain is known to be hosted by, or null when it
     * is not known — never resolved, resolved to nobody we recognise, or
     * never seen. **No lookup, ever**: a null here is a fallback to the
     * domain itself, which is what the site did before.
     */
    public function providerOf(string $domain): ?string
    {
        return $this->known()[self::normalize($domain)]['provider'] ?? null;
    }

    /**
     * What the cache holds about this domain, for « Tester une adresse »
     * (issue #1831): null when the domain was never noted, otherwise the
     * provider the task found (null for nobody recognised) and when it last
     * read the MX records (null while it has not yet). **No lookup, and no
     * write**: a domain typed into the diagnostic is not noted.
     *
     * @return array{provider: ?string, resolved_at: ?string}|null
     */
    public function reading(string $domain): ?array
    {
        $known = $this->known()[self::normalize($domain)] ?? null;

        return $known === null ? null : ['provider' => $known['provider'], 'resolved_at' => $known['resolved_at']];
    }

    /**
     * Writes down that mail goes to this domain, so the task knows to ask
     * about it. A domain already known costs nothing but, once a month, a
     * date.
     *
     * @return bool whether a new domain was noted
     */
    public function note(string $domain, \DateTimeImmutable $now): bool
    {
        $domain = self::normalize($domain);
        if (!DomainPreferences::isPlausibleDomain($domain)) {
            return false;
        }

        $known = $this->known();
        if (isset($known[$domain])) {
            $refreshBefore = $now->modify('-' . self::NOTE_REFRESH_DAYS . ' days')->format('Y-m-d H:i:s');
            if ($known[$domain]['noted_at'] < $refreshBefore) {
                $statement = $this->pdo->prepare(
                    'UPDATE mail_domain_providers SET noted_at = ? WHERE domain_blind_index = ?'
                );
                $statement->execute([$now->format('Y-m-d H:i:s'), $this->blindIndex($domain)]);
                $this->known[$domain]['noted_at'] = $now->format('Y-m-d H:i:s');
            }

            return false;
        }

        if (count($known) >= self::MAXIMUM) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO mail_domain_providers (domain_encrypted, domain_blind_index, noted_at) VALUES (?, ?, ?)'
        );
        try {
            $statement->execute([
                $this->encryption->encrypt($domain, self::CONTEXT),
                $this->blindIndex($domain),
                $now->format('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException $failure) {
            // Another process noted it between our read and our write:
            // that is the outcome we wanted. Anything else is a real
            // refusal and the caller decides what it costs.
            if (!self::isDuplicateKey($failure)) {
                throw $failure;
            }
        }

        $this->known[$domain] = ['provider' => null, 'noted_at' => $now->format('Y-m-d H:i:s'), 'resolved_at' => null];

        return true;
    }

    /**
     * The domains the task should ask about next: never resolved first,
     * then the stalest, and none still inside its back-off.
     *
     * @return list<array{domain: string, failures: int}>
     */
    public function due(\DateTimeImmutable $now, \DateTimeImmutable $staleBefore, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT domain_encrypted, failures FROM mail_domain_providers
              WHERE (resolved_at IS NULL OR resolved_at < :stale)
                AND (retry_after IS NULL OR retry_after <= :now)
              ORDER BY CASE WHEN resolved_at IS NULL THEN 0 ELSE 1 END, resolved_at ASC, noted_at ASC, id ASC
              LIMIT :limit'
        );
        $statement->bindValue(':stale', $staleBefore->format('Y-m-d H:i:s'));
        $statement->bindValue(':now', $now->format('Y-m-d H:i:s'));
        $statement->bindValue(':limit', max(1, $limit), \PDO::PARAM_INT);
        $statement->execute();

        $due = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $due[] = [
                'domain' => $this->encryption->decrypt((string) $row['domain_encrypted'], self::CONTEXT),
                'failures' => (int) $row['failures'],
            ];
        }

        return $due;
    }

    /** A lookup that answered: the provider it names, or null for nobody known. */
    public function recordResolved(string $domain, ?string $provider, \DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE mail_domain_providers
                SET provider = ?, resolved_at = ?, failures = 0, last_error = NULL, retry_after = NULL
              WHERE domain_blind_index = ?'
        );
        $statement->execute([$provider, $now->format('Y-m-d H:i:s'), $this->blindIndex($domain)]);
        $this->known = null;
    }

    /**
     * A lookup that could not be made. **The last good answer stays**: a
     * resolver that is down today says nothing about where the domain's
     * mail went yesterday, and forgetting it would move that domain's
     * results back under its own name for as long as the outage lasts.
     */
    public function recordFailure(
        string $domain,
        string $code,
        \DateTimeImmutable $retryAfter
    ): void {
        $statement = $this->pdo->prepare(
            'UPDATE mail_domain_providers
                SET failures = failures + 1, last_error = ?, retry_after = ?
              WHERE domain_blind_index = ?'
        );
        $statement->execute([
            substr($code, 0, 32),
            $retryAfter->format('Y-m-d H:i:s'),
            $this->blindIndex($domain),
        ]);
    }

    /**
     * How many domains are counted under a provider other than their own
     * name — the personal domains the MX records moved. A count, for a
     * screen: which domains they are is nobody's business but the send
     * path's.
     *
     * « Other than their own name » is asked of the blind indexes, not of
     * the domains: the provider key is indexed the way the domain was, so
     * the comparison needs no decryption and says nothing more than the
     * SQL `provider <> domain` it replaces.
     */
    public function countAttributed(): int
    {
        $statement = $this->pdo->query(
            'SELECT provider, domain_blind_index FROM mail_domain_providers WHERE provider IS NOT NULL'
        );

        $count = 0;
        foreach ($statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!hash_equals((string) $row['domain_blind_index'], $this->blindIndex((string) $row['provider']))) {
                $count++;
            }
        }

        return $count;
    }

    /** A domain nobody has written to since the cut is forgotten. */
    public function purgeNotedBefore(\DateTimeImmutable $cut): int
    {
        $statement = $this->pdo->prepare('DELETE FROM mail_domain_providers WHERE noted_at < ?');
        $statement->execute([$cut->format('Y-m-d H:i:s')]);
        $this->known = null;

        return $statement->rowCount();
    }

    /** @return array<string, array{provider: ?string, noted_at: string, resolved_at: ?string}> */
    private function known(): array
    {
        if ($this->known !== null) {
            return $this->known;
        }

        // Decrypted whole, once: the table holds at most MAXIMUM rows —
        // `note()` refuses past it — and the LIMIT says so to anybody
        // reading this query without that method beside it.
        $known = [];
        $statement = $this->pdo->prepare(
            'SELECT domain_encrypted, provider, noted_at, resolved_at FROM mail_domain_providers'
                . ' ORDER BY id ASC LIMIT :limit'
        );
        $statement->bindValue(':limit', self::MAXIMUM, \PDO::PARAM_INT);
        $statement->execute();
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $domain = $this->encryption->decrypt((string) $row['domain_encrypted'], self::CONTEXT);
            $known[$domain] = [
                'provider' => $row['provider'] === null ? null : (string) $row['provider'],
                'noted_at' => (string) $row['noted_at'],
                'resolved_at' => $row['resolved_at'] === null ? null : (string) $row['resolved_at'],
            ];
        }

        return $this->known = $known;
    }

    /** Trimmed and lower-cased: a blind index is an exact match and nothing else. */
    private static function normalize(string $domain): string
    {
        return strtolower(trim($domain));
    }

    private function blindIndex(string $domain): string
    {
        return $this->encryption->blindIndex(self::normalize($domain), self::BLIND_INDEX_PURPOSE);
    }

    /** MySQL/MariaDB 1062, SQLite 19 — the same test `SeedCopyRepository` uses. */
    private static function isDuplicateKey(\PDOException $exception): bool
    {
        if (($exception->errorInfo[0] ?? '') !== '23000') {
            return false;
        }

        return in_array($exception->errorInfo[1] ?? null, [1062, 19, 7], true);
    }
}
