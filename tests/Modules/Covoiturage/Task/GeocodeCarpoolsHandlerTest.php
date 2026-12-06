<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Geo\GeocodingService;
use Core\Geo\GeoPoint;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\UserAccountRepository;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Task\GeocodeCarpoolsHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Covoiturage\CovoiturageTestHelper as H;

/**
 * The geocoding task's decisions — nothing here reaches Nominatim: every
 * case below either has nothing to send, is switched off, or is answered
 * by a geocoder whose fetch() is replaced.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GeocodeCarpoolsHandlerTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        H::createTables($this->pdo);
    }

    private function context(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            H::encryption(),
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, H::encryption()),
            sys_get_temp_dir()
        );
    }

    public function testSwitchedOffItSendsNothingAndStampsNothing(): void
    {
        $this->pdo->exec(
            "INSERT INTO settings (module_id, setting_key, setting_value, default_value, setting_type, label, description)
             VALUES ('covoiturage', 'covoiturage_geocoding_enabled', '0', '1', 'boolean', 'x', 'x')"
        );
        $id = H::carpool($this->pdo);

        (new GeocodeCarpoolsHandler())->handle([], $this->context());

        $this->assertSame($id, (new CarpoolRepository($this->pdo))->findNextToGeocode()?->id);
    }

    public function testAHandPlacedPointIsNeverQueued(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);
        $carpools->points()->setManual($id, new GeoPoint(50.72, 4.64), new \DateTimeImmutable());

        (new GeocodeCarpoolsHandler())->handle([], $this->context());

        $this->assertSame(0, $carpools->countPendingGeocoding());
        $this->assertSame('50.720000, 4.640000', $carpools->findById($id)?->point?->line());
    }

    public function testAnAddressTooShortToMeanAPlaceIsStampedWithoutBeingSent(): void
    {
        // « Ici » is never sent to a gazetteer; the attempt is stamped so
        // the queue moves on, and the journal says why there is no point.
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo, 10, null, [], null, 'Ici');

        (new GeocodeCarpoolsHandler())->handle([], $this->context());

        $this->assertSame(0, $carpools->countPendingGeocoding());
        $this->assertNull($carpools->findById($id)?->point);
        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertStringContainsString('carpool_not_geocoded', $journal);
    }

    /**
     * Issue #1491: an outage is not an answer. Nothing is stamped, the pass
     * stops at the first carpool, one warning names the status and the
     * count, and the task comes back after the back-off.
     */
    public function testAnUnavailableServiceStampsNothingAndBacksOff(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $first = H::carpool($this->pdo);
        H::carpool($this->pdo, 12);

        (new GeocodeCarpoolsHandler($this->geocoder(['status' => 429, 'body' => '']), static function (int $us): void {
        }))->handle([], $this->context());

        $this->assertCount(1, $this->sent);
        $this->assertSame($first, $carpools->findNextToGeocode()?->id);
        $this->assertSame(2, $carpools->countPendingGeocoding());
        $entries = (new JournalRepository($this->pdo))->search();
        $this->assertCount(1, $entries);
        $this->assertSame('carpool_geocoding_unavailable', $entries[0]['event_type']);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertSame(['status' => '429', 'pending' => 2], json_decode((string) $entries[0]['context'], true));
        $this->assertStringNotContainsString('Grottes', $entries[0]['description'] . (string) $entries[0]['context']);

        $stmt = $this->pdo->prepare(
            "SELECT run_at FROM scheduled_actions WHERE task_key = ? AND status = 'pending'"
        );
        $stmt->execute([GeocodeCarpoolsHandler::TASK_KEY]);
        $delay = strtotime((string) $stmt->fetchColumn()) - time();
        $this->assertGreaterThan(GeocodingService::RETRY_AFTER_UNAVAILABLE_SECONDS - 60, $delay);
    }

    public function testAValidEmptyAnswerIsStampedAsUnknown(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);

        (new GeocodeCarpoolsHandler($this->geocoder(['status' => 200, 'body' => '[]']), static function (int $us): void {
        }))->handle([], $this->context());

        $this->assertSame(0, $carpools->countPendingGeocoding());
        $this->assertNull($carpools->findById($id)?->point);
        $this->assertSame('carpool_not_geocoded', (new JournalRepository($this->pdo))->search()[0]['event_type']);
    }

    public function testAResultRecordsThePoint(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);

        (new GeocodeCarpoolsHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]']),
            static function (int $us): void {
            }
        ))->handle([], $this->context());

        $this->assertSame('50.120000, 5.190000', $carpools->findById($id)?->point?->line());
        $this->assertSame([], (new JournalRepository($this->pdo))->search());
    }

    /**
     * Issue #1701: an address saved while the lookup is in flight. The
     * answer belongs to the OLD address, so it records nothing, stamps
     * nothing, and the carpool stays in the queue for its new address.
     */
    public function testAnAnswerForAnAddressChangedMeanwhileIsNotRecorded(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);
        $this->pdo->exec("UPDATE carpools SET updated_at = '2026-01-01 00:00:00'");
        $quiet = static function (int $us): void {
        };

        // What CarpoolService does when the address changes: the row is
        // updated, then put back in the queue — here, during the lookup.
        $changeTheAddress = function () use ($carpools, $id): void {
            $carpools->update($id, 'Rue des Grottes 14, Han-sur-Lesse', H::day(10), null);
            $carpools->points()->forgetGeocoding($id);
        };

        (new GeocodeCarpoolsHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]'], $changeTheAddress),
            $quiet
        ))->handle([], $this->context());

        $this->assertNull($carpools->findById($id)?->point, 'the old address\'s point is not written');
        $this->assertSame(1, $carpools->countPendingGeocoding(), 'the carpool keeps waiting for its new address');

        // The next pass looks up the address the carpool holds now.
        (new GeocodeCarpoolsHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"51.2","lon":"6.2"}]']),
            $quiet
        ))->handle([], $this->context());

        $this->assertSame('51.200000, 6.200000', $carpools->findById($id)?->point?->line());
        $this->assertSame(0, $carpools->countPendingGeocoding());
    }

    /**
     * `updatedAt` is the fence's token: a carpool read with its events must
     * keep it, or whoever hands it to the store would silently lose the fence
     * (a null token means « no fence »).
     */
    public function testACarpoolKeepsItsUpdatedAtWhenItsEventsAreAttached(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);
        $this->pdo->exec("UPDATE carpools SET updated_at = '2026-01-01 00:00:00'");

        $this->assertSame('2026-01-01 00:00:00', $carpools->findNextToGeocode()?->updatedAt);
        $this->assertSame('2026-01-01 00:00:00', $carpools->findById($id)?->updatedAt);
        $this->assertSame('2026-01-01 00:00:00', $carpools->findNextToGeocode()?->withEvents([])->updatedAt);
    }

    public function testAnUnknownAnswerForAChangedAddressLeavesNoLineAtAll(): void
    {
        // « Adresse non reconnue » would be said of an address the carpool
        // no longer has, and the new one has not been tried yet.
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);
        $this->pdo->exec("UPDATE carpools SET updated_at = '2026-01-01 00:00:00'");

        (new GeocodeCarpoolsHandler(
            $this->geocoder(['status' => 200, 'body' => '[]'], function () use ($carpools, $id): void {
                $carpools->update($id, 'Rue des Grottes 14, Han-sur-Lesse', H::day(10), null);
                $carpools->points()->forgetGeocoding($id);
            }),
            static function (int $us): void {
            }
        ))->handle([], $this->context());

        $this->assertSame([], (new JournalRepository($this->pdo))->search());
        $this->assertSame(1, $carpools->countPendingGeocoding());
    }

    public function testAPointPlacedByHandDuringTheLookupIsKept(): void
    {
        $carpools = new CarpoolRepository($this->pdo);
        $id = H::carpool($this->pdo);

        (new GeocodeCarpoolsHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]'], function () use ($carpools, $id): void {
                $carpools->points()->setManual($id, new GeoPoint(49.0, 4.0), new \DateTimeImmutable());
            }),
            static function (int $us): void {
            }
        ))->handle([], $this->context());

        $this->assertSame('49.000000, 4.000000', $carpools->findById($id)?->point?->line());
        $this->assertTrue($carpools->findById($id)?->pointIsManual);
    }

    /** @var list<string> */
    private array $sent = [];

    /**
     * `$beforeReply` runs between the request and its answer — whatever
     * somebody else does to the row while the lookup is in flight.
     *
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
