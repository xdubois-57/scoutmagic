<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall\SecondOpinion;

use Core\Security\Firewall\Firewall;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallRule;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\SecondOpinion\Blocklist;
use Core\Security\Firewall\SecondOpinion\OpinionSettings;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Security\Firewall\CountingPdo;
use Tests\Core\Security\Firewall\FirewallHarness;
use Tests\DatabaseTestHelper;

/** What a second opinion changes in the firewall, and all it must not (#2108, D4 and D5). */
#[Group('database')]
final class SecondOpinionTest extends TestCase
{
    private FirewallHarness $site;

    protected function setUp(): void
    {
        $this->site = new FirewallHarness(DatabaseTestHelper::createTestDatabase());
    }

    public function testAnOrdinaryRequestAsksNobodyEvenFromAListedAddress(): void
    {
        $this->site->putOnTheList(FirewallHarness::VISITOR);
        $this->site->askReportedIp(100);
        $pdo = new CountingPdo($this->site->pdo);
        $firewall = $this->site->firewall($pdo);

        $this->assertNull($firewall->intercept($this->site->request('/actualites', ['page' => '2']), false));
        $firewall->recordOutcome(false, false);

        $this->assertSame(['SELECT * FROM firewall_sources WHERE source_hash = ?'], $pdo->statements);
        $this->assertSame([], $this->site->http->requests);
    }

    public function testNeitherASignedInPersonNorAnExemptAddressIsLookedUp(): void
    {
        $this->site->askReportedIp(100);
        $this->assertNull($this->site->send('/.env', identified: true));
        $this->assertNull($this->site->send('/.env', address: '192.168.1.4'));
        $this->site->firewallSettings->setMode(FirewallMode::Off);
        $this->assertNull($this->site->send('/.env'));

        $this->assertSame([], $this->site->http->requests);
    }

    public function testAListedAddressIsHeldBackADayFromItsFirstSuspiciousRequest(): void
    {
        $this->site->askReportedIp(100);
        $this->site->putOnTheList('198.51.100.7', '203.0.113.0/28');

        $this->assertSame(403, $this->site->send('/.env')?->getStatusCode());

        $source = $this->site->source();
        $this->assertSame(FirewallTier::OneDay, $source?->tier);
        $this->assertTrue($source->isListed);
        $this->assertSame([], $this->site->http->requests, 'the list answered: the service is not asked');
        $this->assertCount(1, $this->site->events());
        $context = json_decode((string) $this->site->events()[0]['context'], true);
        $this->assertSame('crowdsec', $context['confirmed_by']);
    }

    /** A file that could not be deleted holds nobody back once the access is gone. */
    public function testAListWithoutASavedAccessIsNotConsulted(): void
    {
        $this->site->putOnTheList(FirewallHarness::VISITOR);
        $this->site->pdo->exec('DELETE FROM firewall_credentials');

        $this->assertFalse($this->site->secondOpinion()->secondOpinion()->isConfigured());
        $this->assertNull($this->site->send('/.env'));
        $this->assertSame(FirewallTier::None, $this->site->source()?->tier);
        $this->assertNull($this->site->source()->isListed);
    }

    /** The score goes after a day, and a journal line stays for years. */
    public function testTheJournalNamesWhoConfirmedAndNeverTheScore(): void
    {
        $this->site->askReportedIp(97);
        $this->site->send('/.env');

        $context = json_decode((string) $this->site->events()[0]['context'], true);
        $this->assertSame('reportedip', $context['confirmed_by']);
        $this->assertArrayNotHasKey('score', $context);
        $this->assertStringNotContainsString('97', (string) json_encode($context));
    }

