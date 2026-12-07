<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\TestTools\Privacy;

use Core\Privacy\PrivacyRows;
use Core\Privacy\PrivacySubject;
use Core\Security\EncryptionService;
use Modules\TestTools\Privacy\TestToolsPersonalDataProvider;
use Modules\TestTools\Privacy\TestToolsProcessingDeclarations;
use Modules\TestTools\Repository\AllowedRecipientRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The mail sandbox's answer to the RGPD contract (chantier #1672, IT-03):
 * every captured message addressed to the person goes, with its files.
 */
#[Group('database')]
final class TestToolsPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('test_tools', new TestToolsProcessingDeclarations(), new TestToolsPersonalDataProvider($this->context));
    }

    public function testOneRecipientsMessagesAreReturnedAndNotAnothers(): void
    {
        $this->captured('parent@example.org', 'Votre inscription');
        $this->captured('autre@example.org', 'Rappel');

        $export = (new TestToolsPersonalDataProvider($this->context))->export(new PrivacySubject([], [], ['Parent@example.org']));

        $this->assertSame(['Votre inscription'], array_column(self::block($export, 'Courriels de test retenus avant envoi')->records, 'Objet'));
    }

    public function testThePreviewCountsAndTheErasureDeletesTheMessagesWithTheirFiles(): void
    {
        $mime = $this->file('test_tools/1.eml');
        $attachment = $this->file('test_tools/1-piece.pdf');
        $email = $this->captured('parent@example.org', 'Votre inscription', $mime);
        $this->pdo->prepare(
            "INSERT INTO captured_email_attachments (captured_email_id, file_name, mime_type, file_id) VALUES (?, 'piece.pdf', 'application/pdf', ?)"
        )->execute([$email, $attachment]);
        $this->captured('parent@example.org', 'Rappel');
        $kept = $this->captured('autre@example.org', 'Rappel');
        $subject = new PrivacySubject([], [], ['parent@example.org']);
        $provider = new TestToolsPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'captured_emails'));
        $this->assertCount(2, $preview->files);

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(2, $result->deleted);
        $this->assertSame(
            ['test_tools/1.eml', 'test_tools/1-piece.pdf'],
            array_map(static fn($file): string => $file->relativePath, $result->filesToDelete)
        );
        $this->assertSame(0, $this->countWhere('captured_email_attachments', 'captured_email_id = ?', [$email]));
        $this->assertSame(0, $this->countWhere('files', 'id IN (?, ?)', [$mime, $attachment]));
        $this->assertSame(1, $this->countWhere('captured_emails', 'id = ?', [$kept]));
    }

    /**
     * Issue #1702: an address of the person's on the allowed-recipient
     * list is theirs, copied and removed — matched by the list's own
     * blind-index purpose, not the shared `email` one.
     */
    public function testAnAllowedRecipientAddressIsCopiedAndErased(): void
    {
        $repository = new AllowedRecipientRepository($this->pdo, $this->encryption);
        $repository->replaceAll(['parent@example.org', 'autre@example.org']);
        $subject = new PrivacySubject([], [], ['Parent@example.org']);
        $provider = new TestToolsPersonalDataProvider($this->context);

        $export = $provider->export($subject);
        $block = self::block($export, 'Adresses autorisées à recevoir les courriels de test');
        $this->assertSame(['parent@example.org'], array_column($block->records, 'Adresse'));

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'mail_capture_allowed_recipients'));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $result->deleted);
        $this->assertSame(['autre@example.org'], $repository->addresses());
    }

    /**
     * A row whose address no longer decrypts is still found by its intact
     * index: the copy says it is unreadable, and the erasure removes it
     * rather than failing for the whole module.
     */
    public function testAnUnreadableAllowedAddressIsStillCopiedAndErased(): void
    {
        $this->pdo->prepare(
            'INSERT INTO mail_capture_allowed_recipients (address, address_blind_index) VALUES (?, ?)'
        )->execute([
            'pas-un-chiffré',
            $this->encryption->blindIndex('parent@example.org', AllowedRecipientRepository::BLIND_INDEX_PURPOSE),
        ]);
        $subject = new PrivacySubject([], [], ['parent@example.org']);
        $provider = new TestToolsPersonalDataProvider($this->context);

        $block = self::block($provider->export($subject), 'Adresses autorisées à recevoir les courriels de test');
        $this->assertSame([PrivacyRows::UNREADABLE], array_column($block->records, 'Adresse'));

        $this->assertSame(1, $this->eraseAsPreviewed($provider, $subject)->deleted);
        $this->assertSame(0, $this->countWhere('mail_capture_allowed_recipients', '1 = 1', []));
    }

    public function testNothingOnEitherListPreviewsNothing(): void
    {
        $preview = (new TestToolsPersonalDataProvider($this->context))
            ->erasurePreview(new PrivacySubject([], [], ['personne@example.org']), self::erasureContext());

        $this->assertSame([], $preview->lines);
    }

    private function captured(string $recipient, string $subject, ?int $mimeFile = null): int
    {
        $normalized = EncryptionService::normalizeEmailForIndex($recipient);
        $this->pdo->prepare(
            "INSERT INTO captured_emails (subject, recipient, recipient_blind_index, from_address, mime_file_id)
             VALUES (?, ?, ?, 'site@example.org', ?)"
        )->execute([
            $subject,
            $this->encryption->encrypt($recipient, 'captured_emails.recipient'),
            $this->encryption->blindIndex($normalized, 'email'),
            $mimeFile,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
