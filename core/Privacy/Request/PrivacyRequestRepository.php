<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Database\TransactionScope;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `privacy_requests` and `privacy_request_notes`: the only place a
 * data-subject request is encrypted or decrypted (chantier RGPD, IT-10).
 *
 * In clear: what the deadline, the attention point, the journal and the
 * purge need — the type, the status, the dates, the record ids and the
 * `email` blind index of an address. Encrypted, each under its
 * `table.column` context: the person as noted, the requester, the content
 * and every note, which name somebody.
 */
class PrivacyRequestRepository
{
    private const TABLE = 'privacy_requests';

    private const NOTES = 'privacy_request_notes';

    /** The purpose of the core's shared address index (user_accounts, member_years…). */
    public const EMAIL_PURPOSE = 'email';

    private const COLUMNS = 'id, request_type, status, subject_kind, subject_member_id, subject_user_account_id,
        subject_label_encrypted, requester_encrypted, details_encrypted, received_on, extension_notified_on,
        closed_at, revision, created_at';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /**
     * Every request, newest reception first (the service orders them for
     * the page).
     *
     * @return list<PrivacyRequest>
     */
    public function findAll(): array
    {
        $statement = $this->pdo->query(
            'SELECT ' . self::COLUMNS . ' FROM privacy_requests ORDER BY received_on DESC, id DESC'
        );
        $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];

