<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Presences\Privacy;

use Core\Privacy\PrivacySubject;
use Modules\Presences\Privacy\PresencesPersonalDataProvider;
use Modules\Presences\Privacy\PresencesProcessingDeclarations;
use Modules\Presences\Repository\FamilyNoteRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The presences module's answer to the RGPD contract (chantier #1672,
 * IT-03), on the production engine and with the module NOT enabled: a
 * disabled module keeps its tables, and its provider must answer anyway.
 */
#[Group('database')]
final class PresencesPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'presences',
            new PresencesProcessingDeclarations(),
            new PresencesPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsPresencesAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $absorbed = $this->member('DESK-1B');
        $this->merge($absorbed, $lea);
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->record(10, $lea, 'absent', 'Malade');
        $this->record(11, $absorbed, 'present', null);
        $this->record(10, $tom, 'excused', 'Chez son père');

        $export = (new PresencesPersonalDataProvider($this->context))->export(new PrivacySubject([$lea, $absorbed]));

        $records = self::block($export, 'Présences aux réunions')->records;
        $this->assertCount(2, $records);
        $this->assertSame(['Absent', 'Présent'], array_column($records, 'Présence'));
        // The leader's remark is said to exist, never copied.
        $this->assertSame(['oui', 'non'], array_column($records, 'Remarque du staff'));
        $copy = (string) json_encode($export->blocks, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Malade', $copy);
        $this->assertStringNotContainsString('Chez son père', $copy);
    }

    public function testThePreviewCountsWhatTheErasureDeletesAndNothingElse(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->record(10, $lea, 'absent', 'Malade');
        $this->record(11, $lea, 'present', null);
        $this->record(10, $tom, 'present', null);
        $provider = new PresencesPersonalDataProvider($this->context);
        $before = $this->tableCounts(['presences_records']);

        $preview = $provider->erasurePreview(new PrivacySubject([$lea]), self::erasureContext());

        $this->assertSame($before, $this->tableCounts(['presences_records']), 'A preview writes nothing.');
        $this->assertSame(2, self::lineCount($preview, 'presence_records'));
        $this->assertTrue($provider->erasurePreview(new PrivacySubject([], [], ['x@example.org']), self::erasureContext())->isNothing());

        $result = $this->eraseAsPreviewed($provider, new PrivacySubject([$lea]));

        $this->assertSame(2, $result->deleted);
        $this->assertSame(0, $this->countWhere('presences_records', 'member_id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('presences_records', 'member_id = ?', [$tom]));
    }

    /**
     * Issue #1713: what the family said is its own word — copied in full,
     * the word included — and erased with the person.
     */
    public function testWhatTheFamilySaidIsCopiedInFullAndErased(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->familyNote(10, $lea, true, 'Chez sa grand-mère');
        $this->familyNote(11, $lea, false, 'Arrivera à 15 h');
        $this->familyNote(10, $tom, true, null);
        $provider = new PresencesPersonalDataProvider($this->context);

        $records = self::block($provider->export(new PrivacySubject([$lea])), 'Absences signalées par la famille')
            ->records;
        $this->assertCount(2, $records);
        $this->assertSame(['oui', 'non'], array_column($records, 'Excusé par la famille'));
        $this->assertSame(['Chez sa grand-mère', 'Arrivera à 15 h'], array_column($records, 'Mot pour le staff'));

        $preview = $provider->erasurePreview(new PrivacySubject([$lea]), self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'presence_family_notes'));
        $result = $this->eraseAsPreviewed($provider, new PrivacySubject([$lea]));

        $this->assertSame(2, $result->deleted);
        $this->assertSame(0, $this->countWhere('presences_family_notes', 'member_id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('presences_family_notes', 'member_id = ?', [$tom]));
    }

    private function familyNote(int $eventId, int $memberId, bool $excused, ?string $comment): void
    {
        $this->pdo->prepare(
            'INSERT INTO presences_family_notes (calendar_event_id, member_id, excused, comment_encrypted)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $eventId,
            $memberId,
            $excused ? 1 : 0,
            $comment === null ? null : $this->encryption->encrypt($comment, FamilyNoteRepository::COMMENT_CONTEXT),
        ]);
    }

    private function record(int $eventId, int $memberId, string $status, ?string $comment): void
    {
        $this->pdo->prepare(
            'INSERT INTO presences_records (calendar_event_id, member_id, status, comment_encrypted) VALUES (?, ?, ?, ?)'
        )->execute([
            $eventId,
            $memberId,
            $status,
            $comment === null ? null : $this->encryption->encrypt($comment, 'presences_records.comment'),
        ]);
    }
}
