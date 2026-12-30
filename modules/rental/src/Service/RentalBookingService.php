<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Journal\JournalService;
use Core\Mail\PublicFormName;
use Core\Service\DateInput;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Availability\Occupancy;
use Modules\Rental\Availability\OccupancyProvider;
use Modules\Rental\Booking\BillingIdentity;
use Modules\Rental\Booking\BookingReference;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalModificationRepository;

/**
 * Creating and moving bookings through their life.
 *
 * Also **the occupancy source** the availability calculator has been waiting
 * for since iteration 3: implementing `OccupancyProvider` here is the whole
 * of the wiring, and every calendar, estimate and validation starts
 * accounting for real bookings without a line of the calculator changing.
 *
 * Never reads `$_POST`/`$_SESSION` (ARCHITECTURE.md §13), and never puts a
 * renter's name, email, phone or comment in a journal entry (SECURITY.md §5)
 * — bookings are journaled by id and reference only.
 */
class RentalBookingService implements OccupancyProvider
{
    /**
     * How long the automatic hold lasts by default, in days (#708, IT-01):
     * long enough for a volunteer team to answer, and never past the start
     * of the stay (`automaticHoldUntil()`). It still lapses — a request
     * nobody answers must not keep its dates for ever — and then the
     * request simply goes back to waiting.
     */
    public const DEFAULT_AUTOMATIC_HOLD_DAYS = 30;

    /** The renter's name, as the registration form bounds a parent's (issue #1114). */
    public const MAX_RENTER_NAME_LENGTH = 150;

    /**
     * The longest stay a request may hold automatically (issue #1114).
     * Longer, it is still recorded and answered, but blocks nothing until a
     * manager places an option: nobody has looked at it yet, and a month
     * of somebody else's calendar is not a visitor's to take on their own.
     */
    public const AUTOMATIC_HOLD_MAX_NIGHTS = 30;

    /**
     * How many automatic holds one requester may have running at once,
     * every asset together (issue #1114) — counted on the address and, for
     * a signed-in account, on the account. A family asking for two weekends
     * gets both held; a third request waits like any other, unheld.
     */
    public const MAX_RUNNING_AUTOMATIC_HOLDS = 2;

    /**
     * How many automatic holds anonymous requests from ONE source may have
     * running at once, every asset together (issue #1263). The address a
     * visitor types and the account they are signed in with are theirs to
     * change at every request; the source — an IPv4 address or an IPv6 /64,
     * as for HumanCheck — is not. A little above the per-requester cap, so a
     * household behind one address is not stopped by a neighbour.
     */
    public const MAX_RUNNING_AUTOMATIC_HOLDS_PER_SOURCE = 3;

    /**
     * How many automatic holds anonymous requests may have running on ONE
     * asset at once (issue #1263): beyond it, a new anonymous request is
     * recorded without a hold and waits for a manager, whoever it comes
     * from. A signed-in requester is left to their own cap.
     */
    public const MAX_RUNNING_ANONYMOUS_AUTOMATIC_HOLDS_PER_ASSET = 3;

    private BookingReference $references;

    public function __construct(
        private RentalBookingRepository $bookingRepository,
        private JournalService $journal,
        /**
         * Nullable so the OccupancyProvider half of this class — which is
         * all the calendar needs — can still be built with two arguments.
         * The expiry sweep is the only caller that needs it: a booking it
         * expires takes its modification in progress along (#927, chantier
         * §2.3).
         */
        private ?RentalModificationRepository $modificationRepository = null,
        private ?BookingAudit $bookingAudit = null,
        ?BookingReference $references = null,
        /**
         * The expiry sweep brings an expired booking's receivable to 0
         * (issue #927). Null where nothing expires, or without Finance —
         * the service then raises and moves nothing anyway.
         */
        private ?RentalPaymentService $paymentService = null,
        /**
         * Which address a manager may add to « Autres adresses du
         * locataire » (issue #1106). Null: only Staff d'U may add one —
         * never a free field for everyone — but nothing then knows the
         * unit's own addresses, so that refusal is the rule's alone.
         * public/index.php always wires it.
         */
        private ?\Modules\Rental\Mail\OtherRenterEmailRule $otherEmailRule = null
    ) {
        $this->references = $references ?? BookingReference::secure();
    }

