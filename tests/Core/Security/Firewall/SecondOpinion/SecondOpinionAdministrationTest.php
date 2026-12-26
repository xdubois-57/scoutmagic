<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall\SecondOpinion;

use Core\Security\Firewall\SecondOpinion\AbuseIpDbService;
use Core\Security\Firewall\SecondOpinion\BlocklistDownload;
use Core\Security\Firewall\SecondOpinion\CredentialRepository;
use Core\Security\Firewall\SecondOpinion\CrowdSecAccess;
use Core\Security\Firewall\SecondOpinion\DownloadOutcome;
use Core\Security\Firewall\SecondOpinion\ReputationProblem;
use Core\Security\Firewall\SecondOpinion\ReputationService;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\Firewall\SecondOpinion\SecondOpinionAdministration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Security\Firewall\FirewallHarness;
use Tests\DatabaseTestHelper;

/** What the « Second avis » card will call (#2108). No request ever leaves the machine. */
#[Group('database')]
final class SecondOpinionAdministrationTest extends TestCase
{
    private const URL = 'https://admin.api.crowdsec.net/v1/integrations/00000000-test/content';

    private FirewallHarness $site;
    private SecondOpinionAdministration $admin;

    protected function setUp(): void
    {
        $this->site = new FirewallHarness(DatabaseTestHelper::createTestDatabase());
        $this->admin = $this->site->secondOpinion()->administration();
    }

    public function testNothingIsConfiguredAtFirst(): void
    {
        $list = $this->admin->blocklistStatus();
        $this->assertFalse($list->isConfigured);
        $this->assertNull($list->updatedAt);
        $this->assertNull($list->lastOutcome);
        $reputation = $this->admin->reputationStatus($this->site->now);
        $this->assertNull($reputation->service);
        $this->assertFalse($reputation->hasKey);
        $this->assertSame(75, $reputation->threshold);
        $this->assertNull($this->admin->refreshBlocklist($this->site->now));
        $this->assertNull($this->admin->testKey($this->admin->reputationServices()[0], $this->site->now));
        $this->assertFalse($this->site->secondOpinion()->secondOpinion()->isConfigured());
        $this->assertSame([], $this->site->http->requests);
    }

    public function testSavingTheCrowdSecAccessDownloadsTheList(): void
    {
        $this->site->http->answer(200, "192.0.2.1\n198.51.100.0/24\r\n2001:db8::/48\n# a comment\n\n");

        $this->assertSame(DownloadOutcome::Updated, $this->admin->saveCrowdSec($this->access(), $this->site->now));

        $status = $this->admin->blocklistStatus();
        $this->assertTrue($status->isConfigured);
        $this->assertSame(3, $status->entries);
        $this->assertSame($this->site->now->getTimestamp(), $status->updatedAt?->getTimestamp());
        $this->assertSame(DownloadOutcome::Updated, $status->lastOutcome);
        $this->assertTrue($this->site->blocklist()->contains('198.51.100.40', $this->site->now));
        $request = $this->site->http->requests[0];
        $this->assertSame(self::URL, $request['url']);
        $this->assertContains('Authorization: Basic ' . base64_encode('visiteur:mot-de-passe'), $request['headers']);
        $this->assertStringNotContainsString('mot-de-passe', $this->journal());
    }

    /** @return iterable<string, array{int|null, string, DownloadOutcome}> */
    public static function failures(): iterable
    {
        yield 'once a day only' => [429, '', DownloadOutcome::AlreadyToday];
        yield 'refused' => [401, '', DownloadOutcome::Refused];
        yield 'an error' => [500, '', DownloadOutcome::Unavailable];
        yield 'moved elsewhere: the password does not follow' => [302, '', DownloadOutcome::Unavailable];
        yield 'nothing' => [null, '', DownloadOutcome::Unavailable];
        yield 'an empty list' => [200, "\n", DownloadOutcome::EmptyList];
        yield 'a page, not a list' => [200, "<html>\n<p>Oops</p>\n192.0.2.4\n</html>", DownloadOutcome::Unavailable];
        yield 'everybody' => [200, "0.0.0.0/0\n::/0\n::/16\n2000::/3", DownloadOutcome::EmptyList];
    }

