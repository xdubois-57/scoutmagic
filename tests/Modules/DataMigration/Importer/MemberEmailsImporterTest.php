<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Importer;

use Core\Import\MemberRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\ImportedMemberEmailWriter;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;
use Modules\DataMigration\Importer\AnalysisSummary;
use Modules\DataMigration\Importer\ImporterRegistry;
use Modules\DataMigration\Importer\MemberEmailsImporter;
use Modules\DataMigration\Importer\PreviewNote;
use Modules\DataMigration\Repository\ItemMappingRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * What « Adresses e-mail secondaires » declares to the module: a core
 * capability (no module required), its format and its limits, and the
 * preview's wording. The import itself is driven end to end in
 * {@see MemberEmailsImportOnMysqlTest}.
 */
#[Group('database')]
final class MemberEmailsImporterTest extends TestCase
{
    private MemberEmailsImporter $importer;

    protected function setUp(): void
    {
        // Nothing here reaches either collaborator: they are built over a
        // connection no test statement uses.
        $pdo = new \PDO('sqlite::memory:');
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->importer = new MemberEmailsImporter(
            new MemberRepository($pdo),
            new ImportedMemberEmailWriter(
                new MemberEmailRepository($pdo, $encryption),
                new JournalService(new JournalRepository($pdo))
            ),
            new ItemMappingRepository($pdo)
        );
    }

    public function testItIsACoreImportOfferedWhateverModulesAreEnabled(): void
    {
        $this->assertSame('adresses-secondaires', $this->importer->key());
        $this->assertNull($this->importer->requiredModule());

        $registry = new ImporterRegistry(static fn (string $module): bool => false);
        $registry->add($this->importer);
        $this->assertSame($this->importer, $registry->find('adresses-secondaires'));
    }

    public function testItReadsVersionOneOfItsFormatWithinItsLimits(): void
    {
        $format = $this->importer->archiveFormat();

        $this->assertSame('scoutmagic-member-emails', $format->format);
        $this->assertSame(1, $format->majorVersion);
        $this->assertSame(16 * 1024 * 1024, $format->maxArchiveBytes);
        $this->assertSame(16 * 1024 * 1024, $format->limits->maxEntryBytes);
        $this->assertSame(16 * 1024 * 1024, $format->limits->maxTotalBytes);
        $this->assertTrue($format->limits->allowsName('emails.jsonl'));
        $this->assertTrue($format->limits->allowsName('manifest.json'));
        $this->assertFalse($format->limits->allowsName('adresses.csv'));
        $this->assertFalse($format->limits->allowsName('images/portrait.jpg'));
    }

    public function testThePreviewAlwaysWarnsThatTheAddressesAreConfirmedAtOnce(): void
    {
        $notes = $this->importer->previewNotes(self::summary(0));

        $this->assertCount(1, $notes);
        $this->assertSame(PreviewNote::WARNING, $notes[0]->level);
        $this->assertStringContainsString('confirmée aussitôt', $notes[0]->text);
        $this->assertStringContainsString('se connecter', $notes[0]->text);
    }

    public function testThePreviewSaysHowManyAddressesTheMembersAlreadyHave(): void
    {
        $one = $this->importer->previewNotes(self::summary(1));
        $this->assertCount(2, $one);
        $this->assertSame(PreviewNote::INFO, $one[1]->level);
        $this->assertSame('1 adresse est déjà sur la fiche du membre. Elle est laissée telle quelle.', $one[1]->text);

        $this->assertSame(
            '12 adresses sont déjà sur la fiche de leur membre. Elles sont laissées telles quelles.',
            $this->importer->previewNotes(self::summary(12))[1]->text
        );
    }

    public function testItsWordingSaysNothingIsSentAndNothingExistingChanges(): void
    {
        $this->assertSame('Adresses e-mail secondaires', $this->importer->title());
        $this->assertSame('adresses', $this->importer->unitLabel());
        $effects = implode(' ', $this->importer->effects());
        $this->assertStringContainsString('Aucun courriel n\'est envoyé', $effects);
        $this->assertStringContainsString('Aucune adresse existante n\'est modifiée', $effects);
    }

    private static function summary(int $alreadyThere): AnalysisSummary
    {
        return new AnalysisSummary(
            20,
            10,
            $alreadyThere,
            0,
            [],
            $alreadyThere > 0 ? [MemberEmailsImporter::TAG_ALREADY_THERE => $alreadyThere] : [],
            []
        );
    }
}