    /**
     * Records a public request: allocates its reference, snapshots the price
     * it was quoted, and places the automatic hold.
     *
     * The caller has already validated the range and verified `HumanCheck` —
     * this method is about persisting a decision, not about deciding.
     *
     * **Except availability, which is decided again here, under the
     * asset's lock** (#927, chantier §2.1). The caller's check ran on the
     * state as it was a moment ago; two visitors sending the same week at
     * the same second both passed it. `$availableUnderLock` is that check
     * once more, run inside the transaction that writes, after every other
     * writer of the asset has let go — the second visitor is told the
     * dates went, in the calculator's own words. The public form always
     * passes it; only fixtures building data omit it.
     *
     * @param array{
     *     name: string,
     *     email: string,
     *     phone: ?string,
     *     organisation: ?string,
     *     purpose: ?string,
     *     comment: ?string
     * } $renter `phone` and `purpose` are required and refused when blank;
     *   `organisation` and `comment` are genuinely optional.
     * @param array{
     *     conditions_version: ?string,
     *     conditions_text: ?string,
     *     privacy_version: ?string,
     *     privacy_text: ?string
     * } $acceptances
     * @param (callable(): string[])|null $availableUnderLock The French reasons the range cannot be had, asked
     *     under the asset's lock; empty means free.
     * @param array<string, ?string>|null $billing What the contract and the invoice are made out to (#1944),
     *     as `BillingIdentity::fromPosted()` reads it: the address and the country are required and refused
     *     here when missing or malformed, BEFORE anything is locked or written. Written in the same
     *     transaction as the booking, so a refusal of either leaves neither — no request, no occupation,
     *     no notification. The public form always passes it; only fixtures building data omit it.
     * @return array{booking: RentalBooking, tracking_token: string}
     * @throws RentalException
     */
    public function createFromPublicRequest(
        int $assetId,
        string $arrivalDate,
        string $departureDate,
        int $units,
        ?int $estimatedPersons,
        ?int $renterCategoryId,
        array $renter,
        ?PriceQuote $estimatedPrice,
        array $acceptances,
        \DateTimeImmutable $now,
        int $automaticHoldDays = self::DEFAULT_AUTOMATIC_HOLD_DAYS,
        ?callable $availableUnderLock = null,
        ?int $requesterAccountId = null,
        ?string $sourceAddress = null,
        ?array $billing = null,
        ?callable $onCreated = null
    ): array {
        $name = trim($renter['name']);
        $email = trim($renter['email']);
        $phone = trim((string) ($renter['phone'] ?? ''));
        $purpose = trim((string) ($renter['purpose'] ?? ''));

        if ($name === '') {
            throw new RentalException('Votre nom est obligatoire.');
        }

        // A name, and nothing else (issue #1114): it is written into the
        // messages the unit sends this renter, so it is bounded, on one
        // line and without a web address — the browser's own limits are a
        // convenience, never the boundary.
        if (mb_strlen($name) > self::MAX_RENTER_NAME_LENGTH) {
            throw new RentalException(
                'Votre nom ne peut pas dépasser ' . self::MAX_RENTER_NAME_LENGTH . ' caractères.'
            );
        }

        $nameViolation = PublicFormName::violation($name);
        if ($nameViolation !== null) {
            throw new RentalException($nameViolation);
        }

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RentalException('Une adresse email valide est obligatoire.');
        }

        // Required as of §22.5, and required HERE rather than only in the
        // browser: a `required` attribute is a convenience for the visitor,
        // never a guarantee to the unit. A manager answering a request needs
        // a number to call when an arrival goes wrong, and needs to know
        // what the hall is being used for before saying yes — a request
        // giving neither costs the first two e-mails of every file.
        //
        // The organisation is deliberately NOT one of these: a family
        // letting the hall for a communion has none, and making it
        // mandatory only makes them invent an answer (§22.5, and the
        // chantier's own « Écarté, explicitement »).
        if ($phone === '') {
            throw new RentalException('Votre téléphone est obligatoire.');
        }

        if ($purpose === '') {
            throw new RentalException("L'objet de la location est obligatoire.");
        }

        // The billing coordinates the contract needs (#1944), refused here
        // like the phone above: the form's `required` is a convenience.
        if ($billing !== null) {
            BillingIdentity::assertComplete($billing);
        }

        // Both boxes are required, and the second is deliberately NOT framed
        // as consent: the processing is necessary to the booking, and calling
        // it consent would misrepresent the legal basis (§6.13).
        if (($acceptances['conditions_version'] ?? null) === null) {
            throw new RentalException('Vous devez accepter les conditions de location.');
        }

