<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Security\EncryptionService;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\WrittenBy;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalRenterMessageRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Repository\RentalUnreadMessageRepository;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalThreadService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\Modules\Rental\Repository\RentalMilestoneMarkRepositoryOnMysqlTest;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * The hourly ceilings of a booking's thread (#1966, lot C) against a second
 * request, on the engine production runs and with **two real connections**.
 *
 * Each ceiling is counted, then its place taken, under the booking's row
 * lock. Here the other request arrives at exactly the moment the first one
 * has counted — a repository whose count lets it in then — and finds the
 * row held: it waits (a one-second lock timeout, so the test ends) instead
 * of counting the same free place. Without the lock it would have counted
 * it and written past the ceiling.
 */
#[Group('database')]
final class RentalThreadCeilingOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBooking $booking;
    private ?\Throwable $otherRequest = null;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $bookingId = RentalMilestoneMarkRepositoryOnMysqlTest::booking($this->pdo);
        $booking = (new RentalBookingRepository($this->pdo, $this->encryption))->findById($bookingId);
        $this->assertNotNull($booking);
        $this->booking = $booking;
    }

    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testTheRenterCannotPassTheCeilingWithTwoRequestsAtOnce(): void
    {
        $now = new \DateTimeImmutable();
        $messages = new RentalRenterMessageRepository($this->pdo, $this->encryption);
        for ($i = 1; $i < RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR; $i++) {
            $messages->create($this->booking->id, 'Message ' . $i, $now);
        }

        $other = $this->secondConnection();
        $racing = new class ($this->pdo, $this->encryption, function () use ($other, $now): void {
            $this->otherRequest = $this->outcomeOf(
                fn() => $this->service($other)->postRenterMessage($this->booking, 'De l\'autre onglet', $now)
            );
        }) extends RentalRenterMessageRepository {
            private bool $done = false;

            public function __construct(\PDO $pdo, EncryptionService $encryption, private \Closure $meanwhile)
            {
                parent::__construct($pdo, $encryption);
            }

            public function countSince(int $bookingId, \DateTimeImmutable $since): int
            {
                $count = parent::countSince($bookingId, $since);
                if (!$this->done) {
                    $this->done = true;
                    ($this->meanwhile)();
                }

                return $count;
            }
        };

        $this->service($this->pdo, $racing)->postRenterMessage($this->booking, 'Le dixième', $now);

        $this->assertLockWaitTimeout($this->otherRequest);
        $this->assertSame(
            RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR,
            $messages->countSince($this->booking->id, $now->modify('-1 hour'))
        );
    }

    public function testTwoManagersCannotPassTheCeilingAtOnce(): void
    {
        $now = new \DateTimeImmutable();
        $log = new RentalSentEmailRepository($this->pdo, $this->encryption);
        for ($i = 1; $i < RentalThreadService::MAX_WRITTEN_PER_HOUR; $i++) {
            $log->record($this->booking->id, SentEmail::KIND_WRITTEN, 'jeanne@example.be', 'S', 'T', 'H', [],
                '<m' . $i . '@test>', SentEmail::STATUS_SENT, $now, new WrittenBy('M' . $i, 7, null));
        }

        $other = $this->secondConnection();
        $racing = new class ($this->pdo, $this->encryption, function () use ($other, $now): void {
            $this->otherRequest = $this->outcomeOf(fn() => $this->service($other)->writeToRenter(
                $this->booking,
                $this->asset($other),
                new WrittenBy('De l\'autre gestionnaire', 8, null),
                'Paul',
                $now
            ));
        }) extends RentalSentEmailRepository {
            private bool $done = false;
            private \PDO $connection;

            public function __construct(\PDO $pdo, EncryptionService $encryption, private \Closure $meanwhile)
            {
                parent::__construct($pdo, $encryption);
                $this->connection = $pdo;
            }

            public function countSince(int $bookingId, string $kind, \DateTimeImmutable $since): int
            {
                $count = parent::countSince($bookingId, $kind, $since);
                // The count taken under the lock, not the early one.
                if (!$this->done && $this->connection->inTransaction()) {
                    $this->done = true;
                    ($this->meanwhile)();
                }

                return $count;
            }
        };

        $this->service($this->pdo, null, $racing)->writeToRenter(
            $this->booking,
            $this->asset($this->pdo),
            new WrittenBy('Le vingtième', 7, null),
            'Marie',
            $now
        );

        // Its place could not be reserved, so it was refused in French with
        // nothing sent — the wait behind the lock reaches it as that.
        $this->assertInstanceOf(\Modules\Rental\Service\RentalException::class, $this->otherRequest);
        $this->assertSame(RentalBookingMailService::WRITTEN_NOT_KEPT, $this->otherRequest->getMessage());
        $this->assertSame(
            RentalThreadService::MAX_WRITTEN_PER_HOUR,
            $log->countSince($this->booking->id, SentEmail::KIND_WRITTEN, $now->modify('-1 hour'))
        );
    }

    /** Issue #2037: the last place of the hour is one manager's, and the other mints no link. */
    public function testTwoManagersCannotPassTheCeilingOfTheTrackingLinkAtOnce(): void
    {
        $limit = RentalBookingMailService::MAX_TRACKING_LINKS_PER_HOUR;
        $log = new RentalSentEmailRepository($this->pdo, $this->encryption);
        for ($i = 1; $i < $limit; $i++) {
            $log->record($this->booking->id, SentEmail::KIND_TRACKING_LINK, 'jeanne@example.be', 'S', 'T', 'H', [],
                '<t' . $i . '@test>', SentEmail::STATUS_SENT, new \DateTimeImmutable());
        }
        $other = $this->secondConnection();
        $otherMinted = false;

        $sent = $this->mail($this->pdo)->replaceTrackingLink(
            $this->booking,
            $this->asset($this->pdo),
            function () use ($other, &$otherMinted): string {
                // Under the first manager's lock.
                $this->otherRequest = $this->outcomeOf(function () use ($other, &$otherMinted): void {
                    $this->mail($other)->replaceTrackingLink(
                        $this->booking,
                        $this->asset($other),
                        static function () use (&$otherMinted): string {
                            $otherMinted = true;

                            return str_repeat('b', 64);
                        }
                    );
                });

                return str_repeat('a', 64);
            }
        );

        $this->assertTrue($sent);
        $this->assertLockWaitTimeout($this->otherRequest);
        $this->assertFalse($otherMinted);
        $this->assertSame($limit, $log->countRecordedSince(
            $this->booking->id,
            SentEmail::KIND_TRACKING_LINK,
            new \DateTimeImmutable('-1 hour')
        ));
    }

    private function mail(\PDO $pdo): RentalBookingMailService
    {
        $settings = $this->createStub(\Core\Config\SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn(string $key): ?string => $key === 'base_url' ? 'https://unite.test' : null
        );

        return new RentalBookingMailService(
            $this->createStub(MailService::class),
            EmailTemplateRendererFactory::shippedOnlyForModule(TestTwig::create(['rental']), 'rental'),
            $settings,
            new JournalService(new JournalRepository($pdo)),
            sentEmails: new RentalSentEmailRepository($pdo, $this->encryption)
        );
    }

    private function assertLockWaitTimeout(?\Throwable $thrown): void
    {
        $this->assertInstanceOf(\PDOException::class, $thrown, 'the other request must wait on the lock');
        $this->assertStringContainsString('1205', $thrown->getMessage(), 'a lock wait timeout');
    }

    private function outcomeOf(\Closure $request): ?\Throwable
    {
        try {
            $request();

            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    private function service(
        \PDO $pdo,
        ?RentalRenterMessageRepository $messages = null,
        ?RentalSentEmailRepository $sentEmails = null
    ): RentalThreadService {
        $journal = new JournalService(new JournalRepository($pdo));
        $sentEmails ??= new RentalSentEmailRepository($pdo, $this->encryption);
        $settings = $this->createStub(\Core\Config\SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn(string $key): ?string => $key === 'base_url' ? 'https://unite.test' : null
        );

        return new RentalThreadService(
            $messages ?? new RentalRenterMessageRepository($pdo, $this->encryption),
            new RentalUnreadMessageRepository($pdo),
            new \Modules\Rental\Repository\RentalMessageVisibilityRepository($pdo),
            $sentEmails,
            new RentalBookingRepository($pdo, $this->encryption),
            new RentalBookingMailService(
                $this->createStub(MailService::class),
                EmailTemplateRendererFactory::shippedOnlyForModule(TestTwig::create(['rental']), 'rental'),
                $settings,
                $journal,
                sentEmails: $sentEmails
            ),
            $journal
        );
    }

    private function asset(\PDO $pdo): RentalAsset
    {
        $asset = (new RentalAssetRepository($pdo, $this->encryption))->findById($this->booking->assetId);
        $this->assertNotNull($asset);

        return $asset;
    }

    private function secondConnection(): \PDO
    {
        $current = $this->pdo->prepare('SELECT DATABASE()');
        $current->execute();
        $other = self::productionEngineConnection((string) $current->fetchColumn())->getPdo();
        $other->prepare('SET SESSION innodb_lock_wait_timeout = 1')->execute();

        return $other;
    }
}
