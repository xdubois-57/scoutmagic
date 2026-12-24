<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Core\Config\AppClock;
use Core\Database\TransactionScope;
use Core\Journal\JournalService;
use Core\Security\AccountActionLog;
use Core\Member\MemberProfile;
use Modules\Covoiturage\Repository\Carpool;
use Modules\Covoiturage\Repository\Offer;
use Modules\Covoiturage\Repository\OfferRepository;
use Modules\Covoiturage\Repository\SeatRequest;
use Modules\Covoiturage\Repository\SeatRequestRepository;

/**
 * Seats offered and asked — the members' half of the module. Every
 * identified member offers or asks (D1); every rule about who may do what
 * to whom is checked here, the controller only passes the viewer along.
 *
 * **The place is never an input.** An offer carries its meeting point and
 * nothing else: at the outbound, the destination is the carpool's place;
 * at the return, the departure is. Whatever a form posts about the other
 * end is not read.
 *
 * **Seats are counted in people, and only acceptance holds them (D4).** A
 * pending request reserves nothing — a phantom booking is not possible —
 * and a request is accepted whole: the driver refuses one too large, and
 * the family asks again for fewer people.
 */
class OfferService
{
    /** A car, not a coach. */
    public const MAX_SEATS = 8;

    /**
     * Cars one account may offer one way in one carpool (issue #2042): a
     * family's few, not a list that buries everyone else's. Whoever
     * organizes the carpool is not bounded — they type cars for families.
     */
    public const MAX_CARS_PER_DIRECTION = 3;

    /**
     * A word of explanation on a refusal or a withdrawal, not a message:
     * shorter than an offer's 500-character note on purpose (#703).
     */
    public const COMMENT_MAX_LENGTH = 200;

    /**
     * From the third request an account takes back in the same car within a
     * day, the next one waits (issue #1934). Asking and withdrawing in a
     * loop wrote to the driver at every turn. Not from the first: a request
     * cannot be edited, so a parent who ticked the wrong child withdraws it
     * and asks again at once.
     */
    public const WITHDRAWALS_BEFORE_WAITING = 3;
    public const WAIT_AFTER_WITHDRAWAL_MINUTES = 15;

    public function __construct(
        private OfferRepository $offers,
        private SeatRequestRepository $requests,
        private \PDO $pdo,
        /** Null in the tests that are not about notifications. */
        private ?CarpoolNotifier $notifier = null,
        /** Counts the requests an account takes back; null leaves them unbounded. */
        private ?AccountActionLog $actions = null,
        private ?JournalService $journal = null
    ) {
    }

    /**
     * One offer, or two when the driver also offers the return — two
     * separate cars in the model, each with its seats and its requests.
     *
     * @param array<string, mixed> $input
     * @return list<int> the offer ids created
     * @throws CarpoolException
     */
    public function propose(Carpool $carpool, array $input, CarpoolViewer $viewer): array
    {
        $this->assertStillAhead($carpool);

        $direction = ($input['direction'] ?? Offer::OUTBOUND) === Offer::RETURN ? Offer::RETURN : Offer::OUTBOUND;
        if ($direction === Offer::RETURN && !$carpool->hasReturn()) {
            throw new CarpoolException('Ce covoiturage n\'a pas de retour.');
        }
        $common = $this->validateCommon($input, 1);
        $time = $this->time($input['departure_time'] ?? '');
        // Everything is checked before the first row is written: an
        // outbound car saved on its own would be created a second time when
        // the driver fixes the return time and resubmits.
        $returnTime = null;
        if (($input['also_return'] ?? '') === '1' && $direction === Offer::OUTBOUND && $carpool->hasReturn()) {
            $returnTime = $this->time(
                $input['return_departure_time'] ?? '',
                'Indiquez l\'heure de départ du retour, par exemple 16:00.'
            );
        }

        return TransactionScope::run($this->pdo, function () use (
            $carpool,
            $direction,
            $time,
            $returnTime,
            $common,
            $viewer
        ): array {
            // Both ways are checked before either car is written.
            $this->assertCarLeft($carpool, $direction, $viewer);
            if ($returnTime !== null) {
                $this->assertCarLeft($carpool, Offer::RETURN, $viewer);
            }

            $ids = [$this->offers->create(
                $carpool->id,
                $direction,
                $time,
                $common['endpoint'],
                $common['seats'],
                $viewer->accountId,
                $common['driver_name'],
                $common['phone'],
                $common['note']
            )];
            if ($returnTime !== null) {
                $ids[] = $this->offers->create(
                    $carpool->id,
                    Offer::RETURN,
                    $returnTime,
                    $common['endpoint'],
                    $common['seats'],
                    $viewer->accountId,
                    $common['driver_name'],
                    $common['phone'],
                    $common['note']
                );
            }

            return $ids;
        });
    }

