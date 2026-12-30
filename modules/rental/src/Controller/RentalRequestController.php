<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Creation\CreationClaim;
use Core\Creation\CreationGuard;
use Core\Creation\CreationOwner;
use Core\Creation\CreationToken;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Notification\NotificationService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\HumanCheck\HumanCheckService;
use Core\Service\DateInput;
use Core\Service\IntegerInput;
use Modules\Calendar\Api\IcsFeedBuilderInterface;
use Modules\Rental\Availability\BookingConstraints;
use Modules\Rental\Booking\BillingIdentity;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RequestReceipt;
use Modules\Rental\Booking\TrackingPage;
use Modules\Rental\Calendar\RenterFeedBuilder;
use Modules\Rental\Document\RentalDocument;
use Modules\Rental\Mail\MessageSubmission;
use Modules\Rental\Pricing\PricingRequest;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Service\ManagerRecipientResolver;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalConditionsService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalManagerService;
use Modules\Rental\Service\RentalOperationsService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Support;
use Twig\Environment;

/**
 * The public request form and the renter's tracking page — the two `public`
 * surfaces where a non-member interacts with a booking.
 *
 * **The tracking page is protected by a capability token, not by a session.**
 * A renter has no account and never will (§6.26), so possession of the token
 * *is* the authorisation — and the token is given by e-mail only, never to
 * the browser that sent the request, because the address was typed and not
 * proven (issue #2024; a visitor signed in with that address excepted). That
 * makes three rules absolute here: the token is
 * verified before anything is loaded, a wrong token and an unknown booking
 * are answered identically so the page cannot be used to probe which
 * references exist, and the token is never written to a log or a journal
 * entry (§13 of the conventions).
 *
 * **Never rendered on the tracking page** (§6.26): internal comments, notes
 * on a damage still being assessed, or any downloadable file. What the renter
 * does get is the full, live price breakdown — every line, every change,
 * immediately.
 */
class RentalRequestController extends AbstractController
{
    private const HUMAN_CHECK_FORM_KEY = 'rental_request';

    /**
     * Requests one signed-in account may send in an hour (issue #1536) —
     * wide, by the maintainer's decision, so that a manager typing in
     * several requests never meets it.
     */
    public const MAX_REQUESTS_PER_ACCOUNT_PER_HOUR = 30;

    /** The notification a new request raises (#708, IT-05). */
    public const NEW_REQUEST_NOTIFICATION = 'rental.new_request';

    public function __construct(
        Environment $twig,
        private RentalAssetRepository $assetRepository,
        private RentalBookingService $bookingService,
        private RentalAvailabilityService $availabilityService,
        private RentalPricingService $pricingService,
        private RentalBookingMailService $mailService,
        private RentalManagerService $managerService,
        private ScoutYearService $scoutYearService,
        private HumanCheckService $humanCheckService,
        private SettingService $settingService,
        private RentalOperationsService $operationsService,
        /**
         * The conditions as versions (issue #494): the form shows the one
         * in force and carries its version, and a submission is accepted
         * only against that same version.
         */
        private RentalConditionsService $conditionsService,
        /**
         * Optional (§6.32): null without the `calendar` module, in which
         * case the renter's page simply offers no ICS link. Only the ICS
         * generator is borrowed — no calendar row is ever involved.
         */
        /**
         * The calendar's PUBLISHED feed-formatting Api (ARCHITECTURE.md
         * §7.5) — null with the module disabled, and the tracking page
         * simply offers no ICS link.
         */
        private ?IcsFeedBuilderInterface $icsBuilder = null,
        private ?RenterFeedBuilder $renterFeedBuilder = null,
        /**
         * « Nouvelle demande de location » (#708, IT-05): a notification,
         * not a direct email, to the people the shared rule names. Null
         * leaves the managers to find the request on their pages.
         */
        private ?NotificationService $notificationService = null,
        private ?ManagerRecipientResolver $recipientResolver = null,
        /**
         * The contract's two signatures (#708, IT-16): the renter sends
         * their signed copy from this page and downloads the contract
         * signed by both parties — the one file this page ever serves.
         * Null offers neither.
         */
        private ?\Modules\Rental\Service\RentalSignedContractService $signedContractService = null,
        private ?\Modules\Rental\Service\RentalDocumentService $documentService = null,
        private ?\Core\File\UploadHandler $uploadHandler = null,
        /** Whether a contract still says what its booking says (#708, IT-20). */
        private ?\Modules\Rental\Service\RentalContractValidityService $contractValidity = null,
        /**
         * How to pay, with the SEPA QR (chantier #927, §2.4), once the
         * booking has a receivable. Null shows no payment block.
         */
        private ?\Modules\Rental\Service\RentalPaymentService $paymentService = null,
        /**
         * « Incidents et dégâts » (#980): the decided incidents and whether
         * one is still being assessed. Null shows no such section.
         */
        private ?\Modules\Rental\Service\RentalStayService $stayService = null,
        /**
         * Where a manager who could not be told of a request is said
         * (#1221). Null — a controller built without it — leaves that to
         * the server's log.
         */
        private ?\Core\Journal\JournalService $journalService = null,
        /**
         * The site's privacy policy in force (chantier RGPD, IT-06): the
         * text a renter takes note of, and its archived version, which the
         * booking cites. Null — a controller built without it — records
         * the empty text.
         */
        private ?\Core\Privacy\PrivacyPolicyService $privacyPolicy = null,
        /**
         * « Envoyer un message » from the tracking page, and the exchange
         * the page shows (#1966, lot C, D10). Null offers neither.
         */
        private ?\Modules\Rental\Service\RentalThreadService $threadService = null,
        /**
         * One send, one request (issue #2217). A guard without storage, the
         * default, protects nothing.
         */
        private CreationGuard $creations = new CreationGuard(),
        /**
         * Whether the first send's acknowledgement left, asked when a second
         * send is answered with its request. Null takes it for granted.
         */
        private ?\Modules\Rental\Repository\RentalSentEmailRepository $sentEmails = null
    ) {
        parent::__construct($twig);
    }