    #[DataProvider('failures')]
    public function testWhateverFailsTheOldListIsKept(?int $status, string $body, DownloadOutcome $expected): void
    {
        $this->site->http->answer(200, '192.0.2.1');
        $this->admin->saveCrowdSec($this->access(), $this->site->now);
        $status === null ? $this->site->http->timeOut() : $this->site->http->answer($status, $body);
        $later = $this->site->now->modify('+1 day');

        $this->assertSame($expected, $this->admin->refreshBlocklist($later));

        $this->assertTrue($this->site->blocklist()->contains('192.0.2.1', $later));
        $state = $this->admin->blocklistStatus();
        $this->assertSame($expected, $state->lastOutcome);
        $this->assertSame($later->getTimestamp(), $state->lastAttemptAt?->getTimestamp());
        $this->assertSame($this->site->now->getTimestamp(), $state->updatedAt?->getTimestamp());
    }

    public function testAListCutAtTheCapLosesItsLastLineOnly(): void
    {
        // What the cap leaves of 203.0.113.99: another address altogether.
        $body = "198.51.100.1\n203.0.113.9";
        $body = str_repeat("\n", BlocklistDownload::MAX_BYTES - strlen($body)) . $body;
        $this->site->http->answer(200, $body);

        $this->assertSame(DownloadOutcome::Updated, $this->admin->saveCrowdSec($this->access(), $this->site->now));
        $this->assertTrue($this->site->blocklist()->contains('198.51.100.1', $this->site->now));
        $this->assertFalse($this->site->blocklist()->contains('203.0.113.9', $this->site->now));
    }

    public function testARefusedAccessIsNotKeptAndAnotherFailureIs(): void
    {
        $this->site->http->answer(401, '');
        $this->admin->saveCrowdSec($this->access(), $this->site->now);
        $this->assertFalse($this->admin->blocklistStatus()->isConfigured);
        $this->site->http->answer(429, '');
        $this->admin->saveCrowdSec($this->access(), $this->site->now);
        $this->assertTrue($this->admin->blocklistStatus()->isConfigured);
    }

    public function testRemovingTheAccessRemovesTheList(): void
    {
        $this->site->http->answer(200, '192.0.2.1');
        $this->admin->saveCrowdSec($this->access(), $this->site->now);
        $this->assertTrue($this->admin->removeCrowdSec());

        $status = $this->admin->blocklistStatus();
        $this->assertFalse($status->isConfigured);
        $this->assertNull($status->updatedAt);
        $this->assertNull($status->lastOutcome);
        $this->assertNull($this->site->blocklist()->contains('192.0.2.1', $this->site->now));
    }

    /** @return iterable<string, array{\Closure(self): void, bool}> */
    public static function changesWhileTheListIsOnItsWay(): iterable
    {
        yield 'removed' => [static fn(self $test) => $test->admin->removeCrowdSec(), false];
        yield 'replaced by another' => [static function (self $test): void {
            $test->site->http->answer(200, '192.0.2.77');
            $other = CrowdSecAccess::of(self::URL, 'un-autre', 'mot-de-passe');
            self::assertNotNull($other);
            $test->admin->saveCrowdSec($other, $test->site->now);
        }, true];
    }

    /** @param \Closure(self): void $change */
    #[DataProvider('changesWhileTheListIsOnItsWay')]
    public function testAListThatComesAfterItsAccessWentIsThrownAway(\Closure $change, bool $hasAnother): void
    {
        $this->site->http->answer(200, '192.0.2.1');
        $this->admin->saveCrowdSec($this->access(), $this->site->now);
        $this->site->http->meanwhile = function () use ($change): void {
            $this->site->http->meanwhile = null;
            $change($this);
            $this->site->http->answer(200, '192.0.2.1');
        };

        $this->assertNull($this->admin->refreshBlocklist($this->site->now));

        $list = $this->site->blocklist();
        $this->assertSame($hasAnother, $list->contains('192.0.2.77', $this->site->now) ?? false);
        $this->assertNotTrue($list->contains('192.0.2.1', $this->site->now));
        $this->assertSame($hasAnother, $this->admin->blocklistStatus()->lastOutcome !== null);
    }

