<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Privacy;

use Core\Privacy\BusinessReference;
use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Privacy\InboundMailPersonalDataProvider;
use Modules\InboundMail\Privacy\InboundMailProcessingDeclarations;
use Modules\InboundMail\Repository\InboundMessageRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The stored mail's answer to the RGPD contract (chantier #1672, IT-03,
 * D4): a person's own mail goes unless a kept record holds it, and the
 * mail filed under a record another module deletes goes with that record.
 */
#[Group('database')]
final class InboundMailPrivacyTest extends ModulePrivacyTestCase
{
    private InboundMessageRepository $messages;

    private int $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->messages = new InboundMessageRepository($this->pdo, $this->encryption);
        $this->pdo->prepare('INSERT INTO inbound_mailboxes (username_encrypted, password_encrypted) VALUES (?, ?)')->execute([
            $this->encryption->encrypt('unite@example.org', 'inbound_mailboxes.username'),
            $this->encryption->encrypt('secret', 'inbound_mailboxes.password'),
        ]);
        $this->mailbox = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'inbound_mail',
            new InboundMailProcessingDeclarations(),
            new InboundMailPersonalDataProvider($this->context)
        );
    }

    public function testOneSendersMailIsReturnedAndNotAnothers(): void
    {
        $this->message('renter@example.org', 'Ma réservation');
        $this->message('other@example.org', 'Autre chose');

        $export = (new InboundMailPersonalDataProvider($this->context))->export(new PrivacySubject([], [], [' Renter@Example.org ']));

        $this->assertSame(['Ma réservation'], array_column(self::block($export, 'Courriels que vous avez envoyés à l\'unité')->records, 'Objet'));
    }

    public function testThePreviewSortsWhatGoesWhatFollowsARecordAndWhatIsSomebodyElses(): void
    {
        $own = $this->message('renter@example.org', 'Question');
        $ownFiled = $this->message('renter@example.org', 'Contrat signé');
        $spouseFiled = $this->message('spouse@example.org', 'Horaires d\'arrivée');
        $ownKept = $this->message('renter@example.org', 'Contrat de l\'an dernier');
        $sharedFiled = $this->message('other@example.org', 'Deux locations');
        $unrelated = $this->message('other@example.org', 'Rien à voir');
        $this->messages->addLink($ownFiled, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->addLink($spouseFiled, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->addLink($ownKept, 'rental', 'LOC-2', LinkOrigin::REFERENCE);
        $this->messages->addLink($sharedFiled, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->addLink($sharedFiled, 'rental', 'LOC-3', LinkOrigin::REFERENCE);
        $released = $this->attachment($own, 'inbound/a.bin');
        $shared = $this->attachment($own, 'inbound/b.bin');
        $this->attachmentOf($unrelated, $shared);
        $context = self::erasureContext()->withDeletedReferences([new BusinessReference('rental', 'LOC-1')]);
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new InboundMailPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, $context);
        $this->assertSame(3, self::lineCount($preview, 'messages'), 'Own unfiled, own filed under LOC-1, the spouse\'s under LOC-1.');
        $this->assertSame(1, self::lineCount($preview, 'messages_kept_with_a_record'));
        $this->assertSame(ErasureAction::Keep, self::previewLine($preview, 'messages_kept_with_a_record')->action);
        $this->assertSame(['inbound/a.bin'], array_map(static fn($file): string => $file->relativePath, $preview->files));

        $result = $this->eraseAsPreviewed($provider, $subject, $context);

        $this->assertSame(3, $result->deleted);
        $this->assertSame(['inbound/a.bin'], array_map(static fn($file): string => $file->relativePath, $result->filesToDelete));
        $this->assertSame(0, $this->countWhere('inbound_messages', 'id IN (?, ?, ?)', [$own, $ownFiled, $spouseFiled]));
        $this->assertSame(1, $this->countWhere('inbound_messages', 'id = ?', [$ownKept]), 'It follows the kept contract.');
        $this->assertSame(1, $this->countWhere('inbound_messages', 'id = ?', [$sharedFiled]));
        $this->assertSame(0, $this->countWhere('inbound_message_links', "business_reference = 'LOC-1'"));
        $this->assertSame(1, $this->countWhere('inbound_message_links', "message_id = ? AND business_reference = 'LOC-3'", [$sharedFiled]));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$released]));
        $this->assertSame(1, $this->countWhere('files', 'id = ? AND owner_id = ?', [$shared, $unrelated]), 'Handed over to the message that still holds it.');
    }

    public function testASortingManagerLosesTheirNameOnTheirActions(): void
    {
        $manager = $this->account('chef@example.org');
        $message = $this->message('renter@example.org', 'Question');
        $this->messages->addLink($message, 'rental', 'LOC-2', LinkOrigin::REFERENCE, 0, $manager);
        $subject = new PrivacySubject([], [$manager], ['chef@example.org']);
        $provider = new InboundMailPersonalDataProvider($this->context);

        $this->assertSame(1, self::lineCount($provider->erasurePreview($subject, self::erasureContext()), 'sorting_actions'));
        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame([0, 1], [$result->deleted, $result->anonymised]);
        $this->assertSame(1, $this->countWhere('inbound_message_links', 'message_id = ? AND created_by_user_account_id IS NULL', [$message]));
    }

    private function message(string $from, string $subject): int
    {
        return $this->messages->create(
            $this->mailbox,
            'INBOX',
            1,
            random_int(1, 1_000_000),
            bin2hex(random_bytes(8)) . '@example.org',
            null,
            $subject,
            $from,
            'Expéditeur',
            'Bonjour',
            '<p>Bonjour</p>',
            new \DateTimeImmutable('2026-11-20 10:00:00')
        );
    }

    private function attachment(int $message, string $path): int
    {
        $file = $this->file($path);
        $this->pdo->prepare("UPDATE files SET owner_type = 'inbound_message', owner_id = ? WHERE id = ?")->execute([$message, $file]);
        $this->attachmentOf($message, $file);

        return $file;
    }

    private function attachmentOf(int $message, int $file): void
    {
        $this->messages->addAttachment($message, $file, 'piece.pdf', 'application/pdf', 10, hash('sha256', (string) $file));
    }
}