        if (($acceptances['privacy_version'] ?? null) === null) {
            throw new RentalException('Vous devez confirmer avoir pris connaissance de la politique de '
                . 'confidentialité.');
        }

        // Decided here for the answer the visitor gets, and DECIDED AGAIN under
        // the asset's lock below: between the public form's own read of the
        // ceilings and this write, other requests may have taken the room
        // (issue #1263). Held in an object so the lock's closure can lower it.
        $hold = new \ArrayObject(['until' => self::automaticHoldUntil($now, $arrivalDate, $automaticHoldDays)]);

        /** @return array{id: int, tracking_token: string} */
        $create = fn(string $reference): array => $this->bookingRepository->create(
            $assetId,
            $reference,
            $arrivalDate,
            $departureDate,
            max(1, $units),
            $estimatedPersons,
            $renterCategoryId,
            [
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'organisation' => $renter['organisation'] ?? null,
                'purpose' => $purpose,
                'comment' => $renter['comment'] ?? null,
            ],
            $estimatedPrice,
            $hold['until'],
            $hold['until'] !== null ? HoldOrigin::AUTOMATIC : null,
            $acceptances['conditions_version'],
            self::hashAcceptedText($acceptances['conditions_text'] ?? ''),
            $acceptances['privacy_version'],
            self::hashAcceptedText($acceptances['privacy_text'] ?? ''),
            $now,
            $requesterAccountId,
            $sourceAddress
        );

        // The booking and its billing coordinates as one write (#1944): this
        // runs inside the asset's lock, whose transaction rolls both back if
        // either fails — a request is never recorded without the address it
        // was sent with.
        /** @return array{id: int, tracking_token: string} */
        $write = function (string $reference) use ($create, $billing, $onCreated): array {
            $created = $create($reference);
            if ($billing !== null) {
                $this->bookingRepository->saveBillingIdentity($created['id'], $billing);
            }
            if ($onCreated !== null) {
                $onCreated($created['id']);
            }

            return $created;
        };

        // The source's own lock, before the asset's and never waited for
        // (issue #1399): the source's ceiling crosses the assets, which the
        // asset's lock does not. A request of the same source being recorded
        // at this very moment holds it, and this one is then recorded
        // without a hold — the very thing a request over a ceiling is — so
        // two requests cannot be given the last place together.
        $lockedSource = null;
        if ($hold['until'] !== null && $requesterAccountId === null && $sourceAddress !== null) {
            if ($this->bookingRepository->lockSource($sourceAddress)) {
                $lockedSource = $sourceAddress;
            } else {
                $hold['until'] = null;
            }
        }

        // Checked and written as one: no other request, option or
        // confirmation of this asset can land between the two. The lock
        // itself failing is the driver's business, never the visitor's —
        // the same sentence as a write that failed.
        try {
            $created = $this->bookingRepository->withAssetLocked(
                $assetId,
                function () use (
                    $availableUnderLock,
                    $write,
                    $hold,
                    $assetId,
                    $requesterAccountId,
                    $sourceAddress,
                    $now
                ): array {
                    $reasons = $availableUnderLock !== null ? $availableUnderLock() : [];
                    if ($reasons !== []) {
                        throw new RentalException(implode(' ', $reasons));
                    }

                    // The anonymous ceilings, counted again with the asset
                    // held: the request is then recorded without a hold,
                    // never refused. Both are exact here: the asset's by the
                    // asset's lock, the source's by the source's own, held
                    // since before this one was taken (issue #1399).
                    if ($hold['until'] !== null
                        && $requesterAccountId === null
                        && $this->anonymousCeilingReached($assetId, $sourceAddress, $now)
                    ) {
                        $hold['until'] = null;
                    }

                    return $this->writeWithFreshReference($write);
                }
            );
        } catch (\PDOException $e) {
            throw new RentalException(self::SUBMISSION_FAILED, 0, $e);
        } finally {
            if ($lockedSource !== null) {
                $this->bookingRepository->unlockSource($lockedSource);
            }
        }

        $booking = $this->bookingRepository->findById($created['id']);
        if ($booking === null) {
            throw new RentalException("La demande n'a pas pu être enregistrée.");
        }

        // Reference and ids only. A renter's name or email in the journal
        // would make it a second, unprotected copy of the personal data the
        // booking table encrypts (SECURITY.md §5). The tracking token is
        // never logged either (§13 of the conventions).
        $this->journal->log(
            'rental',
            'rental_booking_received',
            'info',
            'Demande de location reçue : ' . $booking->reference,
            ['booking_id' => $booking->id, 'asset_id' => $assetId]
        );

