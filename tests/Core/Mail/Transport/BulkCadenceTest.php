<?php

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Mail\Transport\BulkCadence;
use Core\Mail\Transport\DomainPreferences;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\MailReserve;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\SendCounterRepository;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * D7, written as a test: a lane that switches adopts the NEXT provider's
 * cadence, never the previous one's.
 *
 * This used to be a pair of settings on `mass_mail` — one global number
 * for the whole installation — which could not express the sentence
 * above at all. A cadence describes what a relay accepts, so it belongs
 * to the relay (D6), and the answer changes the moment the mailing lane
 * falls back.
 *
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class BulkCadenceTest extends TestCase
{
    private \PDO $pdo;
    private MailProviderRepository $providers;
    private LaneChainRepository $chains;
    private SendCounterRepository $counters;
    private SettingService $settings;
    /** @var array<string, string> */
    private array $secrets = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->providers = new MailProviderRepository($this->pdo);
        $this->chains = new LaneChainRepository($this->pdo);
        $this->counters = new SendCounterRepository($this->pdo);
        $this->settings = new SettingService(new SettingRepository($this->pdo));
    }

    public function testItReadsTheCadenceOfTheFirstEnabledProvider(): void
    {
        $first = $this->addRelay('Premier', batchSize: 30, interval: 7);
        $this->addRelay('Second', batchSize: 100, interval: 2);
        $this->chains->append(MailLane::Bulk, $first, true);

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->cadence()->current());
    }

    public function testAfterAQuotaIsSpentItAdoptsTheNextProvidersCadence(): void
    {
        $first = $this->addRelay('Premier', batchSize: 30, interval: 7, dailyQuota: 2);
        $second = $this->addRelay('Second', batchSize: 100, interval: 2);
        $this->chains->append(MailLane::Bulk, $first, true);
        $this->chains->append(MailLane::Bulk, $second, true);

        $this->assertSame(30, $this->cadence()->current()['batch_size'], 'While the first has room.');

        $this->counters->increment($first, MailLane::Bulk);
        $this->counters->increment($first, MailLane::Bulk);

        $this->assertSame(
            ['batch_size' => 100, 'interval_minutes' => 2],
            $this->cadence()->current(),
            'The lane has switched, so it paces itself on the provider now carrying it.'
        );
    }

    public function testADisabledFirstEntryIsNotTheOneThatSetsTheCadence(): void
    {
        $disabled = $this->addRelay('Désactivé', batchSize: 1, interval: 120);
        $active = $this->addRelay('Actif', batchSize: 60, interval: 5);
        $this->chains->append(MailLane::Bulk, $disabled, false);
        $this->chains->append(MailLane::Bulk, $active, true);

        $this->assertSame(60, $this->cadence()->current()['batch_size']);
    }

    /**
     * The local send's cadence is two settings rather than a column,
     * because there is no row to carry one — which is the same fact that
     * makes it undeletable (D5). The default is prudent on purpose (D6).
     */
    public function testTheLocalSendFallsBackToItsPrudentDefault(): void
    {
        $this->chains->append(MailLane::Bulk, MailProvider::LOCAL_ID, true);

        $this->assertSame(
            [
                'batch_size' => MailProviderDirectory::DEFAULT_LOCAL_BATCH_SIZE,
                'interval_minutes' => MailProviderDirectory::DEFAULT_LOCAL_BATCH_INTERVAL,
            ],
            $this->cadence()->current()
        );
    }

    public function testTheLocalSendsCadenceIsWhateverTheSettingSays(): void
    {
        $this->settings->register(
            MailProviderDirectory::SETTING_LOCAL_BATCH_SIZE,
            '10',
            'number',
            'Envoi local — messages par lot',
            'Test'
        );
        $this->settings->set(MailProviderDirectory::SETTING_LOCAL_BATCH_SIZE, '4');
        $this->chains->append(MailLane::Bulk, MailProvider::LOCAL_ID, true);

        $this->assertSame(4, $this->cadence()->current()['batch_size']);
    }

    /**
     * Every enabled entry spent: nothing more will leave today, and what
     * happens to the messages is D9's business rather than the cadence's.
     * Answering with the first of them keeps the pacing sane instead of
     * inventing one.
     */
    public function testAnExhaustedLaneStillAnswersWithARealCadence(): void
    {
        $only = $this->addRelay('Unique', batchSize: 25, interval: 9, dailyQuota: 1);
        $this->chains->append(MailLane::Bulk, $only, true);
        $this->counters->increment($only, MailLane::Bulk);

        $this->assertSame(25, $this->cadence()->current()['batch_size']);
    }

    /**
     * **A lane whose state cannot be read goes at the local send's
     * prudent pace** — slower, never stopped. Here the day's counters are
     * missing, as on a database the migration has not reached: a
     * mailing's pacing must not become an exception. Both halves, the
     * table being the only difference.
     */
    public function testALaneThatCannotBeReadFallsBackToTheLocalSendsPrudentCadence(): void
    {
        $first = $this->addRelay('Premier', batchSize: 30, interval: 7);
        $this->chains->append(MailLane::Bulk, $first, true);
        $this->assertSame(30, $this->cadence()->current()['batch_size'], 'The premise: the relay sets the pace.');

        $this->pdo->exec('DROP TABLE mail_send_counters');

        $this->assertSame(MailProvider::LOCAL_ID, $this->cadence()->activeProvider()->id);
        $this->assertSame(
            [
                'batch_size' => MailProviderDirectory::DEFAULT_LOCAL_BATCH_SIZE,
                'interval_minutes' => MailProviderDirectory::DEFAULT_LOCAL_BATCH_INTERVAL,
            ],
            $this->cadence()->current()
        );
    }

    // ── Whether the lane has room (issue #1454) ───────────────────────

    /**
     * The question a mailing asks before each batch: a lane whose every
     * enabled quota is spent suspends the mailing rather than having the
     * chain defer it message by message.
     */
    public function testALaneHasRoomUntilItsLastQuotaIsSpent(): void
    {
        $first = $this->addRelay('Premier', batchSize: 30, interval: 7, dailyQuota: 1);
        $second = $this->addRelay('Second', batchSize: 30, interval: 7, dailyQuota: 1);
        $this->chains->append(MailLane::Bulk, $first, true);
        $this->chains->append(MailLane::Bulk, $second, true);

        $this->assertTrue($this->cadence()->hasRoomLeft());

        $this->counters->increment($first, MailLane::Bulk);
        $this->assertTrue($this->cadence()->hasRoomLeft(), 'The second provider still has its quota.');

        $this->counters->increment($second, MailLane::Bulk);
        $this->assertFalse($this->cadence()->hasRoomLeft());
    }

    /** A provider with no known quota never runs out, and a disabled entry never counts. */
    public function testAProviderWithoutAQuotaAlwaysHasRoomAndADisabledOneNever(): void
    {
        $spent = $this->addRelay('Épuisé', batchSize: 30, interval: 7, dailyQuota: 1);
        $unbounded = $this->addRelay('Sans quota', batchSize: 30, interval: 7);
        $this->chains->append(MailLane::Bulk, $spent, true);
        $this->chains->append(MailLane::Bulk, $unbounded, false);
        $this->counters->increment($spent, MailLane::Bulk);

        $this->assertFalse($this->cadence()->hasRoomLeft(), 'The unbounded relay is disabled.');

        $this->chains->append(MailLane::Bulk, MailProvider::LOCAL_ID, true);
        $this->assertTrue($this->cadence()->hasRoomLeft(), 'The local send has no known ceiling (D6).');
    }

    /**
     * **The chain's reading, reserve included** (D8): on the mailing lane
     * the share kept for sign-in links and transactional mail comes off
     * the quota first, so « room » here is what the chain would accept.
     */
    public function testTheReserveComesOffTheMailingLanesQuota(): void
    {
        $shared = $this->addRelay('Partagé', batchSize: 30, interval: 7, dailyQuota: 200);
        $this->chains->append(MailLane::Bulk, $shared, true);
        $this->chains->append(MailLane::Transactional, $shared, true);
        $reserve = new MailReserve($this->counters, $this->chains);
        $kept = $reserve->forProvider($this->directory()->all()[$shared])->messages;
        $this->assertGreaterThan(0, $kept, 'The premise: a shared relay keeps a reserve.');

        for ($i = 0; $i < 200 - $kept - 1; $i++) {
            $this->counters->increment($shared, MailLane::Bulk);
        }
        $this->assertTrue($this->cadence($reserve)->hasRoomLeft(), 'One message before the reserve.');

        $this->counters->increment($shared, MailLane::Bulk);
        $this->assertFalse($this->cadence($reserve)->hasRoomLeft());
        $this->assertTrue($this->cadence()->hasRoomLeft(), 'Without the reserve the quota is read whole.');
    }

    /**
     * **The cadence reads the same ceiling as the room** (issue #1454).
     * 170 of 200 spent with 30 reserved is a full relay for the mailing
     * lane — the chain steps past it, hasRoomLeft() says so — and the
     * mailing must be paced on the relay that will actually carry it, not
     * on the one the raw quota still called active.
     */
    public function testARelayFullOnceTheReserveIsTakenOffIsNotTheActiveOne(): void
    {
        $shared = $this->addRelay('Partagé', batchSize: 30, interval: 7, dailyQuota: 200);
        $next = $this->addRelay('Suivant', batchSize: 100, interval: 2);
        $this->chains->append(MailLane::Bulk, $shared, true);
        $this->chains->append(MailLane::Bulk, $next, true);
        $this->chains->append(MailLane::Transactional, $shared, true);
        $reserve = new MailReserve($this->counters, $this->chains);
        $this->assertSame(
            30,
            $reserve->forProvider($this->directory()->all()[$shared])->messages,
            'The premise: a fresh shared relay keeps the floor.'
        );
        for ($i = 0; $i < 170; $i++) {
            $this->counters->increment($shared, MailLane::Bulk);
        }

        $this->assertSame($next, $this->cadence($reserve)->activeProvider()->id);
        $this->assertSame(['batch_size' => 100, 'interval_minutes' => 2], $this->cadence($reserve)->current());
        $this->assertTrue($this->cadence($reserve)->hasRoomLeft(), 'the next relay has no quota');
        $this->assertSame($shared, $this->cadence()->activeProvider()->id, 'without a reserve, 170 < 200');
    }

    /**
     * No chain laid down means the configured relay carries the message,
     * and a chain that cannot be read must not stop a mailing: room, both.
     */
    public function testALaneWithNoChainOrNoReadableStateHasRoom(): void
    {
        $this->assertTrue($this->cadence()->hasRoomLeft());

        $only = $this->addRelay('Unique', batchSize: 25, interval: 9, dailyQuota: 1);
        $this->chains->append(MailLane::Bulk, $only, true);
        $this->counters->increment($only, MailLane::Bulk);
        $this->assertFalse($this->cadence()->hasRoomLeft(), 'The premise: this lane is full.');

        $this->pdo->exec('DROP TABLE mail_send_counters');

        $this->assertTrue($this->cadence()->hasRoomLeft());
    }

    // ── The prudent cadence of a routed mailing (#1831, D4) ───────────

    /** No rule at all: the first relay with room paces the mailing alone, as before. */
    public function testWithoutAnyRuleTheFirstRelaySetsThePace(): void
    {
        [$first] = $this->twoRelays();

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->routedCadence()->current());
        $this->assertSame($first, $this->routedCadence()->activeProvider()->id);
    }

    /**
     * **A manual exception sending Microsoft through a slower relay slows
     * the whole mailing**: smallest batch, longest interval, among the
     * first relay and the designated one.
     */
    public function testAManualBulkExceptionToAnotherRelayTakesTheSmallestBatchAndTheLongestInterval(): void
    {
        [$first, $slow] = $this->twoRelays();
        $this->rules()->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['bulk' => $slow],
            7,
            new \DateTimeImmutable()
        );

        $this->assertSame(['batch_size' => 10, 'interval_minutes' => 7], $this->routedCadence()->current());
        $this->assertSame($first, $this->routedCadence()->activeProvider()->id, 'The active relay is unchanged.');
    }

    /** Both bounds come from wherever they are: one relay may be the smaller, the other the slower. */
    public function testEachBoundIsTakenFromWhicheverRelayIsMorePrudent(): void
    {
        $first = $this->addRelay('Premier', batchSize: 30, interval: 7);
        $other = $this->addRelay('Autre', batchSize: 50, interval: 20);
        $this->chains->append(MailLane::Bulk, $first, true);
        $this->chains->append(MailLane::Bulk, $other, true);
        $this->rules()->createManual(
            MailRoutingTarget::domain('famille-exemple.be'),
            ['bulk' => $other],
            7,
            new \DateTimeImmutable()
        );

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 20], $this->routedCadence()->current());
    }

    /** A proposal of the seed boxes moves Microsoft's mail just as surely: it counts too. */
    public function testASeedProposalCountsToo(): void
    {
        [, $slow] = $this->twoRelays();
        $this->rules()->putSeed(MailRoutingTarget::family(MailFamily::Google), $slow, new \DateTimeImmutable());

        $this->assertSame(['batch_size' => 10, 'interval_minutes' => 7], $this->routedCadence()->current());
    }

    /**
     * A proposal a manual exception on the same target outranks routes
     * nothing (D2), so it slows nothing either.
     */
    public function testASeedProposalHiddenByAManualExceptionDoesNotCount(): void
    {
        [, $slow] = $this->twoRelays();
        $target = MailRoutingTarget::family(MailFamily::Microsoft);
        $this->rules()->putSeed($target, $slow, new \DateTimeImmutable());
        $this->rules()->createManual($target, [], 7, new \DateTimeImmutable());

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->routedCadence()->current());
    }

    /** A rule naming the relay that already paces the mailing changes nothing. */
    public function testARuleNamingTheFirstRelayChangesNothing(): void
    {
        [$first] = $this->twoRelays();
        $this->rules()->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['bulk' => $first],
            7,
            new \DateTimeImmutable()
        );

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->routedCadence()->current());
    }

    /**
     * **An exception the chain would ignore is ignored here too** (D6): a
     * designated relay out of quota, disabled in the lane, absent from it,
     * or deleted carries nothing, so it paces nothing.
     */
    public function testADesignatedRelayTheChainCannotUseIsIgnored(): void
    {
        [, $slow] = $this->twoRelays(slowQuota: 1);
        $outside = $this->addRelay('Hors voie', batchSize: 1, interval: 90);
        foreach ([$slow, $outside, 9999] as $designated) {
            $this->rules()->createManual(
                MailRoutingTarget::domain('famille-' . $designated . '.be'),
                ['bulk' => $designated],
                7,
                new \DateTimeImmutable()
            );
        }
        $this->assertSame(10, $this->routedCadence()->current()['batch_size'], 'The premise: the slow relay counts.');

        $this->counters->increment($slow, MailLane::Bulk);

        $this->assertSame(
            ['batch_size' => 30, 'interval_minutes' => 7],
            $this->routedCadence()->current(),
            'Exhausted, outside the lane or deleted: none of them carries anything today.'
        );
    }

    public function testADesignatedRelayDisabledInTheLaneIsIgnored(): void
    {
        $first = $this->addRelay('Premier', batchSize: 30, interval: 7);
        $disabled = $this->addRelay('Désactivé', batchSize: 10, interval: 60);
        $this->chains->append(MailLane::Bulk, $first, true);
        $this->chains->append(MailLane::Bulk, $disabled, false);
        $this->rules()->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['bulk' => $disabled],
            7,
            new \DateTimeImmutable()
        );

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->routedCadence()->current());
    }

    /** The pace is a mailing's question: exceptions on the two other lanes do not touch it. */
    public function testExceptionsOnTheOtherLanesDoNotAffectTheCadence(): void
    {
        [, $slow] = $this->twoRelays();
        $this->chains->append(MailLane::Authentication, $slow, true);
        $this->chains->append(MailLane::Transactional, $slow, true);
        $this->rules()->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['authentication' => $slow, 'transactional' => $slow],
            7,
            new \DateTimeImmutable()
        );

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->routedCadence()->current());
    }

    /** Rules that cannot be read leave today's cadence, never an exception. */
    public function testUnreadableRulesLeaveTheUsualCadence(): void
    {
        [, $slow] = $this->twoRelays();
        $this->rules()->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['bulk' => $slow],
            7,
            new \DateTimeImmutable()
        );
        $this->pdo->exec('DROP TABLE mail_routing_rules');

        $this->assertSame(['batch_size' => 30, 'interval_minutes' => 7], $this->routedCadence()->current());
    }

    /**
     * Two relays on the mailing lane: a quick first one, and a slow second
     * one a rule may designate.
     *
     * @return array{0: int, 1: int}
     */
    private function twoRelays(?int $slowQuota = null): array
    {
        $first = $this->addRelay('Rapide', batchSize: 30, interval: 7);
        $slow = $this->addRelay('Prudent', batchSize: 10, interval: 5, dailyQuota: $slowQuota);
        $this->chains->append(MailLane::Bulk, $first, true);
        $this->chains->append(MailLane::Bulk, $slow, true);

        return [$first, $slow];
    }

    private function rules(): MailRoutingRuleRepository
    {
        return new MailRoutingRuleRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    private function routedCadence(): BulkCadence
    {
        return new BulkCadence(
            $this->directory(),
            $this->chains,
            $this->counters,
            null,
            new DomainPreferences($this->rules())
        );
    }

    private function directory(): MailProviderDirectory
    {
        return new MailProviderDirectory($this->providers, new ProviderConnections($this->secrets), $this->settings);
    }

    private function addRelay(string $name, int $batchSize, int $interval, ?int $dailyQuota = null): int
    {
        $id = $this->providers->create($name, $dailyQuota, $batchSize, $interval);
        $this->secrets[ProviderConnections::prefixFor($id) . '_host'] = 'smtp.' . strtolower($name) . '.test';

        return $id;
    }

    private function cadence(?MailReserve $reserve = null): BulkCadence
    {
        $connections = new ProviderConnections($this->secrets);

        return new BulkCadence(
            new MailProviderDirectory($this->providers, $connections, $this->settings),
            $this->chains,
            $this->counters,
            $reserve
        );
    }
}
