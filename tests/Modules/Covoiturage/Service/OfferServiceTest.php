<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Core\Member\MemberProfile;
use Core\Security\Role;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Repository\Offer;
use Modules\Covoiturage\Repository\OfferRepository;
use Modules\Covoiturage\Repository\SeatRequest;
use Modules\Covoiturage\Repository\SeatRequestRepository;
use Modules\Covoiturage\Service\CarpoolException;
use Modules\Covoiturage\Service\OfferService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Covoiturage\CovoiturageTestHelper as H;
use Tests\Modules\Covoiturage\LockHookedSeatRequestRepository;

/**
 * Offers and requests: the place is the carpool's, seats are counted in
 * people, only acceptance holds them, and a request is accepted whole.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class OfferServiceTest extends TestCase
{
    private \PDO $pdo;
    private OfferService $service;
    private OfferRepository $offers;
    private SeatRequestRepository $requests;
    private CarpoolRepository $carpools;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        H::createTables($this->pdo);
        $this->offers = new OfferRepository($this->pdo, H::encryption());
        $this->requests = new SeatRequestRepository($this->pdo, H::encryption());
        $this->carpools = new CarpoolRepository($this->pdo);
        $this->service = new OfferService($this->offers, $this->requests, $this->pdo);
    }

    /**
     * @return array<string, string>
     */
    private function offerInput(array $overrides = []): array
    {
        return array_merge([
            'direction' => 'outbound',
            'departure_time' => '08:30',
            'endpoint' => 'Parking des locaux',
            'seats' => '4',
            'driver_name' => 'Sophie Martin',
            'phone' => '0471 23 45 67',
            'note' => '',
        ], $overrides);
    }

    private static function member(int $memberYearId, string $first, string $last): MemberProfile
    {
        return new MemberProfile(
            $memberYearId, $memberYearId, 'D' . $memberYearId, $first, $last, null, null, null, null,
            null, null, null, null, null, false, false, [], [], '2026-2027'
        );
    }

    /** @return list<MemberProfile> */
    private static function family(): array
    {
        return [self::member(11, 'Tom', 'Leroy'), self::member(12, 'Léa', 'Leroy'), self::member(13, 'Zoé', 'Leroy')];
    }

    public function testAnOfferCarriesOnlyItsMeetingPointNeverThePlace(): void
    {
        // Whatever a form posts about the other end is not read: the
        // destination of an outbound trip is the carpool's place.
        $carpoolId = H::carpool($this->pdo, 10, 11);
        $carpool = $this->carpools->findById($carpoolId);
        $this->assertNotNull($carpool);

        [$outbound] = $this->service->propose($carpool, $this->offerInput([
            'destination' => 'Ailleurs, rue inventée 1',
            'address' => 'Ailleurs, rue inventée 1',
        ]), H::viewer(1));

        $offer = $this->offers->findById($outbound);
        $this->assertSame('Parking des locaux', $offer?->endpoint);
        $this->assertSame(Offer::OUTBOUND, $offer->direction);
        $this->assertSame('Gîte de Han-sur-Lesse, rue des Grottes 12', $this->carpools->findById($carpoolId)?->address);
        $this->assertStringNotContainsString(
            'Ailleurs',
            (string) json_encode($this->pdo->query('SELECT * FROM carpool_offers')->fetchAll(\PDO::FETCH_ASSOC))
        );
    }

    public function testAReturnOfferKeepsTheCarpoolPlaceAsItsDeparture(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);

        [$id] = $this->service->propose($carpool, $this->offerInput([
            'direction' => 'return',
            'endpoint' => 'Gare de Wavre',
        ]), H::viewer(1));

        $offer = $this->offers->findById($id);
        $this->assertSame(Offer::RETURN, $offer?->direction);
        $this->assertSame('Gare de Wavre', $offer->endpoint);
    }

    public function testThereIsNoReturnOfferWithoutAReturnDate(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10));
        $this->assertNotNull($carpool);

        $this->expectException(CarpoolException::class);
        $this->service->propose($carpool, $this->offerInput(['direction' => 'return']), H::viewer(1));
    }

    public function testAlsoOfferingTheReturnMakesTwoSeparateCars(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);

        $ids = $this->service->propose($carpool, $this->offerInput([
            'also_return' => '1',
            'return_departure_time' => '16:00',
        ]), H::viewer(1));

        $this->assertCount(2, $ids);
        $this->assertSame(Offer::RETURN, $this->offers->findById($ids[1])?->direction);
        $this->assertSame('16:00', $this->offers->findById($ids[1])?->departureTime);
    }

    public function testAMissingReturnTimeSavesNeitherCar(): void
    {
        // Checked before anything is written: an outbound car saved on its
        // own would be created a second time when the driver resubmits.
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);

        try {
            $this->service->propose($carpool, $this->offerInput([
                'also_return' => '1',
                'return_departure_time' => '',
            ]), H::viewer(1));
            $this->fail('A missing return time must be refused.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('retour', $e->getMessage());
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM carpool_offers')->fetchColumn());
    }

    /** Issue #2042: a family's few cars, not a list that buries the others'. */
    public function testAnAccountOffersOnlyAFewCarsEachWay(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);
        $ids = [];
        for ($i = 0; $i < OfferService::MAX_CARS_PER_DIRECTION; $i++) {
            $ids[] = $this->service->propose($carpool, $this->offerInput(), H::viewer(1))[0];
        }

        try {
            $this->service->propose($carpool, $this->offerInput(), H::viewer(1));
            $this->fail('One car too many was accepted.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('à l\'aller', $e->getMessage());
        }
        $this->assertSame(OfferService::MAX_CARS_PER_DIRECTION, $this->offerCount());

        // The other way and another account have their own.
        $this->service->propose($carpool, $this->offerInput(['direction' => 'return']), H::viewer(1));
        $this->service->propose($carpool, $this->offerInput(), H::viewer(2));

        // A car taken off frees its place.
        $first = $this->offers->findById($ids[0]);
        $this->assertNotNull($first);
        $this->service->cancel($first, H::viewer(1), $carpool);
        $this->assertCount(1, $this->service->propose($carpool, $this->offerInput(), H::viewer(1)));
    }

    /** The maximum is per carpool: full in one says nothing about another. */
    public function testCarsOfAnotherCarpoolDoNotCount(): void
    {
        $first = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $other = $this->carpools->findById(H::carpool($this->pdo, 12, 13));
        $this->assertNotNull($first);
        $this->assertNotNull($other);
        for ($i = 0; $i < OfferService::MAX_CARS_PER_DIRECTION; $i++) {
            $this->service->propose($first, $this->offerInput(), H::viewer(1));
        }

        $this->assertCount(1, $this->service->propose($other, $this->offerInput(), H::viewer(1)));
    }

    public function testAFullReturnRefusesTheOutboundCarToo(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);
        for ($i = 0; $i < OfferService::MAX_CARS_PER_DIRECTION; $i++) {
            $this->service->propose($carpool, $this->offerInput(['direction' => 'return']), H::viewer(1));
        }

        try {
            $this->service->propose($carpool, $this->offerInput([
                'also_return' => '1',
                'return_departure_time' => '16:00',
            ]), H::viewer(1));
            $this->fail('One return car too many was accepted.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('au retour', $e->getMessage());
        }

        $this->assertSame(OfferService::MAX_CARS_PER_DIRECTION, $this->offerCount());
    }

    public function testWhoeverOrganizesTheCarpoolTypesAsManyCarsAsNeeded(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, sectionId: 3));
        $this->assertNotNull($carpool);
        $staff = H::viewer(1, Role::CHIEF, [3]);
        $this->assertTrue($staff->mayOrganize($carpool));

        for ($i = 0; $i <= OfferService::MAX_CARS_PER_DIRECTION; $i++) {
            $this->service->propose($carpool, $this->offerInput(), $staff);
        }

        $this->assertSame(OfferService::MAX_CARS_PER_DIRECTION + 1, $this->offerCount());
    }

    private function offerCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM carpool_offers')->fetchColumn();
    }

    public function testAFullCarSaysSoInAWholeSentence(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $this->assertNotNull($carpool);
        $offerId = H::offer($this->pdo, $carpool->id, 1, 2);
        H::request($this->pdo, $offerId, 2, ['Alice', 'Bob'], 'accepted');
        $second = H::request($this->pdo, $offerId, 3, ['Chloé']);
        $offer = $this->offers->findById($offerId);
        $request = $this->requests->findById($second);
        $this->assertNotNull($offer);
        $this->assertNotNull($request);

        try {
            $this->service->accept($request, $offer, H::viewer(1), $carpool);
            $this->fail('A full car accepted one more passenger.');
        } catch (CarpoolException $e) {
            $this->assertStringStartsWith('Cette voiture est complète', $e->getMessage());
            $this->assertStringNotContainsString('reste que complet', $e->getMessage());
        }
    }

    public function testARequestAlreadyDecidedElsewhereIsNotDecidedAgain(): void
    {
        // The object was read before another tab accepted it; the write is
        // guarded by the status it expects, not by that stale copy.
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $this->assertNotNull($carpool);
        $offerId = H::offer($this->pdo, $carpool->id, 1, 4);
        $requestId = H::request($this->pdo, $offerId, 2, ['Alice']);
        $offer = $this->offers->findById($offerId);
        $stale = $this->requests->findById($requestId);
        $this->assertNotNull($offer);
        $this->assertNotNull($stale);
        $this->service->accept($stale, $offer, H::viewer(1), $carpool);

        $this->expectException(CarpoolException::class);
        $this->service->refuse($stale, $offer, H::viewer(1), $carpool);
    }

    public function testARequestNamesSeveralPeopleAndCountsThemAll(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1, 3);
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);

        $requestId = $this->service->request(
            $carpool,
            $offer,
            ['passengers' => ['11', '12', '99'], 'phone' => '0495 88 77 66'],
            H::viewer(2),
            self::family(),
            'Famille Leroy'
        );
        $request = $this->requests->findById($requestId);

        // 99 is not in the family: only the family's own members are named.
        $this->assertSame(['Tom Leroy', 'Léa Leroy'], $request?->passengerNames);
        $this->assertSame(2, $request->passengerCount);

        // Pending holds nothing; accepted holds two seats, not one.
        $this->assertSame(0, $this->requests->acceptedSeats($offerId));
        $this->service->accept($request, $offer, H::viewer(1), $carpool);
        $this->assertSame(2, $this->requests->acceptedSeats($offerId));
    }

    public function testARequestLargerThanTheFreeSeatsIsRefusedWhole(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1, 3);
        H::request($this->pdo, $offerId, 5, ['A', 'B'], SeatRequest::ACCEPTED);
        $pendingId = H::request($this->pdo, $offerId, 6, ['C', 'D']);
        $offer = $this->offers->findById($offerId);
        $pending = $this->requests->findById($pendingId);
        $this->assertNotNull($offer);
        $this->assertNotNull($pending);

        // One seat left, two people asked: accepted whole or not at all.
        try {
            $this->service->accept($pending, $offer, H::viewer(1), $carpool);
            $this->fail('A request for two was accepted with one seat left.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('1 place libre', $e->getMessage());
        }
        $this->assertSame(SeatRequest::PENDING, $this->requests->findById($pendingId)?->status);
        $this->assertSame(2, $this->requests->acceptedSeats($offerId));
    }

    public function testAskingForMorePeopleThanThereAreSeatsLeftIsRefused(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1, 2);
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);

        $this->expectException(CarpoolException::class);
        $this->service->request(
            $carpool,
            $offer,
            ['passengers' => ['11', '12', '13'], 'phone' => '0495 88 77 66'],
            H::viewer(2),
            self::family(),
            'Famille Leroy'
        );
    }

    public function testSeatsCannotGoBelowWhatIsAlreadyGranted(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1, 4);
        H::request($this->pdo, $offerId, 5, ['A', 'B', 'C'], SeatRequest::ACCEPTED);
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($offer);

        try {
            $this->service->update($offer, $this->offerInput(['seats' => '2']), H::viewer(1), $carpool);
            $this->fail('Seats went below the three already granted.');
        } catch (CarpoolException $e) {
            $this->assertSame(OfferService::seatsBelowTaken(3), $e->getMessage());
        }
        $this->assertSame(4, $this->offers->findById($offerId)?->seats);

        // Exactly the granted number is fine.
        $this->service->update($offer, $this->offerInput(['seats' => '3']), H::viewer(1), $carpool);
        $this->assertSame(3, $this->offers->findById($offerId)?->seats);
    }

    public function testAChangeOfTimeOrPlaceIsReportedSoPassengersCanBeTold(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offer = $this->offers->findById(H::offer($this->pdo, (int) $carpool?->id, 1));
        $this->assertNotNull($offer);

        $this->assertFalse($this->service->update($offer, $this->offerInput(['seats' => '5']), H::viewer(1), $carpool));
        $this->assertTrue($this->service->update($offer, $this->offerInput(['departure_time' => '09:00']), H::viewer(1), $carpool));
    }

    public function testOnlyTheDriverDecides(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1);
        $request = $this->requests->findById(H::request($this->pdo, $offerId, 2, ['A']));
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($request);
        $this->assertNotNull($offer);

        foreach (['accept', 'refuse'] as $action) {
            try {
                $this->service->{$action}($request, $offer, H::viewer(3), $carpool);
                $this->fail("{$action} by somebody who does not drive.");
            } catch (CarpoolException) {
                $this->assertSame(SeatRequest::PENDING, $this->requests->findById($request->id)?->status);
            }
        }
    }

    public function testRevokingAGrantedSeatIsNotARefusal(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1);
        $requestId = H::request($this->pdo, $offerId, 2, ['A'], SeatRequest::ACCEPTED);
        $offer = $this->offers->findById($offerId);
        $request = $this->requests->findById($requestId);
        $this->assertNotNull($offer);
        $this->assertNotNull($request);

        $this->service->revoke($request, $offer, H::viewer(1), $carpool);

        $this->assertSame(SeatRequest::REVOKED, $this->requests->findById($requestId)?->status);
        $this->assertSame(0, $this->requests->acceptedSeats($offerId));
    }

    /** #790: a word past the limit is refused BEFORE the seat is taken back. */
    public function testATooLongWordLeavesTheSeatGranted(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1);
        $requestId = H::request($this->pdo, $offerId, 2, ['A'], SeatRequest::ACCEPTED);
        $offer = $this->offers->findById($offerId);
        $request = $this->requests->findById($requestId);
        $this->assertNotNull($offer);
        $this->assertNotNull($request);

        try {
            $this->service->revoke(
                $request,
                $offer,
                H::viewer(1),
                $carpool,
                str_repeat('x', OfferService::COMMENT_MAX_LENGTH + 1)
            );
            $this->fail('a word of ' . (OfferService::COMMENT_MAX_LENGTH + 1) . ' characters was accepted');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('trop long', $e->getMessage());
        }

        $this->assertSame(SeatRequest::ACCEPTED, $this->requests->findById($requestId)?->status);
    }

    public function testAPendingRequestCannotBeRevokedOnlyRefused(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1);
        $request = $this->requests->findById(H::request($this->pdo, $offerId, 2, ['A']));
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($offer);
        $this->assertNotNull($request);

        $this->expectException(CarpoolException::class);
        $this->service->revoke($request, $offer, H::viewer(1), $carpool);
    }

    public function testTheRequesterWithdrawsAndTheRowGoes(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1);
        $requestId = H::request($this->pdo, $offerId, 2, ['A'], SeatRequest::ACCEPTED);
        $request = $this->requests->findById($requestId);
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($request);
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);

        try {
            $this->service->withdraw($request, H::viewer(3), $carpool, $offer);
            $this->fail('Somebody else withdrew the request.');
        } catch (CarpoolException) {
        }
        $this->service->withdraw($request, H::viewer(2), $carpool, $offer);

        $this->assertNull($this->requests->findById($requestId));
    }

    public function testNobodyAsksASeatInTheirOwnCarNorTwiceInTheSameCar(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offer = $this->offers->findById(H::offer($this->pdo, (int) $carpool?->id, 1));
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);
        $input = ['passengers' => ['11'], 'phone' => '0495 88 77 66'];

        try {
            $this->service->request($carpool, $offer, $input, H::viewer(1), self::family(), 'Famille Martin');
            $this->fail('The driver asked a seat in their own car.');
        } catch (CarpoolException) {
        }

        $this->service->request($carpool, $offer, $input, H::viewer(2), self::family(), 'Famille Leroy');
        $this->expectException(CarpoolException::class);
        $this->service->request($carpool, $offer, $input, H::viewer(2), self::family(), 'Famille Leroy');
    }

    /**
     * Issue #1506, in the order production runs it. Two simultaneous requests
     * of one account both read the car's requests before either takes its
     * lock, and both find none. The second one then waits for the lock while
     * the first creates its request and commits. Once it has the lock, it
     * must read that request — not carry on with the reading it made before.
     *
     * The competing request is written at the very moment the second one is
     * about to take the lock, which is what the hook does: with the check
     * made before the lock (the code as it was) this test creates a second
     * request, and fails.
     */
    public function testARequestMadeWhileWaitingForTheCarLockIsSeenOnceTheLockIsHeld(): void
    {
        $hooked = new LockHookedSeatRequestRepository($this->pdo, H::encryption());
        $service = new OfferService($this->offers, $hooked, $this->pdo);
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offer = $this->offers->findById(H::offer($this->pdo, (int) $carpool?->id, 1));
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);
        $hooked->beforeLock = fn () => H::request($this->pdo, $offer->id, 2, ['Tom Leroy']);

        try {
            $service->request(
                $carpool,
                $offer,
                ['passengers' => ['11'], 'phone' => '0495 88 77 66'],
                H::viewer(2),
                self::family(),
                'Famille Leroy'
            );
            $this->fail('The second request was created next to the first one.');
        } catch (CarpoolException $e) {
            $this->assertSame('Vous avez déjà une demande dans cette voiture.', $e->getMessage());
        }

        $this->assertSame(0, $hooked->created, 'the request that waited for the lock wrote a second row');
    }

    /** The other direction: another family's request never stands in the way of this one. */
    public function testAnotherFamilysRequestMadeMeanwhileDoesNotStopThisOne(): void
    {
        $hooked = new LockHookedSeatRequestRepository($this->pdo, H::encryption());
        $service = new OfferService($this->offers, $hooked, $this->pdo);
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offer = $this->offers->findById(H::offer($this->pdo, (int) $carpool?->id, 1));
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);
        $hooked->beforeLock = fn () => H::request($this->pdo, $offer->id, 3, ['Zoé Durand']);

        $id = $service->request(
            $carpool,
            $offer,
            ['passengers' => ['11'], 'phone' => '0495 88 77 66'],
            H::viewer(2),
            self::family(),
            'Famille Leroy'
        );

        $this->assertNotNull($this->requests->findById($id));
        $this->assertSame(1, $hooked->created);
    }

    public function testCancellingACarRemovesItsRequestsAndReturnsThoseStillHolding(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $offerId = H::offer($this->pdo, (int) $carpool?->id, 1);
        H::request($this->pdo, $offerId, 2, ['A'], SeatRequest::ACCEPTED);
        H::request($this->pdo, $offerId, 3, ['B']);
        H::request($this->pdo, $offerId, 4, ['C'], SeatRequest::REFUSED);
        $offer = $this->offers->findById($offerId);
        $this->assertNotNull($offer);

        $affected = $this->service->cancel($offer, H::viewer(1), $carpool);

        $this->assertCount(2, $affected);
        $this->assertNull($this->offers->findById($offerId));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM carpool_requests')->fetchColumn());
    }

    public function testAPastCarpoolTakesNoNewCar(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo, -3));
        $this->assertNotNull($carpool);

        $this->expectException(CarpoolException::class);
        $this->service->propose($carpool, $this->offerInput(), H::viewer(1));
    }

    public function testThePhoneIsRequiredAndLooksLikeOne(): void
    {
        $carpool = $this->carpools->findById(H::carpool($this->pdo));
        $this->assertNotNull($carpool);

        $this->expectException(CarpoolException::class);
        $this->service->propose($carpool, $this->offerInput(['phone' => 'appelez-moi']), H::viewer(1));
    }

    /** Asking and withdrawing in a loop stops at the third withdrawal (#1934). */
    public function testTheThirdWithdrawalInOneCarMakesTheNextRequestWait(): void
    {
        $service = new OfferService(
            $this->offers,
            $this->requests,
            $this->pdo,
            null,
            new \Core\Security\AccountActionLog($this->pdo)
        );
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);
        $offer = $this->offers->findById(H::offer($this->pdo, $carpool->id, 1));
        $otherCar = $this->offers->findById(H::offer($this->pdo, $carpool->id, 3));
        $this->assertNotNull($offer);
        $this->assertNotNull($otherCar);
        $ask = fn(Offer $car): int => $service->request(
            $carpool,
            $car,
            ['passengers' => ['11'], 'phone' => '0495 88 77 66'],
            H::viewer(2),
            self::family(),
            'Famille Leroy'
        );
        for ($i = 0; $i < OfferService::WITHDRAWALS_BEFORE_WAITING; $i++) {
            $request = $this->requests->findById($ask($offer));
            $this->assertNotNull($request);
            $service->withdraw($request, H::viewer(2), $carpool, $offer);
        }

        try {
            $ask($offer);
            $this->fail('the fourth request must wait');
        } catch (CarpoolException $e) {
            $this->assertMatchesRegularExpression('/à partir de \d\d:\d\d\./', $e->getMessage());
        }
        $this->assertGreaterThan(0, $ask($otherCar), 'another car is not concerned');

        $this->pdo->prepare('UPDATE account_action_log SET created_at = ?')->execute([
            \Core\Config\AppClock::now()->modify('-16 minutes')->format('Y-m-d H:i:s'),
        ]);
        $this->assertGreaterThan(0, $ask($offer), 'once the wait is over');
    }

    public function testWhoeverManagesTheCarpoolRemovesSomebodyElsesCar(): void
    {
        $service = new OfferService(
            $this->offers,
            $this->requests,
            $this->pdo,
            null,
            null,
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
        $carpool = $this->carpools->findById(H::carpool($this->pdo, 10, 11));
        $this->assertNotNull($carpool);
        $offer = $this->offers->findById(H::offer($this->pdo, $carpool->id, 1));
        $this->assertNotNull($offer);

        foreach ([H::viewer(2), H::viewer(3, \Core\Security\Role::CHIEF)] as $stranger) {
            try {
                $service->cancel($offer, $stranger, $carpool);
                $this->fail('neither a family nor another section\'s chief removes a car');
            } catch (CarpoolException) {
                $this->assertNotNull($this->offers->findById($offer->id));
            }
        }

        // The journal drops an account that does not exist.
        $this->pdo->exec("INSERT INTO user_accounts (id, email_encrypted, email_blind_index) VALUES (3, 'x', 'x')");
        $service->cancel($offer, H::viewer(3, \Core\Security\Role::ADMIN), $carpool);

        $this->assertNull($this->offers->findById($offer->id));
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'carpool_offer_removed' AND user_account_id = 3"
        )->fetchColumn());
    }
}
