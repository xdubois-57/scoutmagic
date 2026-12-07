<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the mailing module holds on one person, for its RGPD provider.
 *
 * - **Targets** (`mass_mail_targets`, by member): a mail in the member's
 *   history. `member_id` has no cascade.
 * - **Messages** (`mass_mail_deliveries`): the address a mail was frozen
 *   to. One is the person's when one of its targets is theirs or when its
 *   address index is one of theirs — but a message to a family address
 *   also tracks a brother's or sister's mail, and that one stays.
 * - **Mail-merge rows** naming the member (`audience_rows.member_id`, no
 *   cascade either), and the accounts notified of a merged mail.
 * - **Contacts** of a custom list, by their address index.
 */
class MassMailPrivacyRepository
{
    private const DELIVERY_ADDRESS_CONTEXT = 'mass_mail_deliveries.email_address';
    private const CONTACT_NAME_CONTEXT = 'mass_mail_block_contacts.name';

    /**
     * A message is the subject's: one of its targets is theirs, or its
     * address index is — and no target of anyone else hangs off it.
     * Parameters: member ids, then blind indexes, then member ids.
     */
    private const SUBJECT_DELIVERY = '(
            EXISTS (SELECT 1 FROM mass_mail_delivery_targets dt JOIN mass_mail_targets t ON t.id = dt.target_id
                    WHERE dt.delivery_id = d.id AND t.member_id IN (%1$s))
            OR d.email_blind_index IN (%2$s)
        ) AND NOT EXISTS (
            SELECT 1 FROM mass_mail_delivery_targets dt JOIN mass_mail_targets t ON t.id = dt.target_id
            WHERE dt.delivery_id = d.id AND t.member_id NOT IN (%1$s)
        )';

    private \PDO $pdo;
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->pdo = $pdo;
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function mailsOf(array $memberIds): array
    {
        return $this->rows->fetchAll(
            'SELECT e.subject, e.sent_at, t.audience_row_id
             FROM mass_mail_targets t JOIN mass_mail_emails e ON e.id = t.email_id
             WHERE t.member_id IN ({in}) ORDER BY e.sent_at, e.id',
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function countTargetsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM mass_mail_targets WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * @param list<int> $memberIds
     * @param list<string> $blindIndexes
     * @return list<array{subject: string, address: string, status: string, sent_at: ?string}>
     */
    public function deliveriesOf(array $memberIds, array $blindIndexes): array
    {
        return array_map(fn(array $row): array => [
            'subject' => (string) $row['subject'],
            'address' => $this->rows->decrypt($row['email_address_encrypted'], self::DELIVERY_ADDRESS_CONTEXT),
            'status' => (string) $row['status'],
            'sent_at' => $row['sent_at'] === null ? null : (string) $row['sent_at'],
        ], $this->deliveryQuery(
            'SELECT d.email_address_encrypted, d.status, d.sent_at, e.subject
             FROM mass_mail_deliveries d JOIN mass_mail_emails e ON e.id = d.email_id WHERE %s ORDER BY d.id',
            $memberIds,
            $blindIndexes
        ));
    }

    /**
     * @param list<int> $memberIds
     * @param list<string> $blindIndexes
     */
    public function countDeliveriesOf(array $memberIds, array $blindIndexes): int
    {
        return count($this->deliveryIdsOf($memberIds, $blindIndexes));
    }

    /**
     * Messages first — their target links cascade — then the targets: a
     * family message keeps the sibling's link and loses only this one.
     *
     * @param list<int> $memberIds
     * @param list<string> $blindIndexes
     * @return array{deliveries: int, targets: int}
     */
    public function deleteMailsOf(array $memberIds, array $blindIndexes): array
    {
        $deliveries = $this->rows->execute(
            'DELETE FROM mass_mail_deliveries WHERE id IN ({in})',
            $this->deliveryIdsOf($memberIds, $blindIndexes)
        );
        $targets = $this->rows->execute('DELETE FROM mass_mail_targets WHERE member_id IN ({in})', $memberIds);

        return ['deliveries' => $deliveries, 'targets' => $targets];
    }

    /**
     * The messages found by one of the addresses alone that track ANOTHER
     * member's mail and none of this person's: a brother's mail, sent to a
     * family address. They stay, untouched — the preview lists them to be
     * checked by hand (maintainer decision of 5 December 2026).
     *
     * @param list<int> $memberIds
     * @param list<string> $blindIndexes
     */
    public function countAddressOnlyDeliveriesOf(array $memberIds, array $blindIndexes): int
    {
        if ($blindIndexes === []) {
            return 0;
        }
        $members = $memberIds === [] ? [0] : $memberIds;
        $memberIn = implode(',', array_fill(0, count($members), '?'));
        $indexIn = implode(',', array_fill(0, count($blindIndexes), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM mass_mail_deliveries d WHERE d.email_blind_index IN ({$indexIn})
             AND EXISTS (SELECT 1 FROM mass_mail_delivery_targets dt JOIN mass_mail_targets t ON t.id = dt.target_id
                         WHERE dt.delivery_id = d.id AND t.member_id NOT IN ({$memberIn}))
             AND NOT EXISTS (SELECT 1 FROM mass_mail_delivery_targets dt JOIN mass_mail_targets t ON t.id = dt.target_id
                         WHERE dt.delivery_id = d.id AND t.member_id IN ({$memberIn}))"
        );
        $stmt->execute([...$blindIndexes, ...$members, ...$members]);

        return (int) $stmt->fetchColumn();
    }

    /** @param list<int> $memberIds */
    public function countAudienceRowsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM mass_mail_audience_rows WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * The messages and targets frozen from these rows keep their tracking
     * (`audience_row_id` → NULL by the foreign key, as at the purge).
     *
     * @param list<int> $memberIds
     */
    public function deleteAudienceRowsOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM mass_mail_audience_rows WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $accountIds */
    public function countNotifiedAccountsOf(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM mass_mail_notified_accounts WHERE user_account_id IN ({in})',
            $accountIds
        );
    }

    /** @param list<int> $accountIds */
    public function deleteNotifiedAccountsOf(array $accountIds): int
    {
        return $this->rows->execute(
            'DELETE FROM mass_mail_notified_accounts WHERE user_account_id IN ({in})',
            $accountIds
        );
    }

    /**
     * @param list<string> $blindIndexes
     * @return list<array{list: string, name: ?string, unsubscribed_at: ?string}>
     */
    public function contactsOf(array $blindIndexes): array
    {
        return array_map(fn(array $row): array => [
            'list' => (string) ($row['list_name'] ?? ''),
            'name' => $row['name_encrypted'] === null
                ? null
                : $this->rows->decrypt($row['name_encrypted'], self::CONTACT_NAME_CONTEXT),
            'unsubscribed_at' => $row['unsubscribed_at'] === null ? null : (string) $row['unsubscribed_at'],
        ], $this->rows->fetchAll(
            'SELECT l.name AS list_name, c.name_encrypted, c.unsubscribed_at
             FROM mass_mail_block_contacts c
             JOIN mass_mail_list_blocks b ON b.id = c.block_id JOIN mass_mail_lists l ON l.id = b.list_id
             WHERE c.email_blind_index IN ({in}) ORDER BY c.id',
            $blindIndexes
        ));
    }

    /** @param list<string> $blindIndexes */
    public function countContactsOf(array $blindIndexes): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM mass_mail_block_contacts WHERE email_blind_index IN ({in})',
            $blindIndexes
        );
    }

    /** @param list<string> $blindIndexes */
    public function deleteContactsOf(array $blindIndexes): int
    {
        return $this->rows->execute(
            'DELETE FROM mass_mail_block_contacts WHERE email_blind_index IN ({in})',
            $blindIndexes
        );
    }

    /**
     * @param list<int> $memberIds
     * @param list<string> $blindIndexes
     * @return list<int>
     */
    private function deliveryIdsOf(array $memberIds, array $blindIndexes): array
    {
        return array_values(array_unique(array_map(
            static fn(array $row): int => (int) $row['id'],
            $this->deliveryQuery('SELECT d.id FROM mass_mail_deliveries d WHERE %s', $memberIds, $blindIndexes)
        )));
    }

    /**
     * The delivery condition needs two lists in three places, which
     * PrivacyRows' single `{in}` list does not express. An empty list
     * stands in as a value no row has (member 0, an empty index): with no
     * member id, every target is someone else's, and the message stays.
     *
     * @param list<int> $memberIds
     * @param list<string> $blindIndexes
     * @return list<array<string, mixed>>
     */
    private function deliveryQuery(string $sql, array $memberIds, array $blindIndexes): array
    {
        if ($memberIds === [] && $blindIndexes === []) {
            return [];
        }
        $memberIds = $memberIds === [] ? [0] : $memberIds;
        $blindIndexes = $blindIndexes === [] ? [''] : $blindIndexes;
        $condition = sprintf(
            self::SUBJECT_DELIVERY,
            implode(',', array_fill(0, count($memberIds), '?')),
            implode(',', array_fill(0, count($blindIndexes), '?'))
        );

        $stmt = $this->pdo->prepare(sprintf($sql, $condition));
        $stmt->execute([...$memberIds, ...$blindIndexes, ...$memberIds]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