    /** Same second, same offence, same count: only the tier says the row has moved. */
    public function testAStaleFailedCheckDoesNotShortenAConfirmedSuspension(): void
    {
        $this->site->scan();
        $seen = $this->site->source();
        $this->assertSame(FirewallTier::Check, $seen?->tier);
        $record = fn(FirewallTier $tier, FirewallRule $rule, ?string $by): bool => $this->site->sources
            ->recordOffence($seen, 1, $tier, $rule, null, $seen->lastOffenceAt ?? $this->site->now, $by);

        $this->assertTrue($record(FirewallTier::OneWeek, FirewallRule::ProbePath, 'reportedip'));
        $this->assertFalse($record(FirewallTier::OneHour, FirewallRule::CheckFailed, null));

        $this->assertSame(FirewallTier::OneWeek, $this->site->source()?->tier);
        $this->assertSame('reportedip', $this->site->source()->confirmedBy);
    }

    /** @return iterable<string, array{int, FirewallTier}> */
    public static function scores(): iterable
    {
        yield 'under the threshold' => [74, FirewallTier::None];
        yield 'at the threshold' => [75, FirewallTier::OneDay];
        yield 'almost certain' => [99, FirewallTier::OneDay];
        yield 'certain' => [100, FirewallTier::OneWeek];
    }

    #[DataProvider('scores')]
    public function testTheScoreDecidesTheTier(int $score, FirewallTier $tier): void
    {
        $this->site->putOnTheList('198.51.100.7');
        $this->site->askReportedIp($score);

        $this->site->send('/.env', ['q' => 'un secret']);

        $source = $this->site->source();
        $this->assertSame($tier, $source?->tier);
        $this->assertSame($score, $source->reputationScore);
        $this->assertFalse($source->isListed);
        $this->assertSame(
            ['https://reportedip.com/wp-json/reportedip/v2/check?ip=203.0.113.9'],
            array_column($this->site->http->requests, 'url'),
            'the address, and nothing else of the request'
        );
        $this->assertSame(SecondOpinion::TIMEOUT_SECONDS, $this->site->http->requests[0]['timeout']);
    }

    public function testTheThresholdIsTheOneChosen(): void
    {
        $this->site->askReportedIp(40);
        (new OpinionSettings($this->site->settings))->setThreshold(40);
        $this->site->send('/.env');

        $this->assertSame(FirewallTier::OneDay, $this->site->source()?->tier);
    }

    public function testAnUnconfirmedSourceGoesThroughTheOrdinaryTiers(): void
    {
        $this->site->askReportedIp(0);
        $this->assertNull($this->site->send('/wp-login.php'));
        $this->site->send('/.env');

        $this->assertSame(FirewallTier::Check, $this->site->source()?->tier);
        $this->assertCount(1, $this->site->http->requests, 'one lookup for the two');
    }

    public function testObservationTakesTheSameDecisionAndHoldsNobodyBack(): void
    {
        $this->site->firewallSettings->setMode(FirewallMode::Observe);
        $this->site->askReportedIp(100);

        $this->assertNull($this->site->send('/.env'));
        $this->assertNull($this->site->send('/'));
        $this->assertSame(FirewallTier::OneWeek, $this->site->source()?->tier);
    }

    public function testAScoreIsKeptADayThenAskedAgain(): void
    {
        $this->site->askReportedIp(10);
        $this->site->send('/.env');
        $this->site->advance('+23 hours');
        $this->site->send('/.env');
        $this->assertCount(1, $this->site->http->requests);

        $this->site->advance('+61 minutes');
        $this->site->send('/.env');
        $this->assertCount(2, $this->site->http->requests);
    }

    public function testTwoAddressesOfOneIpv6SubscriberAreOneSource(): void
    {
        $this->site->askReportedIp(10);
        $this->site->send('/.env', address: '2001:db8:1:2::1');
        $this->site->send('/wp-login.php', address: '2001:db8:1:2::ffff');

        $this->assertCount(1, $this->site->http->requests);
        $this->assertStringEndsWith('?ip=2001%3Adb8%3A1%3A2%3A%3A1', $this->site->http->requests[0]['url']);
    }

