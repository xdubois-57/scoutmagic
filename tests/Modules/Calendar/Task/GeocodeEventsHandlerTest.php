<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Geo\GeocodingService;
use Core\Geo\GeoPoint;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Task\GeocodeEventsHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/**
 * The event geocoding task (#1894) — nothing here reaches Nominatim: every
 * case either has nothing to send, is switched off, or is answered by a
 * geocoder whose fetch() is replaced.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GeocodeEventsHandlerTest extends TestCase
{
    private \PDO $pdo;
    private CalendarEventRepository $events;
    private int $calendarId;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $this->pdo->exec("INSERT INTO calendar_calendars (name, visibility) VALUES ('Animateurs', 'public')");
        $this->calendarId = (int) $this->pdo->lastInsertId();
        $this->events = new CalendarEventRepository($this->pdo);
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d');
    }

    private function event(?string $location = 'Rue des Grottes 12, Han-sur-Lesse', int $inDays = 10): int
    {
        return $this->events->create(
            $this->calendarId,
            'Sortie',
            (new \DateTimeImmutable($inDays . ' days'))->format('Y-m-d'),
            null,
            null,
            null,
            $location,
            null,
            null
        );
    }

    private function context(): TaskContext
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        );
    }

    private static function quiet(): \Closure
    {
        return static function (int $us): void {
        };
    }

    public function testOnlyEventsToComeWithALocationAreQueued(): void
    {
        $this->event('Local', -3);
        $this->event(null);
        $this->event('');
        $pending = $this->event('Rue des Grottes 12, Han-sur-Lesse', 0);

        $this->assertSame(1, $this->events->countPendingGeocoding(self::today()));
        $this->assertSame($pending, $this->events->findNextToGeocode(self::today())?->id);
    }

    public function testAMultiDayEventStillUnderWayIsQueued(): void
    {
        $id = $this->events->create(
            $this->calendarId,
            'Camp',
            (new \DateTimeImmutable('-2 days'))->format('Y-m-d'),
            (new \DateTimeImmutable('+3 days'))->format('Y-m-d'),
            null,
            null,
            'Domaine de Mozet',
            null,
            null
        );

        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
    }

    public function testSwitchedOffItSendsNothingAndStampsNothing(): void
    {
        $this->pdo->exec(
            "INSERT INTO settings (module_id, setting_key, setting_value, default_value, setting_type, label, description)
             VALUES ('calendar', 'calendar_geocoding_enabled', '0', '1', 'boolean', 'x', 'x')"
        );
        $id = $this->event();

        (new GeocodeEventsHandler($this->geocoder(['status' => 200, 'body' => '[]']), self::quiet()))
            ->handle([], $this->context());

        $this->assertSame([], $this->sent);
        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
    }

    public function testAHandPlacedPointIsNeverQueued(): void
    {
        $id = $this->event();
        $this->events->points()->setManual($id, new GeoPoint(50.72, 4.64), new \DateTimeImmutable());

        (new GeocodeEventsHandler($this->geocoder(['status' => 200, 'body' => '[]']), self::quiet()))
            ->handle([], $this->context());

        $this->assertSame([], $this->sent);
        $this->assertSame('50.720000, 4.640000', $this->events->findById($id)?->point?->line());
        $this->assertTrue($this->events->findById($id)?->pointIsManual);
    }

    public function testAResultRecordsThePointAndRearmsWhileMoreAreWaiting(): void
    {
        $first = $this->event('Rue des Grottes 12, Han-sur-Lesse', 2);
        $this->event('Domaine de Mozet', 5);

        (new GeocodeEventsHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]']),
            self::quiet()
        ))->handle([], $this->context());

        $this->assertCount(1, $this->sent, 'one request per run');
        $this->assertSame('50.120000, 5.190000', $this->events->findById($first)?->point?->line());
        $this->assertFalse($this->events->findById($first)?->pointIsManual);
        // A new revision, so a subscribed agenda takes the new GEO.
        $this->assertSame(1, $this->events->findById($first)?->sequence);
        $this->assertSame(1, $this->events->countPendingGeocoding(self::today()));
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = ? AND status = 'pending'");
        $stmt->execute([GeocodeEventsHandler::TASK_KEY]);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testAnUnknownLocationIsStampedAndJournaledWithoutItsText(): void
    {
        $id = $this->event();

        (new GeocodeEventsHandler($this->geocoder(['status' => 200, 'body' => '[]']), self::quiet()))
            ->handle([], $this->context());

        $this->assertSame(0, $this->events->countPendingGeocoding(self::today()));
        $this->assertNull($this->events->findById($id)?->point);
        $this->assertSame(0, $this->events->findById($id)?->sequence, 'nothing changed in the feeds');
        $entries = (new JournalRepository($this->pdo))->search();
        $this->assertSame('event_not_geocoded', $entries[0]['event_type']);
        $this->assertStringNotContainsString('Grottes', $entries[0]['description'] . (string) $entries[0]['context']);
    }

    public function testAnUnavailableServiceStampsNothingAndBacksOff(): void
    {
        $id = $this->event();

        (new GeocodeEventsHandler($this->geocoder(['status' => 429, 'body' => '']), self::quiet()))
            ->handle([], $this->context());

        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
        $entries = (new JournalRepository($this->pdo))->search();
        $this->assertSame('event_geocoding_unavailable', $entries[0]['event_type']);
        $stmt = $this->pdo->prepare("SELECT run_at FROM scheduled_actions WHERE task_key = ? AND status = 'pending'");
        $stmt->execute([GeocodeEventsHandler::TASK_KEY]);
        $delay = strtotime((string) $stmt->fetchColumn()) - time();
        $this->assertGreaterThan(GeocodingService::RETRY_AFTER_UNAVAILABLE_SECONDS - 60, $delay);
    }

    /**
     * #1701: a location saved while the lookup is in flight. The answer
     * belongs to the OLD text: nothing is recorded, the event keeps waiting.
     */
    public function testAnAnswerForALocationChangedMeanwhileIsNotRecorded(): void
    {
        $id = $this->event();
        $this->pdo->exec("UPDATE calendar_events SET updated_at = '2026-01-01 00:00:00'");
        $event = $this->events->findById($id);
        \assert($event !== null);

        (new GeocodeEventsHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]'], function () use ($event): void {
                $this->events->update(
                    $event->id,
                    $event->calendarId,
                    $event->title,
                    $event->startDate,
                    null,
                    null,
                    null,
                    'Domaine de Mozet',
                    null
                );
                $this->events->points()->forgetGeocoding($event->id);
            }),
            self::quiet()
        ))->handle([], $this->context());

        $this->assertNull($this->events->findById($id)?->point);
        $this->assertSame(1, $this->events->countPendingGeocoding(self::today()));
    }

    /**
     * @param array{status: int, body: string}|null $reply
     */
    private function geocoder(?array $reply, ?\Closure $beforeReply = null): GeocodingService
    {
        $sent = &$this->sent;

        return new class ($reply, $sent, $beforeReply) extends GeocodingService {
            /**
             * @param array{status: int, body: string}|null $reply
             * @param list<string> $sent
             */
            public function __construct(private ?array $reply, private array &$sent, private ?\Closure $beforeReply)
            {
                parent::__construct('https://unit.test');
            }

            protected function fetch(string $url): ?array
            {
                $this->sent[] = $url;
                if ($this->beforeReply !== null) {
                    ($this->beforeReply)();
                }

                return $this->reply;
            }
        };
    }
}
