<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Modules\Rental\Ai\ClarificationDraft;
use Modules\Rental\Ai\RentalAiAssistant;
use Modules\Rental\Ai\RequestSummary;
use Modules\Rental\Ai\ThreadTranscript;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;

/**
 * The policy behind the managers' AI helpers (#1836): when a booking is worth
 * asking the model about, and what of it is handed over.
 *
 * Only the controller's concerns (CSRF, who may ask, the JSON shape) stay
 * outside. Everything returned is a proposal; nothing is stored. `null` means
 * « nothing to offer », whatever the reason — the page shows one message.
 */
final class RentalAiAdvisor
{
    /**
     * The statuses in which the request still waits for an answer. Not
     * « Informations demandées » any more (#1966, D2): no booking is left
     * in it, and a question goes through the booking's messages.
     */
    private const ASKABLE_STATUSES = [BookingStatus::RECEIVED];

    public function __construct(
        private RentalAiAssistant $assistant,
        private RentalPricingRepository $pricingRepository,
        private ?RentalCommunicationService $communicationService = null,
        private ?RentalSentEmailRepository $sentEmails = null
    ) {
    }

    /** Whether the booking's request still waits for an answer, so a precision can be asked. */
    public static function canAskForPrecisions(BookingStatus $status): bool
    {
        return in_array($status, self::ASKABLE_STATUSES, true);
    }

    /**
     * What the request leaves out, and the draft of the message asking for it.
     *
     * @return array{items: list<string>, draft: string}|null
     */
    public function missingInformation(RentalAsset $asset, RentalBooking $booking): ?array
    {
        if (!self::canAskForPrecisions($booking->status)) {
            return null;
        }

        $summary = RequestSummary::of($booking, $asset->name, $this->categoryLabel($asset, $booking));
        $items = ClarificationDraft::items($this->assistant->missingRequestInformation($summary)->value ?? '');
        if ($items === []) {
            return null;
        }

        return ['items' => $items, 'draft' => ClarificationDraft::message($items)];
    }

    /** A few lines on the exchange with the renter, from `ThreadTranscript::MIN_MESSAGES` messages on. */
    public function threadSummary(RentalBooking $booking): ?string
    {
        $entries = BookingMailTimeline::of(
            $this->communicationService?->timeline($booking) ?? [],
            $this->sentEmails?->findForBooking($booking->id) ?? []
        );
        if (count($entries) < ThreadTranscript::MIN_MESSAGES) {
            return null;
        }

        $messages = [];
        foreach ($entries as $entry) {
            // A message that never left says nothing about what the renter
            // was told (« Non envoyé » in Courrier).
            if ($entry['sent'] !== null && $entry['sent']->failed()) {
                continue;
            }
            $messages[] = [
                'direction' => $entry['direction'],
                'at' => $entry['at'],
                'text' => $entry['message'] !== null
                    ? $entry['message']->bodyText
                    : ($entry['sent'] !== null ? $entry['sent']->displayText() : ''),
            ];
        }

        $transcript = ThreadTranscript::of($messages, RequestSummary::known($booking));

        return $this->assistant->summariseThread($transcript)?->value;
    }

    private function categoryLabel(RentalAsset $asset, RentalBooking $booking): ?string
    {
        if ($booking->renterCategoryId === null) {
            return null;
        }
        foreach ($this->pricingRepository->findCategories($asset->id) as $category) {
            if ($category->id === $booking->renterCategoryId) {
                return $category->label;
            }
        }

        return null;
    }
}
