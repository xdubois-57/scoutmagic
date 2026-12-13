<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\MassMail\Service;

use Core\Config\ScoutYearService;
use Core\File\FileRepository;
use Core\Import\ImportJournalRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberEmailService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Modules\MassMail\Repository\AudienceRepository;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\Email;
use Modules\MassMail\Repository\EmailAttachmentRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Service\MailingListService;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Service\MergeRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * « Renvoyer » against the flip from « Envoi en cours » to « Envoyé »
 * (issue #1684), on the engine production runs.
 *
 * The two used to meet with nothing between them: the flip read « nothing is
 * unsettled », a resend put a message back to 'pending' and left the
 * mailing's status alone because it still read 'sending', and the flip then
 * wrote 'sent' — a mailing shown as sent with a message waiting, whose end
 * line was never written once that message left, and whose counts described
 * the resend. A race of a few milliseconds cannot be produced on demand, so
 * these tests do not try: they stop at the one point where each side has
 * read and not yet written, and ask the engine whether the mailing's row is
 * held there against somebody else — which is what makes the other side wait
 * and read what this one left. SQLite has no row lock to ask about.
 */
#[Group('database')]
#[AllowMockObjectsWithoutExpectations]
final class ResendAgainstTheSentFlipOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private ProbingDeliveries $deliveries;
    private MassMailService $service;
    private int $emailId;
    private int $deliveryId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->deliveries = new ProbingDeliveries($this->pdo, $encryption);

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label) VALUES ('LOU', 'Louveteaux')");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO sections (age_branch_id, desk_code, name) VALUES ({$branchId}, 'LOU01', 'Meute')"
        );
        $sectionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO mass_mail_emails (subject, body_html, section_id, list_type, status)
             VALUES ('Sujet', '<p>x</p>', {$sectionId}, 'default_active_members', 'sending')"
        );
        $this->emailId = (int) $this->pdo->lastInsertId();
        $this->deliveryId = $this->deliveries->create($this->emailId, 'a@test.be');

        $this->service = $this->service($encryption);
    }

    /** The flip reads, and holds the mailing's row until it has written. */
    public function testTheFlipToSentHoldsTheMailingsRowBetweenItsReadAndItsWrite(): void
    {
        $this->deliveries->recordSendSuccess($this->deliveryId);
        $held = null;
        $this->deliveries->beforeHasUnsettled = function () use (&$held): void {
            $held = $this->mailingRowIsHeldAgainstAnotherConnection();
        };

        $this->service->checkAndMarkSentIfComplete($this->emailId);

        $this->assertTrue($held, 'a resend must wait here, not slip in between the read and the write');
        $this->assertSame(Email::STATUS_SENT, $this->statusOfTheMailing());
        $this->assertFalse($this->mailingRowIsHeldAgainstAnotherConnection(), 'and let go of it once written');
    }

    /** « Renvoyer » writes under the same lock, and lets go of it afterwards. */
    public function testAResendHoldsTheMailingsRowWhileItPutsTheMessageBack(): void
    {
        $this->deliveries->recordSendSuccess($this->deliveryId);
        $this->service->checkAndMarkSentIfComplete($this->emailId);
        $this->assertSame(Email::STATUS_SENT, $this->statusOfTheMailing());
        $held = null;
        $this->deliveries->beforeResend = function () use (&$held): void {
            $held = $this->mailingRowIsHeldAgainstAnotherConnection();
        };

        $this->service->resendDelivery($this->deliveryId, null);

        $this->assertTrue($held, 'the flip to « Envoyé » must wait for the resend, not read before it');
        $this->assertSame(Email::STATUS_SENDING, $this->statusOfTheMailing());
        $this->assertFalse($this->mailingRowIsHeldAgainstAnotherConnection(), 'and let go of it once written');
    }

    /**
     * What the lock buys, in the order the flip now sees: a resend that
     * committed first leaves a pending message, so the flip finds the
     * mailing unsettled and leaves it « en cours », writing nothing.
     */
    public function testAMessageAResendJustPutBackKeepsTheMailingInProgressAndSilent(): void
    {
        $this->deliveries->recordSendSuccess($this->deliveryId);
        $this->service->checkAndMarkSentIfComplete($this->emailId);
        $this->service->resendDelivery($this->deliveryId, null);
        $lines = $this->endLines();

        $this->service->checkAndMarkSentIfComplete($this->emailId);

        $this->assertSame(Email::STATUS_SENDING, $this->statusOfTheMailing());
        $this->assertSame($lines, $this->endLines());

        $this->deliveries->recordSendSuccess($this->deliveryId);
        $this->service->checkAndMarkSentIfComplete($this->emailId);

        $this->assertSame(Email::STATUS_SENT, $this->statusOfTheMailing());
        $this->assertSame($lines + 1, $this->endLines(), 'the resent message ends the sending once more');
    }

    private function statusOfTheMailing(): string
    {
        return (string) $this->pdo->query("SELECT status FROM mass_mail_emails WHERE id = {$this->emailId}")
            ->fetchColumn();
    }

    private function endLines(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'email_sent'"
        )->fetchColumn();
    }

    /** Whether another connection, waiting one second, cannot write the mailing's row. */
    private function mailingRowIsHeldAgainstAnotherConnection(): bool
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $other->exec("UPDATE mass_mail_emails SET updated_at = updated_at WHERE id = {$this->emailId}");
        } catch (\PDOException $e) {
            return (int) ($e->errorInfo[1] ?? 0) === 1205;
        }

        return false;
    }

    private function service(EncryptionService $encryption): MassMailService
    {
        return new MassMailService(
            new EmailRepository($this->pdo),
            $this->deliveries,
            $this->createStub(TargetRepository::class),
            $this->createStub(EmailAttachmentRepository::class),
            $this->createStub(FileRepository::class),
            $this->createStub(MailingListService::class),
            $this->createStub(MemberService::class),
            $this->createStub(MemberEmailService::class),
            $this->createStub(SectionService::class),
            $this->createStub(MailService::class),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new HtmlSanitizer(),
            $this->createStub(ScoutYearService::class),
            $this->createStub(ImportJournalRepository::class),
            sys_get_temp_dir(),
            $this->createStub(AudienceRepository::class),
            $this->createStub(MemberResolutionRepository::class),
            new SuppressedAddressRepository($this->pdo),
            new MergeRenderer()
        );
    }
}

/** The real repository, with a hook where the service has read and not yet written. */
final class ProbingDeliveries extends DeliveryRepository
{
    public ?\Closure $beforeHasUnsettled = null;
    public ?\Closure $beforeResend = null;

    public function hasUnsettled(int $emailId): bool
    {
        if ($this->beforeHasUnsettled !== null) {
            ($this->beforeHasUnsettled)();
        }

        return parent::hasUnsettled($emailId);
    }

    public function resend(int $id, bool $lostDeferred = false, ?int $expectedAttempts = null): bool
    {
        if ($this->beforeResend !== null) {
            ($this->beforeResend)();
        }

        return parent::resend($id, $lostDeferred, $expectedAttempts);
    }
}
