<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\CoreProvider;

use Core\GettingStarted\GettingStartedStep;
use Core\Member\MemberNoteRepository;
use Core\Photo\PersonPhotoOwnershipChecker;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;

/**
 * The SQL and the decryption behind {@see CorePersonalDataProvider}: the
 * core's own tables that hold a member, an account or an address
 * (docs/privacy/inventory.md, section 2). No module table, ever (§7.4).
 *
 * Counting and deleting go through one whitelist, {@see TARGETS}: a kind of
 * row is a table and the columns that point at the subject, written here
 * once, so the preview counts exactly what the erasure deletes. The one
 * kind that needs two keys at once — the notifications sent to the account
 * that are not about one of the subject's members — has its own pair,
 * {@see countAccountNotifications()} and {@see deleteAccountNotifications()}.
 */
class CorePersonalDataRepository
{
    /** The shared identity purpose of every core address index (EncryptionService::blindIndex()). */
    public const EMAIL_PURPOSE = 'email';

    /**
     * kind => [table, columns pointing at the subject, what they hold].
     * `member` columns take member ids, `account` columns account ids,
     * `email` columns the core's `email` blind index of an address.
     */
    public const TARGETS = [
        'member_duplicate_candidates' => [
            'member_duplicate_candidates',
            ['kept_member_id', 'duplicate_member_id'],
            'member',
        ],
        'fees_roster_snapshot_members' => ['fees_roster_snapshot_members', ['member_id'], 'member'],
        'member_notes' => ['member_notes', ['member_id'], 'member'],
        'member_emails' => ['member_emails', ['member_id'], 'member'],
        'member_email_alert_log' => ['member_email_alert_log', ['member_id'], 'member'],
        'member_desk_id_aliases' => ['member_desk_id_aliases', ['member_id'], 'member'],
        'member_section_periods' => ['member_section_periods', ['member_id'], 'member'],
        'member_notifications' => ['notifications', ['member_id'], 'member'],
        'member_photos' => ['member_photos', ['member_id'], 'member'],
        'member_documents' => ['member_documents', ['member_id'], 'member'],
        'member_years' => ['member_years', ['member_id'], 'member'],
        'members' => ['members', ['id'], 'member'],
        'user_account_photos' => ['user_account_photos', ['user_account_id'], 'account'],
        // No foreign key to user_accounts (schema/core.sql): nothing takes
        // them with the account, so the erasure deletes them by id
        // (docs/privacy/inventory.md, section 5).
        'push_subscription_request_log' => ['push_subscription_request_log', ['user_account_id'], 'account'],
        'account_action_log' => ['account_action_log', ['user_account_id'], 'account'],
        'security_alert_slots' => ['security_alert_slots', ['user_account_id'], 'account'],
        'user_accounts' => ['user_accounts', ['id'], 'account'],
        'magic_links' => ['magic_links', ['email_blind_index'], 'email'],
        'password_reset_tokens' => ['password_reset_tokens', ['email_blind_index'], 'email'],
        'mail_bounce_states' => ['mail_bounce_states', ['email_blind_index'], 'email'],
        'mail_send_receipts' => ['mail_send_receipts', ['email_blind_index'], 'email'],
        // By address, as they are read back (chantier RGPD, IT-06): the
        // account column is set to NULL by its foreign key when the
        // account goes, and the address is what the row is about.
        'privacy_policy_acknowledgements' => ['privacy_policy_acknowledgements', ['email_blind_index'], 'email'],
    ];

    /** Shown in a copy for a value that no longer decrypts, rather than failing the whole copy. */
    public const UNREADABLE = '(illisible)';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /**
     * The core's `email` blind index of each address.
     *
     * @param list<string> $emailAddresses normalised
     * @return list<string>
     */
    public function emailIndexes(array $emailAddresses): array
    {
        return array_map(
            fn(string $email): string => $this->encryption->blindIndex($email, self::EMAIL_PURPOSE),
            $emailAddresses
        );
    }

