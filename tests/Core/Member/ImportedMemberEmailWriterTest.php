<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\ImportedMemberEmailWriter;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailException;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1766: a secondary address brought over from another site is
 * confirmed at once, sends nothing, and keeps the rules of an address
 * added by hand (one row per address, never the Desk address, five at
 * most).
 */
#[Group('database')]
final class ImportedMemberEmailWriterTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private MemberEmailRepository $emails;
    private ImportedMemberEmailWriter $writer;
    private int $memberId;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->emails = new MemberEmailRepository($this->pdo, $this->encryption);
        $this->writer = new ImportedMemberEmailWriter(
            $this->emails,
            new JournalService(new JournalRepository($this->pdo))
        );

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2026-2027', '2026-09-01', '2027-08-31', 1)");
        $this->yearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D1')");
        $this->memberId = (int) $this->pdo->lastInsertId();
    }

    public function testItNormalisesAnAddressAndRefusesWhatIsNotOne(): void
    {
        $this->assertSame('famille.essai@example.org', $this->writer->normalize("  Famille.Essai@Example.org \t"));
        $this->assertNull($this->writer->normalize('pas-une-adresse'));
        $this->assertNull($this->writer->normalize('   '));
        $this->assertNull($this->writer->normalize(str_repeat('a', 250) . '@example.org'));
    }

    public function testTheAddressIsConfirmedAtOnceWithTheDateTheOldSiteGave(): void
    {
        $now = new \DateTimeImmutable('2026-12-11 10:00:00');

        $id = $this->writer->write(
            $this->memberId,
            'Parent2@Example.org',
            new \DateTimeImmutable('2023-09-14T20:15:00+02:00'),
            7,
            $now
        );

        $this->assertNotNull($id);
        $row = $this->emails->findByMemberAndEmail($this->memberId, 'parent2@example.org');
        $this->assertInstanceOf(MemberEmail::class, $row);
        $this->assertSame($id, $row->id);
        $this->assertSame(MemberEmail::SOURCE_MANUAL, $row->source);
        $this->assertTrue($row->isValid());
        $this->assertSame('parent2@example.org', $row->email);
        $this->assertSame('2026-12-11 10:00:00', $row->confirmedAt?->format('Y-m-d H:i:s'));
        $this->assertSame('2023-09-14 20:15:00', $row->createdAt->format('Y-m-d H:i:s'));
        // Nothing to click, nothing to resend.
        $this->assertNull($row->confirmationTokenHash);
        $this->assertNull($row->confirmationExpiresAt);
        $this->assertNull($row->lastConfirmationSentAt);
    }

    public function testAMissingOrFutureDateIsTheMomentOfTheImport(): void
    {
        $now = new \DateTimeImmutable('2026-12-11 10:00:00');

        $this->writer->write($this->memberId, 'a@example.org', null, null, $now);
        $this->writer->write($this->memberId, 'b@example.org', new \DateTimeImmutable('2027-01-01T00:00:00+00:00'), null, $now);

        foreach (['a@example.org', 'b@example.org'] as $address) {
            $this->assertSame(
                '2026-12-11 10:00:00',
                $this->emails->findByMemberAndEmail($this->memberId, $address)?->createdAt->format('Y-m-d H:i:s')
            );
        }
    }

    public function testNothingIsSentAndTheJournalNeverCarriesTheAddress(): void
    {
        $id = $this->writer->write($this->memberId, 'parent2@example.org', null, 7);

        $lines = $this->pdo->query('SELECT category, event_type, level, description, context, user_account_id FROM event_log')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $lines);
        $this->assertSame('core', $lines[0]['category']);
        $this->assertSame('member_email_imported', $lines[0]['event_type']);
        $this->assertSame('security', $lines[0]['level']);
        $this->assertSame(7, (int) $lines[0]['user_account_id']);
        $this->assertSame(
            ['member_id' => $this->memberId, 'member_email_id' => $id],
            json_decode((string) $lines[0]['context'], true)
        );
        $this->assertStringNotContainsString('parent2', implode(' ', $lines[0]));
        // Not the line an address added by hand writes, which comes with a
        // confirmation mail and an alert.
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_email_added'")->fetchColumn());
    }

    public function testAnAddressTheMemberAlreadyHasIsLeftExactlyAsItIs(): void
    {
        $pending = $this->emails->create($this->memberId, 'attente@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING, 'hash', new \DateTimeImmutable('+1 day'));
        $inactive = $this->emails->create($this->memberId, 'retiree@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_INACTIVE, null, null);

        $this->assertTrue($this->writer->hasAddress($this->memberId, 'attente@example.org'));
        $this->assertNull($this->writer->write($this->memberId, 'Attente@Example.org', null, null));
        $this->assertNull($this->writer->write($this->memberId, 'retiree@example.org', null, null));

        $this->assertSame(MemberEmail::STATUS_PENDING, $this->emails->findById($pending)?->status);
        $this->assertSame(MemberEmail::STATUS_INACTIVE, $this->emails->findById($inactive)?->status);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }

    public function testTheDeskAddressOfTheMemberIsNeverAddedAsASecondaryOne(): void
    {
        $this->deskAddress('Desk@Example.org');

        $this->assertTrue($this->writer->isPrimaryAddress($this->memberId, 'desk@example.org'));
        $this->assertFalse($this->writer->isPrimaryAddress($this->memberId, 'autre@example.org'));
        $this->assertSame(ImportedMemberEmailWriter::REASON_PRIMARY, $this->writer->rejectionReason($this->memberId, 'desk@example.org'));

        $this->expectException(MemberEmailException::class);
        $this->expectExceptionMessage("Cette adresse est déjà l'adresse principale du membre.");
        $this->writer->write($this->memberId, 'DESK@example.org', null, null);
    }

    public function testAnInvalidAddressIsRefusedWithAFullFrenchSentence(): void
    {
        $this->expectException(MemberEmailException::class);
        $this->expectExceptionMessage('Cette adresse e-mail est invalide.');
        $this->writer->write($this->memberId, 'pas-une-adresse', null, null);
    }

    public function testAtMostFiveSecondaryAddressesWhateverTheirStatus(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->assertNotNull($this->writer->write($this->memberId, "a{$i}@example.org", null, null));
        }
        $this->emails->create($this->memberId, 'inactive@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_INACTIVE, null, null);

        $this->assertSame(5, $this->writer->secondaryCount($this->memberId));
        $this->assertSame(ImportedMemberEmailWriter::REASON_TOO_MANY, $this->writer->rejectionReason($this->memberId, 'sixieme@example.org'));

        $this->expectException(MemberEmailException::class);
        $this->expectExceptionMessage("Ce membre a atteint le nombre maximum d'adresses e-mail secondaires.");
        $this->writer->write($this->memberId, 'sixieme@example.org', null, null);
    }

    /** As in addEmail(): a row standing at the Desk address is that address (issue #2143). */
    public function testARowAtTheDeskAddressTakesNoPlaceUnderTheCap(): void
    {
        $this->deskAddress('desk@example.org');
        $this->emails->create($this->memberId, 'desk@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING, null, null);
        for ($i = 1; $i <= 4; $i++) {
            $this->writer->write($this->memberId, "a{$i}@example.org", null, null);
        }

        $this->assertSame(4, $this->writer->secondaryCount($this->memberId));
        $this->assertNull($this->writer->rejectionReason($this->memberId, 'cinquieme@example.org'));
    }

    public function testTheAnalysisCountsTheAddressesItIsAboutToAdd(): void
    {
        $this->writer->write($this->memberId, 'a1@example.org', null, null);

        $this->assertNull($this->writer->rejectionReason($this->memberId, 'x@example.org', 3));
        $this->assertSame(ImportedMemberEmailWriter::REASON_TOO_MANY, $this->writer->rejectionReason($this->memberId, 'x@example.org', 4));
    }

    public function testAnImportedAddressSignsTheMemberIn(): void
    {
        $this->deskAddress('desk@example.org');
        $this->writer->write($this->memberId, 'Parent2@Example.org', null, null);

        $service = new MemberService(
            new MemberYearRepository($this->pdo),
            new MemberProfileRepository(\Core\Database\Connection::withPdo($this->pdo), $this->encryption),
            null,
            $this->emails
        );

        $this->assertSame([$this->memberId], $this->emails->findMemberIdsByValidBlindIndex($this->encryption->blindIndex('parent2@example.org', 'email')));
        $this->assertTrue($service->isLinkedToMember('parent2@example.org', $this->memberId, $this->yearId));
        $this->assertFalse($service->isLinkedToMember('inconnue@example.org', $this->memberId, $this->yearId));
    }

    private function deskAddress(string $email): void
    {
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->memberId,
            $this->yearId,
            $this->encryption->encrypt('Léa', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);
    }
}
