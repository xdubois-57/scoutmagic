<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Modules\Rental\Ai\BookingFile;
use Modules\Rental\Ai\FactState;
use Modules\Rental\Ai\MissingInformation;
use Modules\Rental\Ai\RentalAiAssistant;
use Modules\Rental\Ai\RequestSummary;
use Modules\Rental\Ai\ThreadTranscript;
use Modules\Rental\Booking\BillingIdentity;
use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Pricing\RenterCategory;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;

/**
 * The policy behind the managers' AI helpers (#1836): when a booking is worth
 * asking the model about, and what of it is handed over.
 *
 * Only the controller's concerns (CSRF, who may ask, the JSON shape) stay
 * outside. Everything returned is a proposal; nothing is stored.
 *
 * Every source past the first two is optional, and one that is missing
 * makes its facts **unknown**, never absent (#2002): without the journey,
 * the model is told the steps are unknown; without the bookings, that the
 * billing details are — and nothing unknown is ever asked of the renter.
 */
final class RentalAiAdvisor
{
    public function __construct(
        private RentalAiAssistant $assistant,
        private RentalPricingRepository $pricingRepository,
        private ?RentalCommunicationService $communicationService = null,
        private ?RentalSentEmailRepository $sentEmails = null,
        /** The whole thread since #1966, the tracking page's messages included. */
        private ?RentalThreadService $threads = null,
        /** The booking's steps, read as the dashboard reads them (#2002). */
        private ?RentalJourneyService $journey = null,
        /** The billing details, read only to say whether they are complete (#2002). */
        private ?RentalBookingRepository $bookings = null
    ) {
    }

    /**
     * What is left to ask the renter, from the booking as it stands (#2002),
     * and the draft of the message asking it — the card « Ce qui manque
     * peut-être » and the wand of « Écrire au locataire », whatever the
     * booking's status (#1966, lot E).
     *
     * The model reads the booking's states and the end of the thread; what
     * it proposes is then held to the booking (`MissingInformation`), so a
     * point on something the site already has never reaches the screen.
     * The next step comes from the booking's rules, never from the model.
     */
    public function missingInformation(RentalAsset $asset, RentalBooking $booking): MissingInformation
    {
        $now = new \DateTimeImmutable();
        $milestones = $this->journey?->milestones($booking, $asset, $now);
        $categories = $this->pricingRepository->findCategories($asset->id);
        $file = BookingFile::of(
            $booking,
            $asset->name,
            $asset->arrivalTime,
            $asset->departureTime,
            $this->categoryLabel($categories, $booking),
            $categories !== [],
            $this->billingState($booking),
            $milestones
        );

        $answer = $this->assistant->missingRequestInformation(
            $file->text(),
            ThreadTranscript::of($this->messages($booking, true), RequestSummary::known($booking))
        );
        $found = MissingInformation::fromAnswer($answer?->value, $file);
        if ($found->failed || $milestones === null) {
            return $found;
        }

        return $found->withNextStep(
            BookingJourney::of($milestones, $booking->status, $this->journey->modificationProgress($booking))
                ->headline()
        );
    }

    /** A few lines on the exchange with the renter, from `ThreadTranscript::MIN_MESSAGES` messages on. */
    public function threadSummary(RentalBooking $booking): ?string
    {
        $messages = $this->messages($booking, false);
        if (count($messages) < ThreadTranscript::MIN_MESSAGES) {
            return null;
        }

        $transcript = ThreadTranscript::of($messages, RequestSummary::known($booking));

        return $this->assistant->summariseThread($transcript)?->value;
    }

    /**
     * The thread as the managers read it — the tracking page's messages
     * included since #1966, which the courier alone does not hold — with
     * what never left taken out: a message whose e-mail failed says
     * nothing about what the renter was told (« Non envoyé » in Courrier).
     *
     * $onlyTheConversation keeps the exchange with the renter, as their own
     * page shows it (`visible_to_renter`, #1998): a message they wrote, or
     * one the unit wrote to them — a written one whose e-mail failed
     * included, since the page still shows it. The site's automatic
     * e-mails (their facts are the booking's, which the model reads as
     * states), mail of the unit's box sent to somebody else and mail from
     * an address the page does not take for the renter's stay out.
     *
     * @return list<array{direction: string, at: \DateTimeImmutable, text: string}>
     */
    private function messages(RentalBooking $booking, bool $onlyTheConversation): array
    {
        $entries = $this->threads !== null
            ? $this->threads->managerThread($booking)
            : BookingMailTimeline::of(
                $this->communicationService?->timeline($booking) ?? [],
                $this->sentEmails?->findForBooking($booking->id) ?? []
            );

        $messages = [];
        foreach ($entries as $entry) {
            if ($onlyTheConversation) {
                if (($entry['automatic'] ?? false) === true || ($entry['visible_to_renter'] ?? false) !== true) {
                    continue;
                }
            } else {
                $sent = $entry['sent'] ?? null;
                // Not delivered: failed, still waiting in the outgoing
                // queue, or still on its way (#2188) — the renter has read
                // none of them.
                if (
                    $sent instanceof SentEmail
                    && ($sent->failed() || $sent->isPending() || $sent->beingResent())
                ) {
                    continue;
                }
            }
            $messages[] = [
                'direction' => (string) $entry['direction'],
                'at' => $entry['at'],
                'text' => (string) ($entry['text'] ?? ''),
            ];
        }

        return $messages;
    }

    /** Whether the billing details are complete, by the rule the form holds them to (#1944). */
    private function billingState(RentalBooking $booking): FactState
    {
        if ($this->bookings === null) {
            return FactState::UNKNOWN;
        }

        try {
            BillingIdentity::assertComplete($this->bookings->findBillingIdentity($booking->id));

            return FactState::PRESENT;
        } catch (RentalException) {
            return FactState::ABSENT;
        }
    }

    /** @param array<RenterCategory> $categories */
    private function categoryLabel(array $categories, RentalBooking $booking): ?string
    {
        if ($booking->renterCategoryId === null) {
            return null;
        }

        foreach ($categories as $category) {
            if ($category->id === $booking->renterCategoryId) {
                return $category->label;
            }
        }

        return null;
    }
}
