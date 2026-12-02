<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\OfficialDocuments\Repository;

use Core\Security\EncryptionService;
use Modules\OfficialDocuments\Repository\HealthSheetRepository;
use Modules\OfficialDocuments\Value\HealthSheet;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The one table holding health data about children, and the guarantees that
 * are worth nothing unless a test says them out loud.
 *
 * The first is that what lands in the column is genuinely unreadable —
 * « encrypted at rest » is a claim about bytes, and the way it fails is
 * that somebody stores the JSON and only *means* to encrypt it. So this
 * suite reads the raw column back and looks for the plaintext.
 *
 * The second is that a family's own words survive the round trip through
 * cipher and JSON unchanged, accents and apostrophes included.
 *
 * **Against the REAL engine**, like
 * `Tests\Core\Storage\Location\StorageLocationRepositoryOnMysqlTest`, and
 * for the same reason: `save()` is one `INSERT … ON DUPLICATE KEY UPDATE`
 * so that two households saving the same child's sheet at once cannot race
 * into a duplicate-key error, and that statement is MySQL's. SQLite would
 * refuse to parse it — so a suite that ran this on SQLite would either fail
 * for the wrong reason or, worse, push the repository towards a
 * read-then-write that has the race back.
 *
 * The table is the one the real migration builds from
 * `modules/official_documents/schema.sql` (`Tests\UsesProductionEngine`),
 * foreign key into `members` included — so the sheets here belong to
 * members that exist, as they must on a site, and the module's file is
 * parsed by the engine that will run it in production rather than only
 * read by a human.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class HealthSheetRepositoryTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private HealthSheetRepository $repository;
    private int $memberId;
    /** A second member, for the tests about two sheets side by side. */
    private int $otherMemberId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->repository = new HealthSheetRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );

        $this->memberId = $this->member('HS-1');
        $this->otherMemberId = $this->member('HS-2');
    }

    /**
     * A real member for the foreign key to point at. The id is read back,
     * never assumed: auto-increment carries on from one test to the next.
     */
    private function member(string $deskId): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);

        return (int) $this->pdo->lastInsertId();
    }

    private static function now(string $when = '2026-09-20 10:00:00'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($when);
    }

    private static function sheet(): HealthSheet
    {
        return HealthSheet::fromArray([
            'contact1_name' => 'Xavier Dubois',
            'contact1_phone' => '0470 00 00 00',
            'doctor_last_name' => 'Lhoëst',
            'allergies' => "Arachides, œufs, et l'iode",
            'conditions' => ['asthma' => true],
            'swimming_level' => 'fair',
        ]);
    }

    // --- the guarantee that is about bytes ---

    /**
     * What is in the column must not be readable. Stored plaintext is the
     * failure this catches, and nothing at any other layer would notice it:
     * every read goes back through the Repository, which would hand the
     * same answers back either way.
     */
    public function testWhatLandsInTheColumnIsNotReadable(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());

        $raw = (string) $this->pdo
            ->query('SELECT content_encrypted FROM official_documents_health_sheets')
            ->fetchColumn();

        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('Arachides', $raw);
        $this->assertStringNotContainsString('Xavier Dubois', $raw);
        $this->assertStringNotContainsString('asthma', $raw);
        // Nor the JSON scaffolding, which would give away the shape even
        // if the values themselves were somehow hidden.
        $this->assertStringNotContainsString('contact1_name', $raw);
    }

    /**
     * And the family's own words come back exactly as they typed them —
     * through the cipher and through JSON, accents and apostrophe included.
     */
    public function testTheFamilysOwnWordsComeBackUnchanged(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());

        $back = $this->repository->findForMember($this->memberId);

        $this->assertNotNull($back);
        $this->assertSame("Arachides, œufs, et l'iode", $back->allergies);
        $this->assertSame('Lhoëst', $back->doctorLastName);
        $this->assertTrue($back->conditions['asthma']);
        $this->assertSame('fair', $back->swimmingLevel);
    }

    // --- one row per member, replaced in place ---

    public function testAMemberWithNoSheetHasNothingRatherThanAnEmptyOne(): void
    {
        $this->assertNull($this->repository->findForMember($this->memberId));
        $this->assertNull($this->repository->lastUsedAt($this->memberId));
    }

    /**
     * Saving twice replaces, never accumulates: a second row would be a
     * second truth about somebody's health and no screen could choose.
     */
    public function testSavingTwiceReplacesTheSheetRatherThanAddingOne(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());
        $this->repository->save(
            $this->memberId,
            HealthSheet::fromArray(['allergies' => 'Plus aucune']),
            self::now('2026-10-01 09:00:00')
        );

        $count = (int) $this->pdo
            ->query('SELECT COUNT(*) FROM official_documents_health_sheets')
            ->fetchColumn();

        $this->assertSame(1, $count);
        $this->assertSame('Plus aucune', $this->repository->findForMember($this->memberId)?->allergies);
    }

    /**
     * A replacement genuinely drops what it replaces: a merge would leave
     * an allergy on file that the family had removed on purpose, which is
     * the one direction this must never fail in.
     */
    public function testAReplacementDropsWhatTheFamilyRemoved(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());
        $this->repository->save($this->memberId, HealthSheet::empty(), self::now('2026-10-01 09:00:00'));

        $back = $this->repository->findForMember($this->memberId);

        $this->assertNotNull($back);
        $this->assertTrue($back->isEmpty());
        $this->assertSame('', $back->allergies);
        $this->assertFalse($back->conditions['asthma']);
    }

    /**
     * An empty sheet is a stored sheet, not the absence of one. The family
     * chose to clear it; the difference from « never filled in » only shows
     * up here, and the purge (IT-05) reads this row like any other.
     */
    public function testAnEmptySheetIsStillARow(): void
    {
        $this->repository->save($this->memberId, HealthSheet::empty(), self::now());

        $this->assertNotNull($this->repository->findForMember($this->memberId));
        $this->assertNotNull($this->repository->lastUsedAt($this->memberId));
    }

    // --- last_used_at ---

    public function testSavingIsUsingTheSheet(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());

        $this->assertSame(
            '2026-09-20 10:00:00',
            $this->repository->lastUsedAt($this->memberId)?->format('Y-m-d H:i:s')
        );
    }

    /**
     * Generating a document from a sheet is a family relying on it, so it
     * postpones the purge exactly as retyping it would — WITHOUT touching
     * what the sheet says. A `touch()` that rewrote the content would put a
     * child's health data through a cipher for the sake of a date.
     */
    public function testGeneratingADocumentPostponesThePurgeWithoutChangingTheSheet(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());

        $this->repository->touch($this->memberId, self::now('2027-03-12 14:30:00'));

        $this->assertSame(
            '2027-03-12 14:30:00',
            $this->repository->lastUsedAt($this->memberId)?->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            "Arachides, œufs, et l'iode",
            $this->repository->findForMember($this->memberId)?->allergies
        );
    }

    public function testTouchingAMemberWithNoSheetDoesNothingAndDoesNotFail(): void
    {
        $this->repository->touch($this->memberId, self::now());

        $this->assertNull($this->repository->lastUsedAt($this->memberId));
    }

    // --- « Tout effacer » ---

    /**
     * A delete, not a blanking. What the family asked for is that the site
     * stop holding their child's health data, and a row full of empty
     * strings is still a row holding something.
     */
    public function testClearingEverythingRemovesTheRowRatherThanEmptyingIt(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());

        $this->assertTrue($this->repository->delete($this->memberId));

        $count = (int) $this->pdo
            ->query('SELECT COUNT(*) FROM official_documents_health_sheets')
            ->fetchColumn();
        $this->assertSame(0, $count);
        $this->assertNull($this->repository->findForMember($this->memberId));
    }

    /**
     * Answers whether there was anything to remove, so the caller can
     * journal the fact — with the member id and nothing else.
     */
    public function testClearingASheetThatIsNotThereSaysSo(): void
    {
        $this->assertFalse($this->repository->delete($this->memberId));
    }

    // --- the rest ---

    /**
     * Two members never see each other's sheet. Obvious, and the reason to
     * assert it is that the table is keyed on a member id passed in by a
     * caller: the day that key is wrong, this is what says so.
     */
    public function testTwoMembersSheetsStayApart(): void
    {
        $other = $this->otherMemberId;

        $this->repository->save($this->memberId, self::sheet(), self::now());
        $this->repository->save($other, HealthSheet::fromArray(['allergies' => 'Aucune']), self::now());

        $this->assertSame(
            "Arachides, œufs, et l'iode",
            $this->repository->findForMember($this->memberId)?->allergies
        );
        $this->assertSame('Aucune', $this->repository->findForMember($other)?->allergies);
    }

    /**
     * A row whose content cannot be decrypted — a rotated key, a restore
     * from elsewhere — answers null rather than throwing. The family then
     * gets an empty form they can fill in again, and the next save replaces
     * the unreadable row; an exception would give them an error page and no
     * way forward.
     */
    public function testAnUnreadableRowIsAnEmptyFormRatherThanAnErrorPage(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now());
        $this->pdo->exec(
            "UPDATE official_documents_health_sheets SET content_encrypted = 'ceci n''est pas du chiffré'"
        );

        $this->assertNull($this->repository->findForMember($this->memberId));

        $this->repository->save($this->memberId, HealthSheet::fromArray(['allergies' => 'Arachides']), self::now());
        $this->assertSame('Arachides', $this->repository->findForMember($this->memberId)?->allergies);
    }

    // --- the retention purge ---

    /**
     * The purge decides from `last_used_at` alone, over the whole table.
     *
     * Named rows back, because the handler journals them: a delete that
     * answered a count would leave the journal with nothing to carry but
     * a number, and « une fiche a été effacée » answers no family's
     * question about their own child.
     */
    public function testTheRetentionDeleteAnswersWhoseSheetsItTook(): void
    {
        $other = $this->otherMemberId;
        $this->repository->save($this->memberId, self::sheet(), self::now('2024-01-01 09:00:00'));
        $this->repository->save($other, self::sheet(), self::now('2026-09-01 09:00:00'));

        $taken = $this->repository->deleteUnusedSince(self::now('2025-03-20 10:00:00'));

        $this->assertSame([$this->memberId], $taken);
        $this->assertNull($this->repository->findForMember($this->memberId));
        $this->assertNotNull($this->repository->findForMember($other));
    }

    /**
     * Nothing to take is not an error, and must not be a delete with no
     * WHERE: an empty id list built into an `IN ()` is a syntax error in
     * MySQL, and the naive fix — skipping the guard — empties the table.
     */
    public function testARetentionPassWithNothingToTakeLeavesTheTableAlone(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now('2026-09-01 09:00:00'));

        $this->assertSame([], $this->repository->deleteUnusedSince(self::now('2025-03-20 10:00:00')));
        $this->assertNotNull($this->repository->findForMember($this->memberId));
    }

    /**
     * A sheet used exactly at the cutoff stays: the comparison is strictly
     * older-than. Rounding the other way deletes a family's answers a day
     * early, and there is nowhere to get them back from.
     */
    public function testASheetUsedExactlyAtTheCutoffIsKept(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now('2025-03-20 10:00:00'));

        $this->assertSame([], $this->repository->deleteUnusedSince(self::now('2025-03-20 10:00:00')));
        $this->assertNotNull($this->repository->findForMember($this->memberId));
    }

    /**
     * And the purge reads that date **without decrypting anything** — the
     * property the indexed plain column exists for. Asserted by breaking
     * the cipher: a repository that had to open the sheet to find its date
     * would throw or return nothing here, and this is the only layer where
     * that difference is visible at all.
     */
    public function testTheRetentionDeleteNeverOpensASheet(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now('2024-01-01 09:00:00'));

        $withTheWrongKey = new HealthSheetRepository(
            $this->pdo,
            new EncryptionService(str_repeat('z', 32), str_repeat('y', 32))
        );

        $this->assertSame(
            [$this->memberId],
            $withTheWrongKey->deleteUnusedSince(self::now('2025-03-20 10:00:00')),
            'The purge could not decide without decrypting, which is exactly what it must never do.'
        );
    }

    // --- the race between choosing a sheet and deleting it ---

    /**
     * **The window that would cost a family their data.**
     *
     * The purge reads which sheets are stale, then deletes them. Between
     * those two moments a family can save the sheet or print the document
     * — `touch()` is exactly what the download does — and a delete that
     * matched on `member_id` alone would erase it anyway. Permanently,
     * with nowhere to recover it from, and with the journal recording a
     * retention purge for a sheet that was in active use at the instant it
     * went.
     *
     * This replays that interleaving directly rather than hoping to hit it
     * by timing: the row is chosen while stale, used, and only then
     * deleted. The delete re-evaluates the condition that chose it, so the
     * row survives.
     */
    public function testASheetUsedAfterBeingChosenButBeforeBeingDeletedSurvives(): void
    {
        $cutoff = self::now('2025-03-20 10:00:00');
        $this->repository->save($this->memberId, self::sheet(), self::now('2024-01-01 09:00:00'));

        // Chosen: at this instant the sheet is stale and the purge would
        // take it.
        $this->assertNotNull($this->repository->findForMember($this->memberId));

        // Used: the family downloads their document. This is the write the
        // purge must lose to.
        $this->repository->touch($this->memberId, self::now('2026-09-20 08:00:00'));

        $this->assertFalse(
            $this->repository->deleteIfUnusedSince($this->memberId, $cutoff),
            'A sheet used between the choice and the deletion was erased anyway.'
        );
        $this->assertNotNull($this->repository->findForMember($this->memberId));
    }

    /**
     * And the other side of the same statement: a sheet still stale when
     * the delete runs does go, and says so. Without this, the guard above
     * would be satisfied by a method that never deletes anything.
     */
    public function testASheetStillUnusedWhenTheDeleteRunsIsRemovedAndSaysSo(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now('2024-01-01 09:00:00'));

        $this->assertTrue(
            $this->repository->deleteIfUnusedSince($this->memberId, self::now('2025-03-20 10:00:00'))
        );
        $this->assertNull($this->repository->findForMember($this->memberId));
    }

    /**
     * A sheet that is no longer there — the family pressed « Tout effacer »
     * first — is not reported as purged. The journal would otherwise claim
     * the retention took what a parent had already destroyed themselves.
     */
    public function testASheetAlreadyGoneIsNotReportedAsPurged(): void
    {
        $this->assertFalse(
            $this->repository->deleteIfUnusedSince($this->memberId, self::now('2025-03-20 10:00:00'))
        );
    }

    /**
     * And the whole pass answers only what it actually removed, so the
     * journal never names a sheet that survived.
     */
    public function testThePassAnswersOnlyWhatItActuallyRemoved(): void
    {
        $used = $this->otherMemberId;
        $this->repository->save($this->memberId, self::sheet(), self::now('2024-01-01 09:00:00'));
        $this->repository->save($used, self::sheet(), self::now('2024-01-01 09:00:00'));
        $this->repository->touch($used, self::now('2026-09-20 08:00:00'));

        $taken = $this->repository->deleteUnusedSince(self::now('2025-03-20 10:00:00'));

        $this->assertSame([$this->memberId], $taken);
        $this->assertNotNull($this->repository->findForMember($used));
    }

    // --- a merge of two identities (issue #1462) ---

    public function testAMergeBringsTheAbsorbedIdentitysSheetToTheKeptOne(): void
    {
        $this->repository->save($this->otherMemberId, self::sheet(), self::now());

        $this->assertSame('moved', $this->repository->mergeMember($this->memberId, $this->otherMemberId));

        $this->assertSame("Arachides, œufs, et l'iode", $this->repository->findForMember($this->memberId)?->allergies);
        $this->assertFalse($this->repository->exists($this->otherMemberId));
    }

    /**
     * One sheet per member: when both identities hold one, the most
     * recently used is kept, whichever identity it was on.
     */
    public function testWhenBothHoldASheetTheMostRecentlyUsedIsKept(): void
    {
        $this->repository->save($this->memberId, HealthSheet::fromArray(['allergies' => 'ancienne']), self::now());
        $this->repository->save(
            $this->otherMemberId,
            HealthSheet::fromArray(['allergies' => 'récente']),
            self::now('2026-10-01 10:00:00')
        );

        $this->assertSame('kept_duplicate', $this->repository->mergeMember($this->memberId, $this->otherMemberId));

        $this->assertSame('récente', $this->repository->findForMember($this->memberId)?->allergies);
        $this->assertFalse($this->repository->exists($this->otherMemberId));
    }

    public function testWhenTheKeptIdentitysSheetIsFresherItStays(): void
    {
        $this->repository->save(
            $this->memberId,
            HealthSheet::fromArray(['allergies' => 'récente']),
            self::now('2026-10-01 10:00:00')
        );
        $this->repository->save($this->otherMemberId, HealthSheet::fromArray(['allergies' => 'ancienne']), self::now());

        $this->assertSame('kept_existing', $this->repository->mergeMember($this->memberId, $this->otherMemberId));

        $this->assertSame('récente', $this->repository->findForMember($this->memberId)?->allergies);
        $this->assertFalse($this->repository->exists($this->otherMemberId));
    }

    /**
     * A sheet still on an identity merged into another is out of the
     * family's reach, so it was never « unused »: the purge leaves it for
     * the merge to bring along.
     */
    public function testTheRetentionPurgeNeverTakesASheetHeldByAMergedIdentity(): void
    {
        $this->repository->save($this->otherMemberId, self::sheet(), self::now('2024-01-01 10:00:00'));
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ? WHERE id = ?')
            ->execute([$this->memberId, $this->otherMemberId]);

        $this->assertSame([], $this->repository->deleteUnusedSince(self::now()));
        $this->assertTrue($this->repository->exists($this->otherMemberId));
    }

    // --- the consent to keep the sheet (GDPR art. 9.2.a, issue #1671) ---

    private function account(): int
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['x', bin2hex(random_bytes(8))]);

        return (int) $this->pdo->lastInsertId();
    }

    /** The consent is written with the row it is the consent for: date and account. */
    public function testTheConsentIsRecordedWhenTheRowIsCreated(): void
    {
        $account = $this->account();

        $created = $this->repository->save($this->memberId, self::sheet(), self::now(), true, $account);

        $this->assertTrue($created);
        $this->assertEquals(self::now(), $this->repository->consentGivenAt($this->memberId));
        $this->assertSame(
            $account,
            (int) $this->pdo->query('SELECT consent_given_by FROM official_documents_health_sheets')->fetchColumn()
        );
    }

    /**
     * A later save never moves the consent, and a sheet saved before the box
     * existed never acquires one by being saved: the consent is exactly what
     * was recorded when the row was created.
     */
    public function testALaterSaveNeverMovesOrInventsAConsent(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now(), true, $this->account());
        $this->repository->save($this->memberId, self::sheet(), self::now('2027-01-01 10:00:00'), true, $this->account());
        $this->repository->save($this->memberId, self::sheet(), self::now('2027-02-01 10:00:00'));

        $this->assertEquals(self::now(), $this->repository->consentGivenAt($this->memberId));

        // A sheet from before the box: no consent recorded, and none is added.
        $this->repository->save($this->otherMemberId, self::sheet(), self::now());
        $this->repository->save($this->otherMemberId, self::sheet(), self::now('2027-01-01 10:00:00'), true, 1);

        $this->assertNull($this->repository->consentGivenAt($this->otherMemberId));
        $this->assertTrue($this->repository->exists($this->otherMemberId), 'and it is still readable and editable');
    }

    /** `save()` says whether it created the row: what decides whether a consent was recorded. */
    public function testSaveSaysWhetherItCreatedTheRow(): void
    {
        $this->assertTrue($this->repository->save($this->memberId, self::sheet(), self::now()));
        $this->assertFalse($this->repository->save($this->memberId, self::sheet(), self::now('2026-10-01 10:00:00')));
    }

    /**
     * `replace()` is what a save without the consent box does: it rewrites a
     * sheet that exists and creates nothing — the whole point of the box.
     */
    public function testReplaceWritesToAnExistingSheetAndCreatesNothing(): void
    {
        $this->assertFalse($this->repository->replace($this->memberId, self::sheet(), self::now()));
        $this->assertFalse($this->repository->exists($this->memberId), 'no row, and no write');

        $this->repository->save($this->memberId, HealthSheet::fromArray(['allergies' => 'avant']), self::now(), true, null);

        $this->assertTrue($this->repository->replace(
            $this->memberId,
            HealthSheet::fromArray(['allergies' => 'après']),
            self::now('2026-10-01 10:00:00')
        ));
        $this->assertSame('après', $this->repository->findForMember($this->memberId)?->allergies);
        $this->assertEquals(self::now(), $this->repository->consentGivenAt($this->memberId), 'the consent stays');
        $this->assertEquals(
            self::now('2026-10-01 10:00:00'),
            $this->repository->lastUsedAt($this->memberId),
            'saving is using the sheet'
        );
    }

    /**
     * Rewriting a sheet with exactly the same answers still reports a write:
     * every ciphertext starts with a fresh IV, so the row always changes and
     * `replace()` can answer from the engine alone, with no read afterwards
     * that a concurrent creation could turn into a false « saved ».
     */
    public function testReplacingWithTheSameAnswersStillReportsAWrite(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now(), true, null);

        $this->assertTrue($this->repository->replace($this->memberId, self::sheet(), self::now()));
        $this->assertTrue($this->repository->replace($this->memberId, self::sheet(), self::now()));
    }

    /**
     * « Tout effacer » and the retention purge delete the row, and the
     * consent with it: nothing is left saying the site may keep a sheet that
     * is no longer there, and the next save has to ask again.
     */
    public function testErasingTheSheetWithdrawsTheConsent(): void
    {
        $this->repository->save($this->memberId, self::sheet(), self::now(), true, $this->account());
        $this->repository->save($this->otherMemberId, self::sheet(), self::now('2024-01-01 10:00:00'), true, null);

        $this->repository->delete($this->memberId);
        $this->repository->deleteUnusedSince(self::now());

        $this->assertNull($this->repository->consentGivenAt($this->memberId));
        $this->assertNull($this->repository->consentGivenAt($this->otherMemberId));
        $this->assertFalse($this->repository->replace($this->memberId, self::sheet(), self::now()));
    }

    /** A merge brings the sheet along with the consent that was given for it. */
    public function testAMergeKeepsTheConsentOfTheSheetItMoves(): void
    {
        $this->repository->save($this->otherMemberId, self::sheet(), self::now(), true, $this->account());

        $this->repository->mergeMember($this->memberId, $this->otherMemberId);

        $this->assertEquals(self::now(), $this->repository->consentGivenAt($this->memberId));
    }

    /** Deleting the account that consented keeps the date and loses only the account (ON DELETE SET NULL). */
    public function testDeletingTheAccountKeepsTheDateOfTheConsent(): void
    {
        $account = $this->account();
        $this->repository->save($this->memberId, self::sheet(), self::now(), true, $account);

        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$account]);

        $this->assertEquals(self::now(), $this->repository->consentGivenAt($this->memberId));
        $this->assertNull(
            $this->pdo->query('SELECT consent_given_by FROM official_documents_health_sheets')->fetchColumn() ?: null
        );
    }
}
