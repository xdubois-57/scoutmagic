<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\EncryptionService;
use Core\Mail\Template\EmailTemplateOverrideRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\SlotCapacityRepository;
use Modules\Registration\Service\Recommendation;
use Modules\Registration\Service\RegistrationException;
use Modules\Registration\Service\RequestDecisionService;
use Modules\Registration\Service\RequestEmailService;
use Modules\Registration\Service\RequestStatusService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * The decision dialog's service (issue #843, IT-04): what the « Demandes »
 * list needs to offer it, and the decision it posts — the existing
 * transition of RequestStatusService, then the note — with everything that
 * can refuse checked before anything is written.
 *
 * And, since IT-08, the one door every decision takes (apply()), the
 * confirmation each path says afterwards, and the fiche's note saved on
 * its own.
 */
#[Group('database')]
class RequestDecisionServiceTest extends TestCase
{
    private const REASON_REQUIRED = RequestStatusService::MESSAGE_REFUSAL_REASON_REQUIRED;

    private \PDO $pdo;
    private RegistrationRequestRepository $requests;
    private EmailTemplateOverrideRepository $emailOverrides;
    private SettingService $settings;
    private RequestDecisionService $service;
    private int $pastYearId;
    private int $currentYearId;
    private int $targetYearId;
    private int $baladinsId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->settings = new SettingService(new SettingRepository($this->pdo));
        RegistrationTestHelper::registerManifestSettings($this->settings);
        $yearSettings = [
            ScoutYearResolver::SETTING_PUBLIC_YEAR => 'Public',
            ScoutYearResolver::SETTING_STAFF_YEAR => 'Staff',
        ];
        foreach ($yearSettings as $key => $label) {
            $this->settings->register($key, '0', 'number', $label, 'desc', null, '^[0-9]+$', null, false);
        }
        $this->settings->set('registration_waitlist_enabled', '1', 'registration');

