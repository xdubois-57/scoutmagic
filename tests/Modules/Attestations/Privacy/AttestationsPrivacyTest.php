<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Attestations\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasurePlan;
use Core\Privacy\PrivacySubject;
use Modules\Attestations\Privacy\AttestationsPersonalDataProvider;
use Modules\Attestations\Privacy\AttestationsProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The certificates module's answer to the RGPD contract (chantier #1672,
 * IT-03) — and the order it must keep with the core: a line's file has no
 * cascade, so the core could not delete the member's files while a line
 * still pointed at one.
 */
#[Group('database')]
final class AttestationsPrivacyTest extends ModulePrivacyTestCase
{
    private int $batchId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->prepare(
            "INSERT INTO attestation_batches (scout_year_id, category, label) VALUES (?, 'tax', 'Fiscales 2026')"
        )->execute([$this->yearId]);
        $this->batchId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'attestations',
            new AttestationsProcessingDeclarations(),
            new AttestationsPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsCertificatesAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->line(1, $lea, 'DUPONT Léa', $this->file('attestations/documents/1.pdf', $lea));
        $this->line(2, $tom, 'MARTIN Tom', $this->file('attestations/documents/2.pdf', $tom));

        $export = (new AttestationsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));

        $records = self::block($export, 'Attestations reçues de la fédération')->records;
        $this->assertCount(1, $records);
        $this->assertSame('DUPONT Léa', $records[0]['Nom lu sur l\'attestation']);
        $this->assertSame('Attestation fiscale', $records[0]['Type']);
        $this->assertNull($records[0]['Section citée par l\'attestation']);

        $this->pdo->exec("UPDATE attestation_batch_lines SET section_code = 'SV025B1'");
        $again = (new AttestationsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));
        $this->assertSame('SV025B1', $again->blocks[0]->records[0]['Section citée par l\'attestation']);
    }

    public function testThePreviewCountsLinesFilesAndCandidacies(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->line(1, $lea, 'DUPONT Léa', $this->file('attestations/documents/1.pdf', $lea));
        $this->line(2, $lea, 'DUPONT Léa', $this->file('attestations/documents/2.pdf'));
        $ambiguous = $this->line(3, null, 'DUPONT L.', $this->file('attestations/documents/3.pdf'));
        $this->candidate($ambiguous, $lea);
        $this->candidate($ambiguous, $tom);

        $preview = (new AttestationsPersonalDataProvider($this->context))
            ->erasurePreview(new PrivacySubject([$lea]), self::erasureContext());

        $this->assertSame(2, self::lineCount($preview, 'certificate_lines'));
        $this->assertSame(1, self::lineCount($preview, 'certificate_files'), 'The file Léa owns is the core\'s.');
        $this->assertSame(1, self::lineCount($preview, 'certificate_candidacies'));
        $this->assertSame(['attestations/documents/2.pdf'], array_map(static fn($f) => $f->relativePath, $preview->files));
    }

    public function testErasingTheLinesFirstLetsTheCoreEraseTheMemberAndTouchesNobodyElse(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->line(1, $lea, 'DUPONT Léa', $this->file('attestations/documents/1.pdf', $lea));
        $this->line(2, $tom, 'MARTIN Tom', $this->file('attestations/documents/2.pdf', $tom));
        $ambiguous = $this->line(3, null, 'DUPONT L.', $this->file('attestations/documents/3.pdf'));
        $this->candidate($ambiguous, $lea);
        $this->candidate($ambiguous, $tom);
        $subject = new PrivacySubject([$lea]);

        $this->eraseAsPreviewed(new AttestationsPersonalDataProvider($this->context), $subject);
        $core = $this->eraseAsPreviewed(
            new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)),
            $subject
        );

        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(['attestations/documents/1.pdf'], array_map(static fn($f) => $f->relativePath, $core->filesToDelete));
        $this->assertSame(1, $this->countWhere('attestation_batch_lines', 'member_id = ?', [$tom]));
        $this->assertSame(1, $this->countWhere('attestation_line_candidates', 'member_id = ?', [$tom]));
        $this->assertSame(1, $this->countWhere('attestation_batch_lines', 'id = ?', [$ambiguous]));
    }

    public function testALineAndTheFileItOwnsAreErasedTogetherOrNotAtAll(): void
    {
        $lea = $this->member('DESK-1');
        $line = $this->line(1, $lea, 'DUPONT Léa', $this->file('attestations/documents/1.pdf'));
        $subject = new PrivacySubject([$lea]);
        $provider = new AttestationsPersonalDataProvider($this->context);
        $preview = $provider->erasurePreview($subject, self::erasureContext());

        foreach (['certificate_files', 'certificate_lines'] as $left) {
            $plan = new ErasurePlan('attestations', array_values(array_filter(
                $preview->lines,
                static fn($l): bool => $l->key !== $left
            )));
            try {
                $provider->erase($subject, $plan, self::erasureContext());
                $this->fail("A plan without {$left} must be refused.");
            } catch (\LogicException) {
                $this->assertSame(1, $this->countWhere('attestation_batch_lines', 'id = ?', [$line]), 'Refused before any delete.');
            }
        }
    }

    private function line(int $position, ?int $memberId, string $readName, int $fileId): int
    {
        $this->pdo->prepare(
            'INSERT INTO attestation_batch_lines
                (batch_id, position, first_page, last_page, read_name_encrypted, member_id, state, file_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->batchId,
            $position,
            $position,
            $position,
            $this->encryption->encrypt($readName, 'attestation_batch_lines.read_name'),
            $memberId,
            $memberId === null ? 'ambiguous' : 'matched',
            $fileId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function candidate(int $lineId, int $memberId): void
    {
        $this->pdo->prepare('INSERT INTO attestation_line_candidates (line_id, member_id) VALUES (?, ?)')
            ->execute([$lineId, $memberId]);
    }
}