        return array_map(fn (array $row): PrivacyRequest => $this->hydrate($row), $rows);
    }

    public function find(int $id): ?PrivacyRequest
    {
        return $this->findOne($id, false);
    }

    /**
     * {@see find()} as a locking read, inside {@see atomically()}: the row
     * as committed last, held until the transaction ends — a second save
     * waits, then compares against this one's.
     */
    public function findForUpdate(int $id): ?PrivacyRequest
    {
        return $this->findOne($id, true);
    }

    /**
     * Runs $work in one transaction on this repository's connection, or in
     * the caller's if one is open.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed
    {
        return TransactionScope::run($this->pdo, $work);
    }

    /**
     * @param array{
     *     type: PrivacyRequestType,
     *     subject_kind: PrivacyRequestSubjectKind,
     *     subject_member_id: int|null,
     *     subject_user_account_id: int|null,
     *     subject_email: string|null,
     *     subject_label: string,
     *     requester: string,
     *     details: string,
     *     received_on: \DateTimeImmutable,
     *     extension_notified_on: \DateTimeImmutable|null
     * } $request
     * @return int the new request's id
     */
    public function create(array $request, \DateTimeImmutable $at): int
    {
        $now = $at->format('Y-m-d H:i:s');
        $email = $request['subject_email'];
        $this->pdo->prepare(
            'INSERT INTO privacy_requests
                (request_type, status, subject_kind, subject_member_id, subject_user_account_id,
                 subject_email_blind_index, subject_label_encrypted, requester_encrypted, details_encrypted,
                 received_on, extension_notified_on, closed_at, revision, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 1, ?, ?)'
        )->execute([
            $request['type']->value,
            PrivacyRequestStatus::Received->value,
            $request['subject_kind']->value,
            $request['subject_member_id'],
            $request['subject_user_account_id'],
            $email === null || $email === ''
                ? null
                : $this->encryption->blindIndex(EncryptionService::normalizeEmailForIndex($email), self::EMAIL_PURPOSE),
            $this->encryption->encrypt($request['subject_label'], self::TABLE . '.subject_label'),
            $this->seal('requester', $request['requester']),
            $this->seal('details', $request['details']),
            $request['received_on']->format('Y-m-d'),
            $request['extension_notified_on']?->format('Y-m-d'),
            $now,
            $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Rewrites what a follow-up may change, and moves the revision on. Call
     * it inside {@see atomically()}, after {@see findForUpdate()} checked
     * the revision the page showed: the row is then this transaction's.
     *
     * @param array{
     *     type: PrivacyRequestType,
     *     status: PrivacyRequestStatus,
     *     requester: string,
     *     details: string,
     *     received_on: \DateTimeImmutable,
     *     extension_notified_on: \DateTimeImmutable|null,
     *     closed_at: \DateTimeImmutable|null
     * } $request
     */
    public function update(int $id, array $request, \DateTimeImmutable $at): void
    {
        $this->pdo->prepare(
            'UPDATE privacy_requests
             SET request_type = ?, status = ?, requester_encrypted = ?, details_encrypted = ?, received_on = ?,
                 extension_notified_on = ?, closed_at = ?, revision = revision + 1, updated_at = ?
             WHERE id = ?'
        )->execute([
            $request['type']->value,
            $request['status']->value,
            $this->seal('requester', $request['requester']),
            $this->seal('details', $request['details']),
            $request['received_on']->format('Y-m-d'),
            $request['extension_notified_on']?->format('Y-m-d'),
            $request['closed_at']?->format('Y-m-d H:i:s'),
            $at->format('Y-m-d H:i:s'),
            $id,
        ]);
    }

    /**
     * Moves the revision on without changing a field — an erasure executed
     * for the request (IT-11): a page shown before it can no longer save, or
     * confirm the same erasure a second time. Inside {@see atomically()}.
     */
    public function touch(int $id, \DateTimeImmutable $at): void
    {
        $this->pdo->prepare('UPDATE privacy_requests SET revision = revision + 1, updated_at = ? WHERE id = ?')
            ->execute([$at->format('Y-m-d H:i:s'), $id]);
    }

    /** @return int the note's id */
    public function addNote(int $requestId, string $text, \DateTimeImmutable $at): int
    {
        $this->pdo->prepare(
            'INSERT INTO privacy_request_notes (request_id, note_encrypted, created_at) VALUES (?, ?, ?)'
        )->execute([
            $requestId,
            $this->encryption->encrypt($text, self::NOTES . '.note'),
            $at->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * The notes of one request, in the order they were written.
     *
     * @return list<PrivacyRequestNote>
     */
    public function notes(int $requestId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, request_id, note_encrypted, created_at FROM privacy_request_notes
             WHERE request_id = ? ORDER BY id'
        );
        $statement->execute([$requestId]);

        return array_map(fn (array $row): PrivacyRequestNote => new PrivacyRequestNote(
            (int) $row['id'],
            (int) $row['request_id'],
            $this->open(self::NOTES . '.note', $row['note_encrypted']),
            DateInput::requireFromStorage((string) $row['created_at'], self::NOTES . '.created_at')
        ), $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** How many follow-up notes a request has — inside {@see atomically()}, after its row was locked. */
    public function noteCount(int $requestId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM privacy_request_notes WHERE request_id = ?');
        $statement->execute([$requestId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Deletes one request — and, by their cascades, its notes and its copy
     * of the data, of which the caller has checked there are none. Call it
     * inside {@see atomically()}, after {@see findForUpdate()}.
     *
     * @return bool whether a row was deleted
     */
    public function delete(int $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM privacy_requests WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    /**
     * The reception and extension dates of every open request — a request
     * is open until its closing moment is recorded, whatever its status
     * says —, and nothing else: no name, nothing decrypted. What the
     * attention point counts.
     *
     * @return list<array{received_on: \DateTimeImmutable, extension_notified_on: \DateTimeImmutable|null}>
     */
    public function openDeadlines(): array
    {
        $statement = $this->pdo->query(
            'SELECT received_on, extension_notified_on FROM privacy_requests WHERE closed_at IS NULL ORDER BY id'
        );
        $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];

        return array_map(static fn (array $row): array => [
            'received_on' => self::date((string) $row['received_on'], 'received_on'),
            'extension_notified_on' => $row['extension_notified_on'] === null
                ? null
                : self::date((string) $row['extension_notified_on'], 'extension_notified_on'),
        ], $rows);
    }

    /**
     * Erases the requests closed before $cutoff, their notes with them (by
     * the cascade of `fk_privacy_request_notes_request`). An open request
     * is never erased, however old.
     *
     * @return int the requests erased
     */
    public function deleteClosedBefore(\DateTimeImmutable $cutoff): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM privacy_requests WHERE closed_at IS NOT NULL AND closed_at < ?'
        );
        $statement->execute([$cutoff->format('Y-m-d H:i:s')]);

        return $statement->rowCount();
    }

    /**
     * A member's latest scout year — its row, the one the member's page
     * opens on —, with its first and last name decrypted; null when the
     * member has no year or none decrypts.
     *
     * @return array{member_year_id: int, first_name: string, last_name: string}|null
     */
    public function memberLatestYear(int $memberId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT my.id, my.first_name_encrypted, my.last_name_encrypted
             FROM member_years my
             JOIN scout_years sy ON sy.id = my.scout_year_id
             WHERE my.member_id = ?
             ORDER BY sy.start_date DESC, my.id DESC'
        );
        $statement->execute([$memberId]);
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            try {
                return [
                    'member_year_id' => (int) $row['id'],
                    'first_name' => $this->encryption->decrypt(
                        (string) $row['first_name_encrypted'],
                        'member_years.first_name'
                    ),
                    'last_name' => $this->encryption->decrypt(
                        (string) $row['last_name_encrypted'],
                        'member_years.last_name'
                    ),
                ];
            } catch (DecryptionException) {
                continue;
            }
        }

        return null;
    }

    /**
     * One request, read plainly or as a locking read: ` FOR UPDATE`, except
     * on SQLite, which has no such clause and serialises its writers itself
     * (the convention of Core\Security\PasswordResetRepository). Two literal
     * statements rather than one with a clause appended: nothing but a
     * literal is ever concatenated into SQL (Tests\Security\SqlInjectionAuditTest).
     */
    private function findOne(int $id, bool $lock): ?PrivacyRequest
    {
        $statement = $lock && $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            ? $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM privacy_requests WHERE id = ? FOR UPDATE')
            : $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM privacy_requests WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    private function seal(string $field, string $value): ?string
    {
        return $value === '' ? null : $this->encryption->encrypt($value, self::TABLE . '.' . $field);
    }

    private function open(string $context, mixed $value): string
    {
        return is_string($value) && $value !== '' ? $this->encryption->decrypt($value, $context) : '';
    }

    private static function date(string $value, string $column): \DateTimeImmutable
    {
        return DateInput::iso($value)
            ?? throw new \RuntimeException('Not a stored date: ' . self::TABLE . '.' . $column . '.');
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): PrivacyRequest
    {
        return new PrivacyRequest(
            (int) $row['id'],
            PrivacyRequestType::tryFrom((string) $row['request_type']),
            PrivacyRequestStatus::tryFrom((string) $row['status']),
            PrivacyRequestSubjectKind::tryFrom((string) $row['subject_kind']),
            $row['subject_member_id'] === null ? null : (int) $row['subject_member_id'],
            $row['subject_user_account_id'] === null ? null : (int) $row['subject_user_account_id'],
            $this->open(self::TABLE . '.subject_label', $row['subject_label_encrypted']),
            $this->open(self::TABLE . '.requester', $row['requester_encrypted']),
            $this->open(self::TABLE . '.details', $row['details_encrypted']),
            self::date((string) $row['received_on'], 'received_on'),
            $row['extension_notified_on'] === null
                ? null
                : self::date((string) $row['extension_notified_on'], 'extension_notified_on'),
            $row['closed_at'] === null
                ? null
                : DateInput::requireFromStorage((string) $row['closed_at'], self::TABLE . '.closed_at'),
            (int) $row['revision'],
            DateInput::requireFromStorage((string) $row['created_at'], self::TABLE . '.created_at')
        );
    }
}
