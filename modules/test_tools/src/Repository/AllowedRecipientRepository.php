<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\TestTools\Repository;

use Core\Database\AdvisoryLock;
use Core\Security\EncryptionService;

/**
 * The mail sandbox's allowed recipients (issue #1702): the only place one
 * of these addresses is ever encrypted, decrypted or indexed.
 *
 * Callers hand this class addresses that are already validated and
 * normalised (Modules\TestTools\Service\MailSandboxService::
 * normalizedRecipients()); it does no validation of its own beyond
 * normalising again, so that the index it computes and the one a lookup
 * computes can never disagree.
 */
class AllowedRecipientRepository
{
    /** One context per column (SECURITY.md §30). */
    private const ENCRYPTION_PURPOSE = 'mail_capture_allowed_recipients.address';

    /**
     * A purpose of its own, NOT the shared `email` identity purpose: the
     * list is matched against outgoing recipients and nothing else, so no
     * other table's index has any business being comparable with it.
     */
    public const BLIND_INDEX_PURPOSE = 'mail_capture_allowed_recipient';

    /**
     * One save at a time. Two saves that both read the list before either
     * commits would each keep the rows the other added, and the stored
     * list would be the union of two lists nobody submitted. A row lock
     * cannot prevent that on an empty table (two `FOR UPDATE` gap locks
     * coexist, then the inserts deadlock), so the pair is serialised by a
     * named lock instead — timeout 0, the loser stands down.
     */
    public const SAVE_LOCK = 'mail_capture_allowed_recipients_save';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Every allowed address, decrypted, in alphabetical order — the order
     * the dialog shows them in, and the same on every read.
     *
     * @return list<string>
     */
    public function addresses(): array
    {
        $statement = $this->pdo->query('SELECT address FROM mail_capture_allowed_recipients');
        $rows = $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_COLUMN);

        $addresses = [];
        foreach ($rows as $cipher) {
            $addresses[] = $this->encryption->decrypt((string) $cipher, self::ENCRYPTION_PURPOSE);
        }
        sort($addresses, SORT_STRING);

        return $addresses;
    }

    public function count(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM mail_capture_allowed_recipients');

        return $statement === false ? 0 : (int) $statement->fetchColumn();
    }

    /**
     * Whether EVERY one of $addresses is on the list.
     *
     * An empty set answers false: a message with no recipient at all is
     * not one this list can vouch for, and « nothing to check » must never
     * read as « allowed ». Compared by blind index, so nothing is
     * decrypted on the send path.
     *
     * @param list<string> $addresses
     */
    public function allowsAll(array $addresses): bool
    {
        $indexes = [];
        foreach ($addresses as $address) {
            $normalized = EncryptionService::normalizeEmailForIndex($address);
            if ($normalized === '') {
                return false;
            }
            $indexes[$this->index($normalized)] = true;
        }

        if ($indexes === []) {
            return false;
        }

        $placeholders = implode(', ', array_fill(0, count($indexes), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM mail_capture_allowed_recipients WHERE address_blind_index IN (' . $placeholders . ')'
        );
        $stmt->execute(array_keys($indexes));

        return (int) $stmt->fetchColumn() === count($indexes);
    }

    /**
     * Makes the list exactly $addresses, in one transaction: either the
     * whole new list is in place, or the old one still is.
     *
     * Rows already on the list are kept (only re-encrypted in place) rather
     * than deleted and re-inserted, so the counts returned are the real difference between
     * the two lists — what the journal entry reports.
     *
     * Null when another save holds {@see SAVE_LOCK}: nothing was changed.
     *
     * @param list<string> $addresses Already validated and normalised.
     * @return array{added: int, removed: int}|null
     */
    public function replaceAll(array $addresses): ?array
    {
        if (!AdvisoryLock::acquire($this->pdo, self::SAVE_LOCK)) {
            return null;
        }

        try {
            return $this->replaceAllLocked($addresses);
        } finally {
            AdvisoryLock::release($this->pdo, self::SAVE_LOCK);
        }
    }

    /**
     * @param list<string> $addresses
     * @return array{added: int, removed: int}
     */
    private function replaceAllLocked(array $addresses): array
    {
        $wanted = [];
        foreach ($addresses as $address) {
            $normalized = EncryptionService::normalizeEmailForIndex($address);
            $wanted[$this->index($normalized)] = $normalized;
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->query('SELECT id, address_blind_index FROM mail_capture_allowed_recipients');
            $existing = $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_KEY_PAIR);

            $removed = 0;
            $delete = $this->pdo->prepare('DELETE FROM mail_capture_allowed_recipients WHERE id = ?');
            foreach ($existing as $id => $index) {
                if (!isset($wanted[(string) $index])) {
                    $delete->execute([(int) $id]);
                    $removed++;
                }
            }

            // A kept row is re-encrypted rather than left alone: one whose
            // ciphertext no longer decrypts is repaired by saving the same
            // address again, which is what the page tells the operator to do.
            $kept = array_flip(array_map('strval', $existing));
            $rewrite = $this->pdo->prepare('UPDATE mail_capture_allowed_recipients SET address = ? WHERE id = ?');
            foreach ($kept as $index => $id) {
                if (isset($wanted[$index])) {
                    $cipher = $this->encryption->encrypt($wanted[$index], self::ENCRYPTION_PURPOSE);
                    $rewrite->execute([$cipher, (int) $id]);
                }
            }
            $added = 0;
            $insert = $this->pdo->prepare(
                'INSERT INTO mail_capture_allowed_recipients (address, address_blind_index, created_at)
                 VALUES (?, ?, ?)'
            );
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            foreach ($wanted as $index => $address) {
                if (isset($kept[$index])) {
                    continue;
                }
                $insert->execute([$this->encryption->encrypt($address, self::ENCRYPTION_PURPOSE), $index, $now]);
                $added++;
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return ['added' => $added, 'removed' => $removed];
    }

    private function index(string $normalized): string
    {
        return $this->encryption->blindIndex($normalized, self::BLIND_INDEX_PURPOSE);
    }
}
