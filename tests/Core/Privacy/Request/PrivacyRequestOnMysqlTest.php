<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request;

use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Member\Repository\MemberSearchRepository;
use Core\Member\Service\MemberSearchService;
use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestAttentionProvider;
use Core\Privacy\Request\PrivacyRequestInputException;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Privacy\Request\PrivacyRequestStaleException;
use Core\Privacy\Request\PrivacyRequestStatus;
use Core\Privacy\Request\PrivacyRequestSubjectKind;
use Core\Privacy\Request\PrivacyRequestType;
use Core\Attention\AttentionPoint;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The data-subject requests of the RGPD chantier (IT-10) on the engine
 * production runs: who a request is about, what is encrypted at rest, the
 * deadline, the follow-up's protection against a stale page, the notes,
 * the attention point, and what the core provider says of them.
 */
#[Group('database')]
final class PrivacyRequestOnMysqlTest extends ModulePrivacyTestCase
{
    /** What a request may say, and must never be found in clear. */
    private const DETAILS = 'Ma fille Léa ne veut plus figurer sur les photos du camp';

    private const REQUESTER = 'Marie Dupont, sa mère';

    private const NOTE = 'Appel de Marie Dupont le 12 : photos retirées';

    private PrivacyRequestRepository $repository;

    private PrivacyRequestService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new PrivacyRequestRepository($this->pdo, $this->encryption);
        $this->service = new PrivacyRequestService(
            $this->repository,
            new PrivacySubjectRepository($this->pdo, $this->encryption),
            new UserAccountRepository($this->pdo, $this->encryption),
            new MemberSearchService(
                new MemberSearchRepository(Connection::withPdo($this->pdo), $this->encryption),
                new ScoutYearService($this->pdo)
            )
        );
    }

    public function testAMembersRequestPointsAtTheRecordAndKeepsEverythingNamingEncrypted(): void
    {
        $lea = $this->member('DESK-1', 'Dupont', 'Léa');

        $change = $this->service->create($this->form([
            'subject_kind' => 'member',
            'subject_member_id' => (string) $lea,
        ]), self::at('2026-10-05 10:00'));

        $this->assertTrue($change->created);
        $this->assertSame(['request_id' => $change->requestId, 'type' => 'objection', 'status' => 'received'], $change->journalContext());
        $request = $this->service->request($change->requestId);
        $this->assertNotNull($request);
        $this->assertSame(PrivacyRequestSubjectKind::Member, $request->subjectKind);
        $this->assertSame($lea, $request->subjectMemberId);
        $this->assertSame('Léa Dupont', $request->subjectLabel);
        $this->assertSame(self::REQUESTER, $request->requester);
        $this->assertSame(self::DETAILS, $request->details);
        $this->assertSame(PrivacyRequestStatus::Received, $request->status);
        $this->assertSame(1, $request->revision);
        $this->assertNull($request->closedAt);
        $this->assertSame('2026-11-01', $request->dueOn()->format('Y-m-d'));
        $this->assertSame('/admin/members/' . $this->memberYear($lea), $this->service->memberPage($request));

        $raw = (string) json_encode($this->pdo->query('SELECT * FROM privacy_requests')->fetchAll(\PDO::FETCH_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (['Léa', 'Dupont', 'photos', 'Marie'] as $word) {
            $this->assertStringNotContainsString($word, $raw, "« {$word} » is stored in clear.");
        }
    }

    public function testAnAbsorbedRecordIsReplacedByTheRecordItWasMergedInto(): void
    {
        $kept = $this->member('DESK-1');
        $absorbed = $this->member('DESK-2');
        $this->merge($absorbed, $kept);

        $change = $this->service->create($this->form(['subject_kind' => 'member', 'subject_member_id' => (string) $absorbed]), self::at('2026-10-05'));

        $this->assertSame($kept, $this->service->request($change->requestId)?->subjectMemberId);
    }

    public function testAnErasedMemberLeavesTheRequestAndItsLabel(): void
    {
        $lea = $this->member('DESK-1', 'Dupont', 'Léa');
        $change = $this->service->create($this->form(['subject_kind' => 'member', 'subject_member_id' => (string) $lea]), self::at('2026-10-05'));

        $this->pdo->prepare('DELETE FROM member_years WHERE member_id = ?')->execute([$lea]);
        $this->pdo->prepare('DELETE FROM members WHERE id = ?')->execute([$lea]);

        $request = $this->service->request($change->requestId);
        $this->assertNotNull($request, 'The request proves the answer after the record is gone.');
        $this->assertNull($request->subjectMemberId);
        $this->assertSame('Léa Dupont', $request->subjectLabel);
        $this->assertNull($this->service->memberPage($request));
    }

    public function testAnAccountIsFoundByItsAddressAndAnAddressIsKeptAsTheSharedIndex(): void
    {
        $account = $this->account('parent@example.org');

        $byAccount = $this->service->create($this->form(['subject_kind' => 'account', 'subject_email' => ' Parent@Example.org ']), self::at('2026-10-05'));
        $byAddress = $this->service->create($this->form(['subject_kind' => 'email', 'subject_email' => 'Inconnu@Example.org']), self::at('2026-10-05'));

        $this->assertSame($account, $this->service->request($byAccount->requestId)?->subjectUserAccountId);
        $this->assertSame('parent@example.org', $this->service->request($byAccount->requestId)?->subjectLabel);
        $this->assertSame('inconnu@example.org', $this->service->request($byAddress->requestId)?->subjectLabel);
        $this->assertSame(
            1,
            $this->countWhere('privacy_requests', 'id = ? AND subject_email_blind_index = ?', [
                $byAddress->requestId,
                $this->encryption->blindIndex(EncryptionService::normalizeEmailForIndex('inconnu@example.org'), 'email'),
            ])
        );
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function refusedFilings(): array
    {
        return [
            'no type' => [['type' => ''], 'type de la demande'],
            'an unknown type' => [['type' => 'deletion'], 'type de la demande'],
            'no subject kind' => [['subject_kind' => ''], 'qui la demande concerne'],
            'no member chosen' => [['subject_kind' => 'member', 'subject_member_id' => ''], 'membre concerné'],
            'a member that does not exist' => [['subject_kind' => 'member', 'subject_member_id' => '999999'], 'membre concerné'],
            'an invalid address' => [['subject_kind' => 'email', 'subject_email' => 'pas une adresse'], 'adresse e-mail valable'],
            'an address no account uses' => [['subject_kind' => 'account', 'subject_email' => 'personne@example.org'], 'Aucun compte'],
            'no reception date' => [['received_on' => ''], 'date de réception'],
            'a reception date in the future' => [['received_on' => '2026-10-06'], 'futur'],
            'not a date' => [['received_on' => '2026-02-30'], 'date de réception'],
            'an extension before the reception' => [['extension_notified_on' => '2026-09-30'], 'entre le 01/10/2026 et le 01/11/2026'],
            'an extension after the first deadline' => [
                ['received_on' => '2026-08-01', 'extension_notified_on' => '2026-09-02'],
                'entre le 01/08/2026 et le 01/09/2026',
            ],
            'an extension in the future' => [['extension_notified_on' => '2026-10-20'], 'futur'],
            'a content too long' => [['details' => str_repeat('a', PrivacyRequestService::TEXT_MAX_LENGTH + 1)], 'Contenu de la demande'],
            'a requester too long' => [['requester' => str_repeat('a', PrivacyRequestService::REQUESTER_MAX_LENGTH + 1)], 'Demandeur'],
            'invalid UTF-8' => [['details' => "\xC3\x28"], 'illisibles'],
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('refusedFilings')]
    public function testAFilingThatCannotBeKeptIsRefusedAndWritesNothing(array $fields, string $message): void
    {
        $this->member('DESK-1');
        $base = ['subject_kind' => 'email', 'subject_email' => 'x@example.org', 'received_on' => '2026-10-01'];

        try {
            $this->service->create($this->form($fields + $base), self::at('2026-10-05 10:00'));
            $this->fail('The filing was accepted.');
        } catch (PrivacyRequestInputException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringNotContainsString('Marie', $e->getMessage(), 'A refusal never repeats what was typed.');
        }
        $this->assertSame(0, $this->countWhere('privacy_requests', '1 = 1'));
    }

    public function testControlCharactersAreStrippedAndLineBreaksKept(): void
    {
        $change = $this->service->create($this->form([
            'subject_kind' => 'email',
            'subject_email' => 'x@example.org',
            'details' => "  Première ligne\r\nSeconde\x07 ligne  ",
        ]), self::at('2026-10-05'));

        $this->assertSame("Première ligne\nSeconde ligne", $this->service->request($change->requestId)?->details);
    }

    public function testTheDeadlineOfARequestReceivedOnTheLastDayOfJanuaryFallsOnTheLastDayOfFebruary(): void
    {
        $plain = $this->service->create($this->form(['subject_kind' => 'email', 'subject_email' => 'a@example.org', 'received_on' => '2027-01-31']), self::at('2027-03-15'));
        $extended = $this->service->create($this->form([
            'subject_kind' => 'email',
            'subject_email' => 'b@example.org',
            'received_on' => '2027-01-31',
            'extension_notified_on' => '2027-02-28',
        ]), self::at('2027-03-15'));

        $this->assertSame('2027-02-28', $this->service->request($plain->requestId)?->dueOn()->format('Y-m-d'));
        $this->assertSame('2027-04-28', $this->service->request($extended->requestId)?->dueOn()->format('Y-m-d'));
        $this->assertSame('2027-02-28', $this->service->request($extended->requestId)?->initialDeadline()->format('Y-m-d'));
    }

    public function testClosingRecordsTheMomentAnotherClosedStatusKeepsItAndReopeningClearsIt(): void
    {
        $id = $this->filed();

        $closed = $this->service->update($id, 1, $this->followUp(['status' => 'completed']), self::at('2026-10-10 09:00'));
        $this->assertTrue($closed->statusChanged);
        $this->assertSame([], $closed->fields);
        $this->assertSame(['request_id' => $id, 'type' => 'objection', 'status' => 'completed'], $closed->journalContext());
        $this->assertSame('2026-10-10 09:00', $this->service->request($id)?->closedAt?->format('Y-m-d H:i'));

        $this->service->update($id, 2, $this->followUp(['status' => 'refused']), self::at('2026-10-12 09:00'));
        $this->assertSame('2026-10-10 09:00', $this->service->request($id)?->closedAt?->format('Y-m-d H:i'), 'Closed since the 10th.');

        $this->service->update($id, 3, $this->followUp(['status' => 'in_progress']), self::at('2026-10-13 09:00'));
        $request = $this->service->request($id);
        $this->assertNull($request?->closedAt);
        $this->assertTrue($request?->isOpen());
        $this->assertSame(4, $request?->revision);
    }

    public function testAFollowUpNamesTheFieldsItChangedNeverTheirContent(): void
    {
        $id = $this->filed();

        $change = $this->service->update($id, 1, $this->followUp([
            'type' => 'erasure',
            'details' => 'Autre contenu',
            'extension_notified_on' => '2026-10-04',
        ]), self::at('2026-10-05'));

        $this->assertFalse($change->statusChanged);
        $this->assertSame(['type', 'extension_notified_on', 'details'], $change->fields);
        $this->assertSame(
            ['request_id' => $id, 'type' => 'erasure', 'status' => 'received', 'fields' => ['type', 'extension_notified_on', 'details']],
            $change->journalContext(true)
        );
        $this->assertSame('2027-01-01', $this->service->request($id)?->dueOn()->format('Y-m-d'));
    }

    public function testAnUnchangedSaveWritesNothing(): void
    {
        $id = $this->filed();

        $change = $this->service->update($id, 1, $this->followUp([]), self::at('2026-10-06'));

        $this->assertTrue($change->isEmpty());
        $this->assertSame(1, $this->service->request($id)?->revision);
    }

    public function testAPageShownBeforeAnotherSaveIsRefusedEvenWhenItChangesNothing(): void
    {
        $id = $this->filed();
        $this->service->update($id, 1, $this->followUp(['status' => 'in_progress']), self::at('2026-10-06'));

        foreach ([['status' => 'received'], [], ['status' => 'in_progress']] as $typed) {
            try {
                $this->service->update($id, 1, $this->followUp($typed), self::at('2026-10-07'));
                $this->fail('A stale page was saved over the newer state.');
            } catch (PrivacyRequestStaleException) {
            }
        }
        $request = $this->service->request($id);
        $this->assertSame(PrivacyRequestStatus::InProgress, $request?->status);
        $this->assertSame(2, $request?->revision);
    }

    public function testTwoSavesOfOnePageInARowDoNotBothGoThrough(): void
    {
        $id = $this->filed();

        $this->service->update($id, 1, $this->followUp(['details' => 'Premier']), self::at('2026-10-06'));
        $this->expectException(PrivacyRequestStaleException::class);
        $this->service->update($id, 1, $this->followUp(['details' => 'Second']), self::at('2026-10-06'));
    }

    public function testAFollowUpOfAMissingRequestOrWithAnUnknownStatusIsRefused(): void
    {
        $id = $this->filed();

        try {
            $this->service->update($id + 1000, 1, $this->followUp([]), self::at('2026-10-06'));
            $this->fail('A missing request was saved.');
        } catch (PrivacyRequestInputException $e) {
            $this->assertNotInstanceOf(PrivacyRequestStaleException::class, $e);
        }
        $this->expectException(PrivacyRequestInputException::class);
        $this->service->update($id, 1, $this->followUp(['status' => 'archived']), self::at('2026-10-06'));
    }

    public function testNotesAreEncryptedKeptInOrderAndNeverEmpty(): void
    {
        $id = $this->filed();

        $this->service->addNote($id, self::NOTE, self::at('2026-10-06 10:00'));
        $change = $this->service->addNote($id, "Deuxième\r\nnote", self::at('2026-10-07 10:00'));

        $this->assertSame(['request_id' => $id, 'type' => 'objection', 'status' => 'received'], $change->journalContext());
        $notes = $this->service->notes($id);
        $this->assertSame([self::NOTE, "Deuxième\nnote"], array_map(static fn ($note): string => $note->text, $notes));
        $this->assertSame(1, $this->service->request($id)?->revision, 'A note does not make the follow-up form stale.');
        $raw = (string) json_encode($this->pdo->query('SELECT * FROM privacy_request_notes')->fetchAll(\PDO::FETCH_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE);
        $this->assertStringNotContainsString('Marie', $raw);

        try {
            $this->service->addNote($id, "  \n ", self::at('2026-10-07'));
            $this->fail('An empty note was kept.');
        } catch (PrivacyRequestInputException) {
        }
        $this->expectException(PrivacyRequestInputException::class);
        $this->service->addNote($id + 1000, 'Note', self::at('2026-10-07'));
    }

    // ── Deleting a request filed by mistake (IT-12) ────────────────────

    public function testAReceivedRequestWithoutANoteIsDeletedAndNothingElse(): void
    {
        $id = $this->filed();
        $other = $this->filed();
        $this->service->addNote($other, self::NOTE, self::at('2026-10-06'));

        $change = $this->service->delete($id, 1);

        $this->assertSame(['request_id' => $id, 'type' => 'objection', 'status' => 'received'], $change->journalContext());
        $this->assertNull($this->service->request($id));
        $this->assertNotNull($this->service->request($other), 'Another request is untouched…');
        $this->assertCount(1, $this->service->notes($other), '…and so are its notes.');
        $this->assertSame(1, $this->countWhere('privacy_requests', '1 = 1', []));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statusesThatKeepTheRequest(): array
    {
        return [
            'en cours' => [PrivacyRequestStatus::InProgress->value],
            'traitée' => [PrivacyRequestStatus::Completed->value],
            'refusée' => [PrivacyRequestStatus::Refused->value],
            'retirée' => [PrivacyRequestStatus::Withdrawn->value],
        ];
    }

    #[DataProvider('statusesThatKeepTheRequest')]
    public function testARequestPastReceivedIsNeverDeleted(string $status): void
    {
        $id = $this->filed();
        $this->service->update($id, 1, $this->followUp(['status' => $status]), self::at('2026-10-06'));

        try {
            $this->service->delete($id, 2);
            $this->fail('A request whose follow-up began was deleted.');
        } catch (PrivacyRequestInputException $e) {
            $this->assertNotInstanceOf(PrivacyRequestStaleException::class, $e);
            $this->assertStringContainsString('Seule une demande au statut « Reçue » peut être supprimée.', $e->getMessage());
        }
        $this->assertNotNull($this->service->request($id));
    }

    public function testAReceivedRequestWithANoteIsNeverDeleted(): void
    {
        $id = $this->filed();
        $this->service->addNote($id, self::NOTE, self::at('2026-10-06'));

        try {
            $this->service->delete($id, 1);
            $this->fail('A request with a note was deleted.');
        } catch (PrivacyRequestInputException $e) {
            $this->assertStringContainsString('Une demande qui a une note de suivi ne peut pas être supprimée', $e->getMessage());
            $this->assertStringNotContainsString('Marie', $e->getMessage());
        }
        $this->assertNotNull($this->service->request($id));
        $this->assertCount(1, $this->service->notes($id));
    }

    public function testAReopenedRequestBackToReceivedWithoutANoteMayBeDeleted(): void
    {
        $id = $this->filed();
        $this->service->update($id, 1, $this->followUp(['status' => 'in_progress']), self::at('2026-10-06'));
        $this->service->update($id, 2, $this->followUp(['status' => 'received']), self::at('2026-10-07'));

        $this->service->delete($id, 3);

        $this->assertNull($this->service->request($id), 'The rule is the status and the notes, as they are now.');
    }

    public function testADeletionFromAStalePageOrOfAMissingRequestIsRefused(): void
    {
        $id = $this->filed();
        $this->service->update($id, 1, $this->followUp(['details' => 'Autre contenu']), self::at('2026-10-06'));

        try {
            $this->service->delete($id, 1);
            $this->fail('A stale page deleted the request.');
        } catch (PrivacyRequestStaleException) {
        }
        $this->assertNotNull($this->service->request($id));

        $this->expectException(PrivacyRequestInputException::class);
        $this->service->delete($id + 1000, 1);
    }

    public function testARequestWithACopyOfTheDataIsNotDeletedUntilTheCopyIs(): void
    {
        $exports = new \Core\Privacy\Request\Copy\PrivacyExportRepository($this->pdo, $this->encryption);
        $service = new PrivacyRequestService(
            $this->repository,
            new PrivacySubjectRepository($this->pdo, $this->encryption),
            new UserAccountRepository($this->pdo, $this->encryption),
            null,
            $exports
        );
        $id = $this->filed();
        $request = $service->request($id);
        $this->assertNotNull($request);
        $this->assertSame(PrivacyRequestService::DELETION_ALLOWED, $service->deletionStep($request, 0));
        $exports->create($id, null, str_repeat('0', 64), '{}', 'secret', self::at('2026-10-06'));
        $this->assertSame(
            PrivacyRequestService::DELETION_AFTER_COPY,
            $service->deletionStep($request, 0),
            'While a copy exists, the page must send to the copy rather than offer a deletion it would refuse.'
        );
        $this->assertNull($service->deletionStep($request, 1), 'A request with a note is never deletable.');

        try {
            $service->delete($id, 1);
            $this->fail('A request with a copy under way was deleted.');
        } catch (PrivacyRequestInputException $e) {
            $this->assertStringContainsString('Une copie des données existe pour cette demande', $e->getMessage());
        }
        $this->assertNotNull($service->request($id));

        $exports->deleteForRequest($id);
        $service->delete($id, 1);
        $this->assertNull($service->request($id));
    }

    public function testTheOpenRequestsComeFirstByDeadlineThenTheClosedOnesLatestClosedFirst(): void
    {
        $late = $this->filed('2026-09-01');
        $soon = $this->filed('2026-09-20');
        $closedFirst = $this->filed('2026-08-01');
        $closedLast = $this->filed('2026-08-15');
        $this->service->update($closedFirst, 1, $this->followUp(['status' => 'completed', 'received_on' => '2026-08-01']), self::at('2026-09-01'));
        $this->service->update($closedLast, 1, $this->followUp(['status' => 'withdrawn', 'received_on' => '2026-08-15']), self::at('2026-09-05'));

        $this->assertSame(
            [$late, $soon, $closedLast, $closedFirst],
            array_map(static fn (PrivacyRequest $request): int => $request->id, $this->service->requests())
        );
    }

    public function testTheAttentionPointCountsOverdueAndApproachingOpenRequestsWithDatesOnly(): void
    {
        $this->filed('2026-08-20');                  // due 20 September: overdue
        $this->filed('2026-08-30');                  // due 30 September: overdue, the newer
        $this->filed('2026-09-25');                  // due 25 October: approaching
        $this->filed('2026-09-30');                  // due 30 October: not yet
        $closed = $this->filed('2026-08-01');        // overdue, but closed
        $this->service->update($closed, 1, $this->followUp(['status' => 'completed', 'received_on' => '2026-08-01']), self::at('2026-10-01'));

        $points = (new PrivacyRequestAttentionProvider($this->repository, static fn (): \DateTimeImmutable => self::at('2026-10-18 08:00')))
            ->collect($this->yearId);

        $this->assertCount(2, $points);
        $this->assertSame('2 demandes RGPD ont dépassé leur échéance', $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        $this->assertSame('2026-09-20', $points[0]->dueDate?->format('Y-m-d'), 'The oldest deadline.');
        $this->assertSame('Une demande RGPD arrive à échéance', $points[1]->title);
        $this->assertSame('2026-10-25', $points[1]->dueDate?->format('Y-m-d'));
        foreach ($points as $point) {
            $this->assertSame('/config/rgpd/demandes', $point->actionUrl);
            $this->assertStringNotContainsString('Dupont', $point->title . $point->why, 'A « chef d\'unité » sees the point.');
            $this->assertStringNotContainsString('@', $point->title . $point->why);
        }
    }

    public function testAnExtensionMovesARequestOutOfTheOverdueCount(): void
    {
        $id = $this->filed('2026-08-20');
        $this->service->update($id, 1, $this->followUp(['received_on' => '2026-08-20', 'extension_notified_on' => '2026-09-15']), self::at('2026-10-01'));

        $points = (new PrivacyRequestAttentionProvider($this->repository, static fn (): \DateTimeImmutable => self::at('2026-10-18')))
            ->collect($this->yearId);

        $this->assertSame([], $points, 'Due on 20 November now.');
    }

    public function testThePurgeErasesOnlyTheRequestsClosedBeforeTheCutoffWithTheirNotes(): void
    {
        $old = $this->filed('2026-08-01');
        $this->service->update($old, 1, $this->followUp(['status' => 'completed', 'received_on' => '2026-08-01']), self::at('2026-09-01 10:00'));
        $this->service->addNote($old, self::NOTE, self::at('2026-09-01 10:00'));
        $recent = $this->filed('2026-08-15');
        $this->service->update($recent, 1, $this->followUp(['status' => 'completed', 'received_on' => '2026-08-15']), self::at('2026-09-03 10:00'));
        $open = $this->filed('2026-08-02');

        $purged = $this->repository->deleteClosedBefore(self::at('2026-09-02 00:00'));

        $this->assertSame(1, $purged);
        $this->assertSame(0, $this->countWhere('privacy_requests', 'id = ?', [$old]));
        $this->assertSame(0, $this->countWhere('privacy_request_notes', 'request_id = ?', [$old]), 'Its notes go with it.');
        $this->assertSame(2, $this->countWhere('privacy_requests', 'id IN (?, ?)', [$recent, $open]), 'Closed since the cutoff, or open.');
    }

    public function testTheMemberSearchFindsFormerMembersFromTwoLetters(): void
    {
        $this->member('DESK-1', 'Dupont', 'Léa');

        $this->assertSame([], $this->service->searchMembers('D'));
        $results = $this->service->searchMembers('dup');
        $this->assertCount(1, $results);
        $this->assertSame('Léa Dupont', $results[0]->label);
        $this->assertStringContainsString('2026-2027', (string) $results[0]->subtitle);
        $this->assertSame(['id' => $results[0]->id, 'label' => 'Léa Dupont'], $this->service->memberChoice((string) $results[0]->id));
        $this->assertNull($this->service->memberChoice('999999'));
    }

    public function testACopyListsTheRequestsWithoutTheirContentAndAnErasureKeepsThem(): void
    {
        $lea = $this->member('DESK-1', 'Dupont', 'Léa');
        $this->service->create($this->form(['subject_kind' => 'member', 'subject_member_id' => (string) $lea]), self::at('2026-10-05'));
        $this->service->create($this->form(['subject_kind' => 'email', 'subject_email' => 'autre@example.org']), self::at('2026-10-05'));
        $provider = new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption));
        $subject = (new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption)))->forMember($lea);
        $this->assertInstanceOf(PrivacySubject::class, $subject);

        $block = self::block($provider->export($subject), 'Demandes d\'exercice de vos droits');
        $this->assertCount(1, $block->records, 'Only this person\'s request.');
        $this->assertSame('Opposition', $block->records[0]['Type']);
        $this->assertSame('Reçue', $block->records[0]['Statut']);
        $this->assertStringNotContainsString('photos', (string) json_encode($block->records));

        $line = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'privacy_requests');
        $this->assertSame(ErasureAction::Keep, $line->action);
        $this->assertSame(1, $line->count);
    }

    public function testASubjectWithoutRequestsHasNoKeepLine(): void
    {
        $lea = $this->member('DESK-1');
        $provider = new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption));
        $subject = (new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption)))->forMember($lea);
        $this->assertInstanceOf(PrivacySubject::class, $subject);

        $keys = array_map(
            static fn ($line): string => $line->key,
            $provider->erasurePreview($subject, self::erasureContext())->lines
        );
        $this->assertNotContains('privacy_requests', $keys);
    }

    /** A request about an address, received on $receivedOn; its id. */
    private function filed(string $receivedOn = '2026-10-01'): int
    {
        return $this->service->create(
            $this->form(['subject_kind' => 'email', 'subject_email' => 'x@example.org', 'received_on' => $receivedOn]),
            self::at('2026-10-05 10:00')
        )->requestId;
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function form(array $fields): array
    {
        return $fields + [
            'type' => PrivacyRequestType::Objection->value,
            'subject_kind' => 'email',
            'subject_member_id' => '',
            'subject_email' => '',
            'requester' => self::REQUESTER,
            'details' => self::DETAILS,
            'received_on' => '2026-10-01',
            'extension_notified_on' => '',
        ];
    }

    /**
     * The follow-up form as the page of a request filed by filed() shows it.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function followUp(array $fields): array
    {
        return $fields + [
            'type' => PrivacyRequestType::Objection->value,
            'status' => PrivacyRequestStatus::Received->value,
            'received_on' => '2026-10-01',
            'extension_notified_on' => '',
            'requester' => self::REQUESTER,
            'details' => self::DETAILS,
        ];
    }

    private static function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment);
    }
}
