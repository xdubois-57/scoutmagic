<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Seed;

use Core\Mail\Transport\MailboxProviderRepository;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * Where the seed copies are kept (roadmap IT-07).
 */
class SeedCopyRepository
{
    private const CONTEXT = 'mail_seed_copies.address';

    /**
     * **Its own purpose, not the shared `'email'` one.**
     *
     * `EncryptionService::blindIndex()` states the rule the other way
     * round — indexes COMPARED across tables must share one purpose — and
     * these never are: a seed box is the unit's own mailbox, never a
     * member, so nothing here is ever matched against `member_emails` or
     * `user_accounts`. Domain separation therefore costs nothing and keeps
     * the shared purpose meaning exactly what that method says it means.
     */
    private const BLIND_INDEX_PURPOSE = 'seed_mailbox';

    /**
     * Its own purpose again, and for the same reason: what tags a run
     * reference on a header is never compared with what indexes an
     * address, so the two keys stay separate.
     */
    private const STAMP_PURPOSE = 'seed_run_stamp';

    /**
     * The verdicts `tallyByProviderSince()` counts, in the order it
     * returns them.
     */
    private const TALLIED = ['inbox', 'spam', 'missing', 'elsewhere', 'pending'];

    /**
     * @param MailboxProviderRepository|null $mailboxProviders The MX cache
     *        (issue #422) the results are folded through. Null builds one
     *        on this connection and key, which is what every caller wants;
     *        the parameter is there for a test that needs to hold the same
     *        instance.
     */
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption,
        private ?MailboxProviderRepository $mailboxProviders = null
    ) {
    }

    /** Set once the cache has failed to read: see {@see attributed()}. */
    private bool $attributionUnreadable = false;

    /**
     * The provider a copy is COUNTED under: the one the MX records of its
     * box's domain named (issue #422), or the domain itself.
     *
     * **Folded when read, never when written.** `provider` keeps the
     * box's own domain, so a box first measured before its domain was
     * resolved does not leave its early results in a column of their own:
     * the day the attribution arrives, its whole history moves with it.
     * And an attribution that later changes — a unit moving its mail to
     * another host — moves the history too, which is right: the column
     * says who filters that box, and the site only ever knows the latest
     * answer.
     *
     * **In PHP, not in a SQL join**, and not by choice: the cache's
     * domains are encrypted (SECURITY.md §5), so `mail_domain_providers`
     * has no column `mail_seed_copies.provider` could be compared with.
     * The cache is read whole into memory once per instance, so this is
     * an array lookup per row, never a query.
     *
     * **An unreadable cache attributes nothing, and says so once.** A
     * table not migrated yet, or a key that cannot decrypt it, must not
     * take down a results page that rendered from `mail_seed_copies`
     * alone before the cache existed: every copy keeps its own domain,
     * exactly as if nothing had been resolved — the same answer every
     * other reader of the cache gives. The failure is remembered, so a
     * broken cache is not queried again for each row.
     */
    private function attributed(string $storedProvider): string
    {
        if ($this->attributionUnreadable) {
            return $storedProvider;
        }

        $this->mailboxProviders ??= new MailboxProviderRepository($this->pdo, $this->encryption);

        try {
            return $this->mailboxProviders->providerOf($storedProvider) ?? $storedProvider;
        } catch (\Throwable) {
            $this->attributionUnreadable = true;

            return $storedProvider;
        }
    }

    /**
     * Writes down that a copy is about to go out, or answers false if this
     * box already has one for this run.
     *
     * **The row is written BEFORE the message is sent**, and the order is
     * the point: the unique index is what stops a retry, a second batch or
     * a re-read from emitting a second copy to the same box, and an index
     * consulted after the send would have already let the duplicate out.
     * A send that then fails leaves a `pending` row that the sweep turns
     * into `missing` — which is the truthful answer anyway, since nothing
     * arrived.
     *
     * @return bool whether this caller may now send the copy
     */
    public function claim(string $runReference, string $address, \DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO mail_seed_copies
                (run_reference, seed_address_encrypted, seed_address_blind_index, provider, sent_at, verdict)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        try {
            $statement->execute([
                $runReference,
                $this->encryption->encrypt($address, self::CONTEXT),
                $this->blindIndex($address),
                SeedCopy::providerOf($address),
                $now->format('Y-m-d H:i:s'),
                SeedVerdict::Pending->value,
            ]);
        } catch (\PDOException $failure) {
            // **Only the unique index answers false.** Everything else is
            // a database refusing to write, which is not « we already had
            // it » — the distinction IT-06 had to learn twice.
            if (self::isDuplicateKey($failure)) {
                return false;
            }

            throw $failure;
        }

        return true;
    }

    /**
     * Records where a copy landed. Ignores a second arrival for the same
     * pair: a mailbox re-read is routine, and the first answer is the one
     * that was true.
     *
     * **`missing` is not one of those answers, and it costs a body to
     * treat it as one.** `markMissingBefore()` does not observe anything;
     * it gives up after two days. A copy the provider held in a queue,
     * or a box polled on a slow schedule, can therefore be found AFTER
     * the sweep has already written « jamais arrivé » on it — and the
     * first version refused that arrival, which cascaded: the write
     * answered false, so {@see SeedConsumer} did not recognise the
     * message, so it was neither deleted from the box nor kept out of
     * `inbound_messages` — leaving the **full mailing body**, members'
     * data included, in the message table that the privacy notice
     * promises it is not in. The verdict stayed `missing` on top, feeding
     * the routing a failure that never happened.
     *
     * So an observation overrides a surrender, and only a surrender: a
     * row already saying `inbox`, `spam` or `elsewhere` was read off a
     * real folder and is left exactly as it was.
     */
    public function recordLanding(
        string $runReference,
        string $address,
        string $folder,
        \DateTimeImmutable $now
    ): bool {
        $landed = SeedVerdict::fromFolder($folder);
        // **A folder that says nothing is not a landing.** `fromFolder()`
        // answers `Pending` for « the relay did not say », and writing
        // that down would stamp `recorded_at` on the row — which is the
        // guard `markMissingBefore()` reads, so the copy would be neither
        // found nor ever given up on: `pending` for ever, in a column the
        // screen shows as « en attente ».
        if ($landed === SeedVerdict::Pending) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'UPDATE mail_seed_copies
                SET verdict = ?, landed_folder = ?, recorded_at = ?
              WHERE run_reference = ? AND seed_address_blind_index = ?
                AND verdict IN (?, ?)'
        );
        $statement->execute([
            $landed->value,
            $folder,
            $now->format('Y-m-d H:i:s'),
            $runReference,
            $this->blindIndex($address),
            SeedVerdict::Pending->value,
            SeedVerdict::Missing->value,
        ]);

        // **Rows MATCHED, not rows changed**, which is why the guard is in
        // the WHERE rather than read off `rowCount()`: SQLite reports the
        // first and MySQL the second unless PDO::MYSQL_ATTR_FOUND_ROWS is
        // set, which this application does not set
        // (`docs/quality-pipeline.md`). Asking the WHERE clause the
        // question makes the answer the same on both engines.
        return $statement->rowCount() > 0;
    }

    /**
     * Writes down which relay accepted this box's copy of this run (issue
     * #1831, C4) — after the send, since the row is claimed before it.
     *
     * The local send is relay 0, like everywhere else in the chain. No
     * foreign key: a relay deleted later leaves a number the page names
     * « relais supprimé ».
     */
    public function recordRelay(string $runReference, string $address, int $providerId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE mail_seed_copies SET relay_id = ?
              WHERE run_reference = ? AND seed_address_blind_index = ?'
        );
        $statement->execute([$providerId, $runReference, $this->blindIndex($address)]);
    }

    /**
     * Turns copies nobody ever saw into `missing`.
     *
     * **A separate step rather than a computed state**, because « not yet »
     * and « never » differ only by elapsed time and a screen that computed
     * it on the fly would flip its own verdict as somebody watched. Written
     * down once, it stays what it was.
     *
     * @return int how many were given up on
     */
    public function markMissingBefore(\DateTimeImmutable $cut): int
    {
        // **`recorded_at IS NULL` is the guard that matters**, and it is
        // belt to the braces of `SeedVerdict::fromFolder()` never
        // answering `Pending` for a folder it was actually told. A row
        // whose landing WAS written down is a copy that demonstrably
        // arrived; flipping it to « jamais arrivé » because its verdict
        // happened to read `pending` is how this screen showed the
        // gravest badge it has beside the folder name the copy was found
        // in — and fed that fabricated `missing` to the routing.
        $statement = $this->pdo->prepare(
            'UPDATE mail_seed_copies
                SET verdict = ?, recorded_at = ?
              WHERE verdict = ? AND recorded_at IS NULL AND sent_at < ?'
        );
        $statement->execute([
            SeedVerdict::Missing->value,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            SeedVerdict::Pending->value,
            $cut->format('Y-m-d H:i:s'),
        ]);

        return $statement->rowCount();
    }

    /**
     * Every copy of one run, so the consumer can find which box an arrival
     * belongs to — the one caller that needs the addresses back.
     *
     * @return list<SeedCopy>
     */
    public function forRun(string $runReference): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM mail_seed_copies WHERE run_reference = ? ORDER BY provider ASC, id ASC'
        );
        $statement->execute([$runReference]);

        return $this->hydrateAll($statement);
    }

    /**
     * The runs of the window, most recent first, each with its copies —
     * which is the shape the screen draws: one row per run, one column per
     * provider.
     *
     * @return array<string, list<SeedCopy>> keyed by run reference
     */
    public function runsSince(\DateTimeImmutable $since, int $limit = 50): array
    {
        // **The inner query is wrapped in a derived table, and that is not
        // a style choice.** MySQL refuses `LIMIT` directly inside
        // `IN (SELECT …)` — « This version of MySQL doesn't yet support
        // 'LIMIT & IN/ALL/ANY/SOME subquery' », error 1235 — while SQLite
        // and MariaDB both accept it. So the first version passed every
        // local run and both database jobs, and would have thrown a
        // `PDOException` the first time this page was opened on the one
        // engine a production site is most likely to be running. The
        // extra `SELECT` around it is what makes the subquery a derived
        // table, which MySQL does allow.
        $statement = $this->pdo->prepare(
            'SELECT c.*
               FROM mail_seed_copies c
              WHERE c.run_reference IN (
                    SELECT run_reference FROM (
                        SELECT run_reference, MAX(sent_at) AS latest_sent_at
                          FROM mail_seed_copies
                         WHERE sent_at >= :since
                         GROUP BY run_reference
                         ORDER BY latest_sent_at DESC
                         LIMIT :limit
                    ) AS recent_runs
              )
              ORDER BY c.sent_at DESC, c.id ASC'
        );
        $statement->bindValue(':since', $since->format('Y-m-d H:i:s'));
        $statement->bindValue(':limit', max(1, $limit), \PDO::PARAM_INT);
        $statement->execute();

        // Sorted again once each copy carries its attributed provider:
        // the column order the screen draws follows the provider the copy
        // is COUNTED under, which the database can no longer see. Same
        // keys as the SQL had — sent_at, then provider, then id.
        $copies = $this->hydrateAll($statement, attributed: true);
        usort(
            $copies,
            static fn(SeedCopy $a, SeedCopy $b): int => [$b->sentAt, $a->provider, $a->id]
                <=> [$a->sentAt, $b->provider, $b->id]
        );

        $runs = [];
        foreach ($copies as $copy) {
            $runs[$copy->runReference][] = $copy;
        }

        return $runs;
    }

    /**
     * The counts the support archive carries and the routing reads:
     * per provider, how many landed where.
     *
     * **Uncapped, and separate from the listing above for that reason** —
     * a total summed from a capped list is a total of whatever fitted, the
     * defect IT-06 shipped and had to fix twice.
     *
     * **`runs` counts distinct MAILINGS, not copies**, and the two are
     * very different evidence: five boxes at one provider on one mailing
     * say one thing five times. A sample size read off the copies would
     * cross any threshold on a single observation — which is the noise
     * D13 exists to refuse, and which a test caught this method claiming
     * to guard against while it did not.
     *
     * @return list<array{provider: string, runs: int, inbox: int, spam: int, missing: int,
     *     elsewhere: int, pending: int}>
     */
    public function tallyByProviderSince(\DateTimeImmutable $since): array
    {
        // Two aggregates rather than the rows, so the memory this costs
        // follows the number of domains and mailings, never of copies:
        // the counts per stored domain and verdict, and which mailings
        // each stored domain answered in. Both are then folded under the
        // attributed provider (see `attributed()`), and the second is what
        // keeps `runs` distinct ACROSS the domains folded together — a
        // gmail.com box and a box Google hosts answering the same mailing
        // are still one mailing.
        $counts = $this->pdo->prepare(
            'SELECT provider, verdict, COUNT(*) AS copies
               FROM mail_seed_copies
              WHERE sent_at >= :since
              GROUP BY provider, verdict'
        );
        $counts->bindValue(':since', $since->format('Y-m-d H:i:s'));
        $counts->execute();

        $answeredRuns = $this->pdo->prepare(
            'SELECT DISTINCT provider, run_reference
               FROM mail_seed_copies
              WHERE sent_at >= :since AND verdict <> :pending'
        );
        $answeredRuns->bindValue(':since', $since->format('Y-m-d H:i:s'));
        $answeredRuns->bindValue(':pending', SeedVerdict::Pending->value);
        $answeredRuns->execute();

        /** @var array<string, array<string, int>> $verdicts */
        $verdicts = [];
        foreach ($counts->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $provider = $this->attributed((string) $row['provider']);
            $verdicts[$provider] ??= array_fill_keys(self::TALLIED, 0);
            $verdict = (string) $row['verdict'];
            if (isset($verdicts[$provider][$verdict])) {
                $verdicts[$provider][$verdict] += (int) $row['copies'];
            }
        }

        /** @var array<string, array<string, true>> $runs */
        $runs = [];
        foreach ($answeredRuns->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $runs[$this->attributed((string) $row['provider'])][(string) $row['run_reference']] = true;
        }

        ksort($verdicts, SORT_STRING);

        $tally = [];
        foreach ($verdicts as $provider => $counted) {
            $tally[] = [
                'provider' => (string) $provider,
                'runs' => count($runs[$provider] ?? []),
                'inbox' => $counted['inbox'],
                'spam' => $counted['spam'],
                'missing' => $counted['missing'],
                'elsewhere' => $counted['elsewhere'],
                'pending' => $counted['pending'],
            ];
        }

        return $tally;
    }

    /**
     * Which relays carried the answered copies of each provider — the mix
     * the seeds page prints beside a row (issue #1831, C4), so a figure that
     * blends two relays says so.
     *
     * Answered copies only, the ones {@see tallyByProviderSince()} draws its
     * verdicts from; a pending copy has measured nothing yet. Folded under
     * the attributed provider like the tally. A null relay is a copy sent
     * before the column existed, deferred, or sent without a chain.
     *
     * @return array<string, list<array{relay_id: ?int, copies: int}>>
     *   keyed by attributed provider, most copies first
     */
    public function relaysByProviderSince(\DateTimeImmutable $since): array
    {
        $statement = $this->pdo->prepare(
            'SELECT provider, relay_id, COUNT(*) AS copies
               FROM mail_seed_copies
              WHERE sent_at >= :since AND verdict <> :pending
              GROUP BY provider, relay_id'
        );
        $statement->bindValue(':since', $since->format('Y-m-d H:i:s'));
        $statement->bindValue(':pending', SeedVerdict::Pending->value);
        $statement->execute();

        /** @var array<string, array<string, array{relay_id: ?int, copies: int}>> $mix */
        $mix = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $provider = $this->attributed((string) $row['provider']);
            $relayId = $row['relay_id'] === null ? null : (int) $row['relay_id'];
            $key = $relayId === null ? '' : (string) $relayId;
            $mix[$provider][$key] ??= ['relay_id' => $relayId, 'copies' => 0];
            $mix[$provider][$key]['copies'] += (int) $row['copies'];
        }

        $byProvider = [];
        foreach ($mix as $provider => $relays) {
            $relays = array_values($relays);
            usort(
                $relays,
                static fn(array $a, array $b): int => [$b['copies'], $a['relay_id'] ?? PHP_INT_MAX]
                    <=> [$a['copies'], $b['relay_id'] ?? PHP_INT_MAX]
            );
            $byProvider[(string) $provider] = $relays;
        }

        return $byProvider;
    }

    /**
     * One row per (provider × mailing), with that mailing's answered copies
     * and how many reached an inbox — the shape
     * {@see \Core\Mail\Feedback\Trend\WeeklySeries} consumes (issue #420).
     *
     * **`sample` is 1 and `total` is the answered copies, and the difference
     * is the whole point.** The evidence a week carries is counted in
     * MAILINGS, for the reason {@see \Core\Mail\Feedback\Seed\DomainRouting::MINIMUM_RUNS}
     * gives — five copies of one mailing to five boxes say one thing five
     * times — while the share stays inbox copies over answered copies,
     * because that is what {@see self::tallyByProviderSince()} already puts on
     * the ranking screen. A trend that computed the share per mailing instead
     * would be a second answer to the same question, and the two screens would
     * eventually disagree about the same provider.
     *
     * **Pending copies are excluded from both**, exactly as the ranking does:
     * a copy nobody has answered for is not evidence yet, and counting it
     * either way would make the curve move as the sweep runs rather than as
     * delivery changes. A mailing whose every copy is still pending therefore
     * contributes no row at all — not a row of zeros, which would read as a
     * mailing that landed nowhere.
     *
     * **Dated by `sent_at`, like the purge**, so the points and the edge the
     * curve stops at cannot disagree about which week a mailing belongs to.
     *
     * **And grouped under the ATTRIBUTED provider** (issue #422), like the
     * ranking above it. Grouping on the stored column would draw a line for
     * `famille-durand.be` beside `gmail.com` while the table above it counts
     * that box under Google — the two screens disagreeing about the same
     * provider, which is precisely what the paragraph above refuses. Two
     * stored domains folding onto one provider then hold the same mailing
     * twice, so the rows are merged rather than appended: **one mailing at a
     * provider is one unit of evidence, whatever the number of its boxes**.
     *
     * @return array<string, list<array{at: \DateTimeImmutable, sample: int, hits: int, total: int}>>
     *   keyed by attributed provider, each list ordered oldest first
     */
    public function landingsPerRunSince(\DateTimeImmutable $since): array
    {
        $statement = $this->pdo->prepare(
            'SELECT provider,
                    run_reference,
                    MIN(sent_at) AS sent_at,
                    COUNT(*) AS answered,
                    SUM(CASE WHEN verdict = \'inbox\' THEN 1 ELSE 0 END) AS inbox
               FROM mail_seed_copies
              WHERE sent_at >= :since
                AND verdict <> \'pending\'
              GROUP BY provider, run_reference
              ORDER BY provider ASC, sent_at ASC'
        );
        $statement->bindValue(':since', $since->format('Y-m-d H:i:s'));
        $statement->execute();

        // Keyed by run while the attribution folds, so a mailing that reached
        // two of a provider's domains stays one row. The key is dropped on
        // the way out: the series wants a list, in order.
        $byProvider = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $provider = $this->attributed((string) $row['provider']);
            $run = (string) $row['run_reference'];
            // MIN(sent_at) over a group of a NOT NULL column, so the value is
            // always there — and read the way every other stored date in this
            // class is (SECURITY.md § 35).
            $at = DateInput::requireFromStorage(
                (string) $row['sent_at'],
                'mail_seed_copies.sent_at'
            );

            $existing = $byProvider[$provider][$run] ?? null;
            $byProvider[$provider][$run] = [
                // The earliest send of the mailing at this provider, so a
                // second domain's later row cannot move the mailing's week.
                'at' => $existing === null ? $at : min($existing['at'], $at),
                // One mailing, however many boxes and however many of this
                // provider's domains it reached.
                'sample' => 1,
                'hits' => ($existing['hits'] ?? 0) + (int) $row['inbox'],
                'total' => ($existing['total'] ?? 0) + (int) $row['answered'],
            ];
        }

        // Alphabetical, like the ranking's own `ksort()` after it folds: the
        // SQL ordered the STORED domains, and the attribution reorders them.
        ksort($byProvider, SORT_STRING);

        return array_map(
            static function (array $runs): array {
                // Oldest first, which the SQL gave per stored domain but not
                // across two that folded into one provider.
                usort($runs, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

                return $runs;
            },
            $byProvider
        );
    }

    /**
     * The domains of the boxes that have been measured, so the MX task
     * attributes them too (issue #422). The stored column, never the
     * attributed one: this is the question, not the answer. Each comes
     * with its last send, which is when the site last wrote to it — the
     * date its retention counts from, never the day the task happens to run.
     *
     * @return list<array{domain: string, last_sent_at: \DateTimeImmutable}>
     */
    public function measuredDomains(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT provider, MAX(sent_at) AS last_sent_at FROM mail_seed_copies GROUP BY provider ORDER BY provider'
        );
        $statement->execute();

        return array_map(
            static fn(array $row): array => [
                'domain' => (string) $row['provider'],
                'last_sent_at' => DateInput::requireFromStorage(
                    (string) $row['last_sent_at'],
                    'mail_seed_copies.sent_at'
                ),
            ],
            $statement->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /** Operational data, so it purges — on the send, which is its only date. */
    public function purgeBefore(\DateTimeImmutable $cut): int
    {
        $statement = $this->pdo->prepare('DELETE FROM mail_seed_copies WHERE sent_at < ?');
        $statement->execute([$cut->format('Y-m-d H:i:s')]);

        return $statement->rowCount();
    }

    /**
     * @return list<SeedCopy>
     */
    private function hydrateAll(\PDOStatement $statement, bool $attributed = false): array
    {
        $copies = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $copies[] = new SeedCopy(
                (int) $row['id'],
                (string) $row['run_reference'],
                $this->encryption->decrypt((string) $row['seed_address_encrypted'], self::CONTEXT),
                $attributed ? $this->attributed((string) $row['provider']) : (string) $row['provider'],
                // **Never the raw constructor on a stored moment.** It
                // throws on a malformed string — one bad row and the page
                // is a 500 — and, worse, answers *now* for an empty one,
                // so a copy would silently claim to have been sent today
                // and re-enter every thirty-day window for ever.
                // `sent_at` is `NOT NULL`, hence the `require` form;
                // `recorded_at` is null until a landing is found.
                DateInput::requireFromStorage((string) $row['sent_at'], 'mail_seed_copies.sent_at'),
                SeedVerdict::from((string) $row['verdict']),
                $row['landed_folder'] === null ? null : (string) $row['landed_folder'],
                DateInput::fromStorage($row['recorded_at'] === null ? null : (string) $row['recorded_at']),
                $row['relay_id'] === null ? null : (int) $row['relay_id']
            );
        }

        return $copies;
    }

    /**
     * The value the header actually carries: the run reference plus a
     * keyed tag of it.
     *
     * **A bare run reference on that header is forgeable, and the boxes
     * are not secret.** A reference is `mass_mail:<id>` — a plain
     * auto-increment — and a seed box is an ordinary mailbox whose
     * address anyone may learn. Without this, anybody able to send mail
     * to one could stamp `X-ScoutMagic-Seed: mass_mail:7`, land in
     * whichever folder they like, and have the site record that verdict
     * for a real mailing: `recordLanding()`'s `verdict = 'pending'` guard
     * makes it first-writer-wins, and the forgery arrives before the real
     * copy is polled. With automatic routing on, enough of those move a
     * whole provider's traffic on fabricated evidence.
     *
     * The tag is `EncryptionService::blindIndex()` under its own purpose,
     * so it is keyed by this installation's secret and cannot be computed
     * by anybody who does not hold it. Truncated to 32 hex characters:
     * 128 bits, which is not brute-forceable, and a header that stays a
     * header.
     */
    public function stamp(string $runReference): string
    {
        return $runReference . '.' . substr(
            $this->encryption->blindIndex($runReference, self::STAMP_PURPOSE),
            0,
            32
        );
    }

    /**
     * The run reference a stamp vouches for, or null when it vouches for
     * nothing.
     *
     * Compared with `hash_equals()`: a timing oracle on this would let
     * somebody recover a valid tag one character at a time, and the
     * comparison costs nothing.
     */
    public function referenceFromStamp(string $stamp): ?string
    {
        // From the LAST dot: a run reference may contain one, and
        // splitting from the first would hand the tag a truncated
        // reference to vouch for.
        $cut = strrpos($stamp, '.');
        if ($cut === false || $cut === 0) {
            return null;
        }

        $reference = substr($stamp, 0, $cut);

        return hash_equals($this->stamp($reference), $stamp) ? $reference : null;
    }

    private function blindIndex(string $address): string
    {
        return $this->encryption->blindIndex(
            EncryptionService::normalizeEmailForIndex($address),
            self::BLIND_INDEX_PURPOSE
        );
    }

    /** The driver's own code, never SQLSTATE 23000 alone (IT-06's lesson). */
    private static function isDuplicateKey(\PDOException $exception): bool
    {
        if (($exception->errorInfo[0] ?? '') !== '23000') {
            return false;
        }

        return in_array($exception->errorInfo[1] ?? null, [1062, 19, 7], true);
    }
}
