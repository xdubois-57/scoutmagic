<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Service;

use Core\Attention\AttentionPoint;
use Modules\SosStaff\Api\PhoneProviderInterface;
use Modules\SosStaff\Service\LineCheckWatch;
use Modules\SosStaff\Service\ProviderConfigService;
use Modules\SosStaff\Service\SosAttentionProvider;
use Modules\SosStaff\Service\SosSettingsService;
use PHPUnit\Framework\TestCase;

/**
 * Issue #718 § C point 9, the telephony provider: not configured while the
 * module is on (attention), and the last redirect change failed (urgent) —
 * read from the stored outcome, never from the operator.
 */
class SosAttentionProviderTest extends TestCase
{
    /**
     * @param \Closure(SosSettingsService): void|null $configure more answers
     *        for the settings stub
     * @return AttentionPoint[]
     */
    private function points(
        ?PhoneProviderInterface $provider,
        ?\DateTimeImmutable $failedAt,
        ?\Closure $configure = null,
        bool $simulated = false
    ): array {
        $config = $this->createStub(ProviderConfigService::class);
        $config->method('getActiveProvider')->willReturn($provider);
        $config->method('isSimulatedProviderActive')->willReturn($simulated);
        $settings = $this->createStub(SosSettingsService::class);
        $settings->method('lastRedirectFailureAt')->willReturn($failedAt);
        if ($configure !== null) {
            $configure($settings);
        }
        // Somebody to call, unless the test said otherwise (the first
        // configuration of a stub wins).
        $settings->method('getDefaultNumber')->willReturn('+32470000099');

        return (new SosAttentionProvider($config, $settings))->collect(1);
    }

    public function testAConfiguredOperatorWhoseLastChangeWorkedRaisesNothing(): void
    {
        $this->assertSame([], $this->points($this->createStub(PhoneProviderInterface::class), null));
    }

    public function testASimulatedOperatorAlwaysRaisesAnAttentionPoint(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, simulated: true);

