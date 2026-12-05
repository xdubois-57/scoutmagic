<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Modules\Covoiturage\Privacy\CovoituragePersonalDataProvider;
use Modules\Covoiturage\Privacy\CovoiturageProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The carpool board's answer to the RGPD contract (chantier #1672, IT-03).
 * A driver's offer cascades to the requests other families made on it:
 * the preview counts them on their own line.
 */
#[Group('database')]
final class CovoituragePrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'covoiturage',
            new CovoiturageProcessingDeclarations(),
            new CovoituragePersonalDataProvider($this->context)
        );
    }

    public function testOneAccountsRidesAndRequestsAreReturnedAndNotAnothers(): void
    {
        $driver = $this->account('conducteur@example.org');
        $parent = $this->account('parent@example.org');
        $carpool = $this->carpool($driver);
        $offer = $this->offer($carpool, $driver, 'Jean Conducteur', '0470 11 22 33');
        $this->offer($carpool, $parent, 'Autre Conducteur', '0470 99 99 99');
        $this->request($offer, $parent, 'Marie Parent', 'Léa, Tom');

        $provider = new CovoituragePersonalDataProvider($this->context);
        $export = $provider->export(new PrivacySubject([], [$driver]));

        $offers = self::block($export, 'Trajets que vous proposez')->records;
        $this->assertSame(['Jean Conducteur'], array_column($offers, 'Nom du conducteur'));
        $this->assertSame(['0470 11 22 33'], array_column($offers, 'Téléphone'));
        $this->assertNotContains('Places que vous avez demandées', array_map(static fn($block): string => $block->title, $export->blocks));

        $requests = self::block($provider->export(new PrivacySubject([], [$parent])), 'Places que vous avez demandées')->records;
        $this->assertSame(['Léa, Tom'], array_column($requests, 'Passagers'));
    }

    public function testThePreviewCountsTheOtherFamiliesRequestsAndTheErasureRemovesThem(): void
    {
        $driver = $this->account('conducteur@example.org');
        $parent = $this->account('parent@example.org');
        $carpool = $this->carpool($driver);
        $offer = $this->offer($carpool, $driver, 'Jean Conducteur', '0470 11 22 33');
        $kept = $this->offer($carpool, $parent, 'Autre Conducteur', '0470 99 99 99');
        $this->request($offer, $parent, 'Marie Parent', 'Léa');
        $this->request($kept, $driver, 'Jean Conducteur', 'Paul');
        $subject = new PrivacySubject([], [$driver]);
        $provider = new CovoituragePersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'offers_and_requests'), 'One offer, one request of their own.');
        $this->assertSame(1, self::lineCount($preview, 'requests_of_others'));
        $this->assertSame(1, self::lineCount($preview, 'carpool_authorship'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([3, 1], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('carpool_offers', 'id = ?', [$offer]));
        $this->assertSame(0, $this->countWhere('carpool_requests', 'requester_user_account_id = ? OR offer_id = ?', [$driver, $offer]));
        $this->assertSame(1, $this->countWhere('carpool_offers', 'id = ?', [$kept]), 'Another driver\'s ride stays.');
        $this->assertSame(1, $this->countWhere('carpools', 'id = ? AND created_by_user_account_id IS NULL', [$carpool]));
    }

    private function carpool(int $creator): int
    {
        $this->pdo->prepare("INSERT INTO carpools (address, outbound_date, created_by_user_account_id) VALUES ('Local', '2026-12-12', ?)")
            ->execute([$creator]);

        return (int) $this->pdo->lastInsertId();
    }

    private function offer(int $carpool, int $driver, string $name, string $phone): int
    {
        $this->pdo->prepare(
            "INSERT INTO carpool_offers (carpool_id, direction, departure_time, endpoint, seats, driver_user_account_id,
                driver_name_encrypted, phone_encrypted) VALUES (?, 'outbound', '09:00', 'Gare', 3, ?, ?, ?)"
        )->execute([
            $carpool,
            $driver,
            $this->encryption->encrypt($name, 'carpool_offers.driver_name'),
            $this->encryption->encrypt($phone, 'carpool_offers.phone'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function request(int $offer, int $requester, string $name, string $passengers): void
    {
        $this->pdo->prepare(
            'INSERT INTO carpool_requests (offer_id, requester_user_account_id, requester_name_encrypted, passenger_names_encrypted,
                passenger_count, phone_encrypted) VALUES (?, ?, ?, ?, 1, ?)'
        )->execute([
            $offer,
            $requester,
            $this->encryption->encrypt($name, 'carpool_requests.requester_name'),
            $this->encryption->encrypt($passengers, 'carpool_requests.passenger_names'),
            $this->encryption->encrypt('0470 00 00 00', 'carpool_requests.phone'),
        ]);
    }
}
