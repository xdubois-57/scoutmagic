<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\HoldsAttachmentFiles;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Service\StorageQuotaService;
use Modules\InboundMail\Service\StoredMessageRemover;
use Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * What makes storing everything defensible.
 *
 * This module keeps every message it reads. That is only tenable because a
 * message nothing points at eventually goes, because the disk has a
 * ceiling, and because both say so out loud. This file pins the first two.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RetentionAndQuotaTest extends TestCase
{
    private \PDO $pdo;
    private InboundMessageRepository $messages;
    private PurgeUnlinkedMessagesHandler $purge;
    private \DateTimeImmutable $now;
    private ?string $storagePath = null;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);

        $this->messages = new InboundMessageRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->purge = new PurgeUnlinkedMessagesHandler();
        $this->now = new \DateTimeImmutable('2027-07-12 10:00:00');
    }

    protected function tearDown(): void
    {
        if ($this->storagePath !== null) {
            array_map('unlink', glob($this->storagePath . '/inbound_mail/*') ?: []);
            @rmdir($this->storagePath . '/inbound_mail');
            @rmdir($this->storagePath);
        }
    }

    // ── The retention (D1) ──────────────────────────────────────────────

    public function testAMessageNobodyPointsAtGoesOnceItIsOldEnough(): void
    {
        $old = $this->storeMessage('old@example.be', '-100 days');
        $recent = $this->storeMessage('recent@example.be', '-10 days');

        $this->assertSame(1, $this->runPurge());

        $this->assertNull($this->messages->findAnyForAnalysis($old));
        $this->assertNotNull($this->messages->findAnyForAnalysis($recent));
    }

    public function testAnAssociatedMessageIsNeverPurgedHoweverOldItIs(): void
    {
        $id = $this->storeMessage('old@example.be', '-5 years');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $this->assertSame(0, $this->runPurge());
        $this->assertNotNull($this->messages->findAnyForAnalysis($id));
    }

    public function testAPropositionSomebodySetAsideProtectsNothing(): void
    {
        // A3: `dismissed_at` records a decision that this message is not
        // that module's business. Treating it as a reason to keep the
        // message would make « écarter » mean the opposite of what it says.
        $id = $this->storeMessage('old@example.be', '-5 years');
        $this->messages->addCandidate($id, 'camps', new MessageCandidate('camp-3', 'S', 'sender_window', 'x'));
        $this->messages->dismissCandidate($id, 'camps', 'camp-3', 0, $this->now);

        $this->assertSame(1, $this->runPurge());
        $this->assertNull($this->messages->findAnyForAnalysis($id));
    }

    public function testTheClockRunsFromTheMessagesOwnDateNotFromWhenItWasDetached(): void
    {
        // Otherwise detaching would be a way to keep things indefinitely:
        // a 2024 message detached today would earn a fresh 90 days.
        $id = $this->storeMessage('old@example.be', '-5 years');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->removeLink($id, 'rental', 'LOC-1', $this->now);

        // Still inside the 30-day floor, so not yet.
        $this->assertSame(0, $this->runPurge());

        // Past the floor, and the message's own date was always old
        // enough: it goes, without a second 90 days.
        $this->assertSame(1, $this->runPurge($this->now->modify('+31 days')));
    }

    public function testDetachingAnOldMessageByMistakeLeavesAWindowToNoticeIt(): void
    {
        // A4's floor. Without it, a mis-click on a three-year-old message
        // makes it disappear on the very next nightly purge.
        $id = $this->storeMessage('old@example.be', '-5 years');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->removeLink($id, 'rental', 'LOC-1', $this->now);

        $this->assertSame(0, $this->runPurge($this->now->modify('+29 days')));
        $this->assertNotNull($this->messages->findAnyForAnalysis($id));
    }

    public function testThePurgeTakesTheAttachmentFilesWithIt(): void
    {
        $id = $this->storeMessage('old@example.be', '-100 days');
        $files = new FileRepository($this->pdo);
        $storage = $this->fileStorage();
        $alone = $storage->store('seul', 'application/pdf', 'a.pdf', 'inbound_mail', 'intendant', 'inbound_mail');
        $shared = $storage->store('deux', 'application/pdf', 'b.pdf', 'inbound_mail', 'intendant', 'inbound_mail');
        $path = fn(int $fileId): string => $this->storagePath . '/' . $files->findById($fileId)?->relativePath;
        $alonePath = $path($alone);
        $sharedPath = $path($shared);
        // A standing proposition changes nothing to it (#2040).
        $this->messages->addCandidate($id, 'finance', new MessageCandidate('account-1', 'C', 'iban', 'x'));
        $this->messages->addAttachment($id, $alone, 'a.pdf', 'application/pdf', 10, 'hash');
        $this->messages->addAttachment($id, $shared, 'b.pdf', 'application/pdf', 10, 'hash2');
        $recent = $this->storeMessage('recent@example.be', '-1 day');
        $this->messages->addAttachment($recent, $shared, 'b.pdf', 'application/pdf', 10, 'hash2');
        $this->assertFileExists($alonePath);

        $this->assertSame(1, $this->runPurge());
        $this->assertNull($files->findById($alone));
        // The bytes too, not only the row that named them.
        $this->assertFileDoesNotExist($alonePath);
        $this->assertNotNull($files->findById($shared));
        $this->assertFileExists($sharedPath);
    }

    /**
     * The purges list their messages, then delete them one by one: one that
     * somebody files in between is kept.
     */
    public function testAMessageFiledAfterThePurgeListedItIsKept(): void
    {
        $confirmed = $this->storeMessage('confirmed@example.be', '-100 days');
        $automatic = $this->storeMessage('automatic@example.be', '-100 days');
        $proposed = $this->storeMessage('proposed@example.be', '-100 days');
        $this->messages->addCandidate($proposed, 'finance', new MessageCandidate('account-1', 'C', 'iban', 'x'));
        $this->judge($confirmed, verified: false);
        $this->judge($automatic, verified: false);
        $this->judge($proposed, verified: true);
        $listed = $this->messages->findPurgeableMessageIds($this->now, 90, 10);
        $this->assertCount(3, $listed);
        $this->messages->addLink($confirmed, 'finance', 'account-1', LinkOrigin::MANUAL, 0, 7);
        $this->messages->addLink($automatic, 'finance', 'account-1', LinkOrigin::SENDER);
        $remover = new StoredMessageRemover($this->messages, $this->fileStorage());

        $this->assertFalse($remover->removeUnprotected($confirmed));
        $this->assertNotNull($this->messages->findAnyForAnalysis($confirmed));
        $this->assertTrue($remover->removeUnprotected($automatic), 'an unverified sender files nothing');
        $this->assertTrue($remover->removeUnprotected($proposed));
        $this->assertFalse($remover->removeUnprotected($proposed), 'already gone');

        $verified = $this->storeMessage('verified@example.be', '-100 days');
        $this->judge($verified, verified: true);
        $this->messages->addLink($verified, 'finance', 'account-1', LinkOrigin::SENDER);
        $this->assertFalse($remover->removeUnprotected($verified));
    }

    public function testAReclassifiedFileOutlivesTheMessageItArrivedIn(): void
    {
        // The whole reason detach() releases a preserved file. Without the
        // release, this purge deletes a booking's signed contract ninety
        // days after the email it arrived in — and the booking's document
        // row would point at bytes that are gone.
        $id = $this->storeMessage('old@example.be', '-100 days');
        $files = new FileRepository($this->pdo);
        $contract = $files->create(
            'inbound_mail/contrat.pdf',
            'contrat.pdf',
            'application/pdf',
            10,
            'intendant',
            'inbound_mail',
            null
        );
        $this->messages->addAttachment($id, $contract, 'contrat.pdf', 'application/pdf', 10, 'hash');
        $this->assertSame(1, $this->messages->releaseAttachmentFile($id, $contract));

        $this->assertSame(1, $this->runPurge());
        $this->assertNull($this->messages->findAnyForAnalysis($id), 'the message itself still goes');
        $this->assertNotNull($files->findById($contract), 'but not the file a consumer took over');
    }

    public function testThePurgeIsBounded(): void
    {
        // poor_mans_cron runs inside a page view: a purge that walked five
        // years of mail in one request would be killed halfway.
        for ($i = 0; $i < 3; $i++) {
            $this->storeMessage('m' . $i . '@example.be', '-100 days');
        }

        $this->assertCount(2, $this->messages->findPurgeableMessageIds($this->now, 90, 2));
    }

    // ── An unverified sender's mail protects nothing (#1912) ────────────

    /**
     * Anybody can make a module file or propose their mail: an association
     * or a proposition obtained that way no longer keeps it for ever.
     */
    public function testAnUnverifiedSendersAutomaticFilingIsPurgedByTheRetention(): void
    {
        $linked = $this->storeMessage('linked@example.be', '-100 days');
        $this->messages->addLink($linked, 'finance', 'account-1', LinkOrigin::SENDER);
        $proposed = $this->storeMessage('proposed@example.be', '-100 days');
        $this->messages->addCandidate($proposed, 'finance', new MessageCandidate('account-1', 'C', 'iban', 'x'));
        $this->judge($linked, verified: false);
        $this->judge($proposed, verified: false);

        $this->assertSame(2, $this->runPurge());
    }

    public function testAVerifiedSendersFilingStillProtects(): void
    {
        $linked = $this->storeMessage('linked@example.be', '-100 days');
        $this->messages->addLink($linked, 'finance', 'account-1', LinkOrigin::SENDER);
        $this->judge($linked, verified: true);

        $this->assertSame(0, $this->runPurge());
    }

    /**
     * Issue #2040: « verified » is what any free mailbox gets, and a module
     * proposes on what the sender wrote. Only its confirmation protects.
     */
    public function testAPropositionNobodyConfirmedProtectsNothingWhoeverSentIt(): void
    {
        $waiting = $this->storeMessage('waiting@example.be', '-100 days');
        $confirmed = $this->storeMessage('confirmed@example.be', '-100 days');
        $legacy = $this->storeMessage('legacy@example.be', '-100 days');
        foreach ([$waiting, $confirmed, $legacy] as $id) {
            $this->messages->addCandidate($id, 'finance', new MessageCandidate('account-1', 'C', 'iban', 'x'));
        }
        $this->judge($waiting, verified: true);
        $this->judge($confirmed, verified: true);
        // What confirming a proposition writes: a link, made by a person.
        $this->messages->addLink($confirmed, 'finance', 'account-1', LinkOrigin::MANUAL, 0, 7);

        $this->assertSame(2, $this->runPurge());
        $this->assertNull($this->messages->findAnyForAnalysis($waiting));
        $this->assertNull($this->messages->findAnyForAnalysis($legacy));
        $this->assertNotNull($this->messages->findAnyForAnalysis($confirmed));
    }

    /** A person's decision, and the site's own signed reply address, hold. */
    public function testAnUnverifiedSendersMessageAPersonOrAReplyAddressFiledIsKept(): void
    {
        $byHand = $this->storeMessage('byhand@example.be', '-100 days');
        $this->messages->addLink($byHand, 'rental', 'LOC-1', LinkOrigin::MANUAL, 0, 7);
        $reply = $this->storeMessage('reply@example.be', '-100 days');
        $this->messages->addLink($reply, 'rental', 'LOC-2', LinkOrigin::REPLY_ADDRESS);
        $this->judge($byHand, verified: false);
        $this->judge($reply, verified: false);

        $this->assertSame(0, $this->runPurge());
    }

    /**
     * No reading at all (stored before #1964) is not « unverified »: deleting
     * on a missing reading would empty an archive on the first night.
     */
    public function testAMessageStoredBeforeTheReadingKeepsItsProtection(): void
    {
        $id = $this->storeMessage('legacy@example.be', '-100 days');
        $this->messages->addLink($id, 'finance', 'account-1', LinkOrigin::SENDER);

        $this->assertSame(0, $this->runPurge());
    }

    /**
     * A stay or a booking that filed one of its files still needs it: the
     * message is kept, and so is one filed by a module that cannot be asked.
     */
    public function testAMessageWhoseFileAModuleUsesIsKept(): void
    {
        $held = $this->storeMessage('held@example.be', '-100 days');
        $this->messages->addAttachment($held, 41, 'contrat.pdf', 'application/pdf', 10, 'h41');
        $this->messages->addLink($held, 'camps', 'camp-1', LinkOrigin::PERIOD);
        $unasked = $this->storeMessage('unasked@example.be', '-100 days');
        $this->messages->addLink($unasked, 'disabled', 'x-1', LinkOrigin::SENDER);
        $free = $this->storeMessage('free@example.be', '-100 days');
        $this->messages->addAttachment($free, 42, 'autre.pdf', 'application/pdf', 10, 'h42');
        $this->messages->addLink($free, 'camps', 'camp-1', LinkOrigin::PERIOD);
        $this->judge($held, verified: false);
        $this->judge($unasked, verified: false);
        $this->judge($free, verified: false);

        $this->purge = new PurgeUnlinkedMessagesHandler($this->consumersHolding(41));

        $this->assertSame(1, $this->runPurge());
        $this->assertNotNull($this->messages->findAnyForAnalysis($held));
        $this->assertNotNull($this->messages->findAnyForAnalysis($unasked));
        $this->assertNull($this->messages->findAnyForAnalysis($free));
    }

    /**
     * The measured scenario: an unverified flood filed by a module goes
     * before the unit's own unfiled mail, which used to go instead.
     */
    public function testTheEmergencyPurgeTakesAnUnverifiedFiledFloodBeforeTheUnitsOwnMail(): void
    {
        $legitimate = $this->storeHeavy('unit@example.be', '-20 days', 0.3, 1);
        $flood = [];
        foreach ([2, 3, 4] as $fileId) {
            $id = $this->storeHeavy('flood' . $fileId . '@example.be', '-10 days', 0.6, $fileId);
            $this->messages->addLink($id, 'finance', 'account-1', LinkOrigin::SENDER);
            $this->judge($id, verified: false);
            $flood[] = $id;
        }

        $deleted = $this->emergencyPurge($this->quotaWith('1'));

        $this->assertNotContains($legitimate, $deleted);
        $this->assertNotSame([], $deleted);
        $this->assertSame([], array_diff($deleted, $flood));
    }

    /** Issue #2040: the same flood from a verified sender, proposed by Finance. */
    public function testTheEmergencyPurgeTakesAVerifiedProposedFloodBeforeTheUnitsOwnMail(): void
    {
        $legitimate = $this->storeHeavy('unit@example.be', '-20 days', 0.3, 1);
        $flood = [];
        foreach ([2, 3, 4] as $fileId) {
            $id = $this->storeHeavy('flood' . $fileId . '@example.be', '-10 days', 0.6, $fileId);
            $this->messages->addCandidate($id, 'finance', new MessageCandidate('account-1', 'C', 'iban', 'x'));
            $this->judge($id, verified: true);
            $flood[] = $id;
        }

        $deleted = $this->emergencyPurge($this->quotaWith('1'));

        $this->assertNotContains($legitimate, $deleted);
        $this->assertNotSame([], $deleted);
        $this->assertSame([], array_diff($deleted, $flood));
    }

    /** A message the purge must keep does not stop it from reaching the next. */
    public function testTheEmergencyPurgeGoesPastAMessageItMustKeep(): void
    {
        $held = $this->storeHeavy('held@example.be', '-10 days', 1.2, 1);
        $free = $this->storeHeavy('free@example.be', '-10 days', 0.6, 2);
        $removed = [];

        $purged = $this->quotaWith('1')->handleOverQuota(function (int $id) use ($held, &$removed): bool {
            if ($id === $held) {
                return false;
            }
            $removed[] = $id;

            return $this->messages->deleteMessage($id);
        }, $this->now);

        $this->assertSame(1, $purged);
        $this->assertSame([$free], $removed);
    }

    // ── The Camps reprise (A8) ──────────────────────────────────────────

    public function testAFreshInstallationKeepsNinetyDays(): void
    {
        $this->assertSame(90, $this->purge->retentionDays($this->settingsWith([])));
    }

    public function testAnInstallationThatHadCampsOwnSettingInheritsOneHundredAndEighty(): void
    {
        // Not shortened to 90 in silence: a unit that configured six months
        // of unsorted camp mail expects to find six months of it, and
        // quietly erasing three would be the module deleting data nobody
        // asked it to delete. Copied ONCE now, rather than read live:
        // Camps no longer reads that setting at all since its `unsorted`
        // reference went (IT-07), and a module declaring a setting nothing
        // in it reads is a promise its configuration page does not keep.
        $settings = $this->settingsWith([
            ['camps', 'camps_unsorted_retention_months', '6'],
            ['inbound_mail', PurgeUnlinkedMessagesHandler::SETTING_RETENTION_DAYS, ''],
        ]);

        $this->assertTrue(
            PurgeUnlinkedMessagesHandler::inheritCampsRetention($settings, new SettingRepository($this->pdo))
        );
        $this->assertSame(180, $this->purge->retentionDays($settings));
    }

    public function testAStatedDurationIsNeverOverwrittenByTheInheritedOne(): void
    {
        $settings = $this->settingsWith([
            ['camps', 'camps_unsorted_retention_months', '6'],
            ['inbound_mail', PurgeUnlinkedMessagesHandler::SETTING_RETENTION_DAYS, '30'],
        ]);

        $this->assertFalse(
            PurgeUnlinkedMessagesHandler::inheritCampsRetention($settings, new SettingRepository($this->pdo))
        );
        $this->assertSame(30, $this->purge->retentionDays($settings));
    }

    public function testThereIsNothingToInheritWhenCampsNeverHadTheSetting(): void
    {
        $settings = $this->settingsWith([
            ['inbound_mail', PurgeUnlinkedMessagesHandler::SETTING_RETENTION_DAYS, ''],
        ]);

        $this->assertFalse(
            PurgeUnlinkedMessagesHandler::inheritCampsRetention($settings, new SettingRepository($this->pdo))
        );
        $this->assertSame(90, $this->purge->retentionDays($settings));
    }

    // ── The quota (D5) ──────────────────────────────────────────────────

    public function testTheQuotaRefusesAWriteThatWouldCrossTheCeiling(): void
    {
        $quota = $this->quotaWith('1');
        $this->storeStoredBytes(1024 * 1024);

        $this->assertFalse($quota->accepts(1));
        $this->assertTrue($this->quotaWith('2')->accepts(1));
    }

    public function testAQuotaOfZeroMeansNoCeilingAtAll(): void
    {
        // Deliberately expressible: a unit on its own server has no reason
        // to carry one.
        $this->storeStoredBytes(50 * 1024 * 1024);

        $this->assertTrue($this->quotaWith('0')->accepts(PHP_INT_MAX - 1));
    }

    public function testTheSameFileSharedByTwoMessagesCountsOnce(): void
    {
        // Deduplication means several rows legitimately point at one stored
        // file. Counting it per row would inflate the figure until the
        // quota fired on space nobody uses.
        $first = $this->storeMessage('a@example.be');
        $second = $this->storeMessage('b@example.be');
        $this->messages->addAttachment($first, 7, 'a.pdf', 'application/pdf', 1000, 'shared');
        $this->messages->addAttachment($second, 7, 'a.pdf', 'application/pdf', 1000, 'shared');

        $this->assertSame(1000, $this->messages->totalStoredBytes());
    }

    public function testAnOmittedAttachmentIsNotCountedAgainstTheQuota(): void
    {
        // Otherwise a box already refusing writes would look ever fuller,
        // and the quota would never let go.
        $id = $this->storeMessage('a@example.be');
        $this->messages->addOmittedAttachment($id, 'big.mp4', 'video/mp4', 99_000_000, 'h', 'too_large');

        $this->assertSame(0, $this->messages->totalStoredBytes());
    }

    public function testGoingOverQuotaPurgesWhatNothingPointsAtAndAlertsOnceADay(): void
    {
        $this->storeHeavy('old@example.be', '-10 days', 1.2, 1);
        $kept = $this->storeHeavy('kept@example.be', '-10 days', 0.5, 2);
        $this->messages->addLink($kept, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $alerts = 0;
        $quota = $this->quotaWith('1', function () use (&$alerts): void {
            $alerts++;
        });

        $deleted = [];
        $purged = $quota->handleOverQuota(function (int $id) use (&$deleted): bool {
            $deleted[] = $id;

            return $this->messages->deleteMessage($id);
        }, $this->now);

        // The associated message is never a candidate for the emergency
        // purge, however old.
        $this->assertSame(1, $purged);
        $this->assertNotContains($kept, $deleted);
        $this->assertSame(1, $alerts);

        // Second event the same day: purge again, but do not mail again —
        // a notice per refused attachment on a busy box is unsubscribed
        // from within a week, which leaves nobody told at all.
        $quota->handleOverQuota(static fn(int $id): bool => true, $this->now->modify('+1 hour'));
        $this->assertSame(1, $alerts);

        $quota->handleOverQuota(static fn(int $id): bool => true, $this->now->modify('+25 hours'));
        $this->assertSame(2, $alerts);
    }

    /**
     * The superadmin cannot be told — the mail transport refuses. The
     * synchronisation that hit the ceiling must not fail for it, the
     * journal still records that the ceiling was reached (the durable half
     * of telling somebody), and the « already told today » stamp is NOT
     * written: a notice that never left is retried on the next event
     * rather than silenced for a day.
     */
    public function testAnAlertThatCannotBeSentIsRetriedRatherThanCountedAsSent(): void
    {
        $this->storeHeavy('old@example.be', '-10 days', 2, 1);
        $attempts = 0;
        $settings = $this->settingsWith([
            ['inbound_mail', StorageQuotaService::SETTING_QUOTA_MB, '1'],
            ['inbound_mail', StorageQuotaService::SETTING_LAST_ALERT, ''],
        ]);
        $quota = new StorageQuotaService(
            $this->messages,
            $settings,
            new SettingRepository($this->pdo),
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)),
            function () use (&$attempts): void {
                $attempts++;
                throw new \RuntimeException('SMTP refused');
            }
        );

        $purged = $quota->handleOverQuota(
            fn(int $id): bool => $this->messages->deleteMessage($id),
            $this->now
        );

        $this->assertSame(1, $purged);
        $this->assertSame(1, $attempts);
        $entry = $this->pdo->query(
            "SELECT level, description FROM event_log WHERE event_type = 'inbound_quota_exceeded'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(
            ['level' => 'warning', 'description' => 'Quota de stockage du courrier entrant atteint'],
            $entry
        );
        $stamp = $this->pdo->prepare('SELECT setting_value FROM settings WHERE module_id = ? AND setting_key = ?');
        $stamp->execute(['inbound_mail', StorageQuotaService::SETTING_LAST_ALERT]);
        $this->assertSame('', $stamp->fetchColumn(), 'a notice that never left is not recorded as sent');

        $quota->handleOverQuota(static fn(int $id): bool => true, $this->now->modify('+1 hour'));
        $this->assertSame(2, $attempts, 'so the next event the same day tries again');
    }

    // ── Issue #1534: the reception date and the emergency purge ────────

    /**
     * A sender who dates a message 2090 used to buy it eternal storage:
     * retention measured « older than » the sender's own date never
     * reached it. It is the server's reception that counts.
     */
    public function testAMessageDatedInTheFutureGoesNinetyDaysAfterItsReception(): void
    {
        $future = $this->storeMessage('2090@example.be', '-100 days', new \DateTimeImmutable('2090-01-01 00:00:00'));

        $this->assertSame(1, $this->runPurge());
        $this->assertNull($this->messages->findAnyForAnalysis($future));
    }

    /**
     * And one dated 2001 used to be purged the night it arrived, before
     * anybody read it.
     */
    public function testABackdatedMessageIsKeptNinetyDaysFromItsReception(): void
    {
        $backdated = $this->storeMessage('2001@example.be', '-89 days', new \DateTimeImmutable('2001-01-01 00:00:00'));

        $this->assertSame(0, $this->runPurge());
        $this->assertNotNull($this->messages->findAnyForAnalysis($backdated));
        $this->assertSame(1, $this->runPurge($this->now->modify('+2 days')));
    }

    /**
     * A row stored before `received_at` existed is judged on its storing
     * time — the nightly purge dates it first — never on the sender's
     * date, and never skipped for good.
     */
    public function testARowStoredBeforeTheReceptionDateIsDatedThenJudged(): void
    {
        $id = $this->storeMessage('ancien@example.be', '-1 day', new \DateTimeImmutable('2090-01-01 00:00:00'));
        $this->pdo->prepare('UPDATE inbound_messages SET received_at = NULL, created_at = ? WHERE id = ?')
            ->execute([$this->now->modify('-100 days')->format('Y-m-d H:i:s'), $id]);

        $this->assertSame([], $this->messages->findPurgeableMessageIds($this->now, 90, 10), 'never judged on a NULL');
        $this->assertSame(1, $this->runPurge());
        $this->assertNull($this->messages->findAnyForAnalysis($id));
    }

    /**
     * The audit's reproduction: two of the unit's messages and a flood
     * dated 2090. The purge used to take the unit's oldest first and the
     * flood last; it takes the heaviest, whatever the sender wrote.
     */
    public function testTheEmergencyPurgeTakesTheHeaviestBeforeTheUnitsLightMail(): void
    {
        $unitA = $this->storeHeavy('unit-a@example.be', '-20 days', 0.5, 1);
        $unitB = $this->storeHeavy('unit-b@example.be', '-15 days', 0.5, 2);
        $flood = $this->storeHeavy(
            'flood@example.be',
            '-5 days',
            9,
            3,
            new \DateTimeImmutable('2090-01-01 00:00:00'),
            'flood@example.org'
        );

        $deleted = $this->emergencyPurge($this->quotaWith('8'));

        $this->assertSame([$flood], $deleted);
        $this->assertNotNull($this->messages->findAnyForAnalysis($unitA));
        $this->assertNotNull($this->messages->findAnyForAnalysis($unitB));
    }

    /**
     * It stops once the total is back under 90 % of the quota — not one
     * message per refusal, and not the fifty the batch would allow.
     */
    public function testTheEmergencyPurgeStopsOnceBackUnderNinetyPercent(): void
    {
        $heaviest = $this->storeHeavy('a@example.be', '-10 days', 3, 1);
        $this->storeHeavy('b@example.be', '-11 days', 2, 2);
        $this->storeHeavy('c@example.be', '-12 days', 2, 3);
        $oldest = $this->storeHeavy('d@example.be', '-13 days', 2, 4);

        // 9 Mo stored, quota 8 Mo: 7.2 Mo is the target, 1.8 Mo to free.
        $this->assertSame([$heaviest], $this->emergencyPurge($this->quotaWith('8')));

        // 6 Mo left, quota 5 Mo: 4.5 Mo is the target, 1.5 Mo to free —
        // one message, and between equals the oldest received.
        $this->assertSame([$oldest], $this->emergencyPurge($this->quotaWith('5')));
    }

    /**
     * Mail of the last days goes only once nothing older is left, even
     * when it is the heavier.
     */
    public function testRecentMailGoesOnlyOnceNothingOlderIsLeft(): void
    {
        $recent = $this->storeHeavy('recent@example.be', '-1 day', 6, 1);
        $older = $this->storeHeavy('older@example.be', '-10 days', 1, 2);

        // 7 Mo stored, quota 6 Mo: 1.6 Mo to free. The older message
        // frees 1 Mo, not enough — the recent one goes next.
        $this->assertSame([$older, $recent], $this->emergencyPurge($this->quotaWith('6')));

        $recentAgain = $this->storeHeavy('recent2@example.be', '-1 day', 6, 3);
        $olderAgain = $this->storeHeavy('older2@example.be', '-10 days', 2, 4);

        // 8 Mo, quota 8 Mo: 0.8 Mo to free, and the older one suffices.
        $this->assertSame([$olderAgain], $this->emergencyPurge($this->quotaWith('8')));
        $this->assertNotNull($this->messages->findAnyForAnalysis($recentAgain));
    }

    /**
     * Deleting a message frees nothing when it holds no kept file, or only
     * files another message also holds: losing it would be for nothing.
     */
    public function testTheEmergencyPurgeNeverTakesAMessageThatFreesNothing(): void
    {
        $bare = $this->storeMessage('bare@example.be', '-30 days');
        $sharing = $this->storeHeavy('sharing@example.be', '-30 days', 5, 1);
        $holder = $this->storeMessage('holder@example.be', '-1 day');
        $this->messages->addAttachment($holder, 1, 'f.pdf', 'application/pdf', 5 * 1024 * 1024, 'hash-1');

        $this->assertSame([], $this->emergencyPurge($this->quotaWith('1')));
        $this->assertNotNull($this->messages->findAnyForAnalysis($bare));
        $this->assertNotNull($this->messages->findAnyForAnalysis($sharing));
    }

    public function testUnderNinetyPercentTheEmergencyPurgeRemovesNothing(): void
    {
        $this->storeHeavy('a@example.be', '-30 days', 0.5, 1);

        $this->assertSame([], $this->emergencyPurge($this->quotaWith('1')));
    }

    // ── Issue #1534: the intake budget ──────────────────────────────────

    public function testASenderPastItsDailyBudgetIsRefusedAndAnotherIsNot(): void
    {
        $this->storeHeavy('a@example.be', '-2 hours', 0.8, 1, null, 'flood@example.org');
        $quota = $this->budgetsWith('1', '10');

        $this->assertFalse(
            $quota->withinIntakeBudget(1, 'Flood@Example.org', 300 * 1024, $this->now),
            'the same sender, whatever the case of its address'
        );
        $this->assertTrue($quota->withinIntakeBudget(1, 'jeanne@example.be', 300 * 1024, $this->now));
        $this->assertTrue(
            $quota->withinIntakeBudget(1, 'flood@example.org', 100 * 1024, $this->now),
            'what still fits in the day passes'
        );
    }

    /**
     * A sender changes its address at will: the box's own budget is what
     * bounds a flood spread over many of them.
     */
    public function testABoxPastItsDailyBudgetRefusesEverySender(): void
    {
        $this->storeHeavy('a@example.be', '-2 hours', 0.9, 1, null, 'one@example.org');
        $this->storeHeavy('b@example.be', '-3 hours', 0.9, 2, null, 'two@example.org');
        $quota = $this->budgetsWith('1', '2');

        $this->assertFalse($quota->withinIntakeBudget(1, 'three@example.org', 300 * 1024, $this->now));
        $this->assertTrue(
            $quota->withinIntakeBudget(2, 'three@example.org', 300 * 1024, $this->now),
            'another box has its own day'
        );
    }

    /**
     * The same document resent to several people costs the disk once,
     * and its copies charge nobody's budget.
     */
    public function testADeduplicatedCopyIsNotChargedAgainToTheBudget(): void
    {
        $this->storeHeavy('a@example.be', '-2 hours', 0.6, 1, null, 'one@example.org');
        $copy = $this->storeMessage('b@example.be', '-1 hour', null, 'two@example.org');
        $this->messages->addAttachment($copy, 1, 'f.pdf', 'application/pdf', (int) (0.6 * 1024 * 1024), 'hash-1');
        $quota = $this->budgetsWith('1', '1');

        $this->assertTrue($quota->withinIntakeBudget(1, 'two@example.org', 300 * 1024, $this->now));
        $this->assertTrue($quota->withinIntakeBudget(1, 'three@example.org', 300 * 1024, $this->now));
    }

    public function testMailTheBoxSentIsNotChargedToItsIncomingBudget(): void
    {
        // Written uncharged, as the synchronisation writes sent mail.
        $sent = $this->storeHeavy('sent@example.be', '-1 hour', 0.9, 1, null, 'contact@unite.be', false);
        $this->pdo->prepare("UPDATE inbound_messages SET direction = 'sent' WHERE id = ?")->execute([$sent]);

        $this->assertTrue(
            $this->budgetsWith('1', '1')->withinIntakeBudget(1, 'jeanne@example.be', 500 * 1024, $this->now)
        );
    }

    /**
     * What a pass writes today is charged today, whatever the message's
     * reception date: a pass running two days behind still sees the bytes
     * it just wrote.
     */
    public function testTheBudgetCountsByTheTimeOfTheWriteNotTheReception(): void
    {
        $id = $this->storeMessage('tard@example.be', '-3 days', null, 'flood@example.org');
        $this->messages->addAttachment($id, 1, 'f.pdf', 'application/pdf', 900 * 1024, 'h', $this->now);

        $this->assertFalse(
            $this->budgetsWith('1', '10')->withinIntakeBudget(1, 'flood@example.org', 300 * 1024, $this->now)
        );
    }

    public function testTheBudgetCountsTheLastDayOnly(): void
    {
        $this->storeHeavy('a@example.be', '-25 hours', 0.9, 1, null, 'flood@example.org');

        $this->assertTrue(
            $this->budgetsWith('1', '1')->withinIntakeBudget(1, 'flood@example.org', 500 * 1024, $this->now)
        );
    }

    public function testABudgetOfZeroMeansNone(): void
    {
        $this->storeHeavy('a@example.be', '-1 hour', 50, 1, null, 'flood@example.org');

        $this->assertTrue(
            $this->budgetsWith('0', '0')->withinIntakeBudget(1, 'flood@example.org', 1024, $this->now)
        );
    }

    public function testTheBudgetsDefaultToTwentyFiveAndOneHundredMegabytes(): void
    {
        $this->storeHeavy('a@example.be', '-1 hour', 24.5, 1, null, 'flood@example.org');
        $quota = new StorageQuotaService($this->messages, new SettingService(new SettingRepository($this->pdo)));

        $this->assertFalse($quota->withinIntakeBudget(1, 'flood@example.org', 1024 * 1024, $this->now));
        $this->assertTrue($quota->withinIntakeBudget(1, 'other@example.org', 1024 * 1024, $this->now));

        $this->storeHeavy('b@example.be', '-1 hour', 75, 2, null, 'second@example.org');
        $this->assertFalse($quota->withinIntakeBudget(1, 'other@example.org', 1024 * 1024, $this->now));
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** What the synchronisation records of a sender it read. */
    private function judge(int $messageId, bool $verified): void
    {
        $this->pdo->prepare('UPDATE inbound_messages SET sender_verified = ?, sender_auth = ? WHERE id = ?')
            ->execute([$verified ? 1 : 0, $verified ? 'verified' : 'unreported', $messageId]);
    }

    /** The camps consumer, still using file $fileId. */
    private function consumersHolding(int $fileId): MessageConsumerRegistry
    {
        $consumer = $this->createStubForIntersectionOfInterfaces(
            [MessageConsumerInterface::class, HoldsAttachmentFiles::class]
        );
        $consumer->method('consumerId')->willReturn('camps');
        $consumer->method('heldFileIds')->willReturnCallback(
            static fn(array $fileIds): array => array_values(array_intersect($fileIds, [$fileId]))
        );
        $registry = new MessageConsumerRegistry();
        $registry->register($consumer);

        return $registry;
    }

    private function fileStorage(): EncryptedFileStorageService
    {
        $this->storagePath ??= sys_get_temp_dir() . '/inbound-retention-' . bin2hex(random_bytes(6));
        if (!is_dir($this->storagePath)) {
            mkdir($this->storagePath, 0777, true);
        }

        return new EncryptedFileStorageService(
            new FileRepository($this->pdo),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->storagePath
        );
    }

    private function runPurge(?\DateTimeImmutable $at = null): int
    {
        return $this->purge->purge($this->messages, $this->fileStorage(), 90, $at ?? $this->now);
    }

    // ── The task as the scheduler actually runs it ──────────────────────

    public function testTheScheduledRunRemovesWhatThePurgeWouldAndSaysSoWithACountAlone(): void
    {
        // The journal line is the sensitive part. Naming a sender or a
        // subject there would write down exactly what the retention exists
        // to stop keeping (§8.6), so the entry carries a number and
        // nothing else.
        // handle() reads the real clock rather than this file's frozen
        // 2027, so this one message is dated against it.
        $old = $this->storeRealTimeMessage('vieux@example.be', '-100 days');

        $this->runHandler();

        $this->assertNull($this->messages->findAnyForAnalysis($old));

        $entry = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'inbound_messages_purged'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $row = json_encode($entry, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($row);
        $this->assertStringNotContainsString('vieux@example.be', $row);
        $this->assertStringNotContainsString('Sujet', $row);
        $this->assertStringContainsString('1', $row);
    }

    public function testARunThatRemovedNothingWritesNoJournalEntryAtAll(): void
    {
        // A daily task that logs every time it finds nothing turns the
        // journal into noise nobody reads.
        $this->storeRealTimeMessage('recent@example.be', '-10 days');

        $this->runHandler();

        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_messages_purged'"
            )->fetchColumn()
        );
    }

    public function testTheTaskPutsItselfBackOnTheScheduleEvenWhenItPurgedNothing(): void
    {
        // Unconditional, and not through bootstrap(): the runner marks this
        // task done only after handle() returns, so a guard would find it
        // still pending, skip, and end the chain after one run.
        $this->runHandler();

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions
                  WHERE task_key = '" . PurgeUnlinkedMessagesHandler::TASK_KEY . "'"
            )->fetchColumn()
        );
    }

    public function testTheCampsRetentionIsInheritedOnceRatherThanReadForever(): void
    {
        // A unit that asked for six months of unsorted camp mail expects to
        // find six months of it (A8). The value now MOVES into this
        // module's own setting instead of being read from camps' on every
        // purge — camps stops declaring it, and a reading would find
        // nothing the day that declaration goes.
        $this->declareSetting('camps', PurgeUnlinkedMessagesHandler::CAMPS_LEGACY_SETTING, '6');
        $this->declareSetting('inbound_mail', PurgeUnlinkedMessagesHandler::SETTING_RETENTION_DAYS, '');
        $repository = new SettingRepository($this->pdo);

        $this->assertTrue(PurgeUnlinkedMessagesHandler::inheritCampsRetention(
            new SettingService($repository),
            $repository
        ));

        $this->assertSame(
            PurgeUnlinkedMessagesHandler::CAMPS_LEGACY_RETENTION_DAYS,
            $this->purge->retentionDays(new SettingService($repository))
        );
    }

    public function testTheInheritanceNeverOverwritesAValueTheUnitChoseItself(): void
    {
        // Someone who set 30 days here means 30 days. Inheriting over that
        // would be the module undoing a decision it was told.
        $this->declareSetting('camps', PurgeUnlinkedMessagesHandler::CAMPS_LEGACY_SETTING, '6');
        $this->declareSetting('inbound_mail', PurgeUnlinkedMessagesHandler::SETTING_RETENTION_DAYS, '30');
        $repository = new SettingRepository($this->pdo);

        $this->assertFalse(PurgeUnlinkedMessagesHandler::inheritCampsRetention(
            new SettingService($repository),
            $repository
        ));
        $this->assertSame(30, $this->purge->retentionDays(new SettingService($repository)));
    }

    public function testAUnitThatNeverConfiguredCampsInheritsNothing(): void
    {
        $repository = new SettingRepository($this->pdo);

        $this->assertFalse(PurgeUnlinkedMessagesHandler::inheritCampsRetention(
            new SettingService($repository),
            $repository
        ));
    }

    public function testAFreshInstallationStartsAtTheDefault(): void
    {
        $this->assertSame(
            PurgeUnlinkedMessagesHandler::DEFAULT_RETENTION_DAYS,
            $this->purge->retentionDays(new SettingService(new SettingRepository($this->pdo)))
        );
    }

    private function storeRealTimeMessage(string $messageId, string $age): int
    {
        static $uid = 900;

        return $this->messages->create(
            mailboxId: 1,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: $messageId,
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: (new \DateTimeImmutable())->modify($age),
            receivedAt: (new \DateTimeImmutable())->modify($age)
        );
    }

    private function runHandler(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->purge->handle([], new \Core\Scheduler\TaskContext(
            \Core\Database\Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(\Core\Mail\MailService::class),
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new \Core\Security\UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        ));
    }

    /**
     * Written straight into `settings`: SettingService::set() refuses a key
     * no module registration has declared, and these cases are about the
     * retention rather than about the settings machinery.
     */
    private function declareSetting(string $moduleId, string $key, string $value): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, default_value, setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$moduleId, $key, $value, '', 'text', 'Réglage', '']);
    }

    /**
     * A message the server received $age before $this->now. Its `Date:`
     * says the same unless $sentAt is given — the sender writes that one.
     */
    private function storeMessage(
        string $messageId,
        string $age = '-1 day',
        ?\DateTimeImmutable $sentAt = null,
        string $fromEmail = 'jeanne@example.be'
    ): int {
        static $uid = 100;

        return $this->messages->create(
            mailboxId: 1,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: $messageId,
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: $fromEmail,
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: $sentAt ?? $this->now->modify($age),
            receivedAt: $this->now->modify($age)
        );
    }

    /** A message holding one kept file of $megabytes, file id $fileId. */
    private function storeHeavy(
        string $messageId,
        string $age,
        float $megabytes,
        int $fileId,
        ?\DateTimeImmutable $sentAt = null,
        string $fromEmail = 'jeanne@example.be',
        bool $charged = true
    ): int {
        $id = $this->storeMessage($messageId, $age, $sentAt, $fromEmail);
        $bytes = (int) ($megabytes * 1024 * 1024);
        $this->messages->addAttachment(
            $id,
            $fileId,
            'f.pdf',
            'application/pdf',
            $bytes,
            'hash-' . $fileId,
            // Charged when the synchronisation wrote it, as a new arrival.
            $charged ? $this->now->modify($age) : null
        );

        return $id;
    }

    /**
     * The emergency purge as the synchronisation calls it, recording what
     * it removed.
     *
     * @return int[] the ids removed, in order
     */
    private function emergencyPurge(StorageQuotaService $quota): array
    {
        $deleted = [];
        $quota->handleOverQuota(function (int $id) use (&$deleted): bool {
            $deleted[] = $id;

            return $this->messages->deleteMessage($id);
        }, $this->now);

        return $deleted;
    }

    private function storeStoredBytes(int $bytes): void
    {
        $id = $this->storeMessage('bytes-' . $bytes . '@example.be');
        $this->messages->addAttachment($id, $bytes, 'a.pdf', 'application/pdf', $bytes, 'h' . $bytes);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: string}> $rows module, key, value
     */
    private function settingsWith(array $rows): SettingService
    {
        foreach ($rows as [$module, $key, $value]) {
            $this->pdo->prepare('DELETE FROM settings WHERE module_id = ? AND setting_key = ?')
                ->execute([$module, $key]);
            $stmt = $this->pdo->prepare(
                'INSERT INTO settings (setting_key, setting_value, module_id, setting_type, label, description)
                 VALUES (?, ?, ?, \'text\', \'x\', \'x\')'
            );
            $stmt->execute([$key, $value, $module]);
        }

        return new SettingService(new SettingRepository($this->pdo));
    }

    private function budgetsWith(string $senderMegabytes, string $mailboxMegabytes): StorageQuotaService
    {
        return new StorageQuotaService($this->messages, $this->settingsWith([
            ['inbound_mail', StorageQuotaService::SETTING_SENDER_DAILY_MB, $senderMegabytes],
            ['inbound_mail', StorageQuotaService::SETTING_MAILBOX_DAILY_MB, $mailboxMegabytes],
        ]));
    }

    /**
     * Issue #1721: the scheduled relève and « Relever le courrier
     * maintenant » can reach the ceiling together. The second pass starts
     * while the first is still sending, and must find the day already
     * claimed instead of reading the same expired stamp and sending again.
     */
    public function testAPassStartingWhileAnotherIsSendingDoesNotSendASecondAlert(): void
    {
        $this->storeHeavy('old@example.be', '-10 days', 2, 1);
        $alerts = 0;
        $second = null;
        $first = $this->quotaWith('1', function () use (&$alerts, &$second): void {
            $alerts++;
            // The overlapping pass, with its own settings cache.
            $second->handleOverQuota(static fn(int $id): bool => true, $this->now);
        });
        $second = $this->quotaWith('1', function () use (&$alerts): void {
            $alerts++;
        });

        $first->handleOverQuota(fn(int $id): bool => $this->messages->deleteMessage($id), $this->now);

        $this->assertSame(1, $alerts);
    }

    /** The claim is handed back when the notice could not leave, so a later pass tries again. */
    public function testTheDayIsHandedBackWhenTheAlertCouldNotBeSent(): void
    {
        $this->storeHeavy('old@example.be', '-10 days', 2, 1);
        $attempts = 0;
        $quota = $this->quotaWith('1', function () use (&$attempts): void {
            $attempts++;
            if ($attempts === 1) {
                throw new \RuntimeException('SMTP refused');
            }
        });

        $quota->handleOverQuota(static fn(int $id): bool => true, $this->now);
        $quota->handleOverQuota(static fn(int $id): bool => true, $this->now->modify('+1 minute'));

        $this->assertSame(2, $attempts, 'the refused notice is retried at the next event');

        $quota->handleOverQuota(static fn(int $id): bool => true, $this->now->modify('+2 minutes'));
        $this->assertSame(2, $attempts, 'and once sent, the day is taken');
    }

    private function quotaWith(string $megabytes, ?\Closure $alert = null): StorageQuotaService
    {
        $settings = $this->settingsWith([
            ['inbound_mail', StorageQuotaService::SETTING_QUOTA_MB, $megabytes],
            ['inbound_mail', StorageQuotaService::SETTING_LAST_ALERT, ''],
        ]);

        return new StorageQuotaService(
            $this->messages,
            $settings,
            new SettingRepository($this->pdo),
            null,
            $alert
        );
    }
}
