<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Modules\Rental\Ai\ClarificationDraft;
use Modules\Rental\Ai\RentalAiAssistant;
use Modules\Rental\Ai\RequestSummary;
use Modules\Rental\Ai\ThreadTranscript;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalCommunicationService;
use Modules\Rental\Stay\MeterReading;
use Twig\Environment;

/**
 * The three AI helpers of a booking's managers (#1836, §6.36): a meter index
 * read off a photo, what a request leaves out, and a summary of the exchange.
 *
 * **Each endpoint proposes and stores nothing.** It answers
 * `{success: true, …}` with the suggestion, or `{success: false}` with no
 * detail at all — a model that is slow, unreachable or unsure is silence, and
 * the page says only « Pas de proposition de l'IA. ». Authenticated, the
 * asset's managers only, CSRF checked, and absent altogether when the
 * connector is: `RentalAiAssistant::isAvailable()` is the one gate.
 *
 * What leaves for the provider is exactly what `modules/rental/PRIVACY.md`
 * lists: the photo of the dial; the request without its renter's identity;
 * the thread, addresses and phone numbers masked, no attachment.
 */
final class RentalAiController extends AbstractController
{
    /** A photo is reduced by the browser before it is sent; this only bounds a hand-made request. */
    public const MAX_PHOTO_BYTES = 8 * 1024 * 1024;

    private const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        Environment $twig,
        private RentalAuthorizationService $authorizationService,
        private ScoutYearResolver $scoutYearResolver,
        private RentalAssetRepository $assetRepository,
        private RentalBookingRepository $bookingRepository,
        private RentalPricingRepository $pricingRepository,
        private RentalAiAssistant $assistant,
        private ?RentalCommunicationService $communicationService = null,
        private ?RentalSentEmailRepository $sentEmails = null
    ) {
        parent::__construct($twig);
    }

    /**
     * POST /mes-locations/{slug}/ia/compteur — the index on the photo of a
     * dial, in the form a reading field holds (`813,07`).
     *
     * @param array<string, string> $params
     */
    public function meter(Request $request, array $params): Response
    {
        return $this->guarded($request, $params, function (RentalAsset $asset) use ($request): Response {
            $bytes = $this->uploadedPhoto($request->getFile('photo'), $mime);
            if ($bytes === null) {
                return $this->nothing();
            }

            $thousandths = $this->assistant->readMeter($bytes, (string) $mime)?->asThousandths();
            if ($thousandths === null || $thousandths < 0) {
                return $this->nothing();
            }

            return $this->json(['success' => true, 'value' => self::formatIndex($thousandths)]);
        });
    }

    /**
     * POST /mes-locations/{slug}/reservations/{id}/ia/manquant — what the
     * request does not say, as points and as the draft of the message that
     * asks for them. Only while the request waits for an answer.
     *
     * @param array<string, string> $params
     */
    public function missing(Request $request, array $params): Response
    {
        return $this->guarded($request, $params, function (RentalAsset $asset, RentalBooking $booking): Response {
            if (!in_array($booking->status, [BookingStatus::RECEIVED, BookingStatus::INFO_REQUESTED], true)) {
                return $this->nothing();
            }

            $summary = RequestSummary::of($booking, $asset->name, $this->categoryLabel($asset, $booking));
            $items = ClarificationDraft::items($this->assistant->missingRequestInformation($summary)->value ?? '');
            if ($items === []) {
                return $this->nothing();
            }

            return $this->json([
                'success' => true,
                'items' => $items,
                'draft' => ClarificationDraft::message($items),
            ]);
        }, true);
    }

    /**
     * POST /mes-locations/{slug}/reservations/{id}/ia/resume — a few lines
     * on the exchange with the renter, from four messages on. Never kept.
     *
     * @param array<string, string> $params
     */
    public function summary(Request $request, array $params): Response
    {
        return $this->guarded($request, $params, function (RentalAsset $asset, RentalBooking $booking): Response {
            $entries = BookingMailTimeline::of(
                $this->communicationService?->timeline($booking) ?? [],
                $this->sentEmails?->findForBooking($booking->id) ?? []
            );
            if (count($entries) < ThreadTranscript::MIN_MESSAGES) {
                return $this->nothing();
            }

            $messages = [];
            foreach ($entries as $entry) {
                // A message that never left says nothing about what the
                // renter was told (« Non envoyé » in Courrier).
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
            $summary = $this->assistant->summariseThread($transcript)?->value;
            if ($summary === null) {
                return $this->nothing();
            }

            return $this->json(['success' => true, 'summary' => $summary]);
        }, true);
    }

    /** `813,07`: the thousandths as a field holds them, no grouping, no trailing zeros. */
    public static function formatIndex(int $thousandths): string
    {
        $formatted = MeterReading::format($thousandths);

        return rtrim(rtrim(str_replace(' ', '', $formatted), '0'), ',');
    }

    /**
     * CSRF, the asset's managers, the connector — and, for a booking route,
     * the booking, which must belong to that asset. Every refusal is the
     * same shape the page reads.
     *
     * @param array<string, string> $params
     * @param callable(RentalAsset, RentalBooking): Response|callable(RentalAsset): Response $work
     */
    private function guarded(Request $request, array $params, callable $work, bool $needsBooking = false): Response
    {
        $guard = $this->guardCsrfJson($request);
        if ($guard !== null) {
            return $guard;
        }

        $asset = $this->assetRepository->findBySlug((string) ($params['slug'] ?? ''));
        if ($asset === null || !$this->authorizationService->canManageAsset(
            AuthSession::getEmail(),
            $this->scoutYearResolver->getAuthorizationYear()->id,
            $asset
        )) {
            return $this->json(['success' => false], 404);
        }

        if (!$this->assistant->isAvailable()) {
            return $this->nothing();
        }

        if (!$needsBooking) {
            return $work($asset);
        }

        $bookingId = (int) ($params['id'] ?? 0);
        $booking = $bookingId > 0 ? $this->bookingRepository->findById($bookingId) : null;
        if ($booking === null || $booking->assetId !== $asset->id) {
            return $this->json(['success' => false], 404);
        }

        return $work($asset, $booking);
    }

    private function nothing(): Response
    {
        return $this->json(['success' => false]);
    }

    /**
     * The bytes of the photo sent, or null when it is missing, too big or not
     * an image of an allowed type — judged on the file itself, not on what
     * the browser said it was.
     *
     * @param array<string, mixed>|null $file
     */
    private function uploadedPhoto(?array $file, ?string &$mime): ?string
    {
        $mime = null;
        if (
            !is_array($file)
            || is_array($file['name'] ?? null)
            || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        ) {
            return null;
        }
        $path = (string) ($file['tmp_name'] ?? '');
        if ($path === '' || !is_file($path) || (int) filesize($path) > self::MAX_PHOTO_BYTES) {
            return null;
        }

        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($detected) || !in_array($detected, self::PHOTO_MIMES, true)) {
            return null;
        }

        $bytes = file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $mime = $detected;

        return $bytes;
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