    public function testNoAddressIsStoredInClear(): void
    {
        $this->site->askReportedIp(80);
        $this->site->send('/.env');
        foreach (['firewall_sources', 'firewall_daily_counts', 'settings'] as $table) {
            $rows = $this->site->pdo->query('SELECT * FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC);
            $this->assertStringNotContainsString(FirewallHarness::VISITOR, (string) json_encode($rows), $table);
            $this->assertStringNotContainsString('clef-de-test', (string) json_encode($rows), $table);
        }
    }

    public function testTheDailyQuotaIsNotPassedAndNobodyIsHeldBackForIt(): void
    {
        $this->site->askReportedIp(100);
        $day = SecondOpinion::quotaDay($this->site->now);
        $counters = new FirewallCounterRepository($this->site->pdo);
        for ($i = 0; $i < 999; $i++) {
            $counters->increment(SecondOpinion::quotaCounter('reportedip'), $day);
        }

        $this->site->send('/.env', address: '198.51.100.1');
        $this->assertNull($this->site->send('/.env', address: '198.51.100.2'));

        $this->assertCount(1, $this->site->http->requests);
        $this->assertSame(['waf_probe', 'waf_opinion_failed'], array_column($this->site->events(), 'event_type'));
    }

    /** @return iterable<string, array{\Closure(FirewallHarness): void, string}> */
    public static function breakdowns(): iterable
    {
        yield 'no answer in time' => [static fn(FirewallHarness $site) => $site->http->timeOut(), 'unavailable'];
        yield 'an error' => [static fn(FirewallHarness $site) => $site->http->answer(500, 'oops'), 'unavailable'];
        yield 'not what it documents' => [
            static fn(FirewallHarness $site) => $site->http->answer(200, '{"data":{"abuseConfidencePercentage":"100"}}'),
            'unavailable',
        ];
        yield 'out of range' => [
            static fn(FirewallHarness $site) => $site->http->answer(200, '{"data":{"abuseConfidencePercentage":101}}'),
            'unavailable',
        ];
        yield 'too many' => [static fn(FirewallHarness $site) => $site->http->answer(429, '{}'), 'rate_limited'];
        yield 'a dead key' => [static fn(FirewallHarness $site) => $site->http->answer(401, '{}'), 'key_refused'];
    }

    /** @param \Closure(FirewallHarness): void $break */
    #[DataProvider('breakdowns')]
    public function testABreakdownBlocksNobodyAndIsLeftAloneForAWhile(\Closure $break, string $reason): void
    {
        $this->site->askReportedIp(100);
        $break($this->site);

        $this->assertNull($this->site->send('/.env', address: '198.51.100.1'));
        $this->assertNull($this->site->send('/.env', address: '198.51.100.2'));

        $this->assertCount(1, $this->site->http->requests, 'the next suspicious request does not wait for it');
        $events = $this->site->events();
        $this->assertSame(['waf_opinion_failed'], array_column($events, 'event_type'));
        $this->assertSame(
            ['source' => 'reportedip', 'reason' => $reason],
            json_decode((string) $events[0]['context'], true)
        );
        $this->site->advance('+61 minutes');
        $this->site->askReportedIp(100);
        $this->site->send('/.env', address: '198.51.100.2');
        $this->assertSame(FirewallTier::OneWeek, $this->site->source('198.51.100.2')?->tier);
    }

    public function testTheServiceSaysItselfHowLongToWait(): void
    {
        $this->site->askReportedIp(100);
        $this->site->http->answer(429, '{}', ['Retry-After: 7200']);
        $this->site->send('/.env', address: '198.51.100.1');
        $this->site->advance('+119 minutes');
        $this->site->send('/.env', address: '198.51.100.2');
        $this->assertCount(1, $this->site->http->requests);
        $this->site->advance('+2 minutes');
        $this->site->send('/.env', address: '198.51.100.3');
        $this->assertCount(2, $this->site->http->requests);
    }

    public function testOurOwnStorageFailingBlocksNobody(): void
    {
        $this->site->askReportedIp(100);
        $this->site->pdo->exec('DROP TABLE firewall_credentials');

        $this->assertNull($this->site->send('/.env'));
        $this->site->send('/wp-login.php');

        $this->assertSame(FirewallTier::Check, $this->site->source()?->tier, 'the firewall goes on by itself');
    }

    /** A scanner's requests arrive together: the one that asks must not lose to one that did not wait. */
    public function testTheAnswerStillCountsWhenAnotherRequestMadeTheOffenceMeanwhile(): void
    {
        $this->site->askReportedIp(100);
        $this->site->http->meanwhile = function (): void {
            $this->site->http->meanwhile = null;
            $this->site->send('/wp-login.php');
        };

        $this->site->send('/.env');

        $source = $this->site->source();
        $this->assertSame(FirewallTier::OneWeek, $source?->tier);
        $this->assertSame(1, $source->offenceCount, 'one offence, not two');
        $this->assertCount(1, $this->site->http->requests);
        $this->assertCount(1, $this->site->events());
    }

    public function testABurstOfUnknownAddressesIsConfirmedToo(): void
    {
        $this->site->askReportedIp(80);
        for ($i = 0; $i < 30; $i++) {
            $firewall = $this->site->firewall();
            $firewall->intercept($this->site->request('/inconnue-' . $i), false);
            $this->assertCount(0, $this->site->http->requests);
            $firewall->recordOutcome(true, false);
        }

        $this->assertCount(1, $this->site->http->requests);
        $this->assertSame(FirewallTier::OneDay, $this->site->source()?->tier);
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::BURSTS));
    }

    public function testAFilledHoneypotAloneIsOnlyCounted(): void
    {
        $this->fillHoneypot();

        $this->assertSame(1, $this->site->count(FirewallCounterRepository::HONEYPOTS));
        $this->assertNull($this->site->source(), 'nobody to ask: no trace of its source');
        $this->assertSame([], $this->site->events());
    }

    public function testAFilledHoneypotNobodyConfirmsIsOnlyCounted(): void
    {
        $this->site->putOnTheList('198.51.100.7');
        $this->site->askReportedIp(74);
        $this->fillHoneypot();

        $this->assertSame(FirewallTier::None, $this->site->source()?->tier);
        $this->assertNull($this->site->send('/'));
        $this->assertSame([], $this->site->events());
    }

    public function testAFilledHoneypotFromAListedAddressHoldsItBack(): void
    {
        $this->site->putOnTheList('203.0.113.0/24');
        $this->fillHoneypot();

        $source = $this->site->source();
        $this->assertSame(FirewallTier::OneDay, $source?->tier);
        $this->assertSame(FirewallRule::HoneypotFilled, $source->reason);
        $this->assertSame(403, $this->site->send('/')?->getStatusCode());
        $this->assertSame(['waf_honeypot'], array_column($this->site->events(), 'event_type'));
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::honeypotsConfirmedBy('crowdsec')));
    }

    public function testAFilledHoneypotWithAScoreHoldsItBack(): void
    {
        $this->site->askReportedIp(75);
        $this->fillHoneypot();

        $this->assertSame(FirewallTier::OneDay, $this->site->source()?->tier);
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::honeypotsConfirmedBy('reportedip')));
    }

    /** What another site makes a browser send says nothing about the person behind it. */
    public function testAHoneypotFilledFromAnotherSiteOrByASignedInPersonIsIgnored(): void
    {
        $this->site->askReportedIp(100);
        $this->fillHoneypot(identified: true);
        $this->site->server = ['HTTP_SEC_FETCH_SITE' => 'cross-site'];
        $this->fillHoneypot();

        $this->assertSame(0, $this->site->count(FirewallCounterRepository::HONEYPOTS));
        $this->assertSame([], $this->site->http->requests);
    }

    public function testAListNoLongerRefreshedSaysNothing(): void
    {
        $this->site->putOnTheList(FirewallHarness::VISITOR);
        $this->site->advance('+' . Blocklist::MAX_AGE_DAYS . ' days +1 minute');

        $this->assertNull($this->site->send('/.env'));
        $this->assertNull($this->site->source()?->isListed);
    }

    private function fillHoneypot(bool $identified = false): void
    {
        $firewall = $this->site->firewall();
        $firewall->intercept($this->site->request('/contact', method: 'POST'), $identified);
        $firewall->noteFilledHoneypot();
        $this->assertSame([], $this->site->http->requests, 'the answer leaves first');
        $firewall->recordOutcome(false, false);
    }
}