    /**
     * POST /locations/suivi/{id}/{token}/contrat — the renter sends their
     * signed copy of the contract: a PDF, a scan or a photo (#708, IT-16).
     *
     * The token is verified exactly as on the GET. The file goes through
     * `UploadHandler` like any manager's upload — real MIME check, a name
     * nobody chose, EXIF stripped from a photo, stored outside `public/`
     * and reachable only by the asset's managers.
     *
     * @param array<string, string> $params
     */
    public function uploadSignedCopy(Request $request, array $params): Response
    {
        $dashboard = self::trackingUrl($params, TrackingPage::DASHBOARD);
        if (($guard = $this->guardCsrf($request, $dashboard)) !== null) {
            return $guard;
        }

        $booking = $this->bookingService->findByTrackingToken(
            (int) ($params['id'] ?? 0),
            (string) ($params['token'] ?? '')
        );
        if ($booking === null) {
            return new Response('Not Found', 404);
        }
        $asset = $this->assetRepository->findById($booking->assetId);
        if ($asset === null || $this->signedContractService === null || $this->uploadHandler === null) {
            return new Response('Not Found', 404);
        }

        try {
            // Said before the file is even stored: a copy nobody expects
            // must not land on disk first — nor one whose dates went to
            // somebody else since the hold lapsed (#927, chantier §2.1).
            $refusal = $this->signedContractService->whyNoCopy($booking, $asset);
            if ($refusal !== null) {
                throw new \Modules\Rental\Service\RentalException($refusal);
            }

            $uploaded = $request->getFile('signed_copy');
            if ($uploaded === null || (int) ($uploaded['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new \Modules\Rental\Service\RentalException('Choisissez le fichier de votre copie signée.');
            }

            try {
                $fileId = $this->uploadHandler->handle(
                    $uploaded,
                    \Modules\Rental\Service\RentalDocumentService::STORAGE_SUBDIRECTORY,
                    \Modules\Rental\Service\RentalSignedContractService::COPY_MIMES,
                    \Modules\Rental\Service\RentalSignedContractService::MAX_COPY_BYTES,
                    \Modules\Rental\Service\RentalDocumentService::FILE_ROLE_MIN,
                    'rental',
                    null,
                    \Modules\Rental\Service\RentalDocumentService::OWNER_TYPE,
                    $booking->id,
                    encryptAtRest: true
                );
            } catch (\Core\File\UploadException $e) {
                // French and meant for the visitor (« Le fichier dépasse la
                // taille maximale autorisée »): the one thing that says
                // what to do.
                throw new \Modules\Rental\Service\RentalException($e->getMessage(), 0, $e);
            }

            try {
                $this->signedContractService->receiveCopy($booking, $asset, $fileId);
            } catch (\Modules\Rental\Service\RentalException $e) {
                // Refused under the lock — another copy sent at the same
                // instant was filed first (#1538): the file just stored is
                // listed nowhere and would stay on the disk for ever, a
                // signed contract among them. The manager's path does the
                // same.
                $this->documentService?->discardUnusedUpload($fileId);
                throw $e;
            }
            FlashMessage::set(
                'success',
                'Votre copie signée est bien reçue. Nous la vérifions et vous renvoyons le contrat signé '
                    . 'par les deux parties.'
            );
        } catch (\Modules\Rental\Service\RentalException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($dashboard . '#contrat');
    }

    /**
     * GET /locations/suivi/{id}/{token}/contrat-signe.pdf — the contract
     * signed by both parties, and nothing else (#708, IT-16).
     *
     * **The one file a tracking token ever opens.** It is a capability for
     * this booking's page, not a file credential: this route serves the
     * countersigned contract of THIS booking, after the same check as the
     * page, and there is no id of a document in its address to change. A
     * wrong token, an unknown booking and a contract not countersigned yet
     * get the same answer. It is the fifth deliberate exception to
     * « every download through FileAccessGuard », written down as such in
     * SECURITY.md §6 — anything that widens it reopens that paragraph.
     *
     * @param array<string, string> $params
     */
    public function downloadSignedContract(Request $request, array $params): Response
    {
        return $this->contractPdf(
            $params,
            fn(RentalBooking $booking): ?RentalDocument => $this->signedContractService?->finalContract($booking->id),
            static fn(RentalBooking $booking, RentalDocument $contract): string
                => 'contrat-signe-' . $booking->reference
        );
    }

    /**
     * GET /locations/suivi/{id}/{token}/contrat.pdf — the contract the
     * renter is to sign, exactly as it was sent to them (#1945).
     *
     * **The second file a tracking token opens, chosen the same way as the
     * first** (SECURITY.md §6): nothing in the address names a document;
     * the server picks, for THIS booking only, the contract a copy filed
     * now answers — `RentalSignedContractService::contractToSign()`, which
     * is never a draft, a version superseded, a replacement not sent or a
     * contract of a booking abandoned. Anything else gets the 404 a wrong
     * token gets.
     *
     * @param array<string, string> $params
     */
    public function downloadSentContract(Request $request, array $params): Response
    {
        return $this->contractPdf(
            $params,
            fn(RentalBooking $booking): ?RentalDocument => $this->signedContractService?->contractToSign($booking),
            static fn(RentalBooking $booking, RentalDocument $contract): string => 'contrat-'
                . $booking->reference . '-v' . $contract->version
        );
    }

    /**
     * The one PDF a tracking URL serves: the booking its token opens, the
     * contract `$select` chooses for it, and a 404 indistinguishable from a
     * wrong token when either is missing or its file is gone — never
     * another document in its place. Downloaded, kept by nothing on the
     * way, and never indexed.
     *
     * @param array<string, string> $params
     * @param \Closure(RentalBooking): ?RentalDocument $select
     * @param \Closure(RentalBooking, RentalDocument): string $name the file name, without `.pdf`
     */
    private function contractPdf(array $params, \Closure $select, \Closure $name): Response
    {
        $booking = $this->bookingService->findByTrackingToken(
            (int) ($params['id'] ?? 0),
            (string) ($params['token'] ?? '')
        );
        $contract = $booking !== null ? $select($booking) : null;
        $path = $contract !== null ? $this->documentService?->readablePath($contract) : null;
        if ($booking === null || $contract === null || $path === null) {
            return new Response('Not Found', 404);
        }

        return (new Response((string) file_get_contents($path)))
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $name($booking, $contract) . '.pdf"')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * GET /locations/suivi/{id}/{token}/calendrier.ics — the renter's own
     * feed (§6.32).
     *
     * **Nothing is stored and `FileAccessGuard` is not involved**: this is
     * not a file, it is a document generated from the booking on request.
     * The capability token is the same one that opens their page, verified
     * the same way, and it grants exactly this one booking.
     *
     * A cancelled booking produces a **cancelled event, not an error** — a
     * renter who subscribed needs the entry to disappear from their phone,
     * which only happens if the feed keeps saying it is off.
     *
     * @param array<string, string> $params
     */
    public function renterFeed(Request $request, array $params): Response
    {
        if ($this->icsBuilder === null || $this->renterFeedBuilder === null) {
            return new Response('Not Found', 404);
        }

        $token = (string) ($params['token'] ?? '');
        $booking = $this->bookingService->findByTrackingToken((int) ($params['id'] ?? 0), $token);
        if ($booking === null) {
            // The same answer as a wrong token anywhere else in this
            // controller: never an oracle for which references exist.
            return new Response('Not Found', 404);
        }

        $asset = $this->assetRepository->findById($booking->assetId);
        if ($asset === null) {
            return new Response('Not Found', 404);
        }

        // The contacts and the emergency number on the same terms as the
        // page (#1538): a confirmed booking's, never a mere request's.
        $showsContacts = $booking->showsRenterContacts(new \DateTimeImmutable());
        $scoutYearId = (int) $this->scoutYearService->getCurrentYear()['id'];
        $event = $this->renterFeedBuilder->build(
            $booking,
            $asset,
            $token,
            $showsContacts ? $this->managerService->listRenterContactsForAsset($asset->id, $scoutYearId) : [],
            $showsContacts
        );

        return (new Response(
            $this->icsBuilder->buildVirtualCalendar($this->renterFeedBuilder->calendarName($booking), [$event])
        ))
            ->setHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="location.ics"')
            // Its address carries the tracking token, its body the contacts:
            // no shared cache keeps a copy.
            ->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /locations/{slug}/demande — the request form (§6.13).
     *
     * @param array<string, string> $params
     */
    public function form(Request $request, array $params): Response
    {
        $asset = $this->publicAsset((string) ($params['slug'] ?? ''));
        if ($asset === null) {
            return new Response('Not Found', 404);
        }

        return $this->renderForm($asset, $request, []);
    }

    /**
     * POST /locations/{slug}/demande
     *
     * @param array<string, string> $params
     */
    public function submit(Request $request, array $params): Response
    {
        $asset = $this->publicAsset((string) ($params['slug'] ?? ''));
        if ($asset === null) {
            return new Response('Not Found', 404);
        }

        if (($guard = $this->guardCsrf($request, '/locations/' . $asset->slug)) !== null) {
            return $guard;
        }

        // A double tap is one request, one acknowledgement and one alert
        // (issue #2217). Around every check, not after them: by the time the
        // second send is judged, the first holds the dates and has used up
        // the human check. The session's token, signed in or not: the form is
        // open to everybody.
        return $this->creations->once(
            'rental.request',
            CreationOwner::session(),
            $request->getBody(CreationToken::FIELD),
            fn (CreationClaim $claim): Response => $this->fileRequest($asset, $request, $claim),
            fn (int $bookingId): Response => $this->answerFiledRequest($asset, $bookingId),
            fn (): Response => $this->creationStillRunning('/locations/' . $asset->slug . '/demande')
        );
    }

    /** The submission itself: every check, the booking and its e-mails. */
    private function fileRequest(RentalAsset $asset, Request $request, CreationClaim $claim): Response
    {
        // HumanCheck before anything else. An identified visitor skips its
        // three barriers, but not a ceiling per account (issue #1536): each
        // request sends an acknowledgement to an address it typed and
        // notifies the managers.
        $humanCheck = $this->humanCheckService->verify(
            self::HUMAN_CHECK_FORM_KEY,
            AuthSession::isAuthenticated(),
            $request->getBodyAll(),
            $request->getServer('REMOTE_ADDR'),
            sessionAccountId: AuthSession::getUserAccountId(),
            accountMaxPerHour: self::MAX_REQUESTS_PER_ACCOUNT_PER_HOUR
        );

        if ($humanCheck->reason === HumanCheckService::ACCOUNT_RATE_LIMITED) {
            return $this->renderForm($asset, $request, [
                'Trop de demandes envoyées depuis votre compte cette dernière heure. Merci de réessayer plus tard.',
            ]);
        }
        if (!$humanCheck->accepted) {
            // One generic message whatever tripped — never which barrier —
            // and the visitor's input is re-rendered rather than lost.
            return $this->renderForm($asset, $request, [
                'Votre demande n\'a pas pu être envoyée. Merci de réessayer dans un instant.',
            ]);
        }

        $today = new \DateTimeImmutable('today');
        $now = new \DateTimeImmutable();
        $pricing = $this->pricingService->loadSettings($asset->id);

        $arrival = (string) $request->getBody('arrival', '');
        $departure = (string) $request->getBody('departure', '');
        // Bounded before they reach the price arithmetic (#1538): an
        // unbounded product of nights, people and units overflowed it.
        // A blank field is the default, as it always was.
        $persons = self::boundedOr($request->getBody('persons', ''), 0, BookingConstraints::MAX_PERSONS);
        $units = self::boundedOr($request->getBody('units', ''), 1, BookingConstraints::MAX_UNITS);
        $categoryId = (string) $request->getBody('category', '');

        if (!Support::isDate($arrival) || !Support::isDate($departure)) {
            return $this->renderForm($asset, $request, ['Les dates ne sont pas valides.']);
        }
        if ($persons === null || $units === null) {
            return $this->renderForm($asset, $request, [
                $persons === null
                    ? sprintf(
                        'Le nombre de participants doit être compris entre 0 et %d.',
                        BookingConstraints::MAX_PERSONS
                    )
                    : 'La quantité demandée doit être un nombre entier d\'au moins 1.',
            ]);
        }

        // Availability and the booking rules are re-checked SERVER-SIDE, on
        // the real current state — never trusted from the form. The calendar
        // the visitor saw may be minutes old, and another request may have
        // taken the dates since. Asked twice: here, so every reason is
        // listed beside the others, and once more under the asset's lock by
        // the write itself (#927, chantier §2.1) — two visitors sending the
        // same week at the same second both pass this one.
        $validate = fn(): array => $this->availabilityService->validateRange(
            $asset,
            $pricing->billingUnit,
            DateInput::requireFromStorage($arrival, 'the submitted arrival date'),
            DateInput::requireFromStorage($departure, 'the submitted departure date'),
            $units,
            $today,
            $persons > 0 ? $persons : null,
            now: $now
        );
        $errors = $validate();

        if (!$this->acceptedBox($request, 'accept_conditions')) {
            $errors[] = 'Vous devez accepter les conditions de location.';
        }

        // The version the visitor was SHOWN, not the one in force now: a
        // manager may have saved new conditions while the form was open, and
        // ticking the box then accepted a text nobody displayed. The box
        // proves acceptance of one version only, so a different one is a
        // refusal — with the input kept, and the form now showing the new
        // text to read (issue #494).
        $conditions = $this->conditionsService->current($asset->id);
        if ((string) $request->getBody('conditions_version', '') !== $conditions->version) {
            $errors[] = 'Les conditions de location ont été modifiées pendant que vous remplissiez ce formulaire. '
                . 'Relisez-les avant d\'envoyer votre demande.';
        }

        // The coordinates the contract is drawn up from (#1944), listed with
        // every other reason; the booking service asks again before writing.
        $billing = BillingIdentity::fromPosted(static fn(string $field): mixed => $request->getBody($field));
        try {
            BillingIdentity::assertComplete($billing);
        } catch (RentalException $e) {
            $errors[] = $e->getMessage();
        }

        if (!$this->acceptedBox($request, 'accept_privacy')) {
            $errors[] = 'Vous devez confirmer avoir pris connaissance de la politique de confidentialité.';
        }

        // The version the form showed, when it names an archived one —
        // the one the renter could open from the box —, the one in force
        // otherwise (chantier RGPD, IT-06). Unlike the conditions, a policy
        // changed meanwhile refuses nothing: taking note is not agreeing,
        // and the version read is the one recorded, as at sign-in.
        $privacy = $this->acknowledgedPrivacy((string) $request->getBody('privacy_version', ''));

        if ($errors !== []) {
            return $this->renderForm($asset, $request, $errors);
        }

        // With no rate configured at all, the quote adds up to 0,00 € — and
        // snapshotting that would freeze "Total 0,00 €" onto the booking,
        // where the tracking page shows it to the renter as if it were the
        // price agreed. The public estimate block already refuses to show
        // it (RentalPublicController's `has_tariff`); the same rule has to
        // hold at submission, or the unit spends the first email walking a
        // number back. Null means "no price yet", which is the truth.
        $quote = $pricing->hasAnyRate()
            ? $this->pricingService->quoteWithSettings(
                $pricing,
                new PricingRequest(
                    arrivalDate: $arrival,
                    departureDate: $departure,
                    persons: $persons,
                    units: $units,
                    renterCategoryId: $categoryId !== '' ? (int) $categoryId : null
                )
            )
            : null;

        // The source of the request, for the cap on automatic holds (issue
        // #1263): counted by the booking service as an IPv4 address or an
        // IPv6 /64 and stored only as a blind index.
        $sourceAddress = (string) $request->getServer('REMOTE_ADDR');

        try {
            $result = $this->bookingService->createFromPublicRequest(
                $asset->id,
                $arrival,
                $departure,
                $units,
                $persons > 0 ? $persons : null,
                $categoryId !== '' ? (int) $categoryId : null,
                [
                    'name' => (string) $request->getBody('name', ''),
                    'email' => (string) $request->getBody('email', ''),
                    // Phone and purpose are REQUIRED as of §22.5, so they
                    // are handed over raw and the service refuses an empty
                    // one — the same door that already refuses a missing
                    // name or a malformed address. The organisation stays
                    // optional: a family letting the hall for a communion
                    // has none, and demanding one makes them invent an
                    // answer.
                    'phone' => (string) $request->getBody('phone', ''),
                    'organisation' => Support::optionalString($request->getBody('organisation')),
                    'purpose' => (string) $request->getBody('purpose', ''),
                    'comment' => Support::optionalString($request->getBody('comment')),
                ],
                $quote,
                [
                    // The archived version itself: its text is what the hash
                    // is taken from, and it stays readable at its address.
                    'conditions_version' => $conditions->version,
                    'conditions_text' => $conditions->html,
                    'privacy_version' => $privacy['version'],
                    'privacy_text' => $privacy['text'],
                ],
                $now,
                // The configured period, or none when this request may not
                // take its dates on its own: a stay too long, or a requester
                // already holding the most they may (issue #1114).
                $this->bookingService->automaticHoldDaysFor(
                    $arrival,
                    $departure,
                    (string) $request->getBody('email', ''),
                    AuthSession::getUserAccountId(),
                    $this->automaticHoldDays(),
                    $now,
                    $asset->id,
                    $sourceAddress
                ),
                $validate,
                AuthSession::getUserAccountId(),
                $sourceAddress,
                $billing,
                // Recorded in the booking's own transaction: whatever fails
                // afterwards, a second send leads to this request.
                $claim->created(...)
            );
        } catch (RentalException $e) {
            return $this->renderForm($asset, $request, [$e->getMessage()]);
        }

        $booking = $result['booking'];
        $acknowledged = $this->sendSubmissionEmails($booking, $asset, $result['tracking_token']);

        return $this->answerRequest($asset, $booking, $acknowledged, $result['tracking_token']);
    }

    /**
     * The second send of a page already sent: the answer the first one gave,
     * rebuilt, since its redirect and its session write never reached this
     * request.
     */
    private function answerFiledRequest(RentalAsset $asset, int $bookingId): Response
    {
        // The token BEFORE the booking: should a manager correct the address
        // in between (#2076), the address read afterwards is the new one, and
        // the new link is not handed to whoever held the old address.
        $token = AuthSession::isAuthenticated() ? $this->bookingService->trackingTokenFor($bookingId) : null;

        $booking = $this->bookingService->findById($bookingId);
        if ($booking === null || $booking->assetId !== $asset->id) {
            return $this->redirect('/locations/' . $asset->slug);
        }

        return $this->answerRequest(
            $asset,
            $booking,
            $this->sentEmails?->trackingLinkSentTo($bookingId, $booking->renterEmail) ?? true,
            // Used for the address already proven only; null when it cannot be
            // read back, and « Demande envoyée » answers instead.
            $token
        );
    }

    /**
     * Where a recorded request leads.
     *
     * The address was typed, not proven, and the tracking page shows the
     * e-mails exchanged with it: the link therefore reaches whoever reads
     * that mailbox, by the acknowledgement and by nothing else (issue #2024).
     * One exception — a visitor signed in with that very address has already
     * proven it.
     */
    private function answerRequest(
        RentalAsset $asset,
        RentalBooking $booking,
        bool $acknowledged,
        ?string $trackingToken
    ): Response {
        if ($trackingToken !== null && AuthSession::isOwnAddress($booking->renterEmail)) {
            if (!$acknowledged) {
                FlashMessage::set(
                    'warning',
                    "Votre demande est bien enregistrée, mais l'e-mail portant votre lien de suivi n'a pas pu "
                    . "partir. L'unité vous le renverra ; d'ici là, gardez cette page ouverte ou en favori."
                );
            }

            return $this->redirect('/locations/suivi/' . $booking->id . '/' . $trackingToken);
        }

        RequestReceipt::remember($booking, $acknowledged);

        return $this->redirect('/locations/' . $asset->slug . '/demande/envoyee');
    }

    /**
     * GET /locations/{slug}/demande/envoyee — the confirmation, after the
     * redirect (issue #2024). It names the address the link was sent to and
     * never the link itself. Without a receipt — a bookmark, another
     * browser — there is nothing to confirm: back to the asset.
     *
     * @param array<string, string> $params
     */
    public function submitted(Request $request, array $params): Response
    {
        $asset = $this->publicAsset((string) ($params['slug'] ?? ''));
        if ($asset === null) {
            return new Response('Not Found', 404);
        }

        $receipt = RequestReceipt::read($asset->id);
        if ($receipt === null) {
            return $this->redirect('/locations/' . $asset->slug);
        }

        return $this->render('@rental/public/request_sent.html.twig', [
            'asset' => $asset,
            'receipt' => $receipt,
            'breadcrumb_trail' => [
                ['label' => $asset->name, 'url' => '/locations/' . $asset->slug],
            ],
        ]);
    }

    /**
     * GET /locations/suivi/{id}/{token} — the renter's tracking page, on its
     * dashboard (issue #2003): where the booking stands, its contract, its
     * payment.
     *
     * @param array<string, string> $params
     */
    public function tracking(Request $request, array $params): Response
    {
        $context = fn(
            RentalBooking $booking,
            RentalAsset $asset,
            \DateTimeImmutable $now
        ): array => [
            // « jusqu'au … » from the one source (#1966, C4): none for dates
            // held firmly, nor for a hold already lapsed.
            'held_until' => $booking->heldUntil($now),
            // What they have to do next, the sentence their e-mails end
            // with (#708, IT-15): one source, so the two never disagree.
            'next_step' => $this->mailService->renterNextStep($booking, $asset),
            // What waits on another page is said on this one (#2003).
            'billing_to_complete' => self::takesBilling($booking) && self::billingToComplete(
                $this->operationsService->billingIdentity($booking->id),
                $this->operationsService->onSiteContact($booking->id)
            ),
            'has_incidents' => $this->stayService?->renterIncidents($booking->id)->isEmpty() === false,
            // How to pay: beneficiary, IBAN, the one communication, what is
            // due now and the QR of that transfer (chantier #927, §2.4) —
            // null until a receivable exists.
            'renter_payment' => $this->paymentService?->paymentInstructions(
                $booking,
                $this->paymentService->settingsFor($asset->id)
            ),
            'contract' => $this->contractContext($booking, $asset, $now),
        ];

        return $this->trackingPage($params, TrackingPage::DASHBOARD, $context);
    }

    /**
     * GET /locations/suivi/{id}/{token}/messages — « Vos échanges avec
     * nous », and the form that adds to it.
     *
     * @param array<string, string> $params
     */
    public function trackingMessages(Request $request, array $params): Response
    {
        $threads = $this->threadService;
        if ($threads === null) {
            return new Response('Not Found', 404);
        }

        $context = fn(RentalBooking $booking): array => [
            // The exchange as the renter sees it (#1966, D10): never a
            // message of the unit to somebody else, never an internal note.
            // Who of the unit wrote is named by their display name only
            // (lot F) — never a surname nor an address.
            'renter_thread' => $threads->renterThread(
                $booking,
                fn(array $written): array => $this->writtenAuthorNames($written, $this->scoutYearId())
            ),
            // D5: the page names the e-mail as a way to answer only when a
            // reply reaches the thread.
            'replies_reach_the_thread' => $this->mailService->repliesReachTheThread($booking),
            'renter_message_max_length' => \Modules\Rental\Service\RentalThreadService::MAX_RENTER_MESSAGE_LENGTH,
            'message_key' => MessageSubmission::newKey(),
        ];

        return $this->trackingPage($params, TrackingPage::MESSAGES, $context);
    }

    /**
     * GET /locations/suivi/{id}/{token}/informations — the stay, its price,
     * the calendar link and the incidents.
     *
     * @param array<string, string> $params
     */
    public function trackingInformation(Request $request, array $params): Response
    {
        $context = fn(
            RentalBooking $booking,
            RentalAsset $asset
        ): array => [
            // The price actually in force: the agreed one once it exists,
            // the estimate until then. `effectivePrice()` is the single
            // source both sides read (Booking\RentalBooking) — reading
            // `estimatedPrice` here left this page showing the frozen
            // estimate for ever while the manager's panel showed the
            // negotiated total, and the manager was being told "le locataire
            // le voit immédiatement sur sa page de suivi".
            'quote' => $booking->effectivePrice(),
            // « Incidents et dégâts » (#980): the decided ones, and only the
            // fact that one is being assessed — its description and amount
            // are never built for this page, and a waive reason never is.
            'renter_incidents' => $this->stayService?->renterIncidents($booking->id),
            // Whether the unit is actually holding this booking's deposit:
            // « la caution reste retenue » would be false on a booking that
            // never had one, or whose deposit was asked but never paid.
            'renter_incidents_deposit' => $this->paymentService !== null
                && $this->paymentService->statusFor(
                    $booking,
                    $this->paymentService->settingsFor($asset->id)
                )['security_deposit']['status']->isHeld(),
            // Offered only when the calendar module is there to render it
            // (§6.32); its absence simply hides the link.
            'ics_available' => $this->icsBuilder !== null && $this->renterFeedBuilder !== null,
        ];

        return $this->trackingPage($params, TrackingPage::INFORMATION, $context);
    }

    /**
     * GET /locations/suivi/{id}/{token}/coordonnees — the billing details,
     * who is responsible on site, and the unit's contacts.
     *
     * @param array<string, string> $params
     */
    public function trackingCoordinates(Request $request, array $params): Response
    {
        $context = function (
            RentalBooking $booking,
            RentalAsset $asset,
            \DateTimeImmutable $now
        ): array {
            $showsContacts = $booking->showsRenterContacts($now);
            // The renter's own billing coordinates (§22.6), decrypted for
            // the one person entitled to them — a token for THIS booking
            // reaches this page and nothing else. The block presents itself
            // as a task while something is still to give.
            $billing = $this->operationsService->billingIdentity($booking->id);
            $onSiteContact = $this->operationsService->onSiteContact($booking->id);

            return [
                'takes_billing' => self::takesBilling($booking),
                'billing' => $billing,
                'on_site_contact' => $onSiteContact,
                'billing_to_complete' => self::billingToComplete($billing, $onSiteContact),
                // Only the managers explicitly flagged as renter contacts, and
                // the filter is in SQL rather than in the template: a template
                // that forgot the condition would hand every manager's details
                // to an external renter (§6.3, §6.6). And only to the renter of
                // a confirmed booking (#1538): anyone who fills in the form
                // lands here — not even loaded before that.
                'renter_contacts' => $showsContacts
                    ? $this->managerService->listRenterContactsForAsset($asset->id, $this->scoutYearId())
                    : [],
                // Shown only here, never publicly (§6.6), and on the same terms.
                'emergency_phone' => $showsContacts ? $asset->emergencyPhone : null,
                'shows_contacts' => $showsContacts,
            ];
        };

        return $this->trackingPage($params, TrackingPage::COORDINATES, $context);
    }

    /**
     * What every page of the tracking space shares: the token checked
     * before anything else is loaded, the navigation, and the headers. Each
     * page loads what it shows and nothing more.
     *
     * Internal comments are deliberately absent — no page loads them, which
     * is a stronger guarantee than a template remembering to hide them. Nor
     * does any offer the renter a change of their own (#927, chantier §2.2):
     * they contact the unit.
     *
     * @param array<string, string> $params
     * @param \Closure(RentalBooking, RentalAsset, \DateTimeImmutable): array<string, mixed> $context
     */
    private function trackingPage(array $params, TrackingPage $page, \Closure $context): Response
    {
        $booking = $this->bookingService->findByTrackingToken(
            (int) ($params['id'] ?? 0),
            (string) ($params['token'] ?? '')
        );

        // One answer for "no such booking" and "wrong token" alike: anything
        // else turns this page into an oracle for which references exist.
        if ($booking === null) {
            return new Response('Not Found', 404);
        }

        $asset = $this->assetRepository->findById($booking->assetId);
        if ($asset === null) {
            return new Response('Not Found', 404);
        }

        $offered = array_values(array_filter(
            TrackingPage::cases(),
            fn(TrackingPage $p): bool => $p !== TrackingPage::MESSAGES || $this->threadService !== null
        ));

        return $this->render(
            '@rental/public/tracking_' . $page->value . '.html.twig',
            $context($booking, $asset, new \DateTimeImmutable()) + [
                'booking' => $booking,
                'asset' => $asset,
                'tracking_page' => $page,
                'tracking_pages' => $offered,
                'renter_messages_offered' => $this->threadService !== null,
                // Echoed back so this space's own links and forms carry the
                // capability. It is already in the address bar; it is never
                // journaled and never leaves these pages.
                'tracking_token' => (string) ($params['token'] ?? ''),
                'tracking_url' => self::trackingUrl($params, TrackingPage::DASHBOARD),
                'csrf_token' => CsrfGuard::generateToken(),
                'breadcrumb_current' => $booking->reference,
            ]
        // **Not kept by anything between here and the renter.** These pages
        // carry their name, their dates and their billing coordinates,
        // behind a capability in the URL rather than a session — so a shared
        // computer, a browser's back button or an intermediate cache is
        // exactly where a copy would outlive the link. `no-store` and not
        // `no-cache`, and the same header `SectionRosterController` and
        // `MemberContactController` already set for the same reason.
        )->setHeader('Cache-Control', 'private, no-store');
    }

    private function scoutYearId(): int
    {
        return (int) $this->scoutYearService->getCurrentYear()['id'];
    }

    /** Nothing is invoiced for a letting that never happened; a closed one is. */
    private static function takesBilling(RentalBooking $booking): bool
    {
        return !$booking->status->isAbandoned();
    }

    /**
     * Something of the billing box is still to give: every coordinate, or
     * the responsible person on site, which only that form asks (#1944).
     *
     * @param array<string, string|null> $billing
     * @param array<string, string|null> $onSiteContact
     */
    private static function billingToComplete(array $billing, array $onSiteContact): bool
    {
        return array_filter($billing) === [] || ($onSiteContact['name'] ?? '') === '';
    }

    /**
     * The contract to sign and send back, and the one signed by both parties
     * to download (#708, IT-16).
     *
     * @return array<string, mixed>|null
     */
    private function contractContext(RentalBooking $booking, RentalAsset $asset, \DateTimeImmutable $now): ?array
    {
        if ($this->signedContractService === null) {
            return null;
        }
        // Asked with the asset, as the upload asks it (#1966): the page never
        // invites a copy the upload would refuse — dates gone to somebody
        // else since the hold lapsed.
        $whyNoCopy = $this->signedContractService->whyNoCopy($booking, $asset, $now);

        return [
            'sent' => $this->signedContractService->sentContract($booking->id),
            // The contract to sign, as sent, offered for download beside
            // the copy form (#1945) — chosen by the same rule as the
            // route that serves it, so the page never offers a file the
            // route would refuse.
            'to_sign' => $this->signedContractService->contractToSign($booking),
            'accepts_copy' => $whyNoCopy === null,
            // Why not, said in the contract box rather than leaving it empty.
            'why_no_copy' => $whyNoCopy,
            // A replacement contract whose e-mail failed: no copy is
            // taken until it reaches the renter, and the page says why.
            'replacement_not_received' => $whyNoCopy
                === \Modules\Rental\Service\RentalSignedContractService::REPLACEMENT_NOT_RECEIVED
                ? \Modules\Rental\Service\RentalSignedContractService::REPLACEMENT_NOT_RECEIVED
                : null,
            'pending' => $this->signedContractService->pendingCopy($booking->id),
            'refused' => $this->signedContractService->lastRefusedCopy($booking->id),
            'final' => $this->signedContractService->finalContract($booking->id),
            // A replacement contract out for signature (#927, chantier
            // §2.4): the copy to send is of that one. Null while none
            // has gone — a modification in preparation is the unit's.
            'replacement' => self::sentReplacement($this->signedContractService->replacement($booking->id)),
        ];
    }

    /**
     * POST /locations/suivi/{id}/{token}/facturation — the renter's own
     * billing coordinates (§22.6).
     *
     * **Asked first on the public request form** since #1944 — the
     * address and the country, which the contract cannot be drawn up
     * without, the rest optional — and corrected here. The renter may not
     * empty either (BillingIdentity::assertComplete()): a correction never
     * takes the booking back to one its contract cannot be drawn up for.
     *
     * Written to the same encrypted columns a manager fills in by hand, by
     * the same repository method — one write path, and a manager keeps the
     * right to correct what a renter typed.
     *
     * **No email chases this.** The confirmation already carries the
     * tracking link and a call to action (`Booking\RenterDecision`); a
     * dedicated message, and any reminder about it, is written out of the
     * chantier.
     *
     * @param array<string, string> $params
     */
    public function saveBillingIdentity(Request $request, array $params): Response
    {
        $coordinates = self::trackingUrl($params, TrackingPage::COORDINATES);
        if (($guard = $this->guardCsrf($request, $coordinates)) !== null) {
            return $guard;
        }

        $booking = $this->bookingService->findByTrackingToken(
            (int) ($params['id'] ?? 0),
            (string) ($params['token'] ?? '')
        );

        if ($booking === null) {
            return new Response('Not Found', 404);
        }

        // **Nothing is invoiced for a letting that never happened.** The
        // page hides this block on a refused, cancelled or expired booking,
        // and a hidden form is not a rule: the token reaches this route
        // whatever the page rendered.
        //
        // `isAbandoned()` and not `isFinal()`, deliberately — a CLOSED
        // booking is final and is exactly the one being invoiced, which is
        // why the template shows the block there too. And the guard sits
        // here rather than in the service because it is about who is
        // writing: a manager keeps the right to correct the coordinates on
        // any file, including one that went nowhere.
        if ($booking->status->isAbandoned()) {
            FlashMessage::set(
                'error',
                'Cette réservation n\'a pas eu lieu : ses coordonnées de facturation ne se modifient plus.'
            );

            return $this->redirect($coordinates);
        }

        try {
            $this->operationsService->saveRenterCoordinates(
                $booking->id,
                BillingIdentity::fromPosted(static fn(string $field): mixed => $request->getBody($field)),
                // The same form names the group's responsible person on site
                // (issue #977); a post without the fields leaves it as it was.
                $request->getBody('on_site_contact_name') === null ? null : [
                    'name' => Support::optionalString($request->getBody('on_site_contact_name')),
                    'phone' => Support::optionalString($request->getBody('on_site_contact_phone')),
                ],
                // The renter writing (#1944): the address and the country
                // stay required, as on the request form.
                renterIsWriting: true
            );
        } catch (RentalException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect($coordinates);
        }

        // The address and the VAT number are part of what a contract
        // states (#708, IT-20): one generated and not sent yet is to
        // generate again. Once a contract has gone out, coordinates filled in
        // after it void nothing (#927, chantier §2.3) — and the renter, who
        // has no unsent contract to know of, is told nothing about it.
        $asset = $this->assetRepository->findById($booking->assetId);
        $fresh = $this->bookingService->findByTrackingToken(
            (int) ($params['id'] ?? 0),
            (string) ($params['token'] ?? '')
        ) ?? $booking;
        if ($asset !== null) {
            $this->contractValidity?->recheck($fresh, $asset, null, new \DateTimeImmutable());
        }

        FlashMessage::set('success', 'Vos coordonnées de facturation ont été enregistrées.');

        return $this->redirect($coordinates);
    }

    /**
     * A modification's progress, for the renter's page — only once its
     * replacement contract has gone out to them.
     */
    private static function sentReplacement(
        ?\Modules\Rental\Booking\ModificationProgress $progress
    ): ?\Modules\Rental\Booking\ModificationProgress {
        return $progress !== null && $progress->stage !== \Modules\Rental\Booking\ModificationStage::DRAFT
            && $progress->contract !== null && $progress->contract->sentAt !== null
            ? $progress
            : null;
    }

    /**
     * POST /locations/suivi/{id}/{token}/message — « Envoyer un message »
     * (#1966, lot C): the renter writes to the unit from their page.
     *
     * Whatever the booking's status — a cancelled or closed stay still has
     * things to say — for as long as the link works: a token regenerated
     * since, or another booking's, gets the same 404 as the page. Plain
     * text, escaped wherever it is printed; bounded in length and in
     * number per hour (`RentalThreadService`).
     *
     * The page posts it with fetch (public/assets/js/rental-booking.js) and
     * re-reads its thread; without JavaScript it comes back to Messages.
     *
     * @param array<string, string> $params
     */
    public function sendMessage(Request $request, array $params): Response
    {
        $wantsJson = $request->getServer('HTTP_X_REQUESTED_WITH') === 'XMLHttpRequest';
        $messages = self::trackingUrl($params, TrackingPage::MESSAGES);
        $guard = $wantsJson ? $this->guardCsrfJson($request) : $this->guardCsrf($request, $messages);
        if ($guard !== null) {
            return $guard;
        }

        $booking = $this->bookingService->findByTrackingToken(
            (int) ($params['id'] ?? 0),
            (string) ($params['token'] ?? '')
        );
        if ($booking === null || $this->threadService === null) {
            return new Response('Not Found', 404);
        }

        $body = (string) $request->getBody('body', '');
        $submission = MessageSubmission::of($booking->id, $request->getBody(MessageSubmission::FIELD), $body);
        $answer = $submission->alreadyAnswered();
        $kept = $answer !== null;
        if ($answer === null) {
            try {
                $this->threadService->postRenterMessage($booking, $body, new \DateTimeImmutable());
                $kept = true;
                $answer = [
                    'type' => 'success',
                    'message' => 'Votre message a été envoyé à l\'unité. Sa réponse apparaîtra sur cette page.',
                ];
                $submission->answered($answer['type'], $answer['message']);
            } catch (RentalException $e) {
                $answer = ['type' => 'error', 'message' => $e->getMessage()];
            }
        }

        if ($wantsJson) {
            return $this->json(['success' => $kept, 'message_kept' => $kept] + $answer);
        }
        FlashMessage::set($answer['type'], $answer['message']);

        return $this->redirect($messages);
    }

    /**
     * The display name of the member who wrote each « Écrire au locataire »
     * e-mail, by sent e-mail id. One written by an account with no member
     * (a superadmin) has none: the page names the unit alone.
     *
     * @param list<\Modules\Rental\Mail\SentEmail> $written
     * @return array<int, string>
     */
    private function writtenAuthorNames(array $written, int $scoutYearId): array
    {
        $memberIds = [];
        foreach ($written as $email) {
            if ($email->authorMemberId !== null) {
                $memberIds[] = $email->authorMemberId;
            }
        }
        $names = $this->managerService->displayNamesOf(array_values(array_unique($memberIds)), $scoutYearId);

        $byEmail = [];
        foreach ($written as $email) {
            if ($email->authorMemberId !== null && isset($names[$email->authorMemberId])) {
                $byEmail[$email->id] = $names[$email->authorMemberId];
            }
        }

        return $byEmail;
    }

    /**
     * The address of one page of the tracking space, token included — it is
     * the only way back in, so a redirect that dropped it would lock the
     * renter out of their own booking.
     *
     * @param array<string, string> $params
     */
    private static function trackingUrl(array $params, TrackingPage $page): string
    {
        return $page->url(
            '/locations/suivi/' . (int) ($params['id'] ?? 0) . '/' . (string) ($params['token'] ?? '')
        );
    }

    /**
     * The billing fields as the form shows them: what was posted, or Belgium
     * and nothing else on a form drawn for the first time.
     *
     * @return array<string, string>
     */
    private static function postedBilling(Request $request): array
    {
        $posted = $request->getBody('billing_address') !== null;
        $billing = [];
        foreach (BillingIdentity::FIELDS as $field) {
            $billing[$field] = (string) ($request->getBody('billing_' . $field) ?? '');
        }
        if (!$posted) {
            $billing['country'] = BillingIdentity::DEFAULT_COUNTRY;
        }

        return $billing;
    }

    /**
     * @param string[] $errors
     */
    private function renderForm(RentalAsset $asset, Request $request, array $errors): Response
    {
        $pricing = $this->pricingService->loadSettings($asset->id);

        return $this->render('@rental/public/request.html.twig', [
            'asset' => $asset,
            // « Locations » is declared statically on the route (module.
            // json's breadcrumb.ancestors); only the asset itself is
            // dynamic, so only the asset is resolved here.
            'breadcrumb_trail' => [
                ['label' => $asset->name, 'url' => '/locations/' . $asset->slug],
            ],
            'categories' => $pricing->categories,
            'errors' => $errors,
            // Read, and so archived, before the form shows it: the version it
            // carries is one a renter can always come back to (issue #494).
            'conditions' => $this->conditionsService->current($asset->id),
            // The privacy policy's version in force, archived on this read:
            // the box links to it and the form carries it back, so the
            // booking cites the text the renter could open (IT-06).
            'privacy_version' => $this->shownPrivacyVersion(),
            // Null for an identified session — the partial then renders
            // nothing, which is the documented contract.
            'human_check' => AuthSession::isAuthenticated()
                ? null
                : $this->humanCheckService->generateChallenge(self::HUMAN_CHECK_FORM_KEY),
            'csrf_token' => CsrfGuard::generateToken(),
            // Everything the visitor typed, so a rejection never costs them
            // the form.
            'submitted' => [
                'arrival' => (string) ($request->getBody('arrival') ?? $request->getQuery('arrival', '')),
                'departure' => (string) ($request->getBody('departure') ?? $request->getQuery('departure', '')),
                'persons' => (string) ($request->getBody('persons') ?? $request->getQuery('persons', '')),
                'units' => (string) ($request->getBody('units') ?? $request->getQuery('units', '')),
                'category' => (string) ($request->getBody('category') ?? $request->getQuery('category', '')),
                'name' => (string) ($request->getBody('name') ?? ''),
                'email' => (string) ($request->getBody('email') ?? ''),
                'phone' => (string) ($request->getBody('phone') ?? ''),
                'organisation' => (string) ($request->getBody('organisation') ?? ''),
                'purpose' => (string) ($request->getBody('purpose') ?? ''),
                'comment' => (string) ($request->getBody('comment') ?? ''),
                // The billing coordinates (#1944). The country starts at
                // Belgium on a fresh form, and a refused one keeps what was
                // typed, a blank included.
                'billing' => self::postedBilling($request),
            ],
        ]);
    }

    /**
     * The two emails a submission always sends (§6.28).
     *
     * A delivery failure must not lose the booking that is already
     * committed, so each send is guarded independently: the renter's
     * acknowledgement failing is serious (it carries their only way back)
     * but is still not a reason to throw away a stored request.
     *
     * @return bool whether the acknowledgement left
     */
    private function sendSubmissionEmails(RentalBooking $booking, RentalAsset $asset, string $trackingToken): bool
    {
        $acknowledged = true;
        try {
            $this->mailService->sendAcknowledgement(
                $booking,
                $asset,
                $trackingToken,
                AuthSession::isAuthenticated()
            );
        } catch (\Throwable $e) {
            $acknowledged = false;
            $this->noteAcknowledgementFailure($e, $booking);
        }

        $this->notifyManagers($booking, $asset, $acknowledged);

        return $acknowledged;
    }

    /**
     * The journal line of an acknowledgement that did not leave (issue
     * #2076): the renter was told « L'unité vous le renverra », and this is
     * one of the three places the unit learns it has to — with the managers'
     * notification and the mention on the booking's file. The kind of
     * failure and the booking, never an address.
     */
    private function noteAcknowledgementFailure(\Throwable $e, RentalBooking $booking): void
    {
        try {
            $this->journalService?->log(
                'rental',
                'rental_acknowledgement_failed',
                'warning',
                'L\'accusé de réception d\'une demande n\'a pas pu partir ('
                    . (new \ReflectionClass($e))->getShortName() . ') : le locataire n\'a pas son lien de suivi.',
                ['booking_id' => $booking->id]
            );
        } catch (\Throwable) {
            // The request is stored and the file says it; an error here
            // must not become the renter's error page.
        }
    }

    /**
     * Tells the people who run this asset that a request arrived (#708,
     * IT-05) — through the notification system, which brings what the old
     * direct email lacked: the account's own address, failures in the
     * journal, one reservation per delivery against duplicates, and the
     * account's discretion setting.
     *
     * **No renter identity**, like the email it replaces: the asset and the
     * dates say what it is, and the link opens the booking behind a real
     * permission check.
     */
    private function notifyManagers(RentalBooking $booking, RentalAsset $asset, bool $acknowledged = true): void
    {
        if ($this->notificationService === null || $this->recipientResolver === null) {
            return;
        }

        try {
            $recipients = $this->recipientResolver->recipientsFor($asset->id, 'new_request');
            if ($recipients === []) {
                return;
            }

            $this->notificationService->dispatch(self::NEW_REQUEST_NOTIFICATION, $recipients, [
                'title' => 'Nouvelle demande de location — ' . $asset->name,
                'body' => 'Du ' . self::frenchDate($booking->arrivalDate) . ' au '
                    . self::frenchDate($booking->departureDate) . ' (' . $booking->reference . ').'
                    // Issue #2076: the renter has no tracking link yet.
                    . ($acknowledged ? '' : ' L\'accusé de réception n\'a pas pu partir : renvoyez-le au locataire '
                        . 'depuis l\'onglet « Messages » de la réservation.'),
                'url' => '/mes-locations/' . rawurlencode($asset->slug) . '/reservations/' . $booking->id,
            ]);
        } catch (\Throwable $e) {
            // The managers' page still shows the request; a failed
            // notification must not surface to the renter as their problem —
            // but nobody was told, and that is said (#1221).
            $this->noteManagerNotificationFailure($e, $booking);
        }
    }

    /**
     * The journal line of managers who could not be told of a request — and,
     * should the journal fail too (or be absent), the server's log instead:
     * the request is stored, and an error escaping here would turn it into an
     * error page for the renter. The kind of failure and the booking, never a
     * name or an address.
     */
    private function noteManagerNotificationFailure(\Throwable $e, RentalBooking $booking): void
    {
        $cause = (new \ReflectionClass($e))->getShortName();
        try {
            if ($this->journalService === null) {
                throw new \LogicException('no journal');
            }
            $this->journalService->log(
                'rental',
                'rental_manager_notification_failed',
                'warning',
                'Les gestionnaires n\'ont pas pu être prévenus d\'une nouvelle demande (' . $cause . ').',
                ['booking_id' => $booking->id]
            );
        } catch (\Throwable $journalError) {
            error_log(sprintf(
                'ScoutMagic: managers could not be told of a new request (%s) and neither could the journal (%s):'
                    . ' booking #%d',
                $cause,
                $journalError::class,
                $booking->id
            ));
        }
    }

    private static function frenchDate(string $isoDate): string
    {
        return DateInput::iso($isoDate)?->format('d/m/Y') ?? $isoDate;
    }

    /**
     * How long the automatic hold lasts, in days (#708, IT-01), configurable
     * per installation. 0 turns it off; a negative value is read as 0.
     */
    private function automaticHoldDays(): int
    {
        $configured = $this->settingService->get('automatic_hold_days', 'rental');

        if ($configured === null || $configured === '') {
            return RentalBookingService::DEFAULT_AUTOMATIC_HOLD_DAYS;
        }

        return max(0, (int) $configured);
    }

    private function publicAsset(string $slug): ?RentalAsset
    {
        $asset = $this->assetRepository->findBySlug($slug);

        return $asset !== null && $asset->isPubliclyVisible() ? $asset : null;
    }

    private function acceptedBox(Request $request, string $field): bool
    {
        return $request->getBody($field) !== null;
    }

    /**
     * The version the form shows, or null — the link is then /rgpd and the
     * submission records the version in force. A policy that cannot be
     * read must not take the form down with it.
     */
    private function shownPrivacyVersion(): ?string
    {
        try {
            return $this->privacyPolicy?->current()->version;
        } catch (\Throwable $e) {
            error_log('ScoutMagic: the privacy policy version could not be read (' . $e::class . ').');

            return null;
        }
    }

    /**
     * The privacy policy the renter took note of, text and version: the
     * version $shown names when it is well formed and archived — the one
     * the form linked to, a version superseded since included — and the
     * version in force otherwise (Core\Privacy\PrivacyPolicyService::
     * acknowledgedVersion(), the rule of the sign-in box). The text is the
     * version's, WITHOUT its date — the text the hash is taken on, so the
     * booking's `privacy_hash` is that version's `text_hash`, and the text
     * stays readable at `/rgpd/{privacy_version}`.
     *
     * **The bookings recorded before chantier RGPD IT-06 keep what they
     * have.** This read an editable key nothing ever wrote, so every one of
     * them hashed the empty text: `privacy_hash` is the hash of the empty
     * string and `privacy_version` its first twelve characters, which names
     * no archived version. Nothing can tell which text those renters were
     * shown, and nothing here pretends to. A controller built without the
     * policy service records that same empty text.
     *
     * @return array{version: string, text: string}
     */
    private function acknowledgedPrivacy(string $shown): array
    {
        $version = $this->privacyPolicy?->find($shown) ?? $this->privacyPolicy?->current();
        if ($version === null) {
            return ['version' => substr(RentalBookingService::hashAcceptedText(''), 0, 12), 'text' => ''];
        }

        return ['version' => $version->version, 'text' => $version->bodyHtml];
    }

    /** $min for a blank field, the whole number within [$min, $max] otherwise, null for anything else. */
    private static function boundedOr(mixed $value, int $min, int $max): ?int
    {
        return trim((string) $value) === '' ? $min : IntegerInput::bounded($value, $min, $max);
    }
}