        $years = new ScoutYearService($this->pdo);
        $this->pastYearId = $years->ensureYear('2025-2026');
        $this->currentYearId = $years->ensureYear('2026-2027');
        $this->targetYearId = $years->ensureYear('2027-2028');
        $this->settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->currentYearId);

        $this->baladinsId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'BALA', 'Baladins', 10);
        $capacities = new SlotCapacityRepository($this->pdo);
        $capacities->upsert($this->baladinsId, 1, 10);
        $capacities->upsert($this->baladinsId, 2, 10);

        $this->requests = new RegistrationRequestRepository($this->pdo, $encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->emailOverrides = new EmailTemplateOverrideRepository($this->pdo);
        $this->service = RegistrationTestHelper::decisionService(
            $this->pdo,
            $encryption,
            $this->settings,
            new RequestStatusService($this->requests, $journal)
        );
    }

    private function file(
        int $scoutYearId,
        string $firstName = 'Léa',
        string $birthDate = '2020-06-01'
    ): RegistrationRequest
    {
        $created = $this->requests->create($scoutYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => $firstName,
            'gender' => 'F', 'birth_date' => $birthDate, 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, []);

        $request = $this->requests->findById($created['id']);
        $this->assertNotNull($request);

        return $request;
    }

    /**
     * @return array<int, array{event_type: string, description: string, context: string}>
     */
    private function journal(): array
    {
        return $this->pdo->query('SELECT event_type, description, context FROM event_log ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testTheCurrentAndTheTargetYearAreDecidableAPastOneIsNot(): void
    {
        $this->assertTrue($this->service->isDecidableYear($this->currentYearId));
        $this->assertTrue($this->service->isDecidableYear($this->targetYearId));
        $this->assertFalse($this->service->isDecidableYear($this->pastYearId));
        $this->assertFalse($this->service->isDecidableYear(999));
    }

    public function testTheDialogContextCarriesEachPendingRequestsRecommendation(): void
    {
        $pending = $this->file($this->targetYearId);
        $accepted = $this->file($this->targetYearId, 'Noa', '2020-03-03');
        $this->requests->updateStatus($accepted->id, 'accepted', null);

        $context = $this->service->dialogContext($this->targetYearId);

        $this->assertTrue($context['decidable']);
        $this->assertTrue($context['show_recommendation']);
        $this->assertSame([$pending->id], array_keys($context['recommendations']));
        $this->assertInstanceOf(Recommendation::class, $context['recommendations'][$pending->id]);
        $this->assertSame('yes', $context['recommendations'][$pending->id]->level);
        $this->assertNull($context['accepted_auto_send_at'], 'the automatic sending is off');
        $this->assertNull($context['refused_auto_send_at']);
    }

    public function testNoRecommendationWhileWaitlistsAreNotManagedButTheYearStaysDecidable(): void
    {
        $this->file($this->targetYearId);
        $this->settings->set('registration_waitlist_enabled', '0', 'registration');

        $context = $this->service->dialogContext($this->targetYearId);

        $this->assertTrue($context['decidable']);
        $this->assertFalse($context['show_recommendation']);
        $this->assertSame([], $context['recommendations']);
    }

    public function testAPastYearIsNeitherDecidableNorRecommended(): void
    {
        $this->file($this->pastYearId);

        $context = $this->service->dialogContext($this->pastYearId);

        $this->assertFalse($context['decidable']);
        $this->assertFalse($context['show_recommendation']);
        $this->assertSame([], $context['recommendations']);
    }

    /**
     * The dialog announces the automatic sending of BOTH decisions as soon
     * as it is on — their templates ship with a text (issue #932), so
     * neither waits on a chief to write one.
     */
    public function testTheDialogAnnouncesTheAutomaticSendingOfBothDecisionsOnceItIsOn(): void
    {
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 24);

        $context = $this->service->dialogContext($this->targetYearId);

        $this->assertNotNull($context['accepted_auto_send_at']);
        $this->assertNotNull($context['refused_auto_send_at']);
    }

    public function testAcceptingStoresTheNoteAndJournalsWithoutPersonalData(): void
    {
        $request = $this->file($this->targetYearId);

        $this->service->decide($request, 'accept', "  Appeler les parents d'abord.  ", null, null);

        $decided = $this->requests->findById($request->id);
        $this->assertSame('accepted', $decided->status);
        $this->assertSame("Appeler les parents d'abord.", $decided->internalNotes);
        $this->assertNull($decided->refusalReason);
        // Encrypted at rest, like the fiche's own note.
        $stored = (string) $this->pdo->query(
            'SELECT internal_notes_encrypted FROM registration_requests WHERE id = ' . $request->id
        )->fetchColumn();
        $this->assertStringNotContainsString('Appeler', $stored);

        $journal = $this->journal();
        $this->assertSame(
            ['registration_request_status_changed', 'registration_request_decided'],
            array_column($journal, 'event_type')
        );
        $this->assertSame(
            ['request_id' => $request->id, 'decision' => 'accept', 'note_changed' => true],
            json_decode($journal[1]['context'], true)
        );
        foreach ($journal as $row) {
            foreach (['Léa', 'Dupont', 'Appeler'] as $personal) {
                $this->assertStringNotContainsString($personal, $row['description'] . $row['context']);
            }
        }
    }

    public function testRefusingStoresItsReason(): void
    {
        $request = $this->file($this->targetYearId);

        $this->service->decide($request, 'refuse', '', RegistrationRequest::REFUSAL_NO_ROOM, null);

        $decided = $this->requests->findById($request->id);
        $this->assertSame('refused', $decided->status);
        $this->assertSame('no_room', $decided->refusalReason);
        $this->assertNotNull($decided->finalAt);
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function refusedDecisionProvider(): array
    {
        return [
            'refusal without a reason' => ['refuse', null, self::REASON_REQUIRED],
            'refusal with an empty reason' => ['refuse', '', self::REASON_REQUIRED],
            'refusal with an unknown reason' => ['refuse', 'full', self::REASON_REQUIRED],
            'unknown decision' => ['withdraw', null, 'Décision inconnue : choisissez « Accepter » ou « Refuser ».'],
        ];
    }

    /**
     * Refused before anything is written: the status, the reason, the note
     * and the journal all stay as they were.
     */
    #[DataProvider('refusedDecisionProvider')]
    public function testARefusedDecisionChangesNothingNotEvenTheNote(
        string $decision,
        ?string $reason,
        string $message
    ): void {
        $request = $this->file($this->targetYearId);
        $this->requests->updateInternalNotes($request->id, 'Note avant');
        $request = $this->requests->findById($request->id);

        try {
            $this->service->decide($request, $decision, 'Note après', $reason, null);
            $this->fail('the decision was taken');
        } catch (RegistrationException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $after = $this->requests->findById($request->id);
        $this->assertSame('pending', $after->status);
        $this->assertSame('Note avant', $after->internalNotes);
        $this->assertSame([], $this->journal());
    }

    public function testARequestOfAPastYearCannotBeDecided(): void
    {
        $request = $this->file($this->pastYearId);

        $this->expectException(RegistrationException::class);
        $this->expectExceptionMessage(
            "Cette demande appartient à une année passée, qui se consulte seulement : rien n'a été modifié."
        );

        try {
            $this->service->decide($request, 'accept', 'Note', null, null);
        } finally {
            $this->assertSame('pending', $this->requests->findById($request->id)->status);
            $this->assertNull($this->requests->findById($request->id)->internalNotes);
        }
    }

    /**
     * The dialog decides a pending request. One decided meanwhile — another
     * chief, another tab — is not decided again, and keeps its note.
     */
    public function testARequestNoLongerPendingCannotBeDecided(): void
    {
        $request = $this->file($this->targetYearId);
        $this->requests->updateStatus($request->id, 'accepted', null);
        $accepted = $this->requests->findById($request->id);

        try {
            $this->service->decide($accepted, 'refuse', 'Note', RegistrationRequest::REFUSAL_OTHER, null);
            $this->fail('a request no longer pending was decided');
        } catch (RegistrationException $e) {
            $this->assertStringStartsWith("Cette demande n'est plus en attente", $e->getMessage());
        }

        $this->assertSame('accepted', $this->requests->findById($request->id)->status);
        $this->assertNull($this->requests->findById($request->id)->internalNotes);
    }

    /**
     * The page was loaded with note « A »; a colleague then completed it on
     * the fiche. Accepting from that dialog without touching the note keeps
     * the colleague's text — and an edited note still replaces it.
     */
    public function testAnUntouchedNoteNeverOverwritesOneSavedSinceThePageWasLoaded(): void
    {
        $untouched = $this->file($this->targetYearId);
        $edited = $this->file($this->targetYearId, 'Noa', '2020-03-03');
        foreach ([$untouched, $edited] as $request) {
            $this->requests->updateInternalNotes($request->id, 'A');
            $this->requests->updateInternalNotes($request->id, 'A + appel du papa');
        }

        $this->service->decide($this->requests->findById($untouched->id), 'accept', 'A', null, null, 'A');
        $this->service->decide($this->requests->findById($edited->id), 'accept', 'A, rappeler', null, null, 'A');

        $this->assertSame('A + appel du papa', $this->requests->findById($untouched->id)->internalNotes);
        $this->assertSame('A, rappeler', $this->requests->findById($edited->id)->internalNotes);
    }

    /**
     * A browser posts a textarea with CRLF line endings: a note stored with
     * LF ones, posted back untouched, has not changed.
     */
    public function testLineEndingsAloneAreNoChangeOfTheNote(): void
    {
        $request = $this->file($this->targetYearId);
        $this->requests->updateInternalNotes($request->id, "ligne 1\nligne 2");

        $this->service->decide($this->requests->findById($request->id), 'accept', "ligne 1\r\nligne 2", null, null);

        $this->assertSame("ligne 1\nligne 2", $this->requests->findById($request->id)->internalNotes);
        $decided = array_values(array_filter(
            $this->journal(),
            static fn(array $row) => $row['event_type'] === 'registration_request_decided'
        ));
        $this->assertFalse(json_decode($decided[0]['context'], true)['note_changed']);
    }

    /**
     * The status and the note land together: a note that cannot be written
     * takes the decision — and its journal entries — back with it.
     */
    public function testAFailedNoteWriteUndoesTheDecision(): void
    {
        $request = $this->file($this->targetYearId);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $failing = new class ($this->pdo, $encryption) extends RegistrationRequestRepository {
            public function updateInternalNotes(int $id, ?string $notes): void
            {
                throw new \RuntimeException('the note could not be written');
            }
        };
        $journal = new JournalService(new JournalRepository($this->pdo));
        $service = RegistrationTestHelper::decisionService(
            $this->pdo,
            $encryption,
            $this->settings,
            new RequestStatusService($failing, $journal),
            $failing
        );

        try {
            $service->decide($request, 'accept', 'Une note', null, null);
            $this->fail('the failed note write was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('the note could not be written', $e->getMessage());
        }

        $this->assertSame('pending', $this->requests->findById($request->id)->status);
        $this->assertSame([], $this->journal());
    }

    /**
     * The dialog shows the stored note: left untouched it is not rewritten,
     * and emptied it is cleared.
     */
    public function testAnUntouchedNoteIsNotRewrittenAndAnEmptiedOneIsCleared(): void
    {
        $kept = $this->file($this->targetYearId);
        $this->requests->updateInternalNotes($kept->id, 'Garder');
        $cleared = $this->file($this->targetYearId, 'Noa', '2020-03-03');
        $this->requests->updateInternalNotes($cleared->id, 'Effacer');

        $this->service->decide($this->requests->findById($kept->id), 'accept', 'Garder', null, null);
        $this->service->decide($this->requests->findById($cleared->id), 'accept', '   ', null, null);

        $this->assertSame('Garder', $this->requests->findById($kept->id)->internalNotes);
        $this->assertNull($this->requests->findById($cleared->id)->internalNotes);
        $decided = array_values(array_filter(
            $this->journal(),
            static fn(array $row) => $row['event_type'] === 'registration_request_decided'
        ));
        $this->assertFalse(json_decode($decided[0]['context'], true)['note_changed']);
        $this->assertTrue(json_decode($decided[1]['context'], true)['note_changed']);
    }

    /**
     * apply() is the decision itself, wherever it comes from: unlike the
     * dialog it does not ask the request to be pending — the fiche refuses
     * an accepted request through it — but it checks what the transition
     * checks, and an unknown decision changes nothing.
     */
    public function testApplyTakesTheDecisionAndChecksWhatTheTransitionChecks(): void
    {
        $request = $this->file($this->targetYearId);

        $this->service->apply($request, 'accept', null, null);
        $this->assertSame('accepted', $this->requests->findById($request->id)->status);

        $this->service->apply($this->requests->findById($request->id), 'refuse', 'no_room', null);
        $refused = $this->requests->findById($request->id);
        $this->assertSame('refused', $refused->status);
        $this->assertSame('no_room', $refused->refusalReason);

        $refusals = [['accept', null, 'Transition invalide'], ['withdraw', null, 'Décision inconnue']];
        foreach ($refusals as [$decision, $reason, $message]) {
            try {
                $this->service->apply($this->requests->findById($request->id), $decision, $reason, null);
                $this->fail("« {$decision} » on a refused request must be refused");
            } catch (RegistrationException $e) {
                $this->assertStringStartsWith($message, $e->getMessage());
            }
        }
        $this->assertSame('refused', $this->requests->findById($request->id)->status);
    }

    public function testApplyRefusesARefusalWithoutAValidReason(): void
    {
        $request = $this->file($this->targetYearId);

        foreach ([null, '', 'full'] as $reason) {
            try {
                $this->service->apply($request, 'refuse', $reason, null);
                $this->fail('a refusal without a valid reason must be refused');
            } catch (RegistrationException $e) {
                $this->assertSame(self::REASON_REQUIRED, $e->getMessage());
            }
        }
        $this->assertSame('pending', $this->requests->findById($request->id)->status);
    }

    /**
     * The confirmation answers « un e-mail va-t-il partir ? »: no, and from
     * where to send it — the fiche's block when read on the fiche, each
     * request's fiche after a bulk refusal. No template is ever « à
     * rédiger » (issue #932), so there is no third answer.
     *
     * @return array<string, array{string, ?string, int, string, string}>
     */
    public static function confirmationProvider(): array
    {
        $byHand = "Aucun e-mail n'est parti : envoyez-le depuis la fiche de la demande. "
            . 'La famille voit « en attente » jusque-là.';

        return [
            'accepted from the list' => ['accept', null, 1, 'list', 'Demande acceptée. ' . $byHand],
            'refused from the list' => ['refuse', 'other', 1, 'list', 'Demande refusée (Autre). ' . $byHand],
            'accepted on the fiche' => [
                'accept', null, 1, 'request_page',
                "Demande acceptée. Aucun e-mail n'est parti : envoyez-le avec « Envoyer maintenant », ci-dessous. "
                    . 'La famille voit « en attente » jusque-là.',
            ],
            'bulk refusal' => [
                'refuse', 'no_room', 3, 'bulk',
                "3 demandes refusées (Pas de place). Aucun e-mail n'est parti : envoyez chacun depuis la fiche de "
                    . 'sa demande. Les familles voient « en attente » jusque-là.',
            ],
            'bulk refusal of one' => ['refuse', 'other', 1, 'bulk', 'Demande refusée (Autre). ' . $byHand],
            'nothing to refuse' => ['refuse', 'other', 0, 'bulk', 'Aucune demande à refuser.'],
        ];
    }

    #[DataProvider('confirmationProvider')]
    public function testTheConfirmationSaysWhetherAnEmailLeaves(
        string $decision,
        ?string $reason,
        int $count,
        string $from,
        string $expected
    ): void {
        $this->assertSame($expected, $this->service->confirmation($decision, $reason, $count, $from));
    }

    /**
     * The fiche's note, saved on its own: stored as the dialog stores it,
     * emptied it is cleared, journaled without its text — and the status
     * never moves.
     */
    public function testSaveNoteStoresTheNoteAloneAndJournalsWithoutItsText(): void
    {
        $request = $this->file($this->targetYearId);

        $this->service->saveNote($request, "  Appeler lundi.\r\nSans faute.  ", null);

        $saved = $this->requests->findById($request->id);
        $this->assertSame("Appeler lundi.\nSans faute.", $saved->internalNotes);
        $this->assertSame('pending', $saved->status);
        $journal = $this->journal();
        $this->assertSame(['registration_request_note_saved'], array_column($journal, 'event_type'));
        $this->assertSame(['request_id' => $request->id], json_decode($journal[0]['context'], true));
        $this->assertStringNotContainsString('Appeler', $journal[0]['description']);

        $this->service->saveNote($saved, '   ', null);
        $this->assertNull($this->requests->findById($request->id)->internalNotes);
    }

    // ── The automatic sending (issue #843, IT-09) ───────────────────────

    /**
     * Off by default: a decision plans nothing and the dialog announces no
     * date, templates written or not.
     */
    public function testWithTheAutomaticSendingOffADecisionPlansNothing(): void
    {
        $this->writeDecisionTemplates();
        $request = $this->file($this->targetYearId);

        $this->assertNull($this->service->apply($request, 'accept', null, null));
        $this->assertSame([], $this->emailRows());
        $context = $this->service->dialogContext($this->targetYearId);
        $this->assertNull($context['accepted_auto_send_at']);
        $this->assertNull($context['refused_auto_send_at']);
    }

    /**
     * On, apply() plans the new decision's e-mail for now + the delay, in
     * the same transaction, and answers that due date; the dialog
     * announces the same date for each decision whose template is written.
     */
    public function testWithTheAutomaticSendingOnADecisionIsPlannedForNowPlusTheDelay(): void
    {
        $this->writeDecisionTemplates();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 6);
        $request = $this->file($this->targetYearId);

        $before = new \DateTimeImmutable('+6 hours');
        $planned = $this->service->apply($request, 'refuse', 'no_room', null);
        $after = new \DateTimeImmutable('+6 hours');

        $this->assertNotNull($planned);
        $this->assertGreaterThanOrEqual($before->getTimestamp() - 1, $planned->getTimestamp());
        $this->assertLessThanOrEqual($after->getTimestamp(), $planned->getTimestamp());
        $this->assertSame(
            [['decision' => 'refused', 'state' => 'scheduled', 'due_at' => $planned->format('Y-m-d H:i:s')]],
            $this->emailRows()
        );
        $context = $this->service->dialogContext($this->targetYearId);
        $this->assertInstanceOf(\DateTimeImmutable::class, $context['accepted_auto_send_at']);
        $this->assertInstanceOf(\DateTimeImmutable::class, $context['refused_auto_send_at']);
    }

    /**
     * The dialog's decide() answers the same due date, and a decision that
     * fails plans nothing — the planning is inside the decision's
     * transaction.
     */
    public function testDecideAnswersTheDueDateAndAFailedDecisionPlansNothing(): void
    {
        $this->writeDecisionTemplates();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 24);
        $request = $this->file($this->targetYearId);

        try {
            $this->service->decide($request, 'refuse', '', 'full', null);
            $this->fail('A refusal without a known reason must be refused.');
        } catch (RegistrationException) {
        }
        $this->assertSame([], $this->emailRows());

        $planned = $this->service->decide($request, 'accept', '', null, null);
        $this->assertNotNull($planned);
        $this->assertCount(1, $this->emailRows());
    }

    /**
     * Issue #932: a decision is planned whatever the state of its template —
     * the shipped text is a text — so the refusal is planned although
     * nobody ever wrote one.
     */
    public function testADecisionWhoseTemplateWasNeverWrittenIsPlannedAllTheSame(): void
    {
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 24);

        $planned = $this->service->apply($this->file($this->targetYearId), 'refuse', 'other', null);

        $this->assertNotNull($planned);
        $this->assertCount(1, $this->emailRows());
        $this->assertStringContainsString(
            "L'e-mail de refus partira le",
            $this->service->confirmation('refuse', 'other', 1, 'list', $planned)
        );
    }

    /**
     * D7: a decision taken BEFORE the activation is not planned — switching
     * the automatic sending on scans nothing — while one taken after is.
     */
    public function testDecisionsTakenBeforeTheActivationAreNotPlanned(): void
    {
        $this->writeDecisionTemplates();
        $early = $this->file($this->targetYearId, 'Avant');
        $this->service->apply($early, 'accept', null, null);

        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 24);
        $late = $this->file($this->targetYearId, 'Apres');
        $this->service->apply($late, 'accept', null, null);

        $rows = $this->pdo->query('SELECT registration_request_id FROM registration_decision_emails')
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([$late->id], array_map('intval', $rows));
    }

    /**
     * A request of a past scout year is consultation only (R8, issue #1936):
     * the one door every decision takes refuses it, whatever page asks, and
     * nothing changes nor is planned.
     */
    public function testADecisionOnAPastYearIsRefusedAndNothingIsPlanned(): void
    {
        $this->writeDecisionTemplates();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 24);
        $past = $this->file($this->pastYearId);

        foreach (['accept', 'refuse'] as $decision) {
            try {
                $this->service->apply($past, $decision, 'other', null);
                $this->fail('A decision on a past year must be refused.');
            } catch (RegistrationException $e) {
                $this->assertStringContainsString('année passée', $e->getMessage());
            }
        }

        $this->assertSame(RegistrationRequest::STATUS_PENDING, $this->requests->findById($past->id)?->status);
        $this->assertSame([], $this->emailRows());
        $this->assertNotNull($this->service->apply($this->file($this->currentYearId, 'Courante'), 'accept', null, null));
    }

    /**
     * The confirmation of a planned decision says when the e-mail leaves,
     * from every path.
     *
     * @return array<string, array{string, ?string, int, string, string}>
     */
    public static function automaticConfirmationProvider(): array
    {
        $tail = " ; d'ici là, vous pouvez changer la décision sans que rien ne soit envoyé. ";

        return [
            'accepted from the list' => [
                'accept', null, 1, 'list',
                "Demande acceptée. L'e-mail d'acceptation partira le 13/10/2026 à 14:30" . $tail
                    . 'La famille voit « en attente » jusque-là.',
            ],
            'refused on the fiche' => [
                'refuse', 'no_room', 1, 'request_page',
                "Demande refusée (Pas de place). L'e-mail de refus partira le 13/10/2026 à 14:30" . $tail
                    . 'La famille voit « en attente » jusque-là.',
            ],
            'bulk refusal' => [
                'refuse', 'other', 3, 'bulk',
                '3 demandes refusées (Autre). Les e-mails de refus partiront vers le 13/10/2026 à 14:30' . $tail
                    . 'Les familles voient « en attente » jusque-là.',
            ],
        ];
    }

    #[DataProvider('automaticConfirmationProvider')]
    public function testTheConfirmationOfAPlannedDecisionSaysWhenItsEmailLeaves(
        string $decision,
        ?string $reason,
        int $count,
        string $from,
        string $expected
    ): void {
        $this->writeDecisionTemplates();

        $this->assertSame(
            $expected,
            $this->service->confirmation(
                $decision,
                $reason,
                $count,
                $from,
                new \DateTimeImmutable('2026-10-13 14:30:00')
            )
        );
    }

    /**
     * IT-10: while the automatic acceptance runs, the dialog knows which
     * requests it would take at its next pass — the pass's own rule — and
     * none filed before its date of effect.
     */
    public function testTheDialogSaysWhichRequestsTheAutomaticAcceptanceWouldTake(): void
    {
        $this->writeDecisionTemplates();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settings, 24);
        RegistrationTestHelper::enableAutomaticAcceptance($this->settings, '2026-01-01');
        $first = $this->file($this->targetYearId);
        $second = $this->file($this->targetYearId, 'Noa', '2020-03-03');

        $context = $this->service->dialogContext($this->targetYearId);

        $this->assertTrue($context['auto_accept']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $context['auto_accept_ids']);

        $tomorrow = (new \DateTimeImmutable('+1 day'))->format('Y-m-d');
        RegistrationTestHelper::enableAutomaticAcceptance($this->settings, $tomorrow);
        $later = $this->service->dialogContext($this->targetYearId);
        $this->assertTrue($later['auto_accept']);
        $this->assertSame([], $later['auto_accept_ids']);
    }

    /** Off, or without one of its prerequisites, the dialog says nothing of it. */
    public function testTheDialogSaysNothingOfTheAutomaticAcceptanceWhileItDoesNotRun(): void
    {
        $this->writeDecisionTemplates();
        RegistrationTestHelper::enableAutomaticAcceptance($this->settings, '2026-01-01');
        $this->file($this->targetYearId);

        // The automatic sending is off: the acceptance cannot run.
        $context = $this->service->dialogContext($this->targetYearId);

        $this->assertFalse($context['auto_accept']);
        $this->assertSame([], $context['auto_accept_ids']);
    }

    /**
     * IT-10: an automatic acceptance takes the same door, and its status
     * change says it was automatic; a refusal is never automatic.
     */
    public function testAnAutomaticAcceptanceIsJournaledAsSuchAndARefusalCannotBeAutomatic(): void
    {
        $request = $this->file($this->targetYearId);
        $other = $this->file($this->targetYearId, 'Noa', '2020-03-03');

        $this->service->apply($request, RequestDecisionService::DECISION_ACCEPT, null, null, true);

        $this->assertSame('accepted', $this->requests->findById($request->id)?->status);
        $entry = array_values(array_filter(
            $this->journal(),
            static fn(array $row): bool => $row['event_type'] === 'registration_request_status_changed'
        ))[0];
        $this->assertStringEndsWith('(acceptation automatique)', $entry['description']);
        $this->assertTrue(json_decode($entry['context'], true)['automatic'] ?? false);

        try {
            $this->service->apply($other, RequestDecisionService::DECISION_REFUSE, 'no_room', null, true);
            $this->fail('A refusal is never automatic.');
        } catch (\LogicException) {
            $this->assertSame('pending', $this->requests->findById($other->id)?->status);
        }
    }

    private function writeDecisionTemplates(): void
    {
        $this->emailOverrides->save(
            'registration.request_accepted',
            "Votre demande d'inscription a été acceptée",
            '<p>Bienvenue {{ lien_suivi }}</p>',
            null
        );
        $this->emailOverrides->save(
            'registration.request_refused',
            "Votre demande d'inscription a été refusée",
            '<p>Désolés {{ lien_suivi }}</p>',
            null
        );
    }

    /**
     * @return array<int, array{decision: string, state: string, due_at: ?string}>
     */
    private function emailRows(): array
    {
        return $this->pdo->query('SELECT decision, state, due_at FROM registration_decision_emails ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }
}