    /**
     * @param list<int|string> $keys member ids, account ids or email
     *        indexes, as {@see TARGETS} says for $kind
     */
    public function count(string $kind, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }
        [$sql, $parameters] = $this->where($kind, $keys);
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . self::TARGETS[$kind][0] . $sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<int|string> $keys
     * @return int rows deleted
     */
    public function delete(string $kind, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }
        [$sql, $parameters] = $this->where($kind, $keys);
        $statement = $this->pdo->prepare('DELETE FROM ' . self::TARGETS[$kind][0] . $sql);
        $statement->execute($parameters);

        return $statement->rowCount();
    }

    /**
     * The notifications sent to these accounts that are NOT about one of
     * these members: a notification about the subject's member sent to the
     * subject's account is one row, counted and deleted under the member
     * (`member_notifications`), never twice.
     *
     * @param list<int> $accountIds
     * @param list<int> $memberIds
     */
    public function countAccountNotifications(array $accountIds, array $memberIds): int
    {
        if ($accountIds === []) {
            return 0;
        }
        $aboutMembers = self::membersToLeaveOut($memberIds);
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_account_id IN (' . self::placeholders($accountIds) . ')
             AND (member_id IS NULL OR member_id NOT IN (' . self::placeholders($aboutMembers) . '))'
        );
        $statement->execute([...$accountIds, ...$aboutMembers]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Deletes exactly what {@see countAccountNotifications()} counts.
     *
     * @param list<int> $accountIds
     * @param list<int> $memberIds
     * @return int rows deleted
     */
    public function deleteAccountNotifications(array $accountIds, array $memberIds): int
    {
        if ($accountIds === []) {
            return 0;
        }
        $aboutMembers = self::membersToLeaveOut($memberIds);
        $statement = $this->pdo->prepare(
            'DELETE FROM notifications WHERE user_account_id IN (' . self::placeholders($accountIds) . ')
             AND (member_id IS NULL OR member_id NOT IN (' . self::placeholders($aboutMembers) . '))'
        );
        $statement->execute([...$accountIds, ...$aboutMembers]);

        return $statement->rowCount();
    }

    /**
     * Unlink every record from the record it was merged into, so the rows
     * of one person can be deleted in any order (`fk_members_merged_into`
     * has no cascade). Only these records: a record of somebody else is
     * never merged into one of them, the subject holding every absorbed one.
     *
     * @param list<int> $memberIds
     */
    public function unlinkMerges(array $memberIds): void
    {
        if ($memberIds === []) {
            return;
        }
        $statement = $this->pdo->prepare(
            'UPDATE members SET merged_into_member_id = NULL WHERE id IN (' . self::placeholders($memberIds) . ')'
        );
        $statement->execute($memberIds);
    }

    /**
     * The files of these members: their yearly photos, their private
     * documents, any other file owned by them (`files.owner_member_id`),
     * and the photos a new one replaced. Replacing a photo repoints
     * `member_photos` at the new file and leaves the old one stamped
     * `owner_type = 'member_photo'`, `owner_id` = the member
     * (Core\Photo\MemberPhotoRepository::upsert()), with nothing else
     * pointing at it.
     *
     * @param list<int> $memberIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string, label: string}>
     */
    public function memberFiles(array $memberIds): array
    {
        if ($memberIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($memberIds), '?'));
        $files = [];

        $photos = $this->pdo->prepare(
            "SELECT f.id, f.relative_path, f.encrypted, f.mime_type, y.label AS year_label
             FROM member_photos p JOIN files f ON f.id = p.file_id JOIN scout_years y ON y.id = p.scout_year_id
             WHERE p.member_id IN ({$in}) ORDER BY y.start_date, f.id"
        );
        $photos->execute($memberIds);
        foreach ($photos->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $files[(int) $row['id']] = self::fileRow($row, 'Photo de l\'année ' . $row['year_label']);
        }

        $documents = $this->pdo->prepare(
            "SELECT f.id, f.relative_path, f.encrypted, f.mime_type, d.title
             FROM member_documents d JOIN files f ON f.id = d.file_id
             WHERE d.member_id IN ({$in}) ORDER BY d.created_at, f.id"
        );
        $documents->execute($memberIds);
        foreach ($documents->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $files[(int) $row['id']] ??= self::fileRow($row, 'Document : ' . $row['title']);
        }

        $owned = $this->pdo->prepare(
            "SELECT id, relative_path, encrypted, mime_type, original_name FROM files
             WHERE owner_member_id IN ({$in}) ORDER BY id"
        );
        $owned->execute($memberIds);
        foreach ($owned->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $files[(int) $row['id']] ??= self::fileRow($row, 'Fichier : ' . $row['original_name']);
        }

        $replaced = $this->pdo->prepare(
            "SELECT id, relative_path, encrypted, mime_type FROM files
             WHERE owner_type = ? AND owner_id IN ({$in}) ORDER BY id"
        );
        $replaced->execute([PersonPhotoOwnershipChecker::OWNER_MEMBER, ...$memberIds]);
        foreach ($replaced->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $files[(int) $row['id']] ??= self::fileRow($row, 'Ancienne photo');
        }

        return array_values($files);
    }

    /**
     * The photo of each account (`user_account_photos`).
     *
     * @param list<int> $accountIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string, label: string}>
     */
    public function accountFiles(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT f.id, f.relative_path, f.encrypted, f.mime_type FROM user_account_photos p
             JOIN files f ON f.id = p.file_id WHERE p.user_account_id IN (' . self::placeholders($accountIds) . ')
             ORDER BY f.id'
        );
        $statement->execute($accountIds);

        return array_map(
            static fn(array $row): array => self::fileRow($row, 'Photo du compte'),
            $statement->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * How many rows of $kind point at these files. The `file_id` of
     * `member_photos`, `member_documents` and `user_account_photos` has no
     * `ON DELETE` (schema/core.sql): while one of those rows remains, the
     * `files` row cannot be deleted.
     *
     * @param 'member_photos'|'member_documents'|'user_account_photos' $kind
     * @param list<int> $fileIds
     */
    public function countFileReferences(string $kind, array $fileIds): int
    {
        if ($fileIds === []) {
            return 0;
        }
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . self::TARGETS[$kind][0]
                . ' WHERE file_id IN (' . self::placeholders($fileIds) . ')'
        );
        $statement->execute($fileIds);

        return (int) $statement->fetchColumn();
    }

    /**
     * The `files` rows themselves — after the rows pointing at them are
     * gone. The files on disk are the engine's, after the commit.
     *
     * @param list<int> $fileIds
     */
    public function deleteFileRows(array $fileIds): int
    {
        if ($fileIds === []) {
            return 0;
        }
        $statement = $this->pdo->prepare('DELETE FROM files WHERE id IN (' . self::placeholders($fileIds) . ')');
        $statement->execute($fileIds);

        return $statement->rowCount();
    }

    // ── Reading, for a copy ────────────────────────────────────────────

    /**
     * @param list<int> $memberIds
     * @return list<array<string, string|int|null>>
     */
    public function memberRecords(array $memberIds): array
    {
        return $this->select(
            'SELECT id, desk_id, merged_into_member_id, merged_at, created_at'
                . ' FROM members WHERE id IN (%s) ORDER BY id',
            $memberIds
        );
    }

    /**
     * One row per scout year, decrypted.
     *
     * @param list<int> $memberIds
     * @return list<array<string, string|int|bool|null>>
     */
    public function memberYears(array $memberIds): array
    {
        $rows = $this->select(
            'SELECT my.*, y.label AS year_label FROM member_years my JOIN scout_years y ON y.id = my.scout_year_id
             WHERE my.member_id IN (%s) ORDER BY y.start_date, my.id',
            $memberIds
        );
        $years = [];
        foreach ($rows as $row) {
            $years[] = [
                'year' => (string) $row['year_label'],
                'first_name' => $this->decrypt($row['first_name_encrypted'] ?? null, 'member_years.first_name'),
                'last_name' => $this->decrypt($row['last_name_encrypted'] ?? null, 'member_years.last_name'),
                'totem' => $this->decrypt($row['totem_encrypted'] ?? null, 'member_years.totem'),
                'quali' => $this->decrypt($row['quali_encrypted'] ?? null, 'member_years.quali'),
                'gender' => $this->decrypt($row['gender_encrypted'] ?? null, 'member_years.gender'),
                'birth_date' => $this->decrypt($row['birth_date_encrypted'] ?? null, 'member_years.birth_date'),
                'phone' => $this->decrypt($row['phone_encrypted'] ?? null, 'member_years.phone'),
                'mobile' => $this->decrypt($row['mobile_encrypted'] ?? null, 'member_years.mobile'),
                'email' => $this->decrypt($row['email_encrypted'] ?? null, 'member_years.email'),
                'patrol' => $this->decrypt($row['patrol_encrypted'] ?? null, 'member_years.patrol'),
                'handicap' => $this->decrypt($row['handicap_encrypted'] ?? null, 'member_years.handicap'),
                'formation_level' => $row['formation_level'] ?? null,
                'supplementary_insurance' => $row['supplementary_insurance'] ?? null,
                'federation_mail_consent' => (bool) ($row['federation_mail_consent'] ?? false),
                'unit_mail_consent' => (bool) ($row['unit_mail_consent'] ?? false),
                'is_active' => (bool) ($row['is_active'] ?? false),
                'leaving' => (bool) ($row['leaving'] ?? false),
                'leaving_comment' => $this->decrypt(
                    $row['leaving_comment_encrypted'] ?? null,
                    'member_years.leaving_comment'
                ),
            ];
        }

        return $years;
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, string|null>>
     */
    public function memberAddresses(array $memberIds): array
    {
        $rows = $this->select(
            'SELECT a.*, y.label AS year_label FROM member_addresses a
             JOIN member_years my ON my.id = a.member_year_id JOIN scout_years y ON y.id = my.scout_year_id
             WHERE my.member_id IN (%s) ORDER BY y.start_date, a.id',
            $memberIds
        );
        $addresses = [];
        foreach ($rows as $row) {
            $address = ['year' => (string) $row['year_label'], 'type' => (string) $row['address_type']];
            foreach (['street', 'number', 'box', 'complement', 'postal_code', 'city', 'country'] as $field) {
                $address[$field] = $this->decrypt($row[$field . '_encrypted'] ?? null, 'member_addresses.' . $field);
            }
            $addresses[] = $address;
        }

        return $addresses;
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, string|int|null>>
     */
    public function memberFunctions(array $memberIds): array
    {
        return $this->select(
            'SELECT y.label AS year_label, fn.label AS function_label, s.name AS section_name,
                    mf.start_date, mf.end_date
             FROM member_functions mf JOIN member_years my ON my.id = mf.member_year_id
             JOIN scout_years y ON y.id = my.scout_year_id JOIN functions fn ON fn.id = mf.function_id
             LEFT JOIN sections s ON s.id = mf.section_id
             WHERE my.member_id IN (%s) ORDER BY y.start_date, mf.id',
            $memberIds
        );
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, string|null>>
     */
    public function memberEmails(array $memberIds): array
    {
        $rows = $this->select(
            'SELECT email_encrypted, status, confirmed_at, created_at'
                . ' FROM member_emails WHERE member_id IN (%s) ORDER BY id',
            $memberIds
        );

        return array_map(fn(array $row): array => [
            'email' => $this->decrypt($row['email_encrypted'], 'member_emails.email'),
            'status' => (string) $row['status'],
            'confirmed_at' => $row['confirmed_at'] ?? null,
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /**
     * The staff's notes about these members, text and dates — what an
     * access request now communicates (chantier RGPD, IT-11, « Décidé » :
     * « les notes internes sur un membre ne sont pas exclues d'office »).
     * The body is decrypted by Core\Member\MemberNoteRepository, the one
     * place it ever is (SECURITY.md « The most sensitive free text the site
     * holds »), and the copy is reviewed by a superadmin before it leaves.
     *
     * @param list<int> $memberIds
     * @return list<array{body: string, created_at: string, updated_at: string|null}>
     */
    public function memberNotes(array $memberIds): array
    {
        return (new MemberNoteRepository(
            $this->pdo,
            $this->encryption,
            new UserAccountRepository($this->pdo, $this->encryption)
        ))
            ->forPrivacyCopy($memberIds, self::UNREADABLE);
    }

    /**
     * The notifications sent about these members or to these accounts.
     *
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     * @return list<array<string, string|null>>
     */
    public function notifications(array $memberIds, array $accountIds): array
    {
        $conditions = [];
        $parameters = [];
        if ($memberIds !== []) {
            $conditions[] = 'member_id IN (' . self::placeholders($memberIds) . ')';
            array_push($parameters, ...$memberIds);
        }
        if ($accountIds !== []) {
            $conditions[] = 'user_account_id IN (' . self::placeholders($accountIds) . ')';
            array_push($parameters, ...$accountIds);
        }
        if ($conditions === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT title, body, created_at, read_at FROM notifications WHERE ' . implode(' OR ', $conditions)
            . ' ORDER BY created_at, id'
        );
        $statement->execute($parameters);

        return array_map(fn(array $row): array => [
            'title' => $this->decrypt($row['title'], 'notifications.title'),
            'body' => $this->decrypt($row['body'], 'notifications.body'),
            'created_at' => (string) $row['created_at'],
            'read_at' => $row['read_at'] ?? null,
        ], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The badges assigned to these members, one row per year and badge.
     *
     * @param list<int> $memberIds
     * @return list<array<string, string|null>>
     */
    public function memberBadges(array $memberIds): array
    {
        return array_map(static fn(array $row): array => [
            'year' => (string) $row['year_label'],
            'badge' => (string) $row['badge_name'],
            'assigned_at' => (string) $row['assigned_at'],
        ], $this->select(
            'SELECT y.label AS year_label, b.name AS badge_name, mb.assigned_at
             FROM member_badges mb JOIN member_years my ON my.id = mb.member_year_id
             JOIN scout_years y ON y.id = my.scout_year_id JOIN badges b ON b.id = mb.badge_id
             WHERE my.member_id IN (%s) ORDER BY y.start_date, mb.id',
            $memberIds
        ));
    }

    /**
     * The totem each section gave these members — a value of its own,
     * distinct from the year's `member_years.totem` — decrypted.
     *
     * @param list<int> $memberIds
     * @return list<array<string, string|null>>
     */
    public function memberSectionTotems(array $memberIds): array
    {
        return array_map(fn(array $row): array => [
            'year' => (string) $row['year_label'],
            'section' => (string) $row['section_name'],
            'totem' => $this->decrypt($row['totem_encrypted'], 'member_section_totems.totem'),
            'updated_at' => (string) $row['updated_at'],
        ], $this->select(
            'SELECT y.label AS year_label, s.name AS section_name, t.totem_encrypted, t.updated_at
             FROM member_section_totems t JOIN member_years my ON my.id = t.member_year_id
             JOIN scout_years y ON y.id = my.scout_year_id JOIN sections s ON s.id = t.section_id
             WHERE my.member_id IN (%s) ORDER BY y.start_date, t.id',
            $memberIds
        ));
    }

    /**
     * The notification choices these accounts made, one row per type; a
     * channel left NULL follows the type's default.
     *
     * @param list<int> $accountIds
     * @return list<array<string, string|bool|null>>
     */
    public function notificationPreferences(array $accountIds): array
    {
        $channel = static fn(mixed $value): ?bool => $value === null ? null : (bool) $value;

        return array_map(static fn(array $row): array => [
            'type' => (string) $row['type_id'],
            'in_app' => $channel($row['in_app']),
            'push' => $channel($row['push']),
            'email' => $channel($row['email']),
            'updated_at' => (string) $row['updated_at'],
        ], $this->select(
            'SELECT type_id, in_app, push, email, updated_at FROM notification_preferences
             WHERE user_account_id IN (%s) ORDER BY user_account_id, type_id',
            $accountIds
        ));
    }

    /**
     * When each of these accounts saved its signature — never the image.
     * The signature is readable by its holder alone, through their own
     * account (Core\Signature\PersonalSignatureRepository): a copy that a
     * superadmin prepares and reviews (IT-11) must not become a way to read
     * it, which would let them sign in the holder's name.
     *
     * @param list<int> $accountIds
     * @return list<array<string, string>>
     */
    public function signatures(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'updated_at' => (string) $row['updated_at'],
        ], $this->select(
            'SELECT updated_at FROM user_account_signatures WHERE user_account_id IN (%s) ORDER BY user_account_id',
            $accountIds
        ));
    }

    /**
     * The sign-in links asked for these addresses — dates and state, never
     * the index nor the hashed token.
     *
     * @param list<string> $emailIndexes the core's `email` index of each address
     * @return list<array<string, string|bool|null>>
     */
    public function magicLinks(array $emailIndexes): array
    {
        return array_map(static fn(array $row): array => [
            'created_at' => (string) $row['created_at'],
            'expires_at' => (string) $row['expires_at'],
            'used' => (bool) $row['used'],
            'confirmed_at' => $row['confirmed_at'] ?? null,
        ], $this->select(
            'SELECT created_at, expires_at, used, confirmed_at FROM magic_links
             WHERE email_blind_index IN (%s) ORDER BY created_at, id',
            $emailIndexes
        ));
    }

    /**
     * @param list<string> $emailIndexes
     * @return list<array<string, string|bool>>
     */
    public function passwordResetTokens(array $emailIndexes): array
    {
        return array_map(static fn(array $row): array => [
            'created_at' => (string) $row['created_at'],
            'expires_at' => (string) $row['expires_at'],
            'used' => (bool) $row['used'],
        ], $this->select(
            'SELECT created_at, expires_at, used FROM password_reset_tokens
             WHERE email_blind_index IN (%s) ORDER BY created_at, id',
            $emailIndexes
        ));
    }

    /**
     * The delivery state recorded for these addresses — the category and
     * code of the failure, never the remote server's sentence (which the
     * table does not keep), nor the encrypted address the subject already
     * knows.
     *
     * @param list<string> $emailIndexes
     * @return list<array<string, string|int|null>>
     */
    public function bounceStates(array $emailIndexes): array
    {
        return array_map(static fn(array $row): array => [
            'category' => (string) $row['category'],
            'severity' => (string) $row['severity'],
            'status_code' => (string) $row['status_code'],
            'failures' => (int) $row['failures'],
            'first_seen_at' => (string) $row['first_seen_at'],
            'last_seen_at' => (string) $row['last_seen_at'],
            'blocked_at' => $row['blocked_at'] ?? null,
        ], $this->select(
            'SELECT category, severity, status_code, failures, first_seen_at, last_seen_at, blocked_at
             FROM mail_bounce_states WHERE email_blind_index IN (%s) ORDER BY id',
            $emailIndexes
        ));
    }

    /**
     * @param list<string> $emailIndexes
     * @return list<array<string, string>>
     */
    public function sendReceipts(array $emailIndexes): array
    {
        return array_map(static fn(array $row): array => [
            'last_send_at' => (string) $row['last_send_at'],
        ], $this->select(
            'SELECT last_send_at FROM mail_send_receipts WHERE email_blind_index IN (%s) ORDER BY id',
            $emailIndexes
        ));
    }

    /**
     * Which version of the privacy policy these addresses took note of,
     * and when — never the index nor the address the subject already knows.
     *
     * @param list<string> $emailIndexes
     * @return list<array<string, string>>
     */
    public function policyAcknowledgements(array $emailIndexes): array
    {
        return array_map(static fn(array $row): array => [
            'policy_version' => (string) $row['policy_version'],
            'acknowledged_at' => (string) $row['acknowledged_at'],
        ], $this->select(
            'SELECT policy_version, acknowledged_at FROM privacy_policy_acknowledgements
             WHERE email_blind_index IN (%s) ORDER BY acknowledged_at, id',
            $emailIndexes
        ));
    }

    /**
     * The data-subject requests about these members, accounts or addresses
     * (`privacy_requests`, IT-10): what was asked and how it stands, never
     * the content, the requester or the notes — which may name somebody
     * else, and stay with the unit as the proof it answered.
     *
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     * @param list<string> $emailIndexes
     * @return list<array{request_type: string, status: string, received_on: string, closed_at: string|null}>
     */
    public function privacyRequests(array $memberIds, array $accountIds, array $emailIndexes): array
    {
        $clauses = [];
        $parameters = [];
        foreach ([
            'subject_member_id' => $memberIds,
            'subject_user_account_id' => $accountIds,
            'subject_email_blind_index' => $emailIndexes,
        ] as $column => $values) {
            if ($values !== []) {
                $clauses[] = $column . ' IN (' . self::placeholders($values) . ')';
                $parameters = [...$parameters, ...$values];
            }
        }
        if ($clauses === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT request_type, status, received_on, closed_at FROM privacy_requests WHERE '
                . implode(' OR ', $clauses) . ' ORDER BY received_on, id'
        );
        $statement->execute($parameters);

        return array_map(static fn(array $row): array => [
            'request_type' => (string) $row['request_type'],
            'status' => (string) $row['status'],
            'received_on' => (string) $row['received_on'],
            'closed_at' => $row['closed_at'] === null ? null : (string) $row['closed_at'],
        ], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * How many archived versions of the privacy policy these accounts
     * published — the text the unit wrote or had the AI write
     * (`privacy_policy_versions.created_by_user_account_id`).
     *
     * @param list<int> $accountIds
     */
    public function countPolicyVersionsAuthored(array $accountIds): int
    {
        if ($accountIds === []) {
            return 0;
        }
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM privacy_policy_versions WHERE created_by_user_account_id IN ('
                . self::placeholders($accountIds) . ')'
        );
        $statement->execute($accountIds);

        return (int) $statement->fetchColumn();
    }

    /**
     * The versions stay — a person may have taken note of them, and a
     * booking may cite them —; only their author goes. Written out rather
     * than left to `fk_privacy_policy_versions_author` so the preview
     * counts exactly what the erasure does.
     *
     * @param list<int> $accountIds
     * @return int versions anonymised
     */
    public function anonymisePolicyVersionAuthors(array $accountIds): int
    {
        if ($accountIds === []) {
            return 0;
        }
        $statement = $this->pdo->prepare(
            'UPDATE privacy_policy_versions SET created_by_user_account_id = NULL WHERE created_by_user_account_id IN ('
                . self::placeholders($accountIds) . ')'
        );
        $statement->execute($accountIds);

        return $statement->rowCount();
    }

    /**
     * @param list<int> $accountIds
     * @return list<array<string, string|int|bool|null>>
     */
    public function accounts(array $accountIds): array
    {
        $rows = $this->select(
            'SELECT a.id, a.email_encrypted, a.first_name_encrypted, a.last_name_encrypted, a.password_hash,
                    a.is_active, a.created_at, a.last_login_at,
                    a.push_invitation_dismissed_at, a.passkey_invitation_dismissed_at, a.getting_started_hidden_at,
                    (SELECT COUNT(*) FROM webauthn_credentials w WHERE w.user_account_id = a.id) AS passkeys,
                    (SELECT COUNT(*) FROM device_credentials d WHERE d.user_account_id = a.id) AS devices,
                    (SELECT COUNT(*) FROM push_subscriptions p WHERE p.user_account_id = a.id) AS push_subscriptions
             FROM user_accounts a WHERE a.id IN (%s) ORDER BY a.id',
            $accountIds
        );

        $settledSteps = [];
        foreach (
            $this->select(
                'SELECT user_account_id, step, settled_at FROM getting_started_settled_steps
                 WHERE user_account_id IN (%s) ORDER BY step',
                $accountIds
            ) as $settled
        ) {
            $settledSteps[(int) $settled['user_account_id']][] =
                (GettingStartedStep::tryFrom((string) $settled['step'])?->label() ?? (string) $settled['step'])
                . ' (le ' . (string) $settled['settled_at'] . ')';
        }

        return array_map(fn(array $row): array => [
            'email' => $this->decrypt($row['email_encrypted'], 'user_accounts.email'),
            'first_name' => $this->decrypt($row['first_name_encrypted'] ?? null, 'user_accounts.first_name'),
            'last_name' => $this->decrypt($row['last_name_encrypted'] ?? null, 'user_accounts.last_name'),
            'has_password' => ($row['password_hash'] ?? null) !== null,
            'is_active' => (bool) $row['is_active'],
            'created_at' => (string) $row['created_at'],
            'last_login_at' => $row['last_login_at'] ?? null,
            'passkeys' => (int) $row['passkeys'],
            'devices' => (int) $row['devices'],
            'push_subscriptions' => (int) $row['push_subscriptions'],
            'push_invitation_dismissed_at' => $row['push_invitation_dismissed_at'] ?? null,
            'passkey_invitation_dismissed_at' => $row['passkey_invitation_dismissed_at'] ?? null,
            'getting_started_hidden_at' => $row['getting_started_hidden_at'] ?? null,
            'getting_started_settled_steps' => isset($settledSteps[(int) $row['id']])
                ? implode(', ', $settledSteps[(int) $row['id']])
                : null,
        ], $rows);
    }

    // ── Helpers ────────────────────────────────────────────────────────

    /**
     * @param list<int|string> $keys
     * @return array{string, list<int|string>}
     */
    private function where(string $kind, array $keys): array
    {
        if (!isset(self::TARGETS[$kind])) {
            throw new \InvalidArgumentException('Unknown kind of core row: ' . $kind);
        }
        $in = self::placeholders($keys);
        $conditions = [];
        $parameters = [];
        foreach (self::TARGETS[$kind][1] as $column) {
            $conditions[] = "{$column} IN ({$in})";
            array_push($parameters, ...$keys);
        }

        return [' WHERE ' . implode(' OR ', $conditions), $parameters];
    }

    /**
     * The member ids a notification must not be about. With no member, the
     * list is the id no member has, so the one query serves both cases and
     * stays a literal with bound values.
     *
     * @param list<int> $memberIds
     * @return non-empty-list<int>
     */
    private static function membersToLeaveOut(array $memberIds): array
    {
        return $memberIds === [] ? [0] : $memberIds;
    }

    /**
     * @param list<int|string> $ids
     * @return list<array<string, mixed>>
     */
    private function select(string $sql, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $statement = $this->pdo->prepare(sprintf($sql, self::placeholders($ids)));
        $statement->execute($ids);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function decrypt(mixed $encrypted, string $context): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }
        try {
            return $this->encryption->decrypt((string) $encrypted, $context);
        } catch (DecryptionException) {
            return self::UNREADABLE;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, relative_path: string, encrypted: bool, mime_type: string, label: string}
     */
    private static function fileRow(array $row, string $label): array
    {
        return [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
            'label' => $label,
        ];
    }

    /** @param array<mixed> $values */
    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
