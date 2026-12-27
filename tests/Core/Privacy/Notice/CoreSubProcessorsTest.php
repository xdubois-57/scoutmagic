<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Notice;

use Core\Module\SubProcessorView;
use Core\Privacy\Notice\CoreSubProcessors;
use Core\Security\Firewall\SecondOpinion\AbuseIpDbService;
use Core\Security\Firewall\SecondOpinion\ReportedIpService;
use Core\Security\Firewall\SecondOpinion\ReputationService;
use Core\Storage\Location\Config\GoogleDriveLocationConfig;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\Config\LocationConfig;
use Core\Storage\Location\Config\ObjectStorageLocationConfig;
use PHPUnit\Framework\TestCase;
use Tests\Core\Security\Firewall\FakeHttpClient;

/**
 * The sub-processors core engages itself (chantier RGPD, IT-05): the host,
 * each mail relay, the remote backup copy — named so the notice's list of
 * recipients and its paragraph on transfers say what the site really uses.
 */
final class CoreSubProcessorsTest extends TestCase
{
    public function testTheHostIsAlwaysNamedAndPresumedInEurope(): void
    {
        $views = $this->processors([], null);

        $this->assertCount(1, $views);
        $this->assertSame(SubProcessorView::CATEGORY_HOSTING, $views[0]->category);
        $this->assertSame('L\'hébergeur du site', $views[0]->name);
        $this->assertFalse($views[0]->transfersOutsideEea);
    }

    /**
     * A relay is named by its host — its name is free text an administrator
     * typed, and may be a person's — once per host.
     */
    public function testEachRelayIsNamedOnceByItsHost(): void
    {
        $views = $this->ofCategory(
            $this->processors(['smtp-relay.brevo.com', 'SMTP-relay.brevo.com ', '', 'smtp.example.org'], null),
            SubProcessorView::CATEGORY_MAIL_RELAY
        );

        $this->assertSame(
            ['Relais d\'envoi smtp-relay.brevo.com', 'Relais d\'envoi smtp.example.org'],
            array_map(static fn(SubProcessorView $view): string => $view->name, $views)
        );
    }

    /**
     * A relay whose provider is not known to keep mail in Europe is named as
     * a possible transfer: the notice may say too much there, never too
     * little.
     */
    public function testOnlyARelayKnownToStayInEuropeIsPresentedAsSuch(): void
    {
        $views = $this->ofCategory(
            $this->processors(['ssl0.ovh.net', 'in-v3.mailjet.com', 'smtp.gmail.com', 'ovh.net.example.com'], null),
            SubProcessorView::CATEGORY_MAIL_RELAY
        );

        $this->assertSame(
            [false, false, true, true],
            array_map(static fn(SubProcessorView $view): bool => $view->transfersOutsideEea, $views)
        );
    }

    public function testARemoteBackupOnGoogleDriveIsATransfer(): void
    {
        $views = $this->ofCategory(
            $this->processors([], new GoogleDriveLocationConfig()),
            SubProcessorView::CATEGORY_BACKUP
        );

        $this->assertCount(1, $views);
        $this->assertSame('Google Drive — Google Ireland Limited (transferts hors UE possibles)', $views[0]->name);
        $this->assertTrue($views[0]->transfersOutsideEea);
    }

    public function testARemoteBackupAtAEuropeanObjectStorageIsNot(): void
    {
        $views = $this->ofCategory(
            $this->processors([], new ObjectStorageLocationConfig('https://s3', 'fsn1', 'b', 'k', 'hetzner')),
            SubProcessorView::CATEGORY_BACKUP
        );

        $this->assertSame('Hetzner Object Storage (Allemagne/Finlande, UE)', $views[0]->name);
        $this->assertFalse($views[0]->transfersOutsideEea);
    }

    public function testNoRemoteBackupOrALocalOneNamesNobody(): void
    {
        $this->assertSame([], $this->ofCategory($this->processors([], null), SubProcessorView::CATEGORY_BACKUP));
        $this->assertSame(
            [],
            $this->ofCategory(
                $this->processors([], new LocalLocationConfig('/srv/backups')),
                SubProcessorView::CATEGORY_BACKUP
            )
        );
    }

    /** Issue #2108: named while it is the one asked, with where the address goes. */
    public function testTheFirewallsReputationServiceIsNamedWithItsLocation(): void
    {
        $http = new FakeHttpClient();
        foreach ([
            ['ReportedIP (Allemagne, UE)', false, new ReportedIpService($http)],
            ['AbuseIPDB (États-Unis, hors UE)', true, new AbuseIpDbService($http)],
        ] as [$name, $isTransfer, $service]) {
            $views = $this->ofCategory((new CoreSubProcessors(
                static fn(): array => [],
                static fn(): ?LocationConfig => null,
                static fn(): ReputationService => $service
            ))->getSubProcessors(), SubProcessorView::CATEGORY_IP_REPUTATION);

            $this->assertCount(1, $views);
            $this->assertSame($name, $views[0]->name);
            $this->assertSame($isTransfer, $views[0]->transfersOutsideEea);
        }
        $this->assertSame([], $this->ofCategory(
            $this->processors([], null),
            SubProcessorView::CATEGORY_IP_REPUTATION
        ));
    }

    public function testNothingIsReadBeforeTheNoticeAsks(): void
    {
        $read = false;
        new CoreSubProcessors(
            function () use (&$read): array {
                $read = true;

                return [];
            },
            static fn(): ?LocationConfig => null
        );

        $this->assertFalse($read);
    }

    /**
     * @param list<string> $relayHosts
     * @return list<SubProcessorView>
     */
    private function processors(array $relayHosts, ?LocationConfig $backup): array
    {
        return (new CoreSubProcessors(static fn(): array => $relayHosts, static fn(): ?LocationConfig => $backup))
            ->getSubProcessors();
    }

    /**
     * @param list<SubProcessorView> $views
     * @return list<SubProcessorView>
     */
    private function ofCategory(array $views, string $category): array
    {
        return array_values(array_filter(
            $views,
            static fn(SubProcessorView $view): bool => $view->category === $category
        ));
    }
}
