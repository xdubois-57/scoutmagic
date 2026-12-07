<?php

declare(strict_types=1);

namespace Tests\Modules\Camps\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Geo\GeocodingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Camps\Repository\PlaceRepository;
use Modules\Camps\Task\GeocodePlacesHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Camps\CampsTestHelper;

/**
 * A place that never appears on the map used to have no explanation
 * anywhere.
 *
 * An « unknown » answer is stamped and deliberately never retried — otherwise an
 * address Nominatim cannot make sense of would be re-sent on every single
 * run, for ever, blocking the queue behind it. That design is right, and
 * it is exactly what made the silence permanent: one attempt, no result,
 * no trace, and « pourquoi mes lieux ne sont pas sur la carte » with
 * nothing to answer it.
 *
 * An UNAVAILABLE service is the opposite case (issue #1491): nothing is
 * stamped, the pass stops, one warning says so, and the task retries later.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class GeocodePlacesHandlerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CampsTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    public function testAPlaceTheGeocoderCouldNotPlaceSaysSo(): void
    {
        // No city and no postcode: the service refuses to build a query at
        // all, so nothing is sent anywhere and the answer is « non » with
        // no network in the way.
        $placeId = (new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create('Le pré du fond', 'Chemin sans nom', null, null, null, null);

        (new GeocodePlacesHandler())->handle([], $this->taskContext());

        $entry = (new JournalRepository($this->pdo))->search()[0];
        $this->assertSame('camps_place_not_geocoded', $entry['event_type']);
        $this->assertSame($placeId, json_decode((string) $entry['context'], true)['place_id']);
    }

    public function testTheJournalNamesTheIdAndNotTheAddress(): void
    {
        // The address is what was refused; repeating it in a journal that
        // travels in a support archive adds nothing.
        (new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create('Le pré du fond', 'Chemin sans nom', null, null, null, null);

        (new GeocodePlacesHandler())->handle([], $this->taskContext());

        $entry = (new JournalRepository($this->pdo))->search()[0];
        $this->assertStringNotContainsString('Chemin sans nom', $entry['description'] . (string) $entry['context']);
    }

    public function testGeocodingSwitchedOffWritesNothingAtAll(): void
    {
        // A deliberate switch is not an incident, and a line on every run
        // of a disabled feature is the flood rather than the answer.
        $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, default_value,
                                   setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute(['camps', 'camps_geocoding_enabled', '0', '1', 'boolean', 'Géocodage', '']);
        (new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create('Le pré du fond', 'Chemin sans nom', null, null, null, null);

        (new GeocodePlacesHandler())->handle([], $this->taskContext());

        $this->assertSame([], (new JournalRepository($this->pdo))->search());
    }

    public function testNothingToGeocodeWritesNothing(): void
    {
        (new GeocodePlacesHandler())->handle([], $this->taskContext());

        $this->assertSame([], (new JournalRepository($this->pdo))->search());
    }

    /**
     * @return array<string, array{array{status: int, body: string}|null, string}>
     */
    public static function serviceUnavailable(): array
    {
        return [
            'too many requests' => [['status' => 429, 'body' => '<html>Too Many Requests</html>'], '429'],
            'service unavailable' => [['status' => 503, 'body' => ''], '503'],
            'no response at all' => [null, 'network'],
        ];
    }

    /**
     * Issue #1491: an outage used to be stamped like an unknown address —
     * never retried, and journalled as « adresse non reconnue ».
     *
     * @param array{status: int, body: string}|null $reply
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('serviceUnavailable')]
    public function testAnUnavailableServiceMarksNothingAndIsRetriedLater(?array $reply, string $status): void
    {
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $first = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);
        $places->create('La ferme', 'Rue de la Ferme 1', '6900', 'Marche-en-Famenne', 'Belgique', null);

        (new GeocodePlacesHandler($this->geocoder($reply), static function (int $us): void {
        }))->handle([], $this->taskContext());

        $this->assertSame(1, count($this->sent), 'the pass stops at the first unavailability');
        $this->assertSame($first, $places->findNextToGeocode()?->id, 'not stamped: still first in the queue');
        $this->assertSame(2, $places->countPendingGeocoding());

        $entries = (new JournalRepository($this->pdo))->search();
        $this->assertCount(1, $entries, 'one line per pass, never one per place');
        $this->assertSame('place_geocoding_unavailable', $entries[0]['event_type']);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertSame('camps', $entries[0]['category']);
        $this->assertSame(
            ['status' => $status, 'pending' => 2],
            json_decode((string) $entries[0]['context'], true)
        );
        $this->assertStringNotContainsString('Grottes', $entries[0]['description'] . (string) $entries[0]['context']);
        $this->assertStringNotContainsString('non reconnue', $entries[0]['description']);

        // Retried by the task itself, after the back-off — not five
        // seconds later, and not on every page load.
        $rows = $this->pendingRuns();
        $this->assertCount(1, $rows);
        $delay = strtotime((string) $rows[0]['run_at']) - time();
        $this->assertGreaterThan(GeocodingService::RETRY_AFTER_UNAVAILABLE_SECONDS - 60, $delay);
        $this->assertLessThanOrEqual(GeocodingService::RETRY_AFTER_UNAVAILABLE_SECONDS, $delay);
    }

    public function testTheNextPassAfterTheServiceIsBackPlacesThePlace(): void
    {
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);
        $quiet = static function (int $us): void {
        };

        (new GeocodePlacesHandler($this->geocoder(['status' => 503, 'body' => '']), $quiet))
            ->handle([], $this->taskContext());
        (new GeocodePlacesHandler($this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]']), $quiet))
            ->handle([], $this->taskContext());

        $this->assertSame(0, $places->countPendingGeocoding());
        $this->assertSame(50.12, $places->findById($id)?->latitude);
    }

    public function testAValidEmptyAnswerMarksThePlaceUnknown(): void
    {
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);

        (new GeocodePlacesHandler($this->geocoder(['status' => 200, 'body' => '[]']), static function (int $us): void {
        }))->handle([], $this->taskContext());

        $this->assertSame(0, $places->countPendingGeocoding(), 'an answer is stamped, and not asked again');
        $this->assertNull($places->findById($id)?->latitude);
        $entries = (new JournalRepository($this->pdo))->search();
        $this->assertCount(1, $entries);
        $this->assertSame('camps_place_not_geocoded', $entries[0]['event_type']);
        $this->assertSame([], $this->pendingRuns(), 'nothing left: the chain ends');
    }

    public function testAResultRecordsTheCoordinates(): void
    {
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);

        (new GeocodePlacesHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.123456","lon":"5.198765"}]']),
            static function (int $us): void {
            }
        ))->handle([], $this->taskContext());

        $place = $places->findById($id);
        $this->assertSame(50.123456, $place?->latitude);
        $this->assertSame(5.198765, $place?->longitude);
        $this->assertFalse((bool) $place?->coordinatesAreManual);
        $this->assertSame(0, $places->countPendingGeocoding());
        $this->assertSame([], (new JournalRepository($this->pdo))->search());
    }

    /**
     * Issue #1701: an address saved while the lookup is in flight. The
     * answer belongs to the OLD address, so it records nothing, stamps
     * nothing, and the place stays in the queue for its new address.
     */
    public function testAnAnswerForAnAddressChangedMeanwhileIsNotRecorded(): void
    {
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);
        $this->pdo->exec("UPDATE camp_places SET updated_at = '2026-01-01 00:00:00'");
        $quiet = static function (int $us) : void {
        };

        // What PlaceService does when a chief changes the address: the row
        // is updated, then put back in the queue — here, during the lookup.
        $changeTheAddress = function () use ($places, $id): void {
            $places->update($id, 'Le pré du fond', 'Rue des Grottes 14', '5580', 'Han-sur-Lesse', 'Belgique', null);
            $places->clearGeocoding($id);
        };

        (new GeocodePlacesHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]'], $changeTheAddress),
            $quiet
        ))->handle([], $this->taskContext());

        $this->assertNull($places->findById($id)?->latitude, 'the old address\'s point is not written');
        $this->assertSame(1, $places->countPendingGeocoding(), 'the place keeps waiting for its new address');
        $this->assertCount(1, $this->pendingRuns(), 'and the chain goes on');

        // The next pass looks up the address the place holds now.
        (new GeocodePlacesHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"51.2","lon":"6.2"}]']),
            $quiet
        ))->handle([], $this->taskContext());

        $this->assertSame(51.2, $places->findById($id)?->latitude);
        $this->assertSame(0, $places->countPendingGeocoding());
    }

    public function testAnUnknownAnswerForAChangedAddressLeavesNoLineAtAll(): void
    {
        // « Adresse non reconnue » would be said of an address the place no
        // longer has, and the new one has not been tried yet.
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);
        $this->pdo->exec("UPDATE camp_places SET updated_at = '2026-01-01 00:00:00'");

        (new GeocodePlacesHandler(
            $this->geocoder(['status' => 200, 'body' => '[]'], function () use ($places, $id): void {
                $places->update($id, 'Le pré du fond', 'Rue des Grottes 14', '5580', 'Han-sur-Lesse', 'Belgique', null);
                $places->clearGeocoding($id);
            }),
            static function (int $us): void {
            }
        ))->handle([], $this->taskContext());

        $this->assertSame([], (new JournalRepository($this->pdo))->search());
        $this->assertSame(1, $places->countPendingGeocoding());
    }

    public function testAPointPlacedByHandDuringTheLookupIsKept(): void
    {
        $places = new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $places->create('Le pré du fond', 'Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique', null);

        (new GeocodePlacesHandler(
            $this->geocoder(['status' => 200, 'body' => '[{"lat":"50.12","lon":"5.19"}]'], function () use ($places, $id): void {
                $places->setManualCoordinates($id, 49.0, 4.0);
            }),
            static function (int $us): void {
            }
        ))->handle([], $this->taskContext());

        $place = $places->findById($id);
        $this->assertSame(49.0, $place?->latitude);
        $this->assertTrue((bool) $place?->coordinatesAreManual);
    }

    /** @var list<string> */
    private array $sent = [];

    /**
     * The real geocoder, minus the wire: every request answers $reply.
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

    /** @return list<array<string, mixed>> */
    private function pendingRuns(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM scheduled_actions WHERE module_id = 'camps' AND task_key = ? AND status = 'pending'"
        );
        $stmt->execute([GeocodePlacesHandler::TASK_KEY]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function taskContext(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir()
        );
    }
}