    public function testAListWhoseAccessCannotBeSavedIsNotPutInPlace(): void
    {
        $this->site->http->answer(200, '192.0.2.1');
        $this->site->pdo->exec(
            "CREATE TRIGGER journal_down BEFORE INSERT ON event_log BEGIN SELECT RAISE(ABORT, 'journal down'); END"
        );
        try {
            $this->admin->saveCrowdSec($this->access(), $this->site->now);
            $this->fail('It went through.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('journal down', $e->getMessage());
        }

        $this->assertNull($this->site->blocklist()->header());
        $this->assertFalse($this->admin->blocklistStatus()->isConfigured);
    }

    /** The password is sent there: only CrowdSec's own address will do. */
    public function testOnlyAnIntegrationsOwnAddressIsAccepted(): void
    {
        $this->assertNotNull(CrowdSecAccess::of(' ' . self::URL . ' ', 'visiteur', 'x'));
        foreach ([
            'http://admin.api.crowdsec.net/v1/integrations/a/content',
            'https://admin.api.crowdsec.net.example.org/v1/integrations/a/content',
            'https://example.org/https://admin.api.crowdsec.net/v1/integrations/a/content',
            'https://admin.api.crowdsec.net@example.org/v1/integrations/a/content',
            'https://admin.api.crowdsec.net/v1/integrations/../x/content',
            'https://admin.api.crowdsec.net/v1/integrations/a/content?x=1',
            '',
        ] as $url) {
            $this->assertNull(CrowdSecAccess::of($url, 'visiteur', 'x'), $url);
        }
        $this->assertNull(CrowdSecAccess::of(self::URL, '', 'x'));
        $this->assertNull(CrowdSecAccess::of(self::URL, 'visiteur', ''));
        $this->assertNull(CrowdSecAccess::of(self::URL, 'a:b', 'x'));
        $this->assertNull(CrowdSecAccess::fromJson('not json'));
    }

    public function testReportedIpIsProposedFirst(): void
    {
        $this->assertSame(['ReportedIP', 'AbuseIPDB'], array_map(
            static fn(ReputationService $service): string => $service->label(),
            $this->admin->reputationServices()
        ));
    }

    public function testSavingAReportedIpKeyChecksItForFreeAndChoosesTheService(): void
    {
        $this->site->http->answer(200, '{"data":{"valid":true}}');
        $reply = $this->admin->saveKey($this->admin->reputationServices()[0], 'clef', $this->site->now);

        $this->assertNull($reply->problem);
        $status = $this->admin->reputationStatus($this->site->now);
        $this->assertSame('reportedip', $status->service?->id());
        $this->assertTrue($status->hasKey);
        $this->assertSame(0, $status->lookupsToday);
        $request = $this->site->http->requests[0];
        $this->assertSame('https://reportedip.com/wp-json/reportedip/v2/verify-key', $request['url']);
        $this->assertContains('X-Key: clef', $request['headers']);
        $this->assertStringNotContainsString('"clef"', $this->journal());
    }

    /** AbuseIPDB has no such free endpoint: the test is a lookup, of no visitor, and it is counted. */
    public function testTestingAnAbuseIpDbKeyIsOneLookupOfALoopbackAddress(): void
    {
        $this->site->http->answer(200, '{"data":{"abuseConfidenceScore":0}}');
        $this->admin->saveKey($this->admin->reputationServices()[1], 'clef', $this->site->now);
        $this->admin->testKey($this->admin->reputationServices()[1], $this->site->now);

        $this->assertSame(2, $this->admin->reputationStatus($this->site->now)->lookupsToday);
        $this->assertSame(
            'https://api.abuseipdb.com/api/v2/check?ipAddress=127.0.0.1',
            $this->site->http->requests[0]['url']
        );
        $this->assertContains('Key: clef', $this->site->http->requests[0]['headers']);
    }

    public function testATestThatCostsALookupIsHeldToTheDaysQuota(): void
    {
        [$reportedIp, $abuseIpDb] = $this->admin->reputationServices();
        foreach ([$reportedIp, $abuseIpDb] as $service) {
            $this->site->pdo->prepare('INSERT INTO firewall_daily_counts (count_date, counter, total) VALUES (?, ?, ?)')
                ->execute([
                    SecondOpinion::quotaDay($this->site->now)->format('Y-m-d'),
                    SecondOpinion::quotaCounter($service->id()),
                    1000,
                ]);
        }

        $reply = $this->admin->saveKey($abuseIpDb, 'clef', $this->site->now);
        $this->assertSame(ReputationProblem::RateLimited, $reply->problem);
        $this->assertTrue($this->admin->reputationStatus($this->site->now)->hasKey, 'not refused, only not checked');
        $this->assertSame(
            ReputationProblem::RateLimited,
            $this->admin->testKey($abuseIpDb, $this->site->now)?->problem
        );
        $this->assertSame([], $this->site->http->requests);

        $this->site->http->answer(200, '{"data":{"valid":true}}');
        $this->assertNull($this->admin->saveKey($reportedIp, 'clef', $this->site->now)->problem, 'its test is free');
    }

    public function testBothServicesGiveTheirScoreThroughTheSameInterface(): void
    {
        $this->site->http->answer(200, '{"data":{"abuseConfidenceScore":83,"abuseConfidencePercentage":83}}');
        foreach ($this->admin->reputationServices() as $service) {
            $this->assertSame(83, $service->score('2001:db8::1', 'clef')->score, $service->label());
            $this->assertSame(1000, $service->dailyQuota());
        }
        $this->assertSame(
            'https://api.abuseipdb.com/api/v2/check?ipAddress=2001%3Adb8%3A%3A1',
            $this->site->http->requests[1]['url']
        );
    }

    public function testAFractionIsRoundedDown(): void
    {
        $this->site->http->answer(200, '{"data":{"abuseConfidencePercentage":99.9}}');
        $this->assertSame(99, $this->admin->reputationServices()[0]->score('192.0.2.1', 'clef')->score);
    }

    public function testARefusedKeyIsNotKeptNorOneThatWouldBreakTheHeader(): void
    {
        $service = $this->admin->reputationServices()[0];
        $this->site->http->answer(200, '{"data":{"valid":false}}');
        $this->assertSame(
            ReputationProblem::KeyRefused,
            $this->admin->saveKey($service, 'clef', $this->site->now)->problem
        );
        $this->assertSame(
            ReputationProblem::KeyRefused,
            $this->admin->saveKey($service, "clef\r\nHost: example.org", $this->site->now)->problem
        );
        $this->assertCount(1, $this->site->http->requests);
        $this->assertNull($this->admin->reputationStatus($this->site->now)->service);

        $this->site->http->timeOut();
        $this->admin->saveKey($service, 'clef', $this->site->now);
        $this->assertTrue($this->admin->reputationStatus($this->site->now)->hasKey, 'an outage says nothing of a key');
    }

    public function testAPauseIsShownAndASuccessfulTestEndsIt(): void
    {
        $this->site->askReportedIp(0);
        $this->site->http->answer(401, '{}');
        $this->site->send('/.env');
        $this->assertSame(
            ReputationProblem::KeyRefused,
            $this->admin->reputationStatus($this->site->now)->problem
        );
        $this->assertSame(1, $this->admin->reputationStatus($this->site->now)->lookupsToday);

        $this->site->http->answer(200, '{"data":{"valid":true}}');
        $this->admin->testKey($this->admin->reputationServices()[0], $this->site->now);
        $this->assertNull($this->admin->reputationStatus($this->site->now)->problem);
    }

    public function testChoosingAnotherServiceKeepsTheKeyAndRemovingForgetsIt(): void
    {
        $this->site->askReportedIp(0);
        [$reportedIp, $abuseIpDb] = $this->admin->reputationServices();
        $this->admin->chooseService($abuseIpDb);
        $this->assertFalse($this->admin->reputationStatus($this->site->now)->hasKey);
        $this->assertNull($this->site->secondOpinion()->chosenReputationService(), 'no key: nobody is sent anything');
        $this->admin->chooseService(null);
        $this->assertNull($this->admin->reputationStatus($this->site->now)->service);
        $this->admin->chooseService($reportedIp);
        $this->assertTrue($this->admin->reputationStatus($this->site->now)->hasKey);

        $this->admin->removeKey($reportedIp);
        $this->assertFalse($this->admin->reputationStatus($this->site->now)->hasKey);
        $credentials = new CredentialRepository($this->site->pdo, $this->site->encryption);
        $this->assertFalse($credentials->has('reportedip'));
        $this->assertFalse($credentials->has(AbuseIpDbService::ID));
    }

    public function testTheThresholdIsHeldToItsRange(): void
    {
        foreach ([24 => false, 25 => true, 100 => true, 101 => false] as $value => $isAccepted) {
            $this->assertSame($isAccepted, $this->admin->setThreshold($value), (string) $value);
        }
        $this->assertSame(100, $this->admin->reputationStatus($this->site->now)->threshold);
    }

    private function access(): CrowdSecAccess
    {
        $access = CrowdSecAccess::of(self::URL, 'visiteur', 'mot-de-passe');
        self::assertNotNull($access);

        return $access;
    }

    private function journal(): string
    {
        return (string) json_encode($this->site->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));
    }
}
