<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Health\Security;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Maintenance\Health\Security\Advisory;
use Core\Maintenance\Health\Security\AdvisoryLookup;
use Core\Maintenance\Health\Security\ComponentAssessment;
use Core\Maintenance\Health\Security\ComponentFamily;
use Core\Maintenance\Health\Security\HostSecurityService;
use Core\Maintenance\Health\Security\HostSecurityStore;
use Core\Maintenance\Health\Security\ObservedComponent;
use Core\Maintenance\Health\Security\ReleaseBranch;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * One run of the check against synthetic sources: the cache, a failing
 * source, the NVD's request budget, and the snapshot it stores.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class HostSecurityServiceTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const PHP_CPE = 'cpe:2.3:a:php:php:8.4.1:*:*:*:*:*:*:*';

    private HostSecurityStore $store;
    private SettingService $settings;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->store = new HostSecurityStore($this->settings);
        $this->store->register();
    }

    public function testARunStoresADatedSnapshotThePageCanReadBack(): void
    {
        $source = $this->source([self::PHP_CPE => [new Advisory('CVE-2026-0001', 9.8, '3.1', 'nvd@nist.gov', 'u')]]);

        $snapshot = $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW);

        $this->assertTrue($snapshot->complete);
        $stored = (new HostSecurityStore(new SettingService(new SettingRepository($this->pdo))))->latest();
        $this->assertNotNull($stored);
        $this->assertSame(self::NOW, $stored->checkedAt);
        $this->assertSame(ComponentAssessment::STATE_VULNERABLE, $stored->find('php_web')?->state);
        $this->assertSame(['CVE-2026-0001'], $stored->find('php_web')?->highAdvisoryIds);
    }

    /** The web and the cron sharing a version are one request, not two. */
    public function testEachSourceIsAskedOncePerRunWhateverTheContexts(): void
    {
        $source = $this->source([]);

        $this->service($source)->refresh([$this->php('php_web', '8.4.1'), $this->php('php_cron', '8.4.1')], self::NOW);

        $this->assertSame(['php.net', 'nvd:' . self::PHP_CPE], $source->requests);
    }

    /**
     * A second run within the week is served from the cache — what lets the
     * one-minute continuation ask only for what is missing.
     */
    public function testAFreshCacheIsNotFetchedAgain(): void
    {
        $source = $this->source([]);
        $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW);
        $source->requests = [];

        $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW + 60);

        $this->assertSame([], $source->requests);
    }

    /**
     * The NVD without a key takes five requests per thirty seconds: a run
     * asks four, marks the rest pending and says it is incomplete.
     */
    public function testTheNvdIsAskedAtMostFourTimesAndTheRestWaitsForTheNextPass(): void
    {
        $source = $this->source([]);
        $components = [];
        foreach (['8.4.1', '8.4.2', '8.4.3', '8.4.4', '8.4.5', '8.4.6'] as $i => $version) {
            $components[] = $this->php($i % 2 === 0 ? 'php_web' : 'php_cron', $version);
        }

        $first = $this->service($source)->refresh($components, self::NOW);

        $this->assertCount(HostSecurityService::NVD_REQUESTS_PER_RUN, $source->nvdRequests());
        $this->assertFalse($first->complete);
        $this->assertContains(AdvisoryLookup::PENDING, array_map(static fn(ComponentAssessment $a): string => $a->advisoryStatus, $first->assessments));

        $source->requests = [];
        $second = $this->service($source)->refresh($components, self::NOW + 60);

        $this->assertCount(2, $source->nvdRequests(), 'only what the first pass left');
        $this->assertTrue($second->complete);
    }

    /**
     * Review of #1415: a NVD that keeps failing must not hold the run
     * « incomplete » for ever, which re-armed the task every minute. A
     * failed name is left alone for RETRY_AFTER_FAILURE_SECONDS, so each
     * name costs one attempt and the run completes; then it is tried again.
     */
    public function testAFailingNvdCostsEachNameOneAttemptAndTheRunStillCompletes(): void
    {
        $source = $this->source([]);
        $source->failing = ['nvd' => true];
        $components = [];
        foreach (['8.4.1', '8.4.2', '8.4.3', '8.4.4', '8.4.5', '8.4.6'] as $i => $version) {
            $components[] = $this->php($i % 2 === 0 ? 'php_web' : 'php_cron', $version);
        }

        $first = $this->service($source)->refresh($components, self::NOW);
        $this->assertCount(HostSecurityService::NVD_REQUESTS_PER_RUN, $source->nvdRequests());
        $this->assertFalse($first->complete);

        $source->requests = [];
        $second = $this->service($source)->refresh($components, self::NOW + 60);
        $this->assertCount(2, $source->nvdRequests(), 'the four that just failed are not asked again');
        $this->assertTrue($second->complete, 'nothing left pending: the task goes back to weekly');
        $this->assertContains(AdvisoryLookup::UNAVAILABLE, array_map(static fn(ComponentAssessment $a): string => $a->advisoryStatus, $second->assessments));

        $source->requests = [];
        $this->assertTrue($this->service($source)->refresh($components, self::NOW + 120)->complete);
        $this->assertSame([], $source->nvdRequests());

        $source->requests = [];
        $this->service($source)->refresh($components, self::NOW + HostSecurityService::RETRY_AFTER_FAILURE_SECONDS + 1);
        $this->assertCount(HostSecurityService::NVD_REQUESTS_PER_RUN, $source->nvdRequests(), 'retried once the period is over');
    }

    /**
     * A source that fails keeps its last answer, dated: a vulnerable
     * component stays vulnerable rather than turning « À jour ».
     */
    public function testAFailingSourceKeepsTheLastUsableAnswerDated(): void
    {
        $source = $this->source([self::PHP_CPE => [new Advisory('CVE-2026-0001', 9.8, '3.1', null, 'u')]]);
        $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW);
        $source->failing = ['php.net' => true, 'nvd' => true];

        $later = $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW + 7 * 86400);

        $php = $later->find('php_web');
        $this->assertSame(ComponentAssessment::STATE_VULNERABLE, $php?->state);
        $this->assertSame(AdvisoryLookup::STALE, $php->advisoryStatus);
        $this->assertSame(self::NOW, $php->advisoriesCheckedAt);
        $this->assertNotEmpty(array_filter($php->notes, static fn(string $n): bool => str_contains($n, 'n\'a pas répondu depuis')));
    }

    public function testASourceSilentForLongerThanAMonthIsNoLongerBelieved(): void
    {
        $source = $this->source([self::PHP_CPE => [new Advisory('CVE-2026-0001', 9.8, '3.1', null, 'u')]]);
        $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW);
        $source->failing = ['php.net' => true, 'nvd' => true];

        $later = $this->service($source)->refresh(
            [$this->php('php_web', '8.4.1')],
            self::NOW + HostSecurityService::MAX_STALE_SECONDS + 1
        );

        $this->assertSame(ComponentAssessment::STATE_UNVERIFIABLE, $later->find('php_web')?->state);
        $this->assertFalse($later->find('php_web')->conclusive, 'an unanswered source must not re-arm an alert');
    }

    /** What is kept per CPE name is capped, highest first; the total is still told. */
    public function testOnlyTheGravestAdvisoriesAreKeptAndTheRestCounted(): void
    {
        $many = [];
        for ($i = 1; $i <= 30; $i++) {
            $many[] = new Advisory(sprintf('CVE-2026-%04d', $i), $i / 3, '3.1', null, 'u');
        }

        $snapshot = $this->service($this->source([self::PHP_CPE => $many]))->refresh([$this->php('php_web', '8.4.1')], self::NOW);

        $php = $snapshot->find('php_web');
        $this->assertSame(30, $php?->advisoryCount);
        $this->assertSame('CVE-2026-0030', $php->advisories[0]->id);
        $this->assertCount(ComponentAssessment::DISPLAYED_ADVISORIES, $php->advisories);
        $this->assertCount(count(array_filter($many, static fn(Advisory $a): bool => $a->isHigh())), $php->highAdvisoryIds);
    }

    /**
     * Past the twenty advisories kept in detail, every identifier at
     * CVSS ≥ 7 is still kept — from the fetch AND from the cache — so a new
     * high advisory below the twentieth still grows the notified set
     * (review of #1415).
     */
    public function testEveryHighIdentifierSurvivesTheDetailCapAndTheCache(): void
    {
        $many = [];
        for ($i = 1; $i <= 30; $i++) {
            $many[] = new Advisory(sprintf('CVE-2026-%04d', $i), 8.0, '3.1', null, 'u');
        }
        $source = $this->source([self::PHP_CPE => $many]);

        $first = $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW);
        $second = $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW + 60);

        $this->assertCount(30, $first->find('php_web')?->highAdvisoryIds ?? []);
        $this->assertCount(30, $second->find('php_web')?->highAdvisoryIds ?? [], 'read back from the cache');
        $this->assertCount(1, $source->nvdRequests(), 'the second run was served from the cache');
    }

    /**
     * A cache that no longer fits its settings row keeps fewer details per
     * CPE rather than losing what the run fetched: the next run asks the NVD
     * nothing again and still knows every high identifier (review of #1415).
     */
    public function testACacheTooLargeForItsRowIsTrimmedNotLost(): void
    {
        $many = [];
        for ($i = 1; $i <= 20; $i++) {
            $many[] = new Advisory(sprintf('CVE-2026-%04d', $i), 9.0, '3.1', 'nvd@nist.gov', 'https://nvd.nist.gov/vuln/detail/CVE-2026-' . $i);
        }
        $source = $this->source([self::PHP_CPE => $many]);
        $small = new HostSecurityStore($this->settings, 2500);

        (new HostSecurityService($small, $source))->refresh([$this->php('php_web', '8.4.1')], self::NOW);
        $source->requests = [];
        $again = (new HostSecurityService($small, $source))->refresh([$this->php('php_web', '8.4.1')], self::NOW + 60);

        $this->assertNotSame([], $small->cache(), 'the cache was written');
        $this->assertSame([], $source->requests);
        $this->assertCount(20, $again->find('php_web')?->highAdvisoryIds ?? []);
    }

    /**
     * An unscored advisory sorts last and is the first the detail cap
     * drops; it must still keep the verdict open, from the fetch and from
     * the cache (review of #1415).
     */
    public function testAnUnscoredAdvisoryPastTheDetailCapStillKeepsTheVerdictOpen(): void
    {
        $many = [];
        for ($i = 1; $i <= HostSecurityService::KEPT_ADVISORIES; $i++) {
            $many[] = new Advisory(sprintf('CVE-2026-%04d', $i), 5.0, '3.1', null, 'u');
        }
        $many[] = new Advisory('CVE-2026-9999', null, null, null, 'u');
        $source = $this->source(['cpe:2.3:a:php:php:8.4.28:*:*:*:*:*:*:*' => $many]);
        $component = [$this->php('php_web', '8.4.28')];

        $fetched = $this->service($source)->refresh($component, self::NOW)->find('php_web');
        $cached = $this->service($source)->refresh($component, self::NOW + 60)->find('php_web');

        foreach ([$fetched, $cached] as $assessment) {
            $this->assertNotContains('CVE-2026-9999', array_map(static fn(Advisory $a): string => $a->id, $assessment?->advisories ?? []));
            $this->assertSame(ComponentAssessment::STATE_UNVERIFIABLE, $assessment?->state);
        }
        $this->assertCount(1, $source->nvdRequests(), 'the second verdict came from the cache');
    }

    /**
     * A snapshot too large for its row is trimmed, and the trimmed one —
     * the one the page will read — is what the alerts are run on (review
     * of #1415). One that cannot fit at all is a failure, never a silent skip.
     */
    public function testASnapshotTooLargeForItsRowIsTrimmedAndThatIsTheOneReturned(): void
    {
        $many = [];
        for ($i = 1; $i <= 10; $i++) {
            $many[] = new Advisory(sprintf('CVE-2026-%04d', $i), 9.0, '3.1', 'nvd@nist.gov', 'https://nvd.nist.gov/vuln/detail/CVE-2026-' . $i);
        }
        $component = [$this->php('php_web', '8.4.1')];
        $full = $this->service($this->source([self::PHP_CPE => $many]))->refresh($component, self::NOW);
        $fullBytes = strlen((string) json_encode($full->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $trimmedBytes = strlen((string) json_encode($full->trimmed(3, null)->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertLessThan($fullBytes, $trimmedBytes + 50);

        $settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        $small = new HostSecurityStore($settings, $trimmedBytes + 50);
        $small->register();
        $returned = (new HostSecurityService($small, $this->source([self::PHP_CPE => $many])))->refresh($component, self::NOW);

        $this->assertCount(3, $returned->find('php_web')?->advisories ?? []);
        $this->assertCount(10, $returned->find('php_web')?->highAdvisoryIds ?? [], 'the notified set is kept whole');
        $this->assertEquals($returned, $small->latest(), 'what the alerts read is what the page reads');

        $tiny = new HostSecurityStore($settings, 100);
        $thrown = null;
        try {
            (new HostSecurityService($tiny, $this->source([self::PHP_CPE => $many])))->refresh($component, self::NOW + 60);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        // A PHPUnit failure is itself a RuntimeException: the verdict is read
        // after the catch, never inside the try.
        $this->assertSame('The host security snapshot does not fit its settings row.', $thrown?->getMessage());
        $this->assertSame(self::NOW, $small->latest()?->checkedAt, 'the previous one is left as it was');
    }

    /** A version the host left is not kept in the cache. */
    public function testOnlyWhatTheInventoryNeedsIsCached(): void
    {
        $source = $this->source([]);
        $this->service($source)->refresh([$this->php('php_web', '8.4.1')], self::NOW);

        $this->service($source)->refresh([$this->php('php_web', '8.4.28')], self::NOW + 60);

        $this->assertSame(
            ['cpe:2.3:a:php:php:8.4.28:*:*:*:*:*:*:*'],
            array_keys($this->store->cache()['advisories'] ?? [])
        );
    }

    /**
     * Issue #1632: an early re-run asks a source only for what the cache
     * does not know at all. Six days and an hour have passed — every cached answer is
     * past FRESH_SECONDS, which a weekly run would fetch again — and the
     * cron's PHP has just been measured with another version: only its
     * advisories are asked for.
     */
    public function testAnEarlyRerunAsksOnlyForWhatTheCacheNeverHeldWhateverItsAge(): void
    {
        $this->service($this->source([]))->refresh([$this->php('php_web', '8.4.1')], self::NOW);
        $later = self::NOW + HostSecurityService::FRESH_SECONDS + 3600;

        $rerun = $this->source([]);
        $this->service($rerun)->refresh(
            [$this->php('php_web', '8.4.1'), $this->php('php_cron', '8.4.28')],
            $later,
            [],
            true
        );
        $this->assertSame(['nvd:cpe:2.3:a:php:php:8.4.28:*:*:*:*:*:*:*'], $rerun->requests);

        $weekly = $this->source([]);
        $this->service($weekly)->refresh([$this->php('php_web', '8.4.1')], $later + 60);
        $this->assertContains('php.net', $weekly->requests, 'a weekly run still refreshes what aged');
    }

    /**
     * An early re-run takes an answer older than FRESH_SECONDS from the
     * cache without asking its source: the line says it is old, dated, as
     * a failed source's answer does — never « OK » as if just fetched.
     */
    public function testAnEarlyRerunMarksAnAgedCachedAnswerAsStale(): void
    {
        $this->service($this->source([self::PHP_CPE => [new Advisory('CVE-2026-0001', 9.8, '3.1', null, 'u')]]))
            ->refresh([$this->php('php_web', '8.4.1')], self::NOW);

        $rerun = $this->source([]);
        $snapshot = $this->service($rerun)->refresh(
            [$this->php('php_web', '8.4.1')],
            self::NOW + HostSecurityService::FRESH_SECONDS + 3600,
            [],
            true
        );

        $this->assertSame([], $rerun->requests, 'nothing new to ask');
        $php = $snapshot->find('php_web');
        $this->assertSame(ComponentAssessment::STATE_VULNERABLE, $php?->state);
        $this->assertSame(AdvisoryLookup::STALE, $php->advisoryStatus);
        $this->assertSame(self::NOW, $php->advisoriesCheckedAt);
    }

    /** The moments a context was first found unmeasured travel with the snapshot. */
    public function testTheMeasurementGapsAreStoredWithTheSnapshot(): void
    {
        $this->service($this->source([]))->refresh([$this->php('php_web', '8.4.1')], self::NOW, ['cron' => self::NOW - 600]);

        $stored = (new HostSecurityStore(new SettingService(new SettingRepository($this->pdo))))->latest();
        $this->assertSame(['cron' => self::NOW - 600], $stored?->measurementGaps);
        $this->assertFalse($stored?->measurementOverdue('cron'));
        $this->assertFalse($stored?->measurementOverdue('web'));
    }

    /** @param array<string, list<Advisory>> $advisories */
    private function source(array $advisories): FakeReferenceSource
    {
        return new FakeReferenceSource(
            [new ReleaseBranch('8.4', '8.4.28', true, '2028-12-31')],
            [],
            $advisories
        );
    }

    private function service(FakeReferenceSource $source): HostSecurityService
    {
        return new HostSecurityService($this->store, $source);
    }

    private function php(string $subject, string $version): ObservedComponent
    {
        return new ObservedComponent($subject, ComponentFamily::PHP, ObservedComponent::PRESENT, $version, self::NOW);
    }
}
