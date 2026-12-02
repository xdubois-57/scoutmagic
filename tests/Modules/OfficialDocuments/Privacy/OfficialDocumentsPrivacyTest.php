<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\OfficialDocuments\Privacy;

use Core\Privacy\PrivacyRows;
use Core\Privacy\PrivacySubject;
use Modules\OfficialDocuments\Privacy\OfficialDocumentsPersonalDataProvider;
use Modules\OfficialDocuments\Privacy\OfficialDocumentsProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The official documents module's answer to the RGPD contract (chantier
 * #1672, IT-03): the health sheet, the most sensitive record a module
 * holds, comes back to its own member only and is deleted outright.
 */
#[Group('database')]
final class OfficialDocumentsPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'official_documents',
            new OfficialDocumentsProcessingDeclarations(),
            new OfficialDocumentsPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsSheetIsReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->sheet($lea, ['allergies' => 'Arachides', 'allergic' => 'yes', 'conditions' => ['asthma' => true]]);
        $this->sheet($tom, ['allergies' => 'Pollen']);

        $export = (new OfficialDocumentsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));

        $records = self::block($export, 'Fiche santé')->records;
        $this->assertCount(1, $records);
        $this->assertSame('Arachides', $records[0]['Allergies — Si oui, lesquels ?']);
        $this->assertSame('oui', $records[0]['La personne est-elle allergique (aliments, médicaments, etc.) ?']);
        $this->assertSame('Asthme', $records[0]['Problèmes de santé cochés']);
        $this->assertNotContains('Pollen', $records[0]);
    }

    public function testASheetThatNoLongerDecryptsIsStillShownAsHeld(): void
    {
        $lea = $this->member('DESK-1');
        $this->pdo->prepare(
            'INSERT INTO official_documents_health_sheets (member_id, content_encrypted, last_used_at) VALUES (?, ?, NOW())'
        )->execute([$lea, 'not a ciphertext']);

        $export = (new OfficialDocumentsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));

        $this->assertSame(PrivacyRows::UNREADABLE, self::block($export, 'Fiche santé')->records[0]['Contenu']);
    }

    public function testThePreviewCountsTheSheetsOfEveryRecordOfThePersonAndTheErasureDeletesThemOnly(): void
    {
        $lea = $this->member('DESK-1');
        $absorbed = $this->member('DESK-1B');
        $this->merge($absorbed, $lea);
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->sheet($lea, []);
        $this->sheet($absorbed, []);
        $this->sheet($tom, []);
        $provider = new OfficialDocumentsPersonalDataProvider($this->context);
        $subject = new PrivacySubject([$lea, $absorbed]);

        $preview = $provider->erasurePreview($subject, self::erasureContext());

        $this->assertSame(2, self::lineCount($preview, 'health_sheets'));
        $this->assertSame(3, $this->countWhere('official_documents_health_sheets', '1 = 1'), 'A preview writes nothing.');

        $this->assertSame(2, $this->eraseAsPreviewed($provider, $subject)->deleted);
        $this->assertSame(0, $this->countWhere('official_documents_health_sheets', 'member_id IN (?, ?)', [$lea, $absorbed]));
        $this->assertSame(1, $this->countWhere('official_documents_health_sheets', 'member_id = ?', [$tom]));
    }

    /** @param array<string, mixed> $content */
    private function sheet(int $memberId, array $content): void
    {
        $this->pdo->prepare(
            'INSERT INTO official_documents_health_sheets (member_id, content_encrypted, last_used_at) VALUES (?, ?, NOW())'
        )->execute([
            $memberId,
            $this->encryption->encrypt((string) json_encode($content), 'official_documents_health_sheets.content'),
        ]);
    }
}