        return ['booking' => $booking, 'tracking_token' => $created['tracking_token']];
    }

    /**
     * Writes the booking under a freshly drawn reference, drawing again
     * when the draw collides with one already spent.
     *
     * A collision is one chance in 740 million per pair of bookings
     * ({@see BookingReference}), so a second draw almost never happens and
     * a third practically never does. The bound is there for
     * the case that is not chance at all — a broken random source handing
     * out the same value — where looping forever would hang the visitor's
     * request instead of refusing it.
     *
     * **No `PDOException` may reach the visitor.** This runs on the public
     * request form, where a driver-level message would be both a 500 and a
     * leak of the schema to an anonymous stranger. Whatever happens, the
     * visitor gets one French sentence and the detail goes to the journal
     * through `$previous`.
     *
     * @param callable(string): array{id: int, tracking_token: string} $write
     * @return array{id: int, tracking_token: string}
     * @throws RentalException
     */
    private function writeWithFreshReference(callable $write): array
    {
        $collision = null;
        for ($draw = 0; $draw < self::REFERENCE_DRAWS; $draw++) {
            try {
                $reference = $this->allocateReference();
            } catch (\RuntimeException $e) {
                // The random source itself is broken (`BookingReference::draw()`).
                throw new RentalException(self::SUBMISSION_FAILED, 0, $e);
            }
            try {
                return $write($reference);
            } catch (\PDOException $e) {
                if (!self::isDuplicateKey($e)) {
                    throw new RentalException(self::SUBMISSION_FAILED, 0, $e);
                }
                $collision = $e;
            }
        }

        throw new RentalException(self::SUBMISSION_FAILED, 0, $collision);
    }

    /** How many references one request may draw before it gives up. */
    private const REFERENCE_DRAWS = 3;

    /**
     * What the visitor is told when the write cannot be completed. One
     * sentence, French, naming nothing internal — AGENTS.md § Exception
     * messages that reach a visitor.
     */
    private const SUBMISSION_FAILED =
        "Votre demande n'a pas pu être enregistrée. Réessayez dans un instant ; "
        . "si le problème persiste, contactez l'unité.";

    /**
     * Whether a driver error is a unique-constraint violation.
     *
     * SQLSTATE 23000 covers it on MySQL/MariaDB and on SQLite alike, which
     * is what lets the retry be exercised by the test database rather than
     * only in production.
     */
    private static function isDuplicateKey(\PDOException $e): bool
    {
        return ($e->getCode() === '23000' || $e->getCode() === 23000)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }

    /**
     * A fresh `LOC-XXXXXX`. Uniqueness is the `UNIQUE` index's
     * job, and `writeWithFreshReference()` draws again when it refuses one.
     *
     * @throws \RuntimeException when the random source is broken
     */
    public function allocateReference(): string
    {
        return $this->references->draw();
    }

    /**
     * A hash of the exact text a renter accepted (§6.13).
     *
     * Stored alongside the version so what was agreed can be proven later,
     * even after the wording is reworked — a version string alone would be
     * worthless the first time somebody edits the conditions without
     * bumping it. Never the text itself: the text is not personal data, but
     * copying it onto every booking would bloat the table for nothing.
     */
    public static function hashAcceptedText(string $text): string
    {
        return hash('sha256', trim($text));
    }

    /**
     * Whether the text shown today still matches what this booking's renter
     * accepted. Used by the manager's view to flag a booking whose
     * conditions have since changed.
     */
    public function acceptedTextStillMatches(?string $storedHash, string $currentText): bool
    {
        return $storedHash !== null && hash_equals($storedHash, self::hashAcceptedText($currentText));
    }

    // ── OccupancyProvider ───────────────────────────────────────────────

    /**
     * Every booking holding $assetId over the window, as availability
     * occupancies.
     *
     * One bounded query, and the mapping deliberately discards everything
     * about the renter — a booking, a hold and (later) a manual block all
     * become the same shape, which is what makes them indistinguishable to
     * every public surface (specifications.md §22.2).
     *
     * The filter on `occupiesTheAsset($now)` is what makes a lapsed hold
     * release its dates on this very request rather than on the next run of
     * the expiry task. The SQL prefilter cannot do it alone: the repository
     * query is also what the manager's calendar lists, and a manager must
     * still see a request whose hold has run out.
     *
     * @return Occupancy[]
     */
    public function findOccupancies(
        int $assetId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        \DateTimeImmutable $now
    ): array {
        $occupying = array_filter(
            $this->bookingRepository->findOccupyingBetween(
                $assetId,
                $from->format('Y-m-d'),
                $to->format('Y-m-d')
            ),
            static fn(RentalBooking $booking) => $booking->occupiesTheAsset($now)
        );

        return array_values(array_map(
            static fn(RentalBooking $booking) => $booking->toOccupancy(),
            $occupying
        ));
    }

    // ── Tracking ────────────────────────────────────────────────────────

    /**
     * The booking a tracking token unlocks, or null.
     *
     * Verifies possession before returning anything, and returns null for
     * both "no such booking" and "wrong token" so the caller cannot probe
     * which references exist (§13 of the conventions).
     */
    public function findByTrackingToken(int $bookingId, string $token): ?RentalBooking
    {
        if ($token === '' || !$this->bookingRepository->verifyTrackingToken($bookingId, $token)) {
            return null;
        }

        return $this->bookingRepository->findById($bookingId);
    }

    /**
     * A booking by its id alone, for code that already knows whose it is —
     * never for an id taken from a request: that is findByTrackingToken().
     */
    public function findById(int $bookingId): ?RentalBooking
    {
        return $this->bookingRepository->findById($bookingId);
    }

    /**
     * A booking's tracking token, for the renter and nobody else: in an
     * e-mail to them, or in the redirect that answers their own signed-in
     * request (RentalRequestController::answerRequest()).
     *
     * Null when there is none to read. The caller decides what that means:
     * a decision email skips its link rather than failing the decision —
     * a booking that got confirmed but whose email carried no link is a
     * problem; a confirmation that did not happen because of it is worse.
     */
    public function trackingTokenFor(int $bookingId): ?string
    {
        return $this->bookingRepository->trackingTokenOf($bookingId);
    }

    /**
     * Mints a new tracking token, invalidating the old one. The previous
     * link stops working immediately.
     *
     * @param int|null $actorUserAccountId the account that asked, for the journal
     */
    public function regenerateTrackingToken(int $bookingId, ?int $actorUserAccountId = null): string
    {
        $token = $this->bookingRepository->regenerateTrackingToken($bookingId);

        $this->journal->log(
            'rental',
            'rental_tracking_token_regenerated',
            'security',
            'Lien de suivi régénéré pour une réservation',
            ['booking_id' => $bookingId],
            $actorUserAccountId
        );

        return $token;
    }

    /**
     * The renter's new address, checked before anything changes (issue
     * #2076): a valid address, and not the one the booking already has.
     *
     * @throws RentalException in French
     */
    public function checkReplacementRenterEmail(RentalBooking $booking, string $email): string
    {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
            throw new RentalException("Cette adresse e-mail n'est pas valide.");
        }
        $current = RentalBookingRepository::normalizeEmail($booking->renterEmail);
        if (RentalBookingRepository::normalizeEmail($email) === $current) {
            throw new RentalException('Cette adresse est déjà celle du locataire.');
        }

        return $email;
    }

    /**
     * Replaces the renter's address and mints the new tracking link, as one
     * write (issue #2076): the old address keeps neither the link nor any
     * hold on the booking's mail (`RentalBookingRepository::replaceRenterEmail()`).
     * Called under the booking's lock, by « Régénérer le lien »'s own path,
     * so the hour's ceiling of #2037 counts it. The journal names the
     * account that did it and no address.
     *
     * @return string the new tracking token, for the e-mail to the new address only
     */
    public function replaceRenterEmail(RentalBooking $booking, string $email, ?int $actorUserAccountId): string
    {
        // The address read again under the lock: another manager's
        // replacement in between is the one to retire, not the address
        // this page was opened with.
        $current = $this->bookingRepository->findById($booking->id) ?? $booking;
        $this->bookingRepository->replaceRenterEmail($current, $email);
        $this->journal->log(
            'rental',
            'rental_renter_email_replaced',
            'security',
            "Adresse e-mail du locataire remplacée pour une réservation : l'ancienne ne rattache plus rien",
            ['booking_id' => $booking->id],
            $actorUserAccountId
        );
        // On the booking's history too, where its other managers read it.
        $this->bookingAudit?->record(
            $booking->id,
            BookingAudit::RENTER_EMAIL_REPLACED,
            null,
            RentalBookingRepository::normalizeEmail($email),
            'Adresse remplacée ; nouveau lien de suivi créé',
            null,
            $actorUserAccountId
        );

        return $this->regenerateTrackingToken($booking->id, $actorUserAccountId);
    }

    /**
     * A manager adds one of the « Autres adresses du locataire » (#720,
     * step 5): mail from or to it is matched like the renter's own, within
     * the booking's window. Staff d'U may type any address but the unit's
     * own; any other manager only one already on the booking's mail
     * (`OtherRenterEmailRule`, issue #1106).
     *
     * @throws RentalException
     */
    public function addOtherRenterEmail(
        RentalBooking $booking,
        string $email,
        ?int $actorMemberId,
        bool $actorIsUnitStaff = false
    ): void {
        $normalized = RentalBookingRepository::normalizeEmail($email);
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new RentalException("Cette adresse e-mail n'est pas valide.");
        }
        if ($this->bookingRepository->isAddressOfBooking($booking, $normalized)) {
            throw new RentalException('Cette adresse est déjà celle du locataire pour cette réservation.');
        }
        // Issue #1106: an address added here files the unit's mail with it
        // on this booking, for its managers to read.
        $refusal = $this->otherEmailRule === null
            ? ($actorIsUnitStaff ? null : "Seul le staff d'unité peut ajouter une adresse.")
            : $this->otherEmailRule->refusal($booking, $normalized, $actorIsUnitStaff);
        if ($refusal !== null) {
            throw new RentalException($refusal);
        }
        if (!$this->bookingRepository->addRenterEmail($booking->id, $normalized)) {
            throw new RentalException("L'adresse n'a pas pu être ajoutée.");
        }

        $this->bookingAudit?->record(
            $booking->id,
            BookingAudit::OTHER_EMAIL_CHANGED,
            null,
            $normalized,
            null,
            $actorMemberId
        );
    }

    /**
     * The addresses a manager who is not Staff d'U may choose from: the
     * ones already on the booking's own mail (issue #1106).
     *
     * @return list<string>
     */
    public function otherRenterEmailChoices(RentalBooking $booking): array
    {
        return $this->otherEmailRule?->seenAddresses($booking) ?? [];
    }

    /**
     * A manager removes one of them — typed in by hand or « ajoutée
     * automatiquement ». The messages already filed stay where they are;
     * only the next ones are no longer matched through it.
     *
     * @throws RentalException
     */
    public function removeOtherRenterEmail(RentalBooking $booking, int $id, ?int $actorMemberId): void
    {
        $removed = null;
        foreach ($this->bookingRepository->otherRenterEmails($booking->id) as $other) {
            if ($other->id === $id) {
                $removed = $other;
            }
        }
        if ($removed === null || !$this->bookingRepository->removeRenterEmail($booking->id, $id)) {
            throw new RentalException("Cette adresse n'appartient pas à cette réservation.");
        }

        $this->bookingAudit?->record(
            $booking->id,
            BookingAudit::OTHER_EMAIL_CHANGED,
            $removed->email,
            null,
            null,
            $actorMemberId
        );
    }

    /**
     * How many days a public request's automatic hold lasts: the
     * configured period, or 0 — no hold at all — when the request may not
     * take its dates on its own (issue #1114):
     *
     * - **longer than AUTOMATIC_HOLD_MAX_NIGHTS**: a long stay is answered
     *   by a manager before it blocks anything;
     * - **the requester already has MAX_RUNNING_AUTOMATIC_HOLDS running**,
     *   on their address (compared without its « +tag ») or their account:
     *   the next one waits;
     * - **an anonymous requester's source already has
     *   MAX_RUNNING_AUTOMATIC_HOLDS_PER_SOURCE running**, or **the asset
     *   already has MAX_RUNNING_ANONYMOUS_AUTOMATIC_HOLDS_PER_ASSET anonymous
     *   ones** (issue #1263): the address a visitor types is theirs to
     *   change at every request, so the cap cannot rest on it alone. A
     *   signed-in requester answers to their account's cap.
     *
     * Whichever of these applies, the request is recorded and answered as
     * usual and the visitor is never told which one: it simply does not show
     * its dates as taken. A request overlapping a hold already
     * running needs no rule here: those dates are occupied, and the
     * availability check refuses it.
     *
     * Read by the public form before it calls createFromPublicRequest(),
     * outside the asset's lock. Two requests from one person at the same
     * second can each see one hold fewer than there will be — an
     * acceptable miss for a ceiling that exists to stop a visitor taking
     * the calendar, not to count to the unit.
     */
    public function automaticHoldDaysFor(
        string $arrivalDate,
        string $departureDate,
        string $renterEmail,
        ?int $requesterAccountId,
        int $configuredDays,
        \DateTimeImmutable $now,
        ?int $assetId = null,
        ?string $sourceAddress = null
    ): int {
        if ($configuredDays <= 0) {
            return 0;
        }

        $arrival = DateInput::iso($arrivalDate);
        $departure = DateInput::iso($departureDate);
        if ($arrival === null || $departure === null
            || (int) $arrival->diff($departure)->days > self::AUTOMATIC_HOLD_MAX_NIGHTS
        ) {
            return 0;
        }

        $running = $this->bookingRepository->countRunningAutomaticHolds(
            trim($renterEmail),
            $requesterAccountId,
            $now
        );

        if ($running >= self::MAX_RUNNING_AUTOMATIC_HOLDS) {
            return 0;
        }

        // Only an anonymous request is counted on its source and on the
        // asset: a signed-in one is bounded by its account just above.
        if ($requesterAccountId === null && $this->anonymousCeilingReached($assetId, $sourceAddress, $now)) {
            return 0;
        }

        return $configuredDays;
    }

    /**
     * Whether an ANONYMOUS request has no room left for an automatic hold:
     * its source already has MAX_RUNNING_AUTOMATIC_HOLDS_PER_SOURCE running,
     * or its asset already has MAX_RUNNING_ANONYMOUS_AUTOMATIC_HOLDS_PER_ASSET
     * (issue #1263). Asked outside the lock for the visitor's answer and again
     * under the asset's lock for the write.
     */
    private function anonymousCeilingReached(?int $assetId, ?string $sourceAddress, \DateTimeImmutable $now): bool
    {
        if ($sourceAddress !== null
            && $this->bookingRepository->countRunningAutomaticHoldsFromSource($sourceAddress, $now)
                >= self::MAX_RUNNING_AUTOMATIC_HOLDS_PER_SOURCE
        ) {
            return true;
        }

        return $assetId !== null
            && $this->bookingRepository->countRunningAnonymousAutomaticHoldsOnAsset($assetId, $now)
                >= self::MAX_RUNNING_ANONYMOUS_AUTOMATIC_HOLDS_PER_ASSET;
    }

    /**
     * When a request's automatic hold ends: `$days` after it arrived, but
     * **never past the start of the stay** (#708, IT-01) — a request
     * received on 1 October for a stay on the 10th must not be told « nous
     * bloquons ces dates jusqu'au 31 octobre ». Null when the hold is off
     * (0 days) or the stay has already begun.
     *
     * Pure: also what the contract's minimum hold is capped by (IT-13).
     */
    public static function automaticHoldUntil(
        \DateTimeImmutable $now,
        string $arrivalDate,
        int $days
    ): ?\DateTimeImmutable {
        if ($days <= 0) {
            return null;
        }

        return self::capAtArrival($now->modify('+' . $days . ' days'), $now, $arrivalDate);
    }

    /**
     * `$until`, or the start of the stay if that comes first; null when the
     * stay has already started, since there is nothing left to hold.
     */
    public static function capAtArrival(
        \DateTimeImmutable $until,
        \DateTimeImmutable $now,
        string $arrivalDate
    ): ?\DateTimeImmutable {
        // Midnight of the arrival day on $now's own clock, whatever the
        // default zone: DateInput checks the shape, $now carries the zone.
        $day = DateInput::iso($arrivalDate);
        $arrival = $day?->setTimezone($now->getTimezone())
            ->setDate((int) $day->format('Y'), (int) $day->format('n'), (int) $day->format('j'))
            ->setTime(0, 0);
        if ($arrival !== null && $arrival < $until) {
            $until = $arrival;
        }

        return $until > $now ? $until : null;
    }

    // ── Hold expiry (specifications.md §22.5) ─────────────────────────────────────────────

    /**
     * Processes every lapsed temporary hold.
     *
     * The two origins mean different things, which is the whole reason the
     * origin is stored:
     *
     * - `automatic` — nobody promised anything, so the request just goes
     *   back to waiting and the dates are released. Its status is untouched.
     * - `manager` — an option was promised with a deadline and not taken up,
     *   so the booking becomes **expired** and releases the dates. Not once
     *   the contract has gone out: then it is released like an automatic
     *   hold (`RentalBooking::lapseEndsTheBooking()`, #708, IT-13).
     *
     * A booking already confirmed keeps its dates whatever its hold said: it
     * is held by its status now, and clearing the hold is just tidying up.
     * A booking held firmly by a signed copy is not touched at all.
     *
     * **Decided under the asset's lock, on the booking read again there**
     * (#1966, N1): the list is read without it, and a confirmation, a
     * contract sent, a copy received or an option renewed may land between
     * that read and the write. Every write is then a compare-and-set on the
     * status and the deadline read under the lock, so whatever slipped in
     * wins and the booking is simply left for what it now is.
     *
     * @return array{released: int, expired: int}
     */
    public function expireLapsedHolds(\DateTimeImmutable $now): array
    {
        $counts = ['released' => 0, 'expired' => 0];

        foreach ($this->bookingRepository->findWithLapsedHold($now) as $candidate) {
            $outcome = $this->bookingRepository->withAssetLocked(
                $candidate->assetId,
                fn(): ?string => $this->settleLapsedHold($candidate->id, $now)
            );
            if ($outcome === 'expired') {
                $this->afterExpiry($this->bookingRepository->findById($candidate->id) ?? $candidate);
            }
            if ($outcome !== null) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /**
     * One lapsed hold, under the asset's lock: 'released', 'expired', or
     * null when nothing lapsed any more by the time the lock was taken —
     * renewed, cleared, held firmly, confirmed or ended in between.
     *
     * @return 'released'|'expired'|null
     */
    private function settleLapsedHold(int $bookingId, \DateTimeImmutable $now): ?string
    {
        $booking = $this->bookingRepository->findById($bookingId);
        $lapsed = $booking?->holdUntil;
        if ($booking === null || $lapsed === null || $lapsed > $now) {
            return null;
        }

        if ($booking->status->isFinal() || $booking->status === BookingStatus::CONFIRMED) {
            // Nothing to decide: just drop the stale deadline.
            $this->bookingRepository->clearHoldIf($booking->id, $lapsed);

            return null;
        }

        // Held firmly by a signed copy (#927, chantier §2.1): never
        // touched — not released, not expired, its deadline kept for a
        // refused copy to fall back on.
        if ($booking->holdsFirmly()) {
            return null;
        }

        if (!$booking->lapseEndsTheBooking()) {
            // The request goes back to waiting; the lapse is remembered so
            // the booking page can warn that the dates are free again.
            return $this->bookingRepository->releaseLapsedHold($booking->id, $lapsed) ? 'released' : null;
        }

        if (!$this->bookingRepository->expireLapsedOption($booking->id, $booking->status, $lapsed, $now)) {
            return null;
        }
        // In the same transaction: the expiry and the end of a modification
        // in progress land together (#927, chantier §2.3), and the booking's
        // history says it like any other end (#1966, N3).
        $this->cancelModificationInProgress($booking->id, $now);
        // Pending from this commit on (#1966, N8).
        $this->paymentService?->expectReceivableAt($booking->id, 0);
        $this->bookingAudit?->record(
            $booking->id,
            BookingAudit::STATUS_CHANGED,
            $booking->status->label(),
            BookingStatus::EXPIRED->label(),
            'Option échue sans confirmation : la réservation a expiré et ses dates sont libérées',
            null
        );

        return 'expired';
    }

    /** What follows an expiry once it is committed. */
    private function afterExpiry(RentalBooking $booking): void
    {
        // Nothing is owed for an expired option any more; what came
        // in shows as an overpayment. Never throws.
        $this->paymentService?->abandonAmount($booking);

        $this->journal->log(
            'rental',
            'rental_booking_expired',
            'info',
            'Option de location expirée : ' . $booking->reference,
            ['booking_id' => $booking->id]
        );
    }

    /**
     * A booking that has just expired takes its modification in progress
     * along (#927, chantier §2.3) — `RentalOperationsService::changeStatus()`
     * does the same whenever a manager ends one; the sweep reaches the same
     * final status by another road.
     *
     * No actor: nobody decided this, the deadline did. That is what makes
     * the timeline entry read as automatic (§8.66).
     */
    private function cancelModificationInProgress(int $bookingId, \DateTimeImmutable $now): void
    {
        $cancelled = $this->modificationRepository?->cancelActiveFor($bookingId, null, $now);
        if ($cancelled === null) {
            return;
        }

        $this->bookingAudit?->record(
            $bookingId,
            BookingAudit::MODIFICATION,
            null,
            'Annulée',
            'Modification annulée avec la réservation : ' . $cancelled->summary(),
            null
        );
    }
}