        self::assertCount(1, $points);
        self::assertStringContainsString('Opérateur simulé', $points[0]->title);
        self::assertStringContainsString("la vraie ligne n'est pas pilotée", $points[0]->why);
    }

    /**
     * Issue #1520: the duties nobody will hold, named with their dates —
     * urgent, and pointing at the month of the first one.
     */
    public function testUncoveredDutiesAreAnUrgentPointNamingTheMemberAndTheDate(): void
    {
        $points = $this->points(
            $this->createStub(PhoneProviderInterface::class),
            null,
            static function (SosSettingsService $settings): void {
                /** @var \PHPUnit\Framework\MockObject\Stub&SosSettingsService $settings */
                $settings->method('uncoveredDuties')->willReturn([
                    ['date' => '2026-12-20', 'member_id' => 7],
                    ['date' => '2026-12-21', 'member_id' => 8],
                ]);
                $settings->method('labelForMember')->willReturnCallback(
                    static fn(int $memberId): ?string => $memberId === 7 ? 'Baloo Dupont' : null
                );
            }
        );

        self::assertCount(1, $points);
        self::assertSame('2 gardes SOS ne sont pas assurées', $points[0]->title);
        self::assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        self::assertStringContainsString('20/12/2026 : Baloo Dupont', $points[0]->why);
        self::assertStringContainsString("21/12/2026 : un membre qui n'est plus inscrit cette année", $points[0]->why);
        self::assertSame('/admin/sos/planning?month=2026-12', $points[0]->actionUrl);
    }

    /**
     * Issue #1520: the scheduler stopped — no change of duty is applied any
     * more. Urgent, with the date of the last check.
     */
    public function testStoppedChecksAreAnUrgentPointWithTheLastCheck(): void
    {
        $config = $this->createStub(ProviderConfigService::class);
        $config->method('getActiveProvider')->willReturn($this->createStub(PhoneProviderInterface::class));
        $settings = $this->createStub(SosSettingsService::class);
        $settings->method('lastLineCheckAt')->willReturn(new \DateTimeImmutable('2026-12-14 06:00:00'));
        $settings->method('getDefaultNumber')->willReturn('+32470000099');
        $watch = new LineCheckWatch($settings, null, static fn() => new \DateTimeImmutable('2026-12-14 12:00:00'));

        $points = (new SosAttentionProvider($config, $settings, $watch))->collect(1);

        self::assertCount(1, $points);
        self::assertSame("Le numéro SOS n'est plus contrôlé automatiquement", $points[0]->title);
        self::assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        self::assertStringContainsString('14/12/2026 à 06:00', $points[0]->why);
        self::assertStringContainsString('les changements de garde ne sont plus appliqués', $points[0]->why);
        self::assertSame('/admin/sos', $points[0]->actionUrl);

        $settingsFresh = $this->createStub(SosSettingsService::class);
        $settingsFresh->method('lastLineCheckAt')->willReturn(new \DateTimeImmutable('2026-12-14 11:00:00'));
        $settingsFresh->method('getDefaultNumber')->willReturn('+32470000099');
        $fresh = new LineCheckWatch($settingsFresh, null, static fn() => new \DateTimeImmutable('2026-12-14 12:00:00'));
        self::assertSame([], (new SosAttentionProvider($config, $settingsFresh, $fresh))->collect(1));
    }

    /** Issue #1520: the changeover hour stored is no hour, the default stands in. */
    public function testAStoredHourThatIsNoHourIsAnAttentionPoint(): void
    {
        $points = $this->points(
            $this->createStub(PhoneProviderInterface::class),
            null,
            static function (SosSettingsService $settings): void {
                /** @var \PHPUnit\Framework\MockObject\Stub&SosSettingsService $settings */
                $settings->method('invalidStoredTransitionHour')->willReturn('10h');
            }
        );

        self::assertCount(1, $points);
        self::assertSame("L'heure de changement de garde enregistrée n'est pas une heure", $points[0]->title);
        self::assertSame(AttentionPoint::SEVERITY_ATTENTION, $points[0]->severity);
        self::assertStringContainsString('changent à 10:00', $points[0]->why);
        self::assertSame('/admin/sos/reglages', $points[0]->actionUrl);
    }

    public function testNoOperatorIsAnAttentionPoint(): void
    {
        $points = $this->points(null, null);

        $this->assertCount(1, $points);
        $this->assertSame("Aucun opérateur téléphonique n'est configuré pour le numéro SOS", $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_ATTENTION, $points[0]->severity);
        $this->assertSame('/config/sos', $points[0]->actionUrl);
    }

    /** Not configured says it once: the failure it causes is the same fact. */
    public function testNoOperatorHidesTheFailureItCauses(): void
    {
        $points = $this->points(null, new \DateTimeImmutable('2026-10-18 10:00:00'));

        $this->assertCount(1, $points);
        $this->assertSame(AttentionPoint::SEVERITY_ATTENTION, $points[0]->severity);
    }

    public function testAFailedRedirectIsUrgent(): void
    {
        $points = $this->points(
            $this->createStub(PhoneProviderInterface::class),
            new \DateTimeImmutable('2026-10-18 10:00:00')
        );

        $this->assertCount(1, $points);
        $this->assertSame('Le dernier changement de redirection du numéro SOS a échoué', $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        $this->assertStringContainsString('Le 18/10/2026 à 10:00', $points[0]->why);
        $this->assertSame('/admin/sos', $points[0]->actionUrl);
    }

    /**
     * Issue #1125: a chosen default number that no longer holds says who was
     * chosen and who the line uses instead.
     */
    public function testAStaleDefaultNumberNamesTheChoiceAndTheFallback(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('staleDefaultNumberMemberId')->willReturn(7);
            $settings->method('resolveDefaultNumberMemberId')->willReturn(8);
            $settings->method('labelForMember')->willReturnCallback(
                static fn(int $id): string => $id === 7 ? 'Baloo (Paul Martin)' : 'Akela (Jean Dupont)'
            );
        });

        $this->assertCount(1, $points);
        $this->assertSame("Le numéro par défaut choisi pour le numéro SOS n'est plus valable", $points[0]->title);
        $this->assertStringContainsString('Baloo (Paul Martin)', $points[0]->why);
        $this->assertStringContainsString('Akela (Jean Dupont)', $points[0]->why);
        $this->assertSame(AttentionPoint::SEVERITY_ATTENTION, $points[0]->severity);
        $this->assertSame('/admin/sos/reglages', $points[0]->actionUrl);
    }

    /**
     * Issue #2039: no Staff d'U GSM the line could be sent to, so neither a
     * duty nor the default number can take the calls. Urgent, whatever the
     * last check stored, and gone as soon as the roster has one again.
     */
    public function testNoDestinationAtAllIsUrgentForAsLongAsTheRosterHasNone(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('getDefaultNumber')->willReturn(null);
        });

        $this->assertCount(1, $points);
        $this->assertSame("Le numéro SOS n'a aucun destinataire", $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        $this->assertStringContainsString('ni une garde ni le numéro par défaut', $points[0]->why);
        $this->assertSame('/admin/sos', $points[0]->actionUrl);

        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('noDestinationSince')->willReturn(new \DateTimeImmutable('2026-12-01 10:00:00'));
        });
        $this->assertSame([], $points, 'a destination exists: the stored episode alone raises nothing');
    }

    /** A stale choice with nobody to fall back on is that same fact: said once, urgently. */
    public function testAStaleDefaultNumberWithNoFallbackIsTheNoDestinationPoint(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('getDefaultNumber')->willReturn(null);
            $settings->method('staleDefaultNumberMemberId')->willReturn(7);
            $settings->method('resolveDefaultNumberMemberId')->willReturn(null);
        });

        $this->assertCount(1, $points);
        $this->assertSame("Le numéro SOS n'a aucun destinataire", $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
    }

    /**
     * Issue #1260: the person on duty cannot be reached on their Desk GSM, so
     * the calls go to the default number. The line itself is right — the
     * point stays URGENT regardless, because nobody has the duty phone that
     * was planned, and it names the member and never the number.
     */
    public function testAnUnreachablePersonOnDutyIsUrgentAndNamedWithoutTheirNumber(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('unreachablePlannedMemberId')->willReturn(3);
            $settings->method('labelForMember')->willReturn('Baloo (Paul Martin)');
        });

        $this->assertCount(1, $points);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        $this->assertStringContainsString('Baloo (Paul Martin)', $points[0]->why);
        $this->assertStringContainsString('numéro par défaut', $points[0]->why);
        $this->assertSame('/admin/sos', $points[0]->actionUrl);
    }

    public function testNoUnreachablePersonRaisesNothingOfTheKind(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('unreachablePlannedMemberId')->willReturn(null);
        });

        $this->assertSame([], $points);
    }

    public function testUnusableGsmsAreNamed(): void
    {
        $points = $this->points($this->createStub(PhoneProviderInterface::class), null, function ($settings): void {
            $settings->method('getStaffWithUnusableMobile')->willReturn([
                ['member_id' => 3, 'label' => 'Baloo (Paul Martin)'],
                ['member_id' => 4, 'label' => 'Bagheera (Anne Leroy)'],
            ]);
        });

        $this->assertCount(1, $points);
        $this->assertSame("2 GSM du Staff d'U ne sont pas des numéros de téléphone valides", $points[0]->title);
        $this->assertStringContainsString('Baloo (Paul Martin), Bagheera (Anne Leroy)', $points[0]->why);
        $this->assertSame(AttentionPoint::SEVERITY_ATTENTION, $points[0]->severity);
    }

    /**
     * Review of #1194: with a stale default and a failed redirection, the
     * default-number point states the planned configuration only — the
     * failure point says where the line may really be.
     */
    public function testAStaleDefaultNeverClaimsWhereTheCallsArriveNow(): void
    {
        $points = $this->points(
            $this->createStub(PhoneProviderInterface::class),
            new \DateTimeImmutable('2026-10-18 10:00:00'),
            function ($settings): void {
                $settings->method('staleDefaultNumberMemberId')->willReturn(7);
                $settings->method('resolveDefaultNumberMemberId')->willReturn(8);
                $settings->method('labelForMember')->willReturn('Akela (Jean Dupont)');
            }
        );

        $this->assertCount(2, $points);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        $this->assertStringContainsString('est désormais prévue vers', $points[1]->why);
        $this->assertStringNotContainsString('arrivent', $points[1]->why);
    }
}
