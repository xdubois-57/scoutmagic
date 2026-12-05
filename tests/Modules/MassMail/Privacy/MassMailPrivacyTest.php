<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\MassMail\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Modules\MassMail\Privacy\MassMailPersonalDataProvider;
use Modules\MassMail\Privacy\MassMailProcessingDeclarations;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The mailing module's answer to the RGPD contract (chantier #1672,
 * IT-03): two `member_id` columns without a cascade, a family address
 * shared by siblings, and an unsubscribe list that must outlive it all.
 */
#[Group('database')]
final class MassMailPrivacyTest extends ModulePrivacyTestCase
{
    private int $emailId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->prepare(
            "INSERT INTO mass_mail_emails (subject, body_html, section_id, list_type, status, sent_at)
             VALUES ('Réunion de rentrée', '<p>Bonjour</p>', ?, 'default_section', 'sent', '2026-09-01 10:00:00')"
        )->execute([$this->section()]);
        $this->emailId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'mass_mail',
            new MassMailProcessingDeclarations(),
            new MassMailPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsMailsAndListEntriesAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->sent([$lea], 'lea@example.org');
        $this->sent([$tom], 'tom@example.org');
        $this->listContact('Léa Dupont', 'lea@example.org');
        $this->listContact('Jean Voisin', 'jean@example.org');

        $export = (new MassMailPersonalDataProvider($this->context))
            ->export(new PrivacySubject([$lea], [], ['lea@example.org']));

        $this->assertCount(1, self::block($export, 'Mails reçus')->records);
        $this->assertSame(['lea@example.org'], array_column(self::block($export, 'Adresses auxquelles un mail est parti')->records, 'Adresse'));
        $this->assertSame(['Léa Dupont'], array_column(self::block($export, 'Contact d\'une liste de diffusion')->records, 'Nom'));
    }

    public function testThePreviewCountsAndAFamilyMessageKeepsTheSiblingsLink(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $account = $this->account('lea@example.org');
        $this->sent([$lea], 'lea@example.org');
        $family = $this->sent([$lea, $tom], 'famille@example.org');
        $this->sent([], 'lea@example.org');
        $this->mergeRow($lea, $account);
        $this->listContact('Léa Dupont', 'lea@example.org');
        (new SuppressedAddressRepository($this->pdo))->suppress('lea@example.org');
        $subject = new PrivacySubject([$lea], [$account], ['lea@example.org']);
        $provider = new MassMailPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        // Two targets (her own mail, the family one) and two messages (her
        // address, and the file mail to it); the family message stays.
        $this->assertSame(4, self::lineCount($preview, 'mails'));
        $this->assertSame(1, self::lineCount($preview, 'merge_rows'));
        $this->assertSame(1, self::lineCount($preview, 'notified_accounts'));
        $this->assertSame(1, self::lineCount($preview, 'list_contacts'));
        $this->assertSame(ErasureAction::Keep, self::previewLine($preview, 'unsubscribes')->action);
        $this->assertSame(1, self::lineCount($preview, 'unsubscribes'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame(7, $result->deleted);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('mass_mail_deliveries', 'id = ?', [$family]));
        $this->assertSame(1, $this->countWhere('mass_mail_delivery_targets', 'delivery_id = ?', [$family]), 'Tom keeps his link.');
        $this->assertSame(1, $this->countWhere('mass_mail_targets', 'member_id = ?', [$tom]));
        $this->assertSame(1, $this->countWhere('mass_mail_emails', 'id = ?', [$this->emailId]));
        $this->assertTrue((new SuppressedAddressRepository($this->pdo))->isSuppressed('lea@example.org'));
    }

    /**
     * Maintainer decision of 5 December 2026: a brother's mail sent to the
     * family address is found by the address alone. It is listed, and stays.
     */
    public function testABrothersMailToTheFamilyAddressIsListedToCheckAndStays(): void
    {
        $lea = $this->member('DESK-1');
        $hugo = $this->member('DESK-3', 'Dupont', 'Hugo');
        $hugos = $this->sent([$hugo], 'famille@example.org');
        $subject = new PrivacySubject([$lea], [], ['famille@example.org']);
        $provider = new MassMailPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(0, self::lineCount($preview, 'mails'));
        $this->assertSame(1, self::lineCount($preview, 'mails_on_shared_address'));
        $this->assertTrue(self::previewLine($preview, 'mails_on_shared_address')->isToCheckByHand());

        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $this->countWhere('mass_mail_deliveries', 'id = ?', [$hugos]));
        $this->assertSame(1, $this->countWhere('mass_mail_targets', 'member_id = ?', [$hugo]));
    }

    /** @param list<int> $memberIds */
    private function sent(array $memberIds, string $address): int
    {
        $deliveryId = (new DeliveryRepository($this->pdo, $this->encryption))->create($this->emailId, $address, 'sent');
        foreach ($memberIds as $memberId) {
            $this->pdo->prepare('INSERT INTO mass_mail_targets (email_id, member_id) VALUES (?, ?)')
                ->execute([$this->emailId, $memberId]);
            $this->pdo->prepare('INSERT INTO mass_mail_delivery_targets (delivery_id, target_id) VALUES (?, ?)')
                ->execute([$deliveryId, (int) $this->pdo->lastInsertId()]);
        }

        return $deliveryId;
    }

    private function mergeRow(int $memberId, int $accountId): void
    {
        $this->pdo->exec(
            "INSERT INTO mass_mail_audiences (source_filename, sheet_name, columns_json, row_count) VALUES ('rappel.xlsx', 'Feuil1', '[]', 1)"
        );
        $this->pdo->prepare('INSERT INTO mass_mail_audience_rows (audience_id, row_index, member_id, data_encrypted) VALUES (?, 2, ?, ?)')
            ->execute([(int) $this->pdo->lastInsertId(), $memberId, $this->encryption->encrypt('{}', 'mass_mail_audience_rows.data')]);
        $rowId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO mass_mail_notified_accounts (email_id, audience_row_id, audience_row_key, user_account_id) VALUES (?, ?, ?, ?)'
        )->execute([$this->emailId, $rowId, $rowId, $accountId]);
    }

    private function listContact(string $name, string $email): void
    {
        $this->pdo->exec("INSERT INTO mass_mail_lists (name, description) VALUES ('Voisins', '')");
        $this->pdo->prepare("INSERT INTO mass_mail_list_blocks (list_id, kind) VALUES (?, 'contact_group')")
            ->execute([(int) $this->pdo->lastInsertId()]);
        $this->pdo->prepare('INSERT INTO mass_mail_block_contacts (block_id, name_encrypted, email_encrypted, email_blind_index) VALUES (?, ?, ?, ?)')
            ->execute([
                (int) $this->pdo->lastInsertId(),
                $this->encryption->encrypt($name, 'mass_mail_block_contacts.name'),
                $this->encryption->encrypt($email, 'mass_mail_block_contacts.email'),
                $this->encryption->blindIndex($email, 'mass_mail_block_contact_email'),
            ]);
    }
}
