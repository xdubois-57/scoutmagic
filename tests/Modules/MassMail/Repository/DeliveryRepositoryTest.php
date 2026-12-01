<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail\Repository;

use Core\Security\CapabilityToken;
use Core\Security\EncryptionService;
use Modules\MassMail\Repository\Delivery;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\TargetRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\MassMail\MassMailTestHelper;

/**
 * mass_mail_deliveries — one message, one address (issue #999).
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class DeliveryRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private DeliveryRepository $repository;
    private int $emailId;
    private int $memberId;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        MassMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new DeliveryRepository($this->pdo, $this->encryption);

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', {$branchId}, 'Meute A')");
        $sectionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO mass_mail_emails (subject, body_html, section_id, list_type, status)
             VALUES ('Sujet', '<p>Corps</p>', {$sectionId}, 'default_active_members', 'sending')"
        );
        $this->emailId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_1')");
        $this->memberId = (int) $this->pdo->lastInsertId();
    }

    public function testCreateEncryptsTheAddressStoresItsBlindIndexAndRoundTrips(): void
    {
        $id = $this->repository->create($this->emailId, 'Member@Test.be');

        $stmt = $this->pdo->prepare('SELECT email_address_encrypted, email_blind_index FROM mass_mail_deliveries WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString('Member@Test.be', (string) $row['email_address_encrypted']);
        // Compared lowercased: the blind index of the same address in
        // another case is the same.
        $this->assertSame($this->repository->blindIndex('member@test.be'), $row['email_blind_index']);
        $this->assertSame(64, strlen((string) $row['email_blind_index']));

        $delivery = $this->repository->findById($id);
        $this->assertNotNull($delivery);
        $this->assertSame('Member@Test.be', $delivery->emailAddress);
        $this->assertSame(Delivery::STATUS_PENDING, $delivery->status);
    }

    public function testAMessageIsLinkedToEveryTargetItConcernsAndToNobodyElse(): void
    {
        $targets = new TargetRepository($this->pdo);
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_2')");
        $bob = (int) $this->pdo->lastInsertId();
        $aliceTarget = $targets->create($this->emailId, $this->memberId, $this->scoutYearId);
        $bobTarget = $targets->create($this->emailId, $bob, $this->scoutYearId);

        $family = $this->repository->create($this->emailId, 'famille@test.be');
        $this->repository->linkTargets($family, [$aliceTarget, $bobTarget, $aliceTarget]);
        $contact = $this->repository->create($this->emailId, 'commune@test.be');

        $this->assertSame([$aliceTarget, $bobTarget], $this->repository->findTargetIdsForDelivery($family));
        $this->assertSame([], $this->repository->findTargetIdsForDelivery($contact));
        $this->assertSame([$family => [$aliceTarget, $bobTarget]], $this->repository->findTargetIdsByEmail($this->emailId));
    }

    public function testTheUnsubscribeTokenIsDerivedFromTheMessageAndVerifiedInConstantTime(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');
        $other = $this->repository->create($this->emailId, 'b@test.be');
        $delivery = $this->repository->findById($id);
        $this->assertNotNull($delivery);
        $this->assertNull($this->repository->verifyUnsubscribeToken($id, 'anything'));

        $raw = $this->repository->unsubscribeTokenFor($delivery);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $raw);
        $this->assertSame($raw, $this->repository->unsubscribeTokenFor($delivery), 'the same on every call');
        $this->assertSame($id, $this->repository->verifyUnsubscribeToken($id, $raw)?->id);
        $this->assertNull($this->repository->verifyUnsubscribeToken($id, $raw . 'x'));
        $this->assertNull($this->repository->verifyUnsubscribeToken($id, ''));
        $this->assertNull($this->repository->verifyUnsubscribeToken($other, $raw));
        $this->assertNull($this->repository->verifyUnsubscribeToken($id + 100, $raw));

        // Nothing of the token is stored: the legacy hash column stays empty.
        $stmt = $this->pdo->prepare('SELECT unsubscribe_token_hash FROM mass_mail_deliveries WHERE id = ?');
        $stmt->execute([$id]);
        $this->assertNull($stmt->fetchColumn());
    }

    /**
     * The same message id under another email (an id reused after its row
     * went) is another token: the email's id is part of what is derived.
     */
    public function testTheTokenIsBoundToTheEmailAsWellAsToTheMessageId(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');
        $delivery = $this->repository->findById($id);
        $this->assertNotNull($delivery);
        $sameIdOtherEmail = new Delivery($id, $this->emailId + 1, null, 'a@test.be', null, Delivery::STATUS_SENT,
            null, null, 0, '2026-01-01 00:00:00');

        $this->assertNotSame(
            $this->repository->unsubscribeTokenFor($delivery),
            $this->repository->unsubscribeTokenFor($sameIdOtherEmail)
        );
    }

    /** A message sent before issue #1514: its stored hash still opens it. */
    public function testALegacyStoredHashStillVerifies(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');
        $legacy = CapabilityToken::generate();
        $this->pdo->prepare('UPDATE mass_mail_deliveries SET unsubscribe_token_hash = ? WHERE id = ?')
            ->execute([CapabilityToken::hash($legacy), $id]);
        $delivery = $this->repository->findById($id);
        $this->assertNotNull($delivery);

        $this->assertSame($id, $this->repository->verifyUnsubscribeToken($id, $legacy)?->id);
        $derived = $this->repository->unsubscribeTokenFor($delivery);
        $this->assertSame($id, $this->repository->verifyUnsubscribeToken($id, $derived)?->id);
        $this->assertNull(
            $this->repository->verifyUnsubscribeToken($id, CapabilityToken::hash($legacy)),
            'the stored hash is not itself a token'
        );
    }

    public function testFindOldestPendingRespectsLimitAndFifoOrder(): void
    {
        $first = $this->repository->create($this->emailId, 'a@test.be');
        $this->repository->create($this->emailId, 'b@test.be');

        $batch = $this->repository->findOldestPending(1);

        $this->assertCount(1, $batch);
        $this->assertSame($first, $batch[0]->id);
    }

    public function testFindOldestPendingIgnoresSentAndErrorRows(): void
    {
        $this->repository->create($this->emailId, 'a@test.be', Delivery::STATUS_SENT);
        $this->repository->create($this->emailId, 'b@test.be', Delivery::STATUS_ERROR, 'x');
        $pendingId = $this->repository->create($this->emailId, 'c@test.be');

        $batch = $this->repository->findOldestPending(10);

        $this->assertCount(1, $batch);
        $this->assertSame($pendingId, $batch[0]->id);
    }

    public function testRecordSendSuccessMarksSentAndIncrementsAttempts(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');

        $this->repository->recordSendSuccess($id);

        $delivery = $this->repository->findById($id);
        $this->assertSame(Delivery::STATUS_SENT, $delivery?->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNotNull($delivery->sentAt);
        $this->assertFalse($this->repository->hasUnsettled($this->emailId));
    }

    public function testRecordSendFailureMarksErrorWithMessageAndIncrementsAttempts(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');
        $read = $this->repository->findById($id);
        $this->assertNotNull($read);

        $this->assertTrue($this->repository->recordSendFailure($read, 'Erreur SMTP'));

        $delivery = $this->repository->findById($id);
        $this->assertSame(Delivery::STATUS_ERROR, $delivery?->status);
        $this->assertSame('Erreur SMTP', $delivery->errorMessage);
        $this->assertSame(1, $delivery->attempts);
    }

    /**
     * Only the row the batch read (issue #1647): one settled 'sent', moved by
     * a resend, or gone since is left exactly as it now reads.
     */
    public function testRecordSendFailureWritesOnlyOverTheRowThatWasRead(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');
        $read = $this->repository->findById($id);
        $this->assertNotNull($read);

        $this->assertTrue($this->repository->settleDeferredAsSent($id));
        $this->assertFalse($this->repository->recordSendFailure($read, 'Erreur SMTP'), 'settled sent');
        $sent = $this->repository->findById($id);
        $this->assertSame(Delivery::STATUS_SENT, $sent?->status);
        $this->assertNull($sent->errorMessage);
        $this->assertSame(0, $sent->attempts);

        $this->pdo->exec("UPDATE mass_mail_deliveries SET status = 'pending', attempts = 1 WHERE id = {$id}");
        $this->assertFalse($this->repository->recordSendFailure($read, 'Erreur SMTP'), 'moved by a resend');
        $this->assertSame(Delivery::STATUS_PENDING, $this->repository->findById($id)?->status);

        $this->pdo->exec("DELETE FROM mass_mail_deliveries WHERE id = {$id}");
        $this->assertFalse($this->repository->recordSendFailure($read, 'Erreur SMTP'), 'gone');
    }

    public function testResendResetsToPendingAndIncrementsAttempts(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be', Delivery::STATUS_ERROR, 'Adresse invalide');

        $this->assertTrue($this->repository->resend($id));

        $delivery = $this->repository->findById($id);
        $this->assertSame(Delivery::STATUS_PENDING, $delivery?->status);
        $this->assertNull($delivery->errorMessage);
        $this->assertSame(1, $delivery->attempts);
        $this->assertTrue($this->repository->hasUnsettled($this->emailId));
    }

    /** A message the core's deferred queue holds is not put back by the write itself (issue #1454). */
    public function testResendLeavesADeferredMessageAloneUnlessItsOutcomeWasLost(): void
    {
        $id = $this->repository->create($this->emailId, 'a@test.be');
        $this->repository->recordDeferred($id);

        $this->assertFalse($this->repository->resend($id));
        $this->assertSame(Delivery::STATUS_DEFERRED, $this->repository->findById($id)?->status);

        $this->assertTrue($this->repository->resend($id, lostDeferred: true));
        $this->assertSame(Delivery::STATUS_PENDING, $this->repository->findById($id)?->status);
    }

    public function testCountGroupedByStatusCountsMessages(): void
    {
        $this->repository->create($this->emailId, 'a@test.be');
        $this->repository->create($this->emailId, 'b@test.be', Delivery::STATUS_SENT);
        $this->repository->create($this->emailId, 'c@test.be', Delivery::STATUS_ERROR, 'x');

        $counts = $this->repository->countGroupedByStatus($this->emailId);

        $this->assertSame(['pending' => 1, 'sent' => 1, 'error' => 1, 'unknown' => 0, 'deferred' => 0, 'total' => 3], $counts);
        $this->assertCount(3, $this->repository->findByEmailId($this->emailId));
    }
}
