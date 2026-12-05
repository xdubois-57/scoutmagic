<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Core\Security\EncryptionService;
use Modules\SupportDashboard\Privacy\SupportPersonalDataProvider;
use Modules\SupportDashboard\Privacy\SupportProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The support desk's answer to the RGPD contract (chantier #1672, IT-03):
 * a ticket found by its contact address goes, with its archive.
 */
#[Group('database')]
final class SupportPrivacyTest extends ModulePrivacyTestCase
{
    private int $installation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec("INSERT INTO support_installations (installation_id, secret_hash) VALUES ('inst-1', 'x')");
        $this->installation = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'support_dashboard',
            new SupportProcessingDeclarations(),
            new SupportPersonalDataProvider($this->context)
        );
    }

    public function testOneContactsTicketsAreReturnedAndNotAnothers(): void
    {
        $this->ticket('SUP-1', 'admin@unite.example', 'La synchronisation échoue');
        $this->ticket('SUP-2', 'autre@unite.example', 'Autre problème');

        $export = (new SupportPersonalDataProvider($this->context))->export(new PrivacySubject([], [], ['Admin@Unite.example']));

        $records = self::block($export, 'Demandes de support que vous avez envoyées')->records;
        $this->assertSame(['SUP-1'], array_column($records, 'Référence'));
        $this->assertSame(['La synchronisation échoue'], array_column($records, 'Description'));
        $this->assertSame(['non'], array_column($records, 'Note de résolution du mainteneur'));
    }

    public function testTheMaintainersResolutionNoteIsSaidToExistButNeverCopied(): void
    {
        $ticket = $this->ticket('SUP-1', 'admin@unite.example', 'La synchronisation échoue');
        $this->pdo->prepare("UPDATE support_tickets SET status = 'closed', resolution_note_encrypted = ? WHERE id = ?")
            ->execute([$this->encryption->encrypt('Instance mal configurée', 'support_tickets.resolution_note'), $ticket]);

        $export = (new SupportPersonalDataProvider($this->context))->export(new PrivacySubject([], [], ['admin@unite.example']));

        $records = self::block($export, 'Demandes de support que vous avez envoyées')->records;
        $this->assertSame(['oui'], array_column($records, 'Note de résolution du mainteneur'));
        $this->assertStringNotContainsString('Instance mal configurée', (string) json_encode($export->blocks, JSON_UNESCAPED_UNICODE));
    }

    public function testThePreviewCountsAndTheErasureDeletesTheTicketWithItsArchive(): void
    {
        $archive = $this->file('support/archive-1.zip');
        $ticket = $this->ticket('SUP-1', 'admin@unite.example', 'La synchronisation échoue', $archive, 42);
        $this->ticket('SUP-2', 'admin@unite.example', 'Une autre');
        $kept = $this->ticket('SUP-3', 'autre@unite.example', 'Autre problème');
        $subject = new PrivacySubject([], [], ['admin@unite.example']);
        $provider = new SupportPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'support_tickets'));
        $this->assertSame(1, self::lineCount($preview, 'github_issues'));
        $this->assertSame(ErasureAction::Keep, self::previewLine($preview, 'github_issues')->action);

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(2, $result->deleted);
        $this->assertSame(['support/archive-1.zip'], array_map(static fn($file): string => $file->relativePath, $result->filesToDelete));
        $this->assertSame(0, $this->countWhere('support_tickets', 'id = ?', [$ticket]));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$archive]));
        $this->assertSame(1, $this->countWhere('support_tickets', 'id = ?', [$kept]));
    }

    private function ticket(string $reference, string $contact, string $description, ?int $archive = null, ?int $issue = null): int
    {
        $normalized = EncryptionService::normalizeEmailForIndex($contact);
        $this->pdo->prepare(
            "INSERT INTO support_tickets (reference, installation_id, category, description_encrypted, contact_email_encrypted,
                contact_email_blind_index, archive_file_id, github_issue_number) VALUES (?, ?, 'bug', ?, ?, ?, ?, ?)"
        )->execute([
            $reference,
            $this->installation,
            $this->encryption->encrypt($description, 'support_tickets.description'),
            $this->encryption->encrypt($contact, 'support_tickets.contact_email'),
            $this->encryption->blindIndex($normalized, 'email'),
            $archive,
            $issue,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