    /** @throws CarpoolException */
    private function assertCarLeft(Carpool $carpool, string $direction, CarpoolViewer $viewer): void
    {
        if ($viewer->mayOrganize($carpool)) {
            return;
        }
        $offered = $this->offers->countForDriverLocking($carpool->id, $direction, $viewer->accountId);
        if ($offered >= self::MAX_CARS_PER_DIRECTION) {
            throw new CarpoolException(
                'Vous proposez déjà ' . self::MAX_CARS_PER_DIRECTION . ' voitures '
                    . ($direction === Offer::RETURN ? 'au retour' : 'à l\'aller')
                    . ' dans ce covoiturage : modifiez ou retirez l\'une d\'elles.'
            );
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return bool whether the time or the meeting point changed — what the
     *              passengers already accepted have to be told
     * @throws CarpoolException
     */
    public function update(Offer $offer, array $input, CarpoolViewer $viewer, Carpool $carpool): bool
    {
        $this->assertDriver($offer, $viewer);
        // Checked before the general range: « 3 places sont déjà accordées »
        // is the sentence that tells the driver what to do.
        $taken = $this->requests->acceptedSeats($offer->id);
        if ((int) ($input['seats'] ?? 0) < $taken) {
            throw new CarpoolException(self::seatsBelowTaken($taken));
        }
        $common = $this->validateCommon($input, 1);
        $time = $this->time($input['departure_time'] ?? '');

        $this->offers->update(
            $offer->id,
            $time,
            $common['endpoint'],
            $common['seats'],
            $common['driver_name'],
            $common['phone'],
            $common['note']
        );

        $changed = $time !== $offer->departureTime || $common['endpoint'] !== $offer->endpoint;
        $after = $this->offers->findById($offer->id);
        if ($changed && $after !== null) {
            // The passengers who hold a seat plan around the time and the
            // place; a change of seats or of the note is not news to them.
            $this->notifier?->offerChanged(
                $carpool,
                $offer,
                $after,
                $this->requests->findByOffers([$offer->id])[$offer->id] ?? []
            );
        }

        return $changed;
    }

    /**
     * The sentence the edit form and the refusal share, so the screen says
     * why before the driver even tries.
     */
    public static function seatsBelowTaken(int $taken): string
    {
        return $taken > 1
            ? "Impossible : {$taken} places sont déjà accordées. Retirez d'abord une place accordée."
            : 'Impossible : 1 place est déjà accordée. Retirez d\'abord la place accordée.';
    }

    /**
     * « Retirer ma voiture »: the offer goes, and every request on it.
     *
     * Also for whoever manages the carpool (issue #1934): a car is free text
     * shown to the whole audience, and a carpool that has one cannot be
     * deleted, so an unwanted car stayed until its author took it off.
     *
     * @return list<SeatRequest> the requests that were pending or accepted,
     *                           for whoever has to be told
     * @throws CarpoolException
     */
    public function cancel(Offer $offer, CarpoolViewer $viewer, Carpool $carpool): array
    {
        $byOrganizer = !$viewer->drives($offer) && $viewer->mayOrganize($carpool);
        if (!$byOrganizer) {
            $this->assertDriver($offer, $viewer);
        }
        $affected = array_values(array_filter(
            $this->requests->findByOffers([$offer->id])[$offer->id] ?? [],
            static fn(SeatRequest $r): bool => $r->isActive()
        ));
        $this->offers->delete($offer->id);
        $this->notifier?->offerCancelled($carpool, $offer, $affected, $byOrganizer ? $viewer->accountId : null);
        if ($byOrganizer) {
            $this->journal?->log(
                'covoiturage',
                'carpool_offer_removed',
                'info',
                'Voiture retirée d\'un covoiturage par le staff',
                [
                    'carpool_id' => $carpool->id,
                    'offer_id' => $offer->id,
                    'driver_account_id' => $offer->driverAccountId,
                    'requests' => count($affected),
                ],
                $viewer->accountId
            );
        }

        return $affected;
    }

    /**
     * Seats asked for named people of the requester's family.
     *
     * @param array<string, mixed> $input
     * @param list<MemberProfile> $family the members linked to the account —
     *        the only people a request can name
     * @throws CarpoolException
     */
    public function request(
        Carpool $carpool,
        Offer $offer,
        array $input,
        CarpoolViewer $viewer,
        array $family,
        string $requesterName
    ): int {
        $this->assertStillAhead($carpool);
        if ($viewer->drives($offer)) {
            throw new CarpoolException(
                'C\'est votre propre voiture : vous n\'avez pas besoin d\'y demander une place.'
            );
        }
        // A first look, before the work below, so that the usual second click
        // is answered without a transaction. It decides nothing: two
        // simultaneous requests both pass it. The check that counts is the
        // one made under the car's lock (issue #1506).
        $this->assertNoActiveRequestOf($offer, $viewer);
        $this->assertNotWithdrawnTooOften($offer, $viewer);

        $chosen = array_map('intval', is_array($input['passengers'] ?? null) ? $input['passengers'] : []);
        $names = [];
        foreach ($family as $member) {
            if (in_array($member->memberYearId, $chosen, true)) {
                $names[] = $member->getDisplayNameFull();
            }
        }
        if ($names === []) {
            throw new CarpoolException('Choisissez pour qui vous demandez une place.');
        }

        $phone = $this->phone($input['phone'] ?? '');

        $this->pdo->beginTransaction();
        try {
            $this->requests->lockOffer($offer->id);
            // Made again now that the car's row is held: a plain read before
            // the lock saw nothing for both of two simultaneous requests, and
            // each created its own — the driver was told twice and, accepting
            // both, gave the family its seats twice. Whoever waited for the
            // lock reads the first one's request here (issue #1506).
            $this->assertNoActiveRequestOf($offer, $viewer);
            $free = $offer->seats - $this->requests->acceptedSeats($offer->id);
            if (count($names) > $free) {
                throw new CarpoolException($free <= 0
                    ? 'Cette voiture est complète : demandez une place dans une autre voiture.'
                    : 'Il ne reste que ' . CarpoolFormat::freeSeats($free) . ' dans cette voiture : demandez '
                        . 'pour moins de personnes, ou dans une autre voiture.');
            }
            $id = $this->requests->create($offer->id, $viewer->accountId, $requesterName, $names, $phone);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $created = $this->requests->findById($id);
        if ($created !== null) {
            $this->notifier?->requestReceived($carpool, $offer, $created);
        }

        return $id;
    }

    /**
     * One live request per account and car.
     *
     * @throws CarpoolException
     */
    private function assertNoActiveRequestOf(Offer $offer, CarpoolViewer $viewer): void
    {
        foreach ($this->requests->findByOffers([$offer->id])[$offer->id] ?? [] as $existing) {
            if ($existing->requesterAccountId === $viewer->accountId && $existing->isActive()) {
                throw new CarpoolException('Vous avez déjà une demande dans cette voiture.');
            }
        }
    }

    /** @throws CarpoolException */
    private function assertNotWithdrawnTooOften(Offer $offer, CarpoolViewer $viewer): void
    {
        $withdrawals = $this->actions?->recent(
            self::withdrawalScope($offer->id),
            $viewer->accountId,
            AccountActionLog::RETENTION_HOURS * 60
        ) ?? [];
        if (count($withdrawals) < self::WITHDRAWALS_BEFORE_WAITING) {
            return;
        }
        $from = $withdrawals[count($withdrawals) - 1]->modify('+' . self::WAIT_AFTER_WITHDRAWAL_MINUTES . ' minutes');
        if ($from > AppClock::now()) {
            throw new CarpoolException(
                'Vous avez déjà retiré plusieurs demandes dans cette voiture : vous pourrez en refaire une à partir de '
                    . $from->format('H:i') . '.'
            );
        }
    }

    private static function withdrawalScope(int $offerId): string
    {
        return 'covoiturage.withdraw:' . $offerId;
    }

    /**
     * Accepting holds the seats — all of them, or none (D4).
     *
     * @throws CarpoolException
     */
    public function accept(SeatRequest $request, Offer $offer, CarpoolViewer $viewer, Carpool $carpool): void
    {
        $this->assertDriver($offer, $viewer);
        if (!$request->isPending()) {
            throw new CarpoolException('Cette demande a déjà reçu une réponse.');
        }

        $this->pdo->beginTransaction();
        try {
            // The car's row is held first, so a second acceptance on it
            // waits for this one and then counts its seats (D4).
            $this->requests->lockOffer($offer->id);
            $free = $offer->seats - $this->requests->acceptedSeats($offer->id);
            if ($request->passengerCount > $free) {
                throw new CarpoolException($free <= 0
                    ? 'Cette voiture est complète : refusez cette demande, ou retirez d\'abord une place accordée.'
                    : 'Il ne reste que ' . CarpoolFormat::freeSeats($free) . ' : une demande s\'accepte entière. '
                        . 'Refusez-la, la famille pourra redemander pour moins de personnes.');
            }
            if (!$this->requests->transition($request->id, SeatRequest::PENDING, SeatRequest::ACCEPTED)) {
                throw new CarpoolException('Cette demande a déjà reçu une réponse.');
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->notifier?->requestAccepted($carpool, $offer, $request);
    }

    /** @throws CarpoolException */
    public function refuse(
        SeatRequest $request,
        Offer $offer,
        CarpoolViewer $viewer,
        Carpool $carpool,
        ?string $comment = null
    ): void {
        $this->assertDriver($offer, $viewer);
        $comment = self::comment($comment);
        if (!$request->isPending()) {
            throw new CarpoolException('Cette demande a déjà reçu une réponse.');
        }
        if (!$this->requests->transition($request->id, SeatRequest::PENDING, SeatRequest::REFUSED)) {
            throw new CarpoolException('Cette demande a déjà reçu une réponse.');
        }
        $this->notifier?->requestRefused($carpool, $offer, $request, $comment);
    }

    /**
     * « Retirer cette place »: a seat granted and taken back. Not a refusal
     * — the family had its seat and was organising around it — so it keeps
     * its own status, and its own message — which may carry the driver's
     * optional word (#790), validated before anything changes.
     *
     * @throws CarpoolException
     */
    public function revoke(
        SeatRequest $request,
        Offer $offer,
        CarpoolViewer $viewer,
        Carpool $carpool,
        ?string $comment = null
    ): void {
        $this->assertDriver($offer, $viewer);
        $comment = self::comment($comment);
        if (!$request->isAccepted()) {
            throw new CarpoolException('Seule une place accordée peut être retirée.');
        }
        if (!$this->requests->transition($request->id, SeatRequest::ACCEPTED, SeatRequest::REVOKED)) {
            throw new CarpoolException('Seule une place accordée peut être retirée.');
        }
        $this->notifier?->seatRevoked($carpool, $offer, $request, $comment);
    }

    /**
     * The requester takes their request back, granted or not: the row goes.
     *
     * @throws CarpoolException
     */
    public function withdraw(
        SeatRequest $request,
        CarpoolViewer $viewer,
        Carpool $carpool,
        Offer $offer,
        ?string $comment = null
    ): void {
        $comment = self::comment($comment);
        if ($request->requesterAccountId !== $viewer->accountId) {
            throw new CarpoolException('Cette demande n\'est pas la vôtre.');
        }
        if (!$request->isActive()) {
            throw new CarpoolException('Cette demande n\'est plus en cours.');
        }
        $this->requests->delete($request->id);
        $this->actions?->record(self::withdrawalScope($offer->id), $viewer->accountId);
        $this->notifier?->requestWithdrawn($carpool, $offer, $request, $comment);
    }

    /**
     * The optional word that goes with a refusal, a withdrawal or the
     * taking back of a granted seat (#703, #790): empty means none, and past {@see COMMENT_MAX_LENGTH} it is refused
     * rather than cut — a sentence truncated mid-word says something its
     * author did not. It lives in the notification and nowhere else: a
     * withdrawn request is deleted outright, and a refusal or a revocation
     * has no column for it.
     *
     * @throws CarpoolException
     */
    private static function comment(?string $comment): ?string
    {
        $comment = trim((string) $comment);
        if ($comment === '') {
            return null;
        }
        if (mb_strlen($comment) > self::COMMENT_MAX_LENGTH) {
            throw new CarpoolException(
                'Le commentaire est trop long (' . self::COMMENT_MAX_LENGTH . ' caractères au plus).'
            );
        }

        return $comment;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{endpoint: string, seats: int, driver_name: string, phone: string, note: ?string}
     * @throws CarpoolException
     */
    private function validateCommon(array $input, int $minimumSeats): array
    {
        $endpoint = trim((string) ($input['endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new CarpoolException('Indiquez le point de rendez-vous : un parking, une gare, un carrefour.');
        }
        if (mb_strlen($endpoint) > 150) {
            throw new CarpoolException('Le point de rendez-vous est trop long (150 caractères au plus).');
        }

        $seats = (int) ($input['seats'] ?? 0);
        if ($seats < $minimumSeats || $seats > self::MAX_SEATS) {
            throw new CarpoolException('Le nombre de places doit être compris entre ' . $minimumSeats . ' et '
                . self::MAX_SEATS . '.');
        }

        $driverName = trim((string) ($input['driver_name'] ?? ''));
        if ($driverName === '') {
            throw new CarpoolException('Indiquez qui conduit.');
        }
        if (mb_strlen($driverName) > 120) {
            throw new CarpoolException('Le nom du conducteur est trop long (120 caractères au plus).');
        }

        $note = trim((string) ($input['note'] ?? ''));
        if (mb_strlen($note) > 500) {
            throw new CarpoolException('La note est trop longue (500 caractères au plus).');
        }

        return [
            'endpoint' => $endpoint,
            'seats' => $seats,
            'driver_name' => $driverName,
            'phone' => $this->phone($input['phone'] ?? ''),
            'note' => $note !== '' ? $note : null,
        ];
    }

    private function phone(mixed $value): string
    {
        $phone = trim((string) $value);
        if ($phone === '' || preg_match('/^[+0-9][0-9 .\/()-]{5,24}$/', $phone) !== 1) {
            throw new CarpoolException('Indiquez un numéro de téléphone, par exemple 0471 23 45 67.');
        }

        return $phone;
    }

    private function time(
        mixed $value,
        string $refusal = 'Indiquez l\'heure de départ, par exemple 08:30.'
    ): string {
        $time = trim((string) $value);
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time) !== 1) {
            throw new CarpoolException($refusal);
        }

        return $time;
    }

    private function assertDriver(Offer $offer, CarpoolViewer $viewer): void
    {
        if (!$viewer->drives($offer)) {
            throw new CarpoolException('Seul le conducteur de cette voiture peut le faire.');
        }
    }

    private function assertStillAhead(Carpool $carpool): void
    {
        if ($carpool->lastDate() < (new \DateTimeImmutable('today'))->format('Y-m-d')) {
            throw new CarpoolException('Ce covoiturage est passé.');
        }
    }
}
