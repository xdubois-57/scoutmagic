<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Config\AppClock;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\EncryptionService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * What a ticked box stands for (chantier RGPD #1672, IT-06): the version
 * the form showed when it names an archived one, the version in force for
 * anything else — and never an exception that would cost a sign-in.
 */
#[Group('database')]
final class PrivacyPolicyServiceTest extends TestCase
{
    private const NOTICE = '<h2>Protection des données</h2><p>La notice.</p>';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private PrivacyPolicyVersionRepository $versions;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->versions = new PrivacyPolicyVersionRepository($this->pdo);
    }

    public function testAStaleVersionTheFormShowedIsTheOneRecorded(): void
    {
        $stale = PrivacyPolicyVersion::of('<p>Avant</p>', new \DateTimeImmutable('2025-01-01', AppClock::zone()));
        $this->versions->insert($stale);
        $service = $this->service();

        $this->assertSame($stale->version, $service->acknowledgedVersion($stale->version));
        $this->assertNotSame($stale->version, $service->current()->version);
    }

    /** @return array<string, array{?string}> */
    public static function versionsThatNameNothing(): array
    {
        return [
            'nothing' => [null],
            'a form from before IT-06' => ['1'],
            'well formed, never archived' => ['ffffffffffff'],
            'upper case' => ['FFFFFFFFFFFF'],
            'an injection' => ["' OR 1=1 --"],
        ];
    }

    #[DataProvider('versionsThatNameNothing')]
    public function testAnythingElseStandsForTheVersionInForce(?string $shown): void
    {
        $service = $this->service();

        $this->assertSame($service->current()->version, $service->acknowledgedVersion($shown));
    }

    public function testFindRefusesWhatIsNotAVersionNameWithoutAsking(): void
    {
        $versions = $this->createMock(PrivacyPolicyVersionRepository::class);
        $versions->expects($this->never())->method('find');

        $this->assertNull($this->service($versions)->find('../../etc'));
        $this->assertNull($this->service($versions)->find(''));
    }

    public function testAnUnreadableArchiveGivesNoVersionRatherThanAnError(): void
    {
        $versions = $this->createStub(PrivacyPolicyVersionRepository::class);
        $versions->method('findByHash')->willThrowException(new \PDOException('gone'));
        $versions->method('find')->willThrowException(new \PDOException('gone'));
        $service = $this->service($versions);

        $this->assertNull($service->acknowledgedVersion('0123456789ab'));

        $service->acknowledge(1, 'parent@example.org', null);
        $this->assertSame(0, $this->acknowledgementCount(), 'Nothing recorded, nothing thrown.');
    }

    public function testAnAcknowledgementIsRecordedUnderTheNormalisedAddress(): void
    {
        $service = $this->service();

        $service->acknowledge(null, '  Parent@Example.ORG ', null);
        $service->acknowledge(null, '   ', null);

        $this->assertSame(1, $this->acknowledgementCount(), 'A blank address records nothing.');
        $latest = (new PolicyAcknowledgementRepository($this->pdo, $this->encryption))
            ->latestForAddresses(['parent@example.org']);
        $this->assertSame($service->current()->version, $latest['parent@example.org']['version']);
    }

    public function testTheVersionInForceIsReadOncePerRequest(): void
    {
        $versions = $this->createMock(PrivacyPolicyVersionRepository::class);
        $versions->expects($this->once())->method('findByHash')
            ->willReturn(PrivacyPolicyVersion::of(self::NOTICE, new \DateTimeImmutable('2026-01-01')));
        $service = $this->service($versions);

        $this->assertSame($service->current(), $service->current());
    }

    /**
     * A journal that cannot be written after the version is committed
     * (review of #1708) must not take the page and the sign-in down: the
     * version is served, the box records it, and the next read finds it.
     */
    public function testAJournalThatCannotBeWrittenLeavesTheVersionServed(): void
    {
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \PDOException('event_log is gone'));
        $service = $this->service(journal: $journal);
        $log = (string) tempnam(sys_get_temp_dir(), 'policy-log');
        $previous = ini_set('error_log', $log);
        try {
            $current = $service->current();
            $service->acknowledge(null, 'parent@example.org', null);
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertStringContainsString(
            'privacy policy version ' . $current->version . ' archived without its journal line',
            (string) file_get_contents($log)
        );
        @unlink($log);
        $this->assertNotNull($this->versions->find($current->version));
        $this->assertSame(1, $this->acknowledgementCount());
        $this->assertSame($current->version, $this->service()->current()->version);
    }

    /**
     * The version in force is remembered for the daily purge, which cannot
     * render the live notice: the version found, an older one that came back
     * into force included — it is then not the version archived last.
     */
    public function testTheVersionInForceIsRememberedForThePurge(): void
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(PrivacyPolicyService::IN_FORCE_SETTING, '', 'text', 'x', 'x', null, '^[0-9a-f]{12}$', null, false);
        $back = PrivacyPolicyVersion::of(self::NOTICE, new \DateTimeImmutable('2020-01-01', AppClock::zone()));
        $this->versions->insert($back);
        $this->versions->insert(PrivacyPolicyVersion::of('<p>Entre-temps</p>', new \DateTimeImmutable('2021-01-01', AppClock::zone())));

        $this->service(settings: $settings)->current();

        $settings->clearCache();
        $this->assertSame($back->version, $settings->get(PrivacyPolicyService::IN_FORCE_SETTING));
    }

    private function service(
        ?PrivacyPolicyVersionRepository $versions = null,
        ?JournalService $journal = null,
        ?SettingService $settings = null
    ): PrivacyPolicyService {
        if ($settings === null) {
            $settings = $this->createStub(SettingService::class);
            $settings->method('get')->willReturn('default');
        }
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn(self::NOTICE);

        return new PrivacyPolicyService(
            $settings,
            new EditableContentService(new EditableContentRepository($this->pdo)),
            $content,
            $versions ?? $this->versions,
            new PolicyAcknowledgementRepository($this->pdo, $this->encryption),
            $journal
        );
    }

    private function acknowledgementCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_policy_acknowledgements')->fetchColumn();
    }
}
