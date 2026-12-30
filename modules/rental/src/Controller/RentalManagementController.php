<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Controller;

use Core\Audit\AuditService;
use Core\ScoutYear\ScoutYearResolver;
use Core\File\UploadException;
use Core\Config\SettingService;
use Core\File\UploadHandler;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Core\Security\SessionStore;
use Core\Security\Role;
use Core\Security\UserAccountRepository;
use Core\Security\CsrfGuard;
use Core\View\EditableContentService;
use Core\Service\DateInput;
use Core\Service\IntegerInput;
use Core\View\MonthGrid\DayState;
use Core\View\MonthGrid\DayStateGridBuilder;
use Modules\Calendar\Api\CalendarDirectoryInterface;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Availability\ManagedCalendarDays;
use Modules\Rental\Availability\MonthWindow;
use Modules\Rental\Booking\BillingIdentity;
use Modules\Rental\Booking\BookingBox;
use Modules\Rental\Booking\BookingPage;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\Rental\Mail\MessageSource;
use Modules\Rental\Mail\MessageSubmission;
use Modules\Rental\Mail\ResendRelevance;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\WrittenBy;
use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\BookingTransition;
use Modules\Rental\Booking\BookingAttention;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RenterDecision;
use Modules\Rental\Calendar\PublishFrom;
use Modules\Rental\Document\AssetConditions;
use Modules\Rental\Document\AssetPresentation;
use Modules\Rental\Document\DocumentKeywords;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Document\StandardTemplates;
use Modules\Rental\Document\TemplateDiff;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\HandTickedPayments;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Reminder\ReminderKind;
use Modules\Rental\Reminder\ReminderSchedule;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalAssetReminderRepository;
use Modules\Rental\Repository\RentalBookingCommentRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalBlockService;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalCommunicationService;
use Modules\Rental\Service\RentalComplianceService;
use Modules\Rental\Service\RentalDocumentService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalMilestoneMarkService;
use Modules\Rental\Service\RentalModificationService;
use Modules\Rental\Service\RentalConditionsService;
use Modules\Rental\Service\RentalOperationsService;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalStatisticsService;
use Modules\Rental\Service\RentalStayService;
use Modules\Rental\Stay\IncidentDecision;
use Modules\Rental\Stay\InventoryKind;
use Modules\Rental\Stay\ReadingPhase;
use Modules\Rental\Stay\SettlementLine;
use Modules\Rental\Support;
use Twig\Environment;

/**
 * The managers' own space (§6.4, §6.5) — where an asset is actually operated.
 *
 * Its routes are `role_min: identified`, as low as a logged-in visitor gets,
 * because a manager is explicitly not required to be a chief (§6.3). The
 * route guard therefore grants almost nothing and
 * **`RentalAuthorizationService` is the actual protection**, re-checked
 * server-side at the top of every action here — never inferred from a hidden
 * button, an absent menu entry or a breadcrumb (ARCHITECTURE.md §12).
 *
 * The asset in the URL is always resolved through `manageableAsset()`, which
 * answers **404** rather than 403 for an asset the visitor may not manage:
 * "this exists but is not yours" is itself a disclosure about the unit's
 * assets (§6.6).
 *
 * **What is administered elsewhere, and what is not.** Which assets exist
 * and who manages each one live in `Espace chefs d'U > Locations` at
 * `admin`. Everything that is a property of *one* asset lives here — its
 * bookings, its documents, its stay, and (since the settings page below) its
 * booking rules, its tariff and its deposit rules — reachable by the people
 * who actually run it. Unit staff reach it the same way, as implicit
 * managers of every asset, rather than through a second admin-only screen.
 */
class RentalManagementController extends AbstractController
{
    /** The refused « Écrire au locataire » message, kept for the composer. */
    private const WRITTEN_DRAFT_KEY = 'rental_written_draft';

    /** How far the private calendar pages, in months, either way. */
    private const MONTHS_BACK = 24;
    private const MONTHS_AHEAD = 36;

    /**
     * Bookings per page on the list. A hall that has been let for ten
     * years has hundreds, and the page used to render every one of them.
     */
    private const BOOKINGS_PER_PAGE = 25;

    /**
     * The address of each template's own page under Gabarits (#708, IT-10),
     * in French like every other path of the module. The conditions have
     * one too — `conditions` — but are no DocumentType.
     */
    private const TEMPLATE_DOCUMENT_SLUGS = [
        'contract' => 'contrat',
        'invoice' => 'facture',
    ];

    /**
     * What a manager may attach to a booking (§6.24).
     *
     * A closed list of document and image types, checked by
     * `UploadHandler` against the file's **real** MIME rather than its
     * extension or the browser's claim. No archives and nothing executable:
     * a rental document is a scan, a photo or a PDF.
     */
    private const ALLOWED_DOCUMENT_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/heic',
    ];

    /** 15 MB — a phone photo of a signed contract, with room to spare. */
    private const MAX_DOCUMENT_BYTES = 15 * 1024 * 1024;

    /**
     * Meter and damage photos, once `Core\Image\PhotoNormalizer` made them
     * a JPEG: that is the only type stored (#989).
     *
     * The phone may send JPEG, PNG, WebP or HEIC; the normaliser re-encodes
     * every one into fresh pixels with no metadata, and refuses what it
     * cannot read rather than storing it as it came. That matters more here
     * than anywhere else in the module: a phone photograph taken inside
     * somebody's rented hall carries GPS coordinates.
     */
    private const ALLOWED_PHOTO_MIMES = [
        'image/jpeg',
    ];

    /** Built on first use (journeyService()). */
    private ?\Modules\Rental\Service\RentalJourneyService $journeyService = null;

    public function __construct(
        Environment $twig,
        private RentalAuthorizationService $authorizationService,
        private ScoutYearResolver $scoutYearResolver,
        private RentalAssetRepository $assetRepository,
        private RentalBookingRepository $bookingRepository,
        private AuditService $audit,
        private RentalBookingCommentRepository $commentRepository,
        /**
         * Changing a booking's dates, participants or price (#927, chantier
         * §2.3): directly before the first contract is sent, through a
         * modification and its replacement contract after. Null offers
         * neither.
         */
        private ?RentalModificationService $modificationService,
        private RentalOperationsService $operationsService,
        private RentalBlockService $blockService,
        private RentalAvailabilityService $availabilityService,
        private RentalPricingService $pricingService,
        private MemberService $memberService,
        private DayStateGridBuilder $gridBuilder,
        /**
         * The asset's rental conditions (§22.5) live in the generic
         * editable-content store, and the settings page reads them.
         * Required rather than nullable, deliberately: a null would render
         * the shipped standard text over a unit's own conditions, which
         * reads as an edit that did not save.
         */
        private EditableContentService $editableContentService,
        /**
         * Optional (§6.19): null on an installation without the Finance
         * module, where the payment panel says so rather than rendering a
         * dead section.
         */
        private ?RentalPaymentService $paymentService = null,
        private ?RentalDocumentService $documentService = null,
        private ?RentalBookingMailService $mailService = null,
        private ?UploadHandler $uploadHandler = null,
        private ?RentalStayService $stayService = null,
        /**
         * Optional (§6.31): null without the `calendar` module, in which
         * case the publication section explains that instead of offering a
         * picker with nothing in it. `rental` consuming `calendar` is one
         * half of the circular dependency — see
         * Modules\Calendar\Service\VirtualEventRegistry for how the other
         * half is wired.
         */
        /**
         * The calendar's PUBLISHED read Api (ARCHITECTURE.md §7.5) —
         * null with the module disabled, and the publication section
         * says there is nothing to publish onto.
         */
        private ?CalendarDirectoryInterface $calendarDirectory = null,
        /**
         * Optional (§7.7): null without the `inbound_mail` module, in which
         * case the Communications tab is simply not offered. `rental`
         * consuming `inbound_mail` is an ordinary §7.5 dependency — the
         * booking page works identically without it, minus a tab.
         */
        private ?RentalCommunicationService $communicationService = null,
        /**
         * The asset paperwork register (§6.33). Nullable only so the
         * controller stays constructible in tests that do not care about
         * it — the module always wires one.
         */
        private ?RentalComplianceService $complianceService = null,
        private ?RentalStatisticsService $statisticsService = null,
        /**
         * Only « Régénérer le lien de suivi » needs it — the service half
         * of `RentalBookingRepository::regenerateTrackingToken()`, which is
         * where the journal entry is written. Nullable so the controller
         * stays constructible in the tests that do not reach that action.
         */
        private ?RentalBookingService $bookingService = null,
        /**
         * The « Rappels » section of the settings screen (§6.29) and
         * nothing else. Null simply renders every reminder at the unit's
         * default, which is what an installation that has never opened the
         * section behaves like.
         */
        private ?RentalAssetReminderRepository $assetReminderRepository = null,
        private ?SettingService $settingService = null,
        /** A step completed by hand, from its disc (issue #462, #708 IT-14). */
        private ?RentalMilestoneMarkService $milestoneMarkService = null,
        /**
         * Whether anybody on the asset can be told about a request (#708,
         * IT-05) — the overview warns when nobody can. Null says nothing.
         */
        private ?\Modules\Rental\Service\ManagerRecipientResolver $recipientResolver = null,
        /**
         * The version of the conditions in force, which the Gabarits list
         * dates (#708, IT-10). Without it the line simply has no date.
         */
        private ?RentalConditionsService $conditionsService = null,
        /** The contract's two signatures (#708, IT-16). Null offers neither. */
        private ?\Modules\Rental\Service\RentalSignedContractService $signedContractService = null,
        /**
         * The signature a manager countersigns with (Core\Signature, issue
         * #926): the one their account keeps, or one given in the dialog.
         * Null offers no countersignature.
         */
        private ?\Core\Signature\PersonalSignatureService $personalSignatures = null,
        /** Whether a contract still says what its booking says (#708, IT-20). */
        private ?\Modules\Rental\Service\RentalContractValidityService $contractValidity = null,
        /** « Valider l'état des lieux » and its PDF (#708, IT-17). */
        private ?\Modules\Rental\Service\RentalInventoryValidationService $inventoryValidation = null,
        /**
         * What the site sent the renter (#720, step 2): the other half of
         * « Messages », shown even without `inbound_mail`.
         */
        private ?\Modules\Rental\Repository\RentalSentEmailRepository $sentEmails = null,
        /**
         * How the person who countersigns a contract or validates an
         * inventory is named on it: by their account, never by a totem
         * (issue #825). Null names them « un gestionnaire ».
         */
        private ?\Modules\Rental\Document\SignerName $signerName = null,
        /**
         * Why « Clôturer la location » is refused, and « Clôturer avec un
         * solde non recouvré » (#980, CHANTIER-locations-incidents.md §2.9). Null offers neither.
         */
        private ?\Modules\Rental\Service\RentalClosureService $closureService = null,
        /**
         * Every reading and incident photo goes through it before it is
         * stored (#989). Null builds the one this server can offer
         * (`PhotoNormalizer::forThisServer()`): there is no path that stores
         * a photo without it.
         */
        private ?\Core\Image\PhotoNormalizer $photoNormalizer = null,
        /** Writes each photo's `thumb` derivative (#989, decision Q8). */
        private ?\Core\Photo\ImageVariantService $imageVariants = null,
        /**
         * Told, when a superadmin acts, which account to name in the
         * booking's history (issue #1355, D3) — a superadmin has no member
         * to name. Null records such a change with no author.
         */
        private ?BookingAudit $bookingAudit = null,
        /**
         * Names the account of an action no member did — a superadmin's
         * comment, ticked step or modification (issue #1418). Null leaves
         * such an author unnamed.
         */
        private ?UserAccountRepository $accountNames = null,
        /**
         * Whether the AI helpers are offered at all (#1836): only
         * `isAvailable()` is read here, the calls go through
         * `RentalAiController`.
         */
        private ?\Modules\Rental\Ai\RentalAiAssistant $aiAssistant = null,
        /**
         * The booking's message thread (#1966, lot C): « Écrire au
         * locataire », the renter's page messages, and the unit-wide
         * « lu » state. Null: the Messages page shows the mail alone, and
         * nothing counts as unread.
         */
        private ?\Modules\Rental\Service\RentalThreadService $threadService = null
    ) {
        parent::__construct($twig);
    }

    /**
     * GET /mes-locations/{slug}/reglages — the asset's own settings: what a
     * visitor may ask for, what it costs, and what is expected up front.
     *
     * These three blocks were reachable only at `role_min: admin` until now,
     * which made a chief d'unité the only person able to price a hall
     * somebody else runs day to day. There is one authority in this module
     * and unit staff hold it over every asset (Service\RentalAuthorizationService),
     * so they reach this page as implicit managers rather than through a
     * second, admin-only screen.
     *
     * **The simulator is computed server-side, through the very same engine
     * as the public page and the contract** (Controller\RentalPricingController::simulate()).
     * That is the only thing that makes it a real guard-rail against a wrong
     * tariff rather than a second opinion — a client-side re-implementation
     * would be a guard-rail against nothing.
     *
     * @param array<string, string> $params
     */
    public function settings(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $pricingSettings = $this->pricingService->loadSettings($asset->id);
        $paymentSettings = $this->paymentService !== null
            ? $this->paymentService->settingsFor($asset->id)
            : new PaymentSettings();

        return $this->render('@rental/management/settings.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Réglages',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            'nav_page' => 'settings',
            'constraints' => $this->availabilityService->constraintsFor($asset->id),
            'pricing' => $pricingSettings,
            // Two periods already sharing a day (issue #1355, D9): said, and
            // never corrected for the manager.
            'period_conflicts' => $this->pricingService->periodConflicts($asset->id),
            'billing_units' => \Modules\Rental\Pricing\BillingUnit::all(),
            'fee_natures' => \Modules\Rental\Pricing\RentalFee::natures(),
            'simulation' => RentalPricingController::simulate($this->pricingService, $pricingSettings, [
                'sim_arrival' => $request->getQuery('sim_arrival', ''),
                'sim_departure' => $request->getQuery('sim_departure', ''),
                'sim_persons' => $request->getQuery('sim_persons', 0),
                'sim_units' => $request->getQuery('sim_units', 1),
                'sim_category' => $request->getQuery('sim_category', ''),
            ]),
            'finance_available' => $this->paymentService?->isAvailable() ?? false,
            'payment_settings' => $paymentSettings,
            // The account's NAME, resolved server-side — never the picker,
            // and never the IBAN the picker carries. Which account is in
            // force is legitimate context for whoever runs the asset; the
            // unit's account numbers are not (SECURITY.md §3).
            'payment_account_name' => $this->financeAccountName($paymentSettings->financeAccountId),
            // Whether to offer the link to the page that pins it, rather
            // than a dead end for somebody who cannot reach it.
            'can_pin_account' => $this->authorizationService->hasUnitWideAuthority(
                AuthSession::getEmail(),
                $this->scoutYearId()
            ),
            'deposit_modes' => DepositMode::all(),
            // The « Rappels » section (§6.29): one line per reminder with
            // the value in force, and the unit's default written under an
            // empty field so the number a manager reads is the number that
            // would actually apply.
            'reminders' => $this->reminderRows($asset->id),
            // Who the contract names as landlord (issue #497), resolved —
            // so the card says who it is today and where that comes from,
            // not only what this asset overrides.
            'landlord' => $this->documentService?->landlordFor($asset),
            // The other choice of « Bailleur » (issue #1355, D14): who the
            // documents name when this asset has no landlord of its own.
            'default_landlord' => $this->documentService?->defaultLandlord(),
            'csrf_token' => CsrfGuard::generateToken(),
            'current_path' => '/mes-locations/' . $asset->slug . '/reglages',
        ]);
    }

    /**
     * The display name of the Finance account an asset's money is expected
     * on, or null. Deliberately the name alone: `availableAccounts()` also
     * carries every account's IBAN, which has no business on a page a
     * manager who is not a chief can open.
     */
    private function financeAccountName(?int $accountId): ?string
    {
        if ($accountId === null || $this->paymentService === null) {
            return null;
        }

        foreach ($this->paymentService->availableAccounts() as $account) {
            if ((int) $account['id'] === $accountId) {
                return (string) $account['name'];
            }
        }

        return null;
    }

    /**
     * GET /mes-locations/{slug}/conformite — the asset's paperwork
     * register (§6.33).
     *
     * **A reminder list, not a compliance check.** The page says so in as
     * many words, and there is deliberately nothing here that computes a
     * status: what paperwork a hall needs differs by commune, by federation
     * and by year, and a green tick derived from a date would be a legal
     * opinion this software has no business giving.
     *
     * @param array<string, string> $params
     */
    public function compliance(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->complianceService === null) {
            return $this->notFound();
        }

        return $this->render('@rental/management/compliance.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Conformité',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            'items' => $this->complianceService->forAsset($asset->id),
            'label_suggestions' => $this->complianceService->labelSuggestions(),
            'today' => new \DateTimeImmutable('today'),
            // This asset's own lead time, not the shipped constant: the
            // badge on this page and the reminder that goes out have to
            // agree, or a manager who shortened « Document de conformité
            // expirant » to ten days still sees orange two months out and
            // concludes the setting did nothing.
            'warning_days' => ReminderSchedule::of(
                $this->unitReminderDefaults(),
                $this->assetReminderRepository?->findForAsset($asset->id) ?? []
            )->daysFor(ReminderKind::COMPLIANCE_EXPIRING),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'compliance',
        ]);
    }

    /**
     * GET /mes-locations/{slug}/conformite/nouvelle and
     * GET /mes-locations/{slug}/conformite/{id}/modifier — one register
     * entry on its own page (#708, IT-09), like a shared document.
     *
     * @param array<string, string> $params
     */
    public function complianceForm(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->complianceService === null) {
            return $this->notFound();
        }

        $entry = null;
        if (isset($params['id'])) {
            $entry = $this->complianceService->find($asset->id, (int) $params['id']);
            if ($entry === null) {
                return $this->notFound();
            }
        }

        return $this->renderComplianceForm($asset, $entry, [
            'label' => $entry->label ?? '',
            'expires_on' => $entry->expiresOn ?? '',
            'remark' => $entry->remark ?? '',
        ], null);
    }

    /**
     * POST /mes-locations/{slug}/conformite/nouvelle and
     * POST /mes-locations/{slug}/conformite/{id}/modifier — back to the
     * list once saved; on a refusal, the same page with what was typed.
     *
     * @param array<string, string> $params
     */
    public function complianceSave(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/mes-locations')) !== null) {
            return $guard;
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->complianceService === null) {
            return $this->notFound();
        }

        $entry = null;
        if (isset($params['id'])) {
            $entry = $this->complianceService->find($asset->id, (int) $params['id']);
            if ($entry === null) {
                return $this->notFound();
            }
        }

        $values = [
            'label' => (string) $request->getBody('label', ''),
            'expires_on' => (string) $request->getBody('expires_on', ''),
            'remark' => (string) $request->getBody('remark', ''),
        ];

        try {
            $fileId = $this->uploadComplianceFile($request, $asset);
            if ($entry === null) {
                $this->complianceService->add(
                    $asset->id,
                    $values['label'],
                    Support::optionalString($values['expires_on']),
                    Support::optionalString($values['remark']),
                    $fileId,
                    AuthSession::getUserAccountId()
                );
                FlashMessage::set('success', 'Entrée ajoutée au registre.');
            } else {
                $this->complianceService->update(
                    $asset->id,
                    $entry->id,
                    $values['label'],
                    Support::optionalString($values['expires_on']),
                    Support::optionalString($values['remark']),
                    AuthSession::getUserAccountId()
                );
                if ($fileId !== null) {
                    $this->complianceService->attachFile(
                        $asset->id,
                        $entry->id,
                        $fileId,
                        AuthSession::getUserAccountId()
                    );
                }
                FlashMessage::set('success', 'Entrée mise à jour.');
            }
        } catch (RentalException | UploadException $e) {
            return $this->renderComplianceForm($asset, $entry, $values, $e->getMessage())->setStatusCode(422);
        }

        return $this->redirect('/mes-locations/' . $asset->slug . '/conformite');
    }

    /**
     * POST /mes-locations/{slug}/conformite/supprimer — the list editor's
     * bin (#708, IT-09): JSON in, `{success}` out, the page reloads.
     *
     * @param array<string, string> $params
     */
    public function complianceDelete(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->complianceService === null) {
            return $this->json(['success' => false, 'error' => 'Ce bien n\'existe pas.'], 404);
        }

        try {
            $this->complianceService->delete(
                $asset->id,
                (int) ($data['id'] ?? 0),
                AuthSession::getUserAccountId()
            );
        } catch (RentalException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        FlashMessage::set('success', 'Entrée supprimée.');

        return $this->json(['success' => true]);
    }

    /**
     * @param array{label: string, expires_on: string, remark: string} $values
     */
    private function renderComplianceForm(
        RentalAsset $asset,
        ?\Modules\Rental\Compliance\ComplianceItem $entry,
        array $values,
        ?string $error
    ): Response {
        return $this->render('@rental/management/compliance_form.html.twig', [
            'asset' => $asset,
            'entry' => $entry,
            'values' => $values,
            'error' => $error,
            'label_suggestions' => $this->complianceService?->labelSuggestions() ?? [],
            'breadcrumb_current' => $entry !== null ? $entry->label : 'Ajouter une entrée',
            'breadcrumb_trail' => array_merge(
                $this->assetSubPageTrail($asset),
                [['label' => 'Conformité', 'url' => '/mes-locations/' . $asset->slug . '/conformite']]
            ),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'compliance',
        ]);
    }

    /**
     * The uploaded proof, when there is one.
     *
     * Through `UploadHandler` like every other file in this module: real
     * MIME check, regenerated name, EXIF stripped, stored outside
     * `public/`, and served only through `FileAccessGuard`.
     *
     * @throws UploadException
     */
    private function uploadComplianceFile(Request $request, RentalAsset $asset): ?int
    {
        $file = $request->getFile('document');
        if (
            $this->uploadHandler === null
            || $file === null
            || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
        ) {
            return null;
        }

        return $this->uploadHandler->handle(
            $file,
            RentalComplianceService::STORAGE_SUBDIRECTORY,
            self::ALLOWED_DOCUMENT_MIMES,
            self::MAX_DOCUMENT_BYTES,
            RentalComplianceService::FILE_ROLE_MIN,
            'rental',
            AuthSession::getUserAccountId(),
            RentalComplianceService::FILE_OWNER_TYPE,
            $asset->id,
            encryptAtRest: true
        );
    }

    /**
     * The photos a form posted: `photos[]` (several, #989) and `photo` (one)
     * alike, in that order.
     *
     * A browser posts an untouched file input all the same — as an
     * UPLOAD_ERR_NO_FILE entry. That is "no photo", not a failed upload;
     * without that test the whole reading or incident was refused and lost.
     * Same guard as uploadComplianceFile() above.
     *
     * @return list<array<string, mixed>>
     */
    private static function postedPhotos(Request $request): array
    {
        $photos = $request->getFiles('photos');
        $single = $request->getFile('photo');
        if (is_array($single) && !is_array($single['name'] ?? null)
            && (int) ($single['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ) {
            $photos[] = $single;
        }

        return array_values($photos);
    }

    /**
     * Stores the photos a reading or an incident report carries (#989):
     * each one normalised by `Core\Image\PhotoNormalizer` (a JPEG of 2 400
     * px at most, no EXIF, no GPS), stored through `UploadHandler` like
     * every other file in this module, and given its `thumb` derivative.
     * All or none: one refused photo takes back those already stored.
     *
     * @return list<int> the stored file ids
     * @throws RentalException
     */
    private function storePostedPhotos(Request $request, RentalBooking $booking, int $max): array
    {
        $photos = self::postedPhotos($request);
        if ($photos === [] || $this->uploadHandler === null) {
            return [];
        }
        if (count($photos) > $max) {
            throw new RentalException(
                $max === 1
                    ? 'Une seule photo à la fois ici.'
                    : 'Un incident garde ' . $max . ' photos au plus.'
            );
        }

        return $this->storePhotoFiles($photos, $booking);
    }

    /**
     * The normalising and storing half of `storePostedPhotos()`, for
     * uploads already picked out of the request.
     *
     * @param list<array<string, mixed>> $photos
     * @return list<int> the stored file ids
     * @throws RentalException
     */
    private function storePhotoFiles(array $photos, RentalBooking $booking): array
    {
        if ($this->uploadHandler === null) {
            return [];
        }

        $normalizer = $this->photoNormalizer ??= \Core\Image\PhotoNormalizer::forThisServer();
        $stored = [];
        foreach ($photos as $photo) {
            $normalized = null;
            try {
                $normalized = $normalizer->normalizeUpload($photo, self::MAX_DOCUMENT_BYTES);
                $fileId = $this->uploadHandler->handle(
                    $normalized,
                    RentalDocumentService::STORAGE_SUBDIRECTORY,
                    self::ALLOWED_PHOTO_MIMES,
                    self::MAX_DOCUMENT_BYTES,
                    RentalDocumentService::FILE_ROLE_MIN,
                    'rental',
                    AuthSession::getUserAccountId(),
                    RentalDocumentService::OWNER_TYPE,
                    $booking->id
                );
                $stored[] = $fileId;
                $this->imageVariants?->generate($fileId, 'thumb');
            } catch (UploadException $e) {
                $this->discardUploads($stored);
                // Narrow on purpose — see the identical catch in
                // uploadDocument() above. A refused photo's sentence is
                // the normaliser's, written for the person who took it.
                throw new RentalException($e->getMessage(), 0, $e);
            } finally {
                if ($normalized !== null) {
                    \Core\Image\PhotoNormalizer::discard($normalized);
                }
            }
        }

        return $stored;
    }

    /**
     * Stores the posted photos, then writes what they illustrate — and
     * takes the photos back when that write is refused (a frozen phase, a
     * value that does not parse): nothing would ever reference them.
     *
     * @param callable(list<int>): mixed $write
     * @throws RentalException
     */
    private function withPhotos(Request $request, RentalBooking $booking, int $max, callable $write): void
    {
        $fileIds = $this->storePostedPhotos($request, $booking, $max);
        try {
            $write($fileIds);
        } catch (\Throwable $e) {
            $this->discardUploads($fileIds);
            throw $e;
        }
    }

    /** @param list<int> $fileIds */
    private function discardUploads(array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            $this->documentService?->discardUnusedUpload($fileId);
        }
    }

    /**
     * GET /mes-locations — every asset the visitor manages (§6.5).
     *
     * @param array<string, string> $params
     */
    public function myRentals(Request $request, array $params): Response
    {
        $email = AuthSession::getEmail();
        $scoutYearId = $this->scoutYearId();
        $assets = $this->authorizationService->listManageableAssets($email, $scoutYearId);

        // Someone who manages nothing is still refused (403 — the menu never
        // offered them this page), but with a page saying what this space is
        // and how one becomes able to open it, rather than a bare
        // "Forbidden". The page names no asset and nobody: it is reached
        // precisely by people the module must tell nothing to.
        if ($assets === []) {
            return new Response(
                $this->renderToString('@rental/management/no_access.html.twig', []),
                403
            );
        }

        $bookings = $this->bookingRepository->findAllForAssets(array_map(
            static fn(RentalAsset $asset) => $asset->id,
            $assets
        ));

        // « À traiter » asks a question about every booking of every asset
        // a manager runs (§22.5), from the step each booking's page puts
        // forward.
        $now = new \DateTimeImmutable();
        $attention = BookingAttention::from(
            $bookings,
            $this->nextSteps($bookings, $assets, $now),
            $now
        );

        $countsByAsset = [];
        foreach ($attention as $one) {
            $countsByAsset[$one->booking->assetId] = ($countsByAsset[$one->booking->assetId] ?? 0) + 1;
        }

        return $this->render('@rental/management/my_rentals.html.twig', [
            'assets' => $assets,
            // The subtitle says why every asset is listed, and never calls a
            // superadmin a member of the Staff d'U (issue #1355, D4).
            'is_superadmin' => $this->authorizationService->isSuperAdmin($email),
            'is_unit_staff' => $this->authorizationService->isUnitStaff($email, $scoutYearId),
            'pending_bookings' => $attention,
            'pending_counts' => $countsByAsset,
            'assets_by_id' => $this->indexById($assets),
        ]);
    }

    /**
     * GET /mes-locations/{slug} — one asset's overview.
     *
     * @param array<string, string> $params
     */
    public function overview(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $now = new \DateTimeImmutable();
        $bookings = $this->bookingRepository->findAllForAssets([$asset->id]);

        // The step each booking's page puts forward (#708, IT-12): « À
        // traiter » and its figure read it, so the list and the page agree.
        $attention = BookingAttention::from(
            $bookings,
            $this->nextSteps($bookings, [$asset], $now),
            $now
        );

        // « Nouveaux messages » (#720): what came from the renter that
        // nobody of the unit has opened yet (#1966, D7).
        $unread = $this->threadService?->unreadCounts($bookings) ?? [];

        return $this->render('@rental/management/overview.html.twig', [
            'asset' => $asset,
            // A public asset with no rate at all answers every visitor
            // "Tarif sur demande" — true, but rarely what the unit meant.
            // Nobody used to be told; the public page just looked broken to
            // whoever tried it first.
            'tariff_missing' => $asset->isPublic
                && !$asset->isArchived
                && !$this->pricingService->loadSettings($asset->id)->hasAnyRate(),
            'breadcrumb_current' => $asset->name,
            'breadcrumb_trail' => $this->assetTrail(),
            'bookings' => $bookings,
            // Not a filter on the status any more: a confirmed booking
            // carrying a change request nobody has answered is exactly a
            // thing to deal with, and used to appear on no list at all
            // (Booking\BookingAttention).
            'needs_attention' => $attention,
            'in_progress' => array_values(array_filter(
                $bookings,
                static fn(RentalBooking $b) => $b->isInProgress($now)
            )),
            'mail_unread' => $unread,
            'unread_bookings' => array_values(array_filter(
                $bookings,
                static fn(RentalBooking $b): bool => isset($unread[$b->id])
            )),
            // The three figures of §6.34, read from the live bookings AND
            // the anonymous aggregates a purge left behind — otherwise the
            // year's revenue drops to zero the morning the purge runs.
            'statistics' => $this->statisticsService?->forAsset($asset->id, $now, count($attention)),
            // Requests and reminders go to the Staff d'U when nobody on the
            // asset can be told (#708, IT-05): said where it can be fixed.
            'managers_unreachable' => $this->recipientResolver !== null
                && !$this->recipientResolver->hasReachableManager($asset->id),
            'nav_page' => 'overview',
        ]);
    }

    /**
     * GET /mes-locations/{slug}/reservations — the list, with filters.
     *
     * @param array<string, string> $params
     */
    public function bookings(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $filter = (string) $request->getQuery('statut', '');
        $year = (string) $request->getQuery('annee', '');
        $search = trim((string) $request->getQuery('q', ''));

        // ONE query, then every filter applied to its result. The status
        // filter used to be pushed into the query and then thrown away
        // whenever "à traiter" was chosen — a second full read of the same
        // rows, in the same request. And the renter's name is encrypted,
        // so searching it cannot happen in SQL at all: filtering here is
        // what makes the reference and the name searchable by one box.
        $all = $this->bookingRepository->findAllForAssets([$asset->id]);

        // "À traiter" is not a status but the union of three, so it is a
        // filter of its own rather than something the enum has to pretend
        // to model.
        $status = BookingStatus::tryFrom($filter);
        // Loaded once, and only for the filter that needs it — « À traiter »
        // means the same thing here as on the overview, which is the whole
        // reason Booking\BookingAttention exists rather than four copies of
        // one condition.
        $toDeal = [];
        if ($filter === 'a_traiter') {
            $now = new \DateTimeImmutable();
            foreach (BookingAttention::from(
                $all,
                $this->nextSteps($all, [$asset], $now),
                $now
            ) as $one) {
                $toDeal[$one->booking->id] = true;
            }
        }
        $matching = array_values(array_filter($all, static function (RentalBooking $b) use (
            $filter,
            $status,
            $year,
            $search,
            $toDeal
        ): bool {
            if ($filter === 'a_traiter' && !isset($toDeal[$b->id])) {
                return false;
            }
            if ($status !== null && $b->status !== $status) {
                return false;
            }
            if ($year !== '' && !str_starts_with($b->arrivalDate, $year . '-')) {
                return false;
            }
            if ($search === '') {
                return true;
            }

            $haystack = $b->reference . ' ' . $b->renterName . ' ' . ($b->renterOrganisation ?? '');

            return mb_stripos($haystack, $search) !== false;
        }));

        $perPage = self::BOOKINGS_PER_PAGE;
        $totalPages = max(1, (int) ceil(count($matching) / $perPage));
        $page = min($totalPages, max(1, (int) $request->getQuery('page', 1)));

        return $this->render('@rental/management/bookings.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Réservations',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            'bookings' => array_slice($matching, ($page - 1) * $perPage, $perPage),
            'filter' => $filter,
            'year' => $year,
            'search' => $search,
            // Only the years this asset actually has bookings in: an
            // arbitrary range would offer a dozen empty answers.
            'years' => self::bookingYears($all),
            'statuses' => BookingStatus::cases(),
            'page' => $page,
            'total_pages' => $totalPages,
            'total_matching' => count($matching),
            'pagination_base_url' => '/mes-locations/' . rawurlencode($asset->slug) . '/reservations?'
                . http_build_query(['statut' => $filter, 'annee' => $year, 'q' => $search]) . '&page=',
            'nav_page' => 'bookings',
        ]);
    }

    /**
     * The arrival years this asset has bookings in, newest first.
     *
     * @param RentalBooking[] $bookings
     * @return string[]
     */
    private static function bookingYears(array $bookings): array
    {
        $years = [];
        foreach ($bookings as $booking) {
            $years[substr($booking->arrivalDate, 0, 4)] = true;
        }
        $years = array_keys($years);
        rsort($years);

        return $years;
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id} — one booking's file, on
     * its dashboard (Booking\BookingPage::DASHBOARD).
     *
     * @param array<string, string> $params
     */
    public function booking(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::DASHBOARD);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/modifications — the
     * renter's change requests and the unit's proposals (#708, IT-20).
     *
     * @param array<string, string> $params
     */
    public function bookingChanges(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::CHANGES);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/finances — the price and
     * the payments of one booking.
     *
     * @param array<string, string> $params
     */
    public function bookingFinances(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::FINANCES);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/documents — the papers of
     * one booking.
     *
     * @param array<string, string> $params
     */
    public function bookingDocuments(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::DOCUMENTS);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/etat-des-lieux — the
     * inventories, their meters and the incidents (#708, IT-17); a 404 on
     * an asset with nothing to walk.
     *
     * @param array<string, string> $params
     */
    public function bookingInventory(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::INVENTORY);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/facture — the billing
     * details, the final settlement and the invoice (#708, IT-18).
     *
     * @param array<string, string> $params
     */
    public function bookingInvoice(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::INVOICE);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/messages — everything said
     * with the renter of one booking (#720, #1966 D8, D9). Always there,
     * like every page of the file.
     *
     * @param array<string, string> $params
     */
    public function bookingMessages(Request $request, array $params): Response
    {
        return $this->bookingFilePage($request, $params, BookingPage::MESSAGES);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/courrier — the page's
     * address before #1966 (D8), still in the notifications and the e-mails
     * already sent. Permanently moved; only the two numbers of the route go
     * into the new address, and `bookingFilePage()` decides who may see it.
     *
     * @param array<string, string> $params
     */
    public function legacyMailPage(Request $request, array $params): Response
    {
        return $this->redirect(BookingPage::MESSAGES->url(
            '/mes-locations/' . rawurlencode((string) ($params['slug'] ?? '')) . '/reservations/'
                . (int) ($params['id'] ?? 0)
        ), 301);
    }

    /**
     * The booking's checklist, from what its own records say (§6.15) —
     * one place, because the page and the « Marquer comme fait » action
     * must agree on which steps are ticked by hand.
     *
     * @param \Modules\Rental\Document\RentalDocument[]|null $documents
     * @param array<string, mixed> $payment
     * @return list<\Modules\Rental\Booking\BookingMilestone>
     */
    private function milestonesOf(
        RentalBooking $booking,
        RentalAsset $asset,
        ?array $documents,
        array $payment,
        \DateTimeImmutable $now,
        ?\Modules\Rental\Document\ConditionsVersion $acceptedConditions = null
    ): array {
        $marks = [];
        $marked = $this->decorateWithAuthors(
            $this->milestoneMarkService?->marksFor($booking->id) ?? [],
            'marked_by_member_id',
            'marked_by_account_id'
        );
        foreach ($marked as $key => $mark) {
            if ($mark['marked_at'] instanceof \DateTimeImmutable) {
                $marks[(string) $key] = [
                    'at' => $mark['marked_at'],
                    'by' => is_string($mark['author_name']) ? $mark['author_name'] : null,
                ];
            }
        }

        // The one derivation the renter's e-mails read too (#708, IT-15);
        // only the names of who ticked a step are this page's own.
        return $this->journeyService()->milestones(
            $booking,
            $asset,
            $now,
            $documents,
            $payment,
            $marks,
            $acceptedConditions
        );
    }

    /**
     * Built here from the collaborators this controller already holds, so
     * the checklist it shows is the one RentalJourneyService gives every
     * other reader.
     */
    private function journeyService(): \Modules\Rental\Service\RentalJourneyService
    {
        return $this->journeyService ??= new \Modules\Rental\Service\RentalJourneyService(
            $this->bookingRepository,
            $this->stayService,
            $this->milestoneMarkService,
            $this->documentService,
            $this->paymentService
        );
    }

    /**
     * The step each live booking's page puts forward, and — when it is the
     * renter's — the deadline its reminder runs on (#708, IT-12): what « À
     * traiter » reads, from the very derivation the booking's page shows.
     * Final bookings have no step: only their unread renter messages can
     * put them on the list (#1966, D7).
     *
     * @param RentalBooking[] $bookings
     * @param RentalAsset[] $assets the assets they belong to
     * @return array<int, array{
     *     next: ?\Modules\Rental\Booking\BookingMilestone,
     *     deadline: ?\Modules\Rental\Reminder\RenterDeadline,
     *     modification?: ?\Modules\Rental\Booking\ModificationProgress,
     *     unread: int
     * }>
     */
    private function nextSteps(array $bookings, array $assets, \DateTimeImmutable $now): array
    {
        $assetsById = [];
        foreach ($assets as $asset) {
            $assetsById[$asset->id] = $asset;
        }

        $schedules = [];
        $steps = [];
        // The projects in progress, in one query (#927): one that waits on
        // the unit puts its booking on « À traiter » (§8.54ter).
        $modifications = $this->modificationService?->progressForBookings(
            array_map(static fn(RentalBooking $b): int => $b->id, $bookings)
        ) ?? [];
        // Unread renter messages, in one query, final bookings included: a
        // cancelled or closed stay can still write (#1966, D7).
        $unread = $this->threadService?->unreadCounts($bookings) ?? [];
        // A receivable Finance has not confirmed, on any booking, final
        // ones included, in one query (#1966, D12 a).
        $pending = $this->paymentService?->pendingReceivables(
            array_map(static fn(RentalBooking $b): int => $b->id, $bookings)
        ) ?? [];
        foreach ($bookings as $booking) {
            $asset = $assetsById[$booking->assetId] ?? null;
            if ($asset === null || $booking->status->isFinal()) {
                if (isset($unread[$booking->id]) || isset($pending[$booking->id])) {
                    $steps[$booking->id] = [
                        'next' => null,
                        'deadline' => null,
                        'unread' => $unread[$booking->id] ?? 0,
                        'pending_receivable' => $pending[$booking->id] ?? null,
                    ];
                }
                continue;
            }

            $payment = $this->paymentStatus($booking, $asset);
            $next = BookingJourney::of(
                $this->milestonesOf(
                    $booking,
                    $asset,
                    $this->documentService?->forBooking($booking->id),
                    $payment,
                    $now
                ),
                $booking->status
            )->next();

            $deadline = null;
            if ($next !== null && $next->actor === \Modules\Rental\Booking\StepActor::RENTER) {
                $schedules[$asset->id] ??= ReminderSchedule::of(
                    $this->unitReminderDefaults(),
                    $this->assetReminderRepository?->findForAsset($asset->id) ?? []
                );
                $deadline = \Modules\Rental\Reminder\ReminderPlanner::renterDeadline(
                    $next->key,
                    $booking,
                    $payment,
                    $schedules[$asset->id]
                );
            }

            $steps[$booking->id] = [
                'next' => $next,
                'deadline' => $deadline,
                'modification' => $modifications[$booking->id] ?? null,
                'unread' => $unread[$booking->id] ?? 0,
                'pending_receivable' => $pending[$booking->id] ?? null,
            ];
        }

        return $steps;
    }

    /**
     * POST /mes-locations/etape — complete a step by hand, or reopen one
     * completed by hand (#708, IT-14).
     *
     * Not good practice, and the page's confirmation says so: things happen
     * away from the site — a contract accepted by e-mail, a deposit paid in
     * cash — and the manager has to be able to say so. The tick counts
     * exactly like the site's own answer: next action, « À traiter », and
     * the reminders, which stop chasing it.
     *
     * The journey decides, not the form: the step must be one this booking
     * shows, in a stretch it has reached, still to do (to tick) or ticked
     * by hand (to reopen) — a step the site completed itself never reopens,
     * and a status step (« Réservation confirmée », « Location clôturée »)
     * is never ticked: its disc runs the transition. A hand-made POST for
     * anything else is refused.
     *
     * « Contrat envoyé » ticked by hand has the effects of a real send:
     * the status, and the dates held while the renter signs. Reopened, it
     * puts the booking back to « Demande reçue » if it still is « Contrat
     * envoyé »; the hold is not shortened.
     *
     * @param array<string, string> $params
     */
    public function markMilestone(Request $request, array $params): Response
    {
        $work = function (RentalBooking $booking, RentalAsset $asset) use ($request): void {
            if ($this->milestoneMarkService === null) {
                throw new RentalException('Cette étape ne peut pas être marquée ici.');
            }

            $key = (string) $request->getBody('milestone_key', '');
            $done = (string) $request->getBody('done', '') === '1';
            $now = new \DateTimeImmutable();
            $payment = $this->paymentStatus($booking, $asset);
            $milestones = $this->milestonesOf(
                $booking,
                $asset,
                $this->documentService?->forBooking($booking->id),
                $payment,
                $now
            );
            foreach (BookingJourney::of($milestones, $booking->status)->phases() as $phase) {
                foreach ($phase->milestones as $milestone) {
                    if ($milestone->key !== $key) {
                        continue;
                    }
                    $allowed = $done ? $milestone->canBeCompletedByHand() : $milestone->canBeReopened();
                    if (!$allowed || $phase->isFuture) {
                        break 2;
                    }

                    // One transaction: a reopened « Contrat envoyé » whose
                    // status could not go back must not lose its mark.
                    $marks = $this->milestoneMarkService;
                    $this->operationsService->atomicallyOnAsset(
                        $asset->id,
                        function () use ($marks, $booking, $asset, $key, $milestone, $done, $now): void {
                            // What a payment step still lacked, kept with
                            // its tick (#2216) — read under the lock, so two
                            // ticks at once never both count the same money.
                            $current = $this->bookingRepository->findById($booking->id) ?? $booking;
                            $amountCents = $done
                                ? HandTickedPayments::amountWhenTicked($key, $this->paymentStatus($current, $asset))
                                : null;
                            $marks->set(
                                $booking,
                                $key,
                                $milestone->label,
                                $done,
                                $this->actorMemberId(),
                                $now,
                                $amountCents
                            );

                            if ($key !== BookingMilestones::CONTRACT_SENT) {
                                return;
                            }
                            if ($done) {
                                // Nothing has left yet: dates taken by
                                // somebody else refuse the tick, and the
                                // mark rolls back with it (#927, §2.1).
                                $this->operationsService->assertContractMayHold(
                                    $booking,
                                    $asset,
                                    $now,
                                    $this->contractHoldMinDays()
                                );
                                $this->operationsService->contractSent(
                                    $booking,
                                    $asset,
                                    $this->actorMemberId(),
                                    $now,
                                    $this->contractHoldMinDays()
                                );
                            } elseif ($booking->status === BookingStatus::CONTRACT_SENT) {
                                $this->operationsService->changeStatus(
                                    $booking,
                                    BookingStatus::RECEIVED,
                                    $this->actorMemberId(),
                                    $now
                                );
                            }
                        }
                    );

                    FlashMessage::set(
                        'success',
                        $done
                            ? '« ' . $milestone->label . ' » est marqué comme fait.'
                            : '« ' . $milestone->label . ' » est rouvert : l\'étape est de nouveau à faire.'
                    );

                    return;
                }
            }

            throw new RentalException($done
                ? 'Cette étape ne peut pas être cochée à la main sur cette réservation.'
                : 'Seule une étape cochée à la main peut être rouverte.');
        };

        return $this->bookingAction($request, $work);
    }

    /**
     * The pages this booking offers, in rail order. « Messages » always
     * (#720, #1966): it shows this booking's own thread, whatever the mailbox
     * configuration, and says so when nothing gathers renters' replies.
     *
     * @return list<BookingPage>
     */
    private function bookingPagesOffered(RentalAsset $asset): array
    {
        // « État des lieux » wherever the stay features are: the incidents
        // live there (#708, IT-17), and an asset with nothing to walk can
        // still be damaged. Its walk-throughs are minimal inventories
        // (#989, lot G), signed from there too.
        $inventory = $this->stayService !== null;

        return array_values(array_filter(
            BookingPage::cases(),
            static fn(BookingPage $page): bool => match ($page) {
                BookingPage::INVENTORY => $inventory,
                default => true,
            }
        ));
    }

    /**
     * One page of a booking's file (issue #462). Every page is rendered
     * from the same context: the pages split the file for the reader, not
     * for the data, and the dashboard's journey needs the documents, the
     * payments and the stay to say where the booking stands anyway.
     *
     * The authorisation is the one the file always had, and it is decided
     * before the page is: a booking of another asset, or of no asset this
     * person manages, is a 404 on every page of it.
     *
     * @param array<string, string> $params
     */
    private function bookingFilePage(Request $request, array $params, BookingPage $page): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $booking = $this->bookingOfAsset($asset, (int) ($params['id'] ?? 0));
        if ($booking === null) {
            return $this->notFound();
        }

        $pages = $this->bookingPagesOffered($asset);
        if (!in_array($page, $pages, true)) {
            return $this->notFound();
        }

        $now = new \DateTimeImmutable();

        // Opening « Messages » reads what it shows, for the whole unit
        // (#1966, D7) — after the thread is put together, so « Nouveaux
        // messages » still says where the new ones start, and before the
        // counts below, so its own tab does not still announce what is on
        // the screen. A message filed meanwhile is not on it, and stays
        // unread.
        $messages = [];
        if ($page === BookingPage::MESSAGES) {
            $messages = $this->messagesContext($booking);
            $this->threadService?->markShownRead($booking, self::unreadKeysOf($messages['mail_entries']));
        }

        // Keyed by the enum's own value so the template writes
        // `boxes.payment.anchor` rather than the string that anchor
        // happens to be today: the journey's links are built from the same
        // enum, and a template that spelled its own would send half of them
        // to an id nothing carries (Booking\BookingBox).
        $boxes = [];
        foreach (BookingBox::cases() as $box) {
            $boxes[$box->value] = $box;
        }

        $context = [
            'asset' => $asset,
            'booking' => $booking,
            // No wand, no card, no automatic reading without the connector
            // (#1836).
            'rental_ai' => $this->aiAssistant?->isAvailable() ?? false,
            // The base every link of the file is built on: the rail's
            // chips (`BookingPage::url()`) and the journey's links into a
            // box, wherever it lives (`BookingBox::href()`).
            'booking_url' => $this->bookingUrl($asset, $booking),
            'booking_page' => $page,
            'booking_pages' => $pages,
            // The same last crumb on the four pages: they are one booking's
            // file, and the rail — not the breadcrumb — says which part of
            // it is open. Every ancestor stays a real link, which is the way
            // back to the asset now that the booking's rail replaces the
            // asset's.
            'breadcrumb_current' => $booking->reference,
            'breadcrumb_trail' => $this->bookingTrail($asset),
            'is_in_progress' => $booking->isInProgress($now),
            'nav_page' => 'bookings',
            'boxes' => $boxes,
            // A receivable Finance has not confirmed (#1966, D12 a), on
            // every page of the file.
            'pending_receivable' => $this->paymentService?->pendingReceivable($booking),
            // The tracking link never reached the renter (issue #2076): said
            // on every page of the file until one does.
            'acknowledgement_undelivered' => $this->sentEmails?->acknowledgementUndelivered($booking->id) ?? false,
            // « Modifications (1) » in the rail, on every page of the file,
            // while a modification is in progress (#927, chantier §2.4).
            'booking_page_counts' => [
                BookingPage::CHANGES->value => $this->modificationService?->active($booking->id) !== null ? 1 : 0,
            ],
            // The red pill on « Messages »: what came from the renter that
            // nobody of the unit has opened yet (#1966, D7).
            'booking_page_alerts' => [
                BookingPage::MESSAGES->value => $this->threadService?->unreadCount($booking) ?? 0,
            ],
        ];

        // Each page loads what it renders and nothing else: the pages
        // split the file for the reader, and a Finances page — refreshed
        // after every price line — has no business reading the mailbox or
        // the history.
        return $this->render(
            self::BOOKING_PAGE_TEMPLATES[$page->value],
            $context + match ($page) {
                BookingPage::DASHBOARD => $this->dashboardContext($booking, $asset, $now),
                BookingPage::CHANGES => $this->changesContext($booking),
                BookingPage::FINANCES => $this->financesContext($booking, $asset),
                BookingPage::DOCUMENTS => $this->contractsContext($booking) + [
                    'documents' => $documents = $this->documentService?->forBooking($booking->id) ?? [],
                    // A contract whose stored PDF is gone cannot be sent
                    // again, and the error says « Régénérez-le »: the page
                    // must offer the way to (#708, IT-20).
                    'contracts_without_file' => array_values(array_map(
                        static fn(\Modules\Rental\Document\RentalDocument $d): int => $d->id,
                        array_filter(
                            $documents,
                            fn(\Modules\Rental\Document\RentalDocument $d): bool => $d->type === DocumentType::CONTRACT
                                && $this->documentService?->hasFile($d) !== true
                        )
                    )),
                    'uploadable_types' => DocumentType::uploadable(),
                    // A signed inventory is never deleted (#989, lot E), nor
                    // the photo of a sheet signed on paper (lot F), so the
                    // page does not offer it.
                    'signed_inventory_ids' => array_values(array_filter(array_merge(...array_map(
                        static fn(array $validation): array => [
                            $validation['document_id'],
                            $validation['paper_sheet_document_id'],
                        ],
                        array_values($this->stayService?->inventoryValidations($booking->id) ?? [])
                    )))),
                    // So the page can say, BEFORE a contract goes out, that
                    // it would print « — » where the landlord's address
                    // belongs (issue #497).
                    'landlord' => $this->documentService?->landlordFor($asset),
                ],
                BookingPage::INVENTORY => $this->inventoryContext($booking, $asset),
                BookingPage::INVOICE => $this->invoiceContext($booking, $asset),
                BookingPage::MESSAGES => $messages,
            }
        );
    }

    /**
     * POST /mes-locations/courrier/detacher — « Ce message ne concerne pas
     * cette réservation » (#720). The message leaves this booking for good:
     * its documents still `Non classé` go with it, and the module's rules
     * never file it here again (RentalCommunicationService::detach()).
     *
     * @param array<string, string> $params
     */
    public function detachMessage(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->communicationService === null || !$this->communicationService->detach(
                $booking,
                (int) $request->getBody('message_id', 0),
                AuthSession::getUserAccountId()
            )) {
                throw new RentalException("Ce message n'appartient pas à cette réservation.");
            }

            FlashMessage::set('success', 'Message détaché de la réservation.');
        });
    }

    /**
     * POST /mes-locations/courrier/adresse-ajouter — one more of the
     * « Autres adresses du locataire » (#720, step 5).
     *
     * @param array<string, string> $params
     */
    public function addOtherRenterEmail(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $this->otherRenterEmailService()->addOtherRenterEmail(
                $booking,
                (string) $request->getBody('email', ''),
                $this->actorMemberId(),
                // Issue #1106: only Staff d'U — or a superadmin (#1355, D4) —
                // types an address; any other manager picks one from the
                // booking's own mail.
                $this->authorizationService->hasUnitWideAuthority(AuthSession::getEmail(), $this->scoutYearId())
            );

            FlashMessage::set('success', 'Adresse ajoutée.');
        });
    }

    /**
     * POST /mes-locations/courrier/adresse-retirer — one of them goes,
     * whether a manager typed it or a filing taught it.
     *
     * @param array<string, string> $params
     */
    public function removeOtherRenterEmail(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $this->otherRenterEmailService()->removeOtherRenterEmail(
                $booking,
                (int) $request->getBody('other_email_id', 0),
                $this->actorMemberId()
            );

            FlashMessage::set('success', 'Adresse retirée.');
        });
    }

    /** @throws RentalException */
    private function otherRenterEmailService(): RentalBookingService
    {
        return $this->bookingService
            ?? throw new RentalException('Les adresses du locataire ne sont pas modifiables ici.');
    }

    /**
     * POST /mes-locations/courrier/renvoyer — « Renvoyer » an e-mail the
     * log shows as not sent (#720, step 2): the same text, with the
     * booking's current tracking link and its attachments read from the
     * documents they are.
     *
     * @param array<string, string> $params
     */
    public function resendEmail(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            $sent = $this->sentEmails?->findById((int) $request->getBody('sent_email_id', 0));
            if ($sent === null || $sent->bookingId !== $booking->id || $this->mailService === null) {
                throw new RentalException("Cet e-mail n'appartient pas à cette réservation.");
            }
            // Still in the outgoing queue (#2188): nothing to resend yet.
            if ($sent->isPending()) {
                throw new RentalException(SentEmail::PENDING_RESEND_REFUSAL);
            }
            // The button is only on a failure; a request naming an e-mail
            // that went out is refused here too, not merely not offered.
            if (!$sent->failed()) {
                throw new RentalException("Cet e-mail est déjà parti : il n'y a rien à renvoyer.");
            }
            // Asks for what is done or no longer possible (#1966, D12 b):
            // the page shows why instead of the button — refused here too.
            $pointless = ResendRelevance::refusal($sent, $booking);
            if ($pointless !== null) {
                throw new RentalException(ResendRelevance::refusalMessage($pointless));
            }

            // The token, then the address read again (issue #2076): a
            // replacement in between would pair the new link with the
            // address it replaced. One after the check mints yet another
            // token, and the one read here no longer opens anything.
            $trackingToken = $this->bookingService?->trackingTokenFor($booking->id);
            if ($this->bookingRepository->findById($booking->id)?->renterEmail !== $booking->renterEmail) {
                throw new RentalException("L'adresse du locataire vient de changer : rechargez la page.");
            }

            /** @var list<\Modules\Rental\Document\RentalDocument> $documents */
            $documents = [];
            try {
                $this->mailService->resend(
                    $sent,
                    $booking,
                    $trackingToken,
                    function (int $documentId) use ($booking, $asset, &$documents): ?array {
                        $document = $this->documentService?->find($documentId);
                        if ($document === null || $document->bookingId !== $booking->id) {
                            return null;
                        }
                        // The same check as a first send (sendDocument()),
                        // before anything leaves (#927, chantier §2.1). Not
                        // for a replacement contract: its project holds its
                        // own dates (chantier §2.3).
                        if (self::isContractInForce($document)) {
                            // A first delivery is refused while a copy of the
                            // version before waits, as on the Documents page
                            // (#1966, N6).
                            if (!$document->hasBeenSent()) {
                                $this->signedContractService?->assertNoNewContractWhileACopyWaits($booking->id);
                            }
                            $this->operationsService->assertContractMayHold(
                                $booking,
                                $asset,
                                new \DateTimeImmutable(),
                                $this->contractHoldMinDays()
                            );
                        }
                        // The same refusal as the Documents page's own
                        // « Renvoyer » (sendDocument()): a void contract
                        // describes a booking that no longer exists.
                        if ($document->isSuperseded()) {
                            throw new RentalException(
                                'Ce document a été remplacé : la réservation a changé depuis. '
                                    . 'Générez-en une nouvelle version et envoyez-la.'
                            );
                        }
                        $path = $this->documentService->readablePath($document);
                        if ($path === null) {
                            return null;
                        }
                        $documents[] = $document;

                        return ['path' => $path, 'name' => $document->originalName ?? 'document.pdf'];
                    }
                );
            } catch (RentalException $e) {
                throw $e;
            } catch (\Throwable) {
                throw new RentalException("L'e-mail n'a pas pu partir. Il reste « Non envoyé » ; réessayez plus tard.");
            }

            // What a first send that worked would have recorded
            // (sendDocument()): the document went out, and a contract makes
            // the booking « Contrat envoyé » — without it the renter could
            // not hand in the copy the e-mail asks them to sign. A
            // replacement contract only goes out, as its own « Renvoyer »
            // does (resendReplacementContract(), #1966, N5): the effects of
            // the first contract on the booking are not its own.
            $now = new \DateTimeImmutable();
            foreach ($documents as $document) {
                $this->documentService?->markSent($document->id, $now);
                if (self::isContractInForce($document)) {
                    $this->operationsService->contractSent(
                        $booking,
                        $asset,
                        $this->actorMemberId(),
                        $now,
                        $this->contractHoldMinDays()
                    );
                }
            }

            FlashMessage::set('success', 'E-mail renvoyé.');
        });
    }

    /**
     * A contract of the booking itself — not the replacement contract of
     * a modification (#927, chantier §2.3), which carries its project.
     */
    private static function isContractInForce(\Modules\Rental\Document\RentalDocument $document): bool
    {
        return $document->type === DocumentType::CONTRACT && $document->modificationId === null;
    }

    /**
     * The names of the booking's documents, for the attachments a sent
     * e-mail names by id.
     *
     * @return array<int, string>
     */
    private function documentNames(RentalBooking $booking): array
    {
        $names = [];
        foreach ($this->documentService?->forBooking($booking->id) ?? [] as $document) {
            $names[$document->id] = $document->originalName ?? $document->label();
        }

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<string>
     */
    private static function unreadKeysOf(array $entries): array
    {
        $keys = [];
        foreach ($entries as $entry) {
            if (($entry['unread'] ?? false) === true && is_string($entry['key'] ?? null)) {
                $keys[] = $entry['key'];
            }
        }

        return $keys;
    }

    /**
     * What the Messages page renders (#720, #1966 D9): the booking's thread,
     * oldest first (Mail\BookingMailTimeline), each failed e-mail with
     * whether it is still to resend, and whether anything gathers renters'
     * replies at all — the page is there either way, and says so when
     * nothing does.
     *
     * @return array<string, mixed>
     */
    private function messagesContext(RentalBooking $booking): array
    {
        $names = $this->documentNames($booking);

        return [
            // The one assembler (#1966): the renter's page messages and
            // « Écrire au locataire » among the mail, each said visible to
            // the renter or not.
            'mail_entries' => self::withResendVerdicts($this->threadService !== null
                ? $this->threadService->managerThread(
                    $booking,
                    $names,
                    fn(array $written): array => $this->writtenAuthorNames($written)
                )
                : BookingMailTimeline::of(
                    $this->communicationService?->timeline($booking) ?? [],
                    $this->sentEmails?->findForBooking($booking->id) ?? [],
                    $names
                ), $booking),
            'can_write_to_renter' => $this->canWriteToRenter($booking),
            'written_max_length' => \Modules\Rental\Service\RentalThreadService::MAX_WRITTEN_LENGTH,
            'written_draft' => $this->takeWrittenDraft($booking),
            'message_key' => MessageSubmission::newKey(),
            'mail_module_active' => $this->communicationService !== null,
            'mail_collected' => $this->communicationService?->collects() ?? false,
            // Listed whether or not a box collects: they are the renter's
            // addresses either way, and adding one before the box is
            // opened is how its first message is filed straight away.
            'other_renter_emails' => $this->bookingRepository->otherRenterEmails($booking->id),
            // Issue #1106: Staff d'U — or a superadmin (#1355, D4) — types
            // an address; any other manager chooses among the ones on this
            // booking's mail.
            'other_email_free_entry' => $this->authorizationService->hasUnitWideAuthority(
                AuthSession::getEmail(),
                $this->scoutYearId()
            ),
            'other_email_choices' => $this->bookingService?->otherRenterEmailChoices($booking) ?? [],
        ];
    }

    /**
     * Each failed e-mail of the thread with why it is no longer to resend,
     * or null when « Renvoyer » stays (#1966, D12 b) — the rule the server
     * applies to the request itself.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function withResendVerdicts(array $entries, RentalBooking $booking): array
    {
        return array_map(static function (array $entry) use ($booking): array {
            $sent = $entry['sent'] ?? null;
            $entry['resend_refusal'] = $sent instanceof SentEmail && $sent->failed()
                ? ResendRelevance::refusal($sent, $booking)
                : null;

            return $entry;
        }, $entries);
    }

    /** « Écrire au locataire » is offered: the thread exists and the renter has an address. */
    private function canWriteToRenter(RentalBooking $booking): bool
    {
        return $this->threadService !== null && trim($booking->renterEmail) !== '';
    }

    /**
     * What the dashboard renders: the journey, the details, and the boxes
     * that stayed with them.
     *
     * @return array<string, mixed>
     */
    private function dashboardContext(RentalBooking $booking, RentalAsset $asset, \DateTimeImmutable $now): array
    {
        $payment = $this->paymentStatus($booking, $asset);
        $documents = $this->documentService?->forBooking($booking->id);
        // The checklist is derived from what the booking's own records say
        // — the contract that was sent, the deposit that arrived, the
        // inventory that was finished — never from a stored flag, so
        // pressing a button moves the line it belongs to (§6.15).
        $milestones = $this->milestonesOf(
            $booking,
            $asset,
            $documents,
            $payment,
            $now,
            $this->documentService?->acceptedConditions($booking)
        );
        $transitions = BookingTransition::allowedFrom($booking->status);

        return [
            // The checklist staged into the five stretches, with the heading
            // that says what holds the booking up — one derivation, one
            // component (Booking\BookingJourney, issue #462).
            'journey' => $this->journeyOf($booking, $asset, $milestones, $payment, $now),
            // Keyed by status value so the template can ask "does this
            // button write to the renter?" without knowing which statuses
            // do — that answer belongs to Booking\RenterDecision alone.
            'renter_decisions' => self::renterDecisionPrompts($transitions),
            // The details' total, and what has been paid against it.
            'quote' => $this->operationsService->workingQuote($booking, $asset),
            'payment' => $payment,
            'comments' => $this->decorateWithAuthors($this->commentRepository->findForBooking($booking->id)),
            // The booking's own change history (§6.15), through Core\Audit
            // (§8.66) like every other timeline on the site. The partial
            // renders the first page server-side; later pages come from
            // /api/audit/{type}/{id}, which is why the entity type has to be
            // registered in AuditAccessResolver.
            'audit_page' => $this->audit->page(
                BookingAudit::ENTITY_TYPE,
                $booking->id,
                1,
                AuditService::DEFAULT_PER_PAGE
            ),
            'audit_labels' => BookingAudit::FIELD_LABELS,
            'contract_step' => $this->contractStep($booking, $asset, $documents, $now),
            // What still stands in the way of « Clôturer la location », and
            // the amount an unrecovered closure would write off (#980).
            'closure' => $this->closureService?->check($booking),
            // Said once the stay is over: before it, money still due is the
            // ordinary state of a booking, not a reason a closure waits.
            'closure_refusal_shown' => $now->format('Y-m-d') >= substr($booking->departureDate, 0, 10),
            // « 2 nouveaux messages du locataire, le dernier le … — Lire »
            // (#1966, D7), and « Écrire au locataire », which leads to the
            // writing field of Messages.
            'unread_messages' => $this->threadService?->unreadSummary($booking)
                ?? ['count' => 0, 'latest' => null],
            'can_write_to_renter' => $this->canWriteToRenter($booking),
        ];
    }

    /**
     * The journey with what only this controller knows (#708, IT-19): a
     * modification in progress, which comes before everything else (#927,
     * chantier §2.4); a step of the renter's now late (IT-12); dates no
     * longer held on a request still waiting (IT-01), or held firmly.
     *
     * @param list<\Modules\Rental\Booking\BookingMilestone> $milestones
     * @param array<string, mixed> $payment
     */
    private function journeyOf(
        RentalBooking $booking,
        RentalAsset $asset,
        array $milestones,
        array $payment,
        \DateTimeImmutable $now
    ): BookingJourney {
        $next = BookingJourney::firstOutstanding($milestones);
        $lateSince = null;
        if ($next !== null && $next->actor === \Modules\Rental\Booking\StepActor::RENTER) {
            $deadline = \Modules\Rental\Reminder\ReminderPlanner::renterDeadline(
                $next->key,
                $booking,
                $payment,
                ReminderSchedule::of(
                    $this->unitReminderDefaults(),
                    $this->assetReminderRepository?->findForAsset($asset->id) ?? []
                )
            );
            if ($deadline !== null && $deadline->isLate($now)) {
                $lateSince = $deadline->expected;
            }
        }

        return BookingJourney::of(
            $milestones,
            $booking->status,
            $this->modificationService?->progress($booking->id),
            // « Dates bloquées jusqu'au … » from the one source (#1966, C4).
            $booking->heldUntil($now),
            $lateSince,
            $booking->holdLapsedSince($now),
            $booking->holdsFirmly() ? $booking->signedCopyReceivedAt : null,
            cancellable: $this->closureService?->whyNotCancellable($booking, $now) === null
        );
    }

    /**
     * What the contract's two steps on the dashboard need (#708, IT-16):
     * the version a send would mail, whether it already went, the address
     * it goes to and how long the dates stay held once it has — said in
     * the confirmation before anything leaves — and the landlord whose
     * missing address would print « — » on it.
     *
     * @param \Modules\Rental\Document\RentalDocument[]|null $documents
     * @return array<string, mixed>|null null when documents are unavailable
     */
    private function contractStep(
        RentalBooking $booking,
        RentalAsset $asset,
        ?array $documents,
        \DateTimeImmutable $now
    ): ?array {
        if ($this->documentService === null || $documents === null) {
            return null;
        }

        $latest = null;
        foreach ($documents as $document) {
            // The contract in force: a replacement contract out for
            // signature is answered on Documents (#927, chantier §2.4).
            if ($document->type !== DocumentType::CONTRACT || !$document->countsForTheBooking()) {
                continue;
            }
            if ($latest === null || $document->version > $latest->version) {
                $latest = $document;
            }
        }

        $account = AuthSession::getUserAccountId();
        $pendingCopy = $this->signedContractService?->pendingCopy($booking->id);

        return [
            'latest' => $latest,
            'is_locked' => $this->documentService->textIsLocked($booking, DocumentType::CONTRACT),
            'renter_email' => $booking->renterEmail,
            // What the send will make of the hold, from the rule the send
            // itself applies.
            'hold_until' => $this->operationsService->contractHoldUntil($booking, $now, $this->contractHoldMinDays()),
            'landlord' => $this->documentService->landlordFor($asset),
            // The countersignature (#708, IT-16): the copy waiting for an
            // answer, and whether THIS manager has a signature to sign with.
            'pending_copy' => $pendingCopy,
            // What the countersignature asks the manager to confirm: the
            // pages without their annotations, by their choice once neither
            // Ghostscript nor their browser could draw them, or pages a
            // browser drew (#1532, #1947). Null when nothing.
            'review_confirmation' => $pendingCopy !== null
                ? $this->signedContractService->reviewConfirmation($pendingCopy)
                : null,
            // Whether it is a PDF to prepare, and the review copy it already
            // has (#1947) — what the step's script starts from.
            'review' => $pendingCopy !== null ? $this->signedContractService->reviewState($pendingCopy) : null,
            'refused_copy' => $this->signedContractService?->lastRefusedCopy($booking->id),
            'has_signature' => $account !== null && ($this->personalSignatures?->has($account) ?? false),
            'max_refusal_length' => \Modules\Rental\Service\RentalSignedContractService::MAX_REFUSAL_LENGTH,
        ];
    }

    /**
     * After any gesture on a booking, whether a contract generated and not
     * yet sent still says what the booking says (#708, IT-20; #927 — once
     * one has been sent, only a countersignature replaces it). When it no
     * longer does, the manager is told in the same breath as their own
     * gesture's answer: it is to generate again.
     */
    private function recheckContract(int $bookingId, RentalAsset $asset): void
    {
        if ($this->contractValidity === null) {
            return;
        }
        $fresh = $this->bookingRepository->findById($bookingId);
        if ($fresh === null
            || !$this->contractValidity->recheck($fresh, $asset, $this->actorMemberId(), new \DateTimeImmutable())
        ) {
            return;
        }

        $said = FlashMessage::get();
        FlashMessage::set(
            'warning',
            trim(
                ($said['message'] ?? '')
                . ' Le contrat généré ne correspond plus à la réservation : il est à régénérer avant '
                . 'd\'être envoyé.'
            )
        );
    }

    /**
     * POST /mes-locations/contrat-contresigner — checks the renter's copy
     * and countersigns it, in one gesture (#708, IT-16), from the signature
     * dialog (`partials/signature_dialog.html.twig`, issue #926): with the
     * signature the manager's account keeps, or one traced or imported
     * there for this contract — kept in their account only when they
     * ticked « Mémoriser ». The renter receives the contract signed by both
     * parties.
     *
     * The account is the session's, never one the form names. The image is
     * read and decoded here, before the service takes any lock.
     *
     * @param array<string, string> $params
     */
    public function countersignContract(Request $request, array $params): Response
    {
        $work = function (RentalBooking $booking, RentalAsset $asset) use ($request): void {
            $account = AuthSession::getUserAccountId();
            if ($this->signedContractService === null || $this->personalSignatures === null || $account === null) {
                throw new RentalException("La contresignature n'est pas disponible.");
            }

            try {
                $signature = $this->personalSignatures->forSigning(
                    $account,
                    \Core\Signature\SignatureSubmission::fromRequest($request)
                );
            } catch (\Core\Signature\SignatureException $e) {
                // bookingAction() answers a RentalException, and only that:
                // the core's sentence is already the visitor's.
                throw new RentalException($e->getMessage(), 0, $e);
            }

            $final = $this->signedContractService->countersign(
                $booking,
                $asset,
                (int) $request->getBody('document_id', 0),
                $signature,
                $this->actorMemberId(),
                new \DateTimeImmutable(),
                // The box the dialog shows for an unflattened review copy
                // (#1532): the copy as opened, annotations left out, confirmed.
                (string) $request->getBody('review_confirmed', '') === '1',
                // The review copy the page opened (#1947): another one kept
                // since is refused rather than signed unseen.
                self::optionalInt($request->getBody('review_file_id', ''))
            );

            // Said as it happened: an e-mail that did not leave is not « il
            // le reçoit », and a manager told so has no reason to resend it.
            // A replacement contract's countersignature applied its
            // modification (#927, chantier §2.3): said in the same breath.
            $applied = $final->modificationId !== null
                ? 'Contrat de remplacement contresigné : la modification est appliquée à la réservation. '
                : 'Contrat contresigné. ';
            FlashMessage::set(
                $final->sentAt !== null ? 'success' : 'warning',
                $applied . ($final->sentAt !== null
                    ? 'Le locataire reçoit le contrat signé par e-mail et peut le télécharger depuis sa page '
                        . 'de suivi.'
                    : "L'e-mail au locataire n'a pas pu partir. Il peut télécharger le contrat signé depuis sa "
                        . 'page de suivi ; renvoyez-le depuis Documents.')
                . ($signature->willBeRemembered() ? ' Votre signature est enregistrée dans Mon compte.' : '')
            );
        };

        return $this->bookingAction($request, $work);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/copie-signee/{documentId}
     * — « Ouvrir la copie reçue » (#1532): the copy waiting for an answer as
     * it will be countersigned, never the file as it came. Its review copy
     * is made on the first opening — the renter's pages with their
     * annotations and filled fields drawn in, or, when Ghostscript is
     * absent or fails on the file, as
     * they stand — and the answer is a redirect to it through
     * `/files/{id}`, where `FileAccessGuard` and the booking's ownership
     * checker decide as for every document of the booking. A photo or a
     * scan is its own file. A copy that can no longer be answered, or
     * cannot be read, goes back to the booking with the reason.
     *
     * @param array<string, string> $params
     */
    public function signedCopyForReview(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->signedContractService === null) {
            return $this->notFound();
        }
        $booking = $this->bookingOfAsset($asset, (int) ($params['id'] ?? 0));
        if ($booking === null) {
            return $this->notFound();
        }

        try {
            $fileId = $this->signedContractService->reviewFileOf($booking, (int) ($params['documentId'] ?? 0));
        } catch (RentalException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect($this->bookingUrl($asset, $booking));
        }

        $url = \Core\File\FilePublicIds::urlFor($fileId);

        return $url !== '' ? $this->redirect($url) : $this->notFound();
    }

    /**
     * POST /mes-locations/copie-preparer — prepares the renter's copy for
     * its review (#1947): `ready` with the review copy to open, or
     * `browser` with the original the page flattens with MuPDF.js because
     * Ghostscript is absent or failed. `without_annotations=1` is the
     * manager's last resort once both failed: the pages as they are,
     * countersigned after a confirmation. Answered in JSON to the page's
     * script, through bookingAction() like every gesture on a booking
     * (CSRF, the manager's right on this asset, this asset's booking).
     *
     * @param array<string, string> $params
     */
    public function prepareSignedCopy(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): array {
            if ($this->signedContractService === null) {
                throw new RentalException("La relecture des copies n'est pas disponible.");
            }

            return self::preparedCopyAsJson($this->signedContractService->prepareForReview(
                $booking,
                (int) $request->getBody('document_id', 0),
                (string) $request->getBody('without_annotations', '') === '1'
            ));
        });
    }

    /**
     * POST /mes-locations/copie-aplatie — the review copy the manager's
     * browser flattened with MuPDF.js (#1947), posted as `flattened_copy` with the
     * original it was made from (`original_file_id`). Untrusted bytes:
     * RentalSignedContractService::keepBrowserReview() says what it checks
     * and why that is not proof — the manager opens the result before
     * countersigning it. Read only from a file PHP received with this
     * request, within the size a signed contract may weigh.
     *
     * @param array<string, string> $params
     */
    public function keepBrowserFlattenedCopy(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): array {
            if ($this->signedContractService === null) {
                throw new RentalException("La relecture des copies n'est pas disponible.");
            }

            return self::preparedCopyAsJson($this->signedContractService->keepBrowserReview(
                $booking,
                (int) $request->getBody('document_id', 0),
                (int) $request->getBody('original_file_id', 0),
                self::uploadedFlattenedCopy($request)
            ));
        });
    }

    /**
     * The bytes of the flattened copy posted as `flattened_copy`.
     *
     * @throws RentalException when none came, PHP refused it, or it is too heavy
     */
    private static function uploadedFlattenedCopy(Request $request): string
    {
        $file = $request->getFile('flattened_copy');
        $error = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $path = is_array($file) ? (string) ($file['tmp_name'] ?? '') : '';
        $limit = \Modules\Rental\Service\RentalSignedContractService::MAX_SIGNED_CONTRACT_BYTES;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
            || ($error === UPLOAD_ERR_OK && (int) ($file['size'] ?? 0) > $limit)) {
            throw new RentalException(
                'La copie préparée par votre navigateur dépasse ce que cet hébergement accepte. Contresignez-la '
                    . 'sans ses annotations, ou demandez au locataire un fichier plus léger.'
            );
        }
        if ($error !== UPLOAD_ERR_OK || $path === '' || !is_uploaded_file($path)) {
            throw new RentalException("La copie préparée par votre navigateur n'est pas arrivée. Réessayez.");
        }
        $bytes = file_get_contents($path, false, null, 0, $limit + 1);
        if ($bytes === false) {
            throw new RentalException("La copie préparée par votre navigateur n'est pas arrivée. Réessayez.");
        }

        return $bytes;
    }

    /**
     * What the page's script reads of a prepared copy (#1947): the state,
     * the review copy's id and URL when it is ready, and the original's URL
     * — the file as the renter sent it, opened beside the review copy and
     * flattened by the browser when the state is `browser`.
     *
     * @param array{state: string, fileId: ?int, flattened: bool, confirmation: ?string, originalFileId: int} $prepared
     * @return array<string, mixed>
     */
    private static function preparedCopyAsJson(array $prepared): array
    {
        return [
            'state' => $prepared['state'],
            'review_file_id' => $prepared['fileId'],
            'review_url' => $prepared['fileId'] !== null ? \Core\File\FilePublicIds::urlFor($prepared['fileId']) : null,
            'flattened' => $prepared['flattened'],
            'confirmation' => $prepared['confirmation'],
            'original_file_id' => $prepared['originalFileId'],
            'original_url' => \Core\File\FilePublicIds::urlFor($prepared['originalFileId']),
        ];
    }

    /**
     * POST /mes-locations/copie-refuser — refuses the renter's copy with a
     * short reason they are sent; they may send another (#708, IT-16).
     *
     * @param array<string, string> $params
     */
    public function refuseSignedCopy(Request $request, array $params): Response
    {
        $work = function (RentalBooking $booking, RentalAsset $asset) use ($request): void {
            if ($this->signedContractService === null) {
                throw new RentalException("Le refus d'une copie n'est pas disponible.");
            }

            $mailed = $this->signedContractService->refuseCopy(
                $booking,
                $asset,
                (int) $request->getBody('document_id', 0),
                (string) $request->getBody('reason', ''),
                $this->actorMemberId(),
                new \DateTimeImmutable()
            );

            FlashMessage::set(
                $mailed ? 'success' : 'warning',
                $mailed
                    ? 'Copie refusée : le locataire a reçu le motif et peut en déposer une autre.'
                    : "Copie refusée, mais l'e-mail au locataire n'a pas pu partir. Sa page de suivi "
                        . 'dit le motif ; prévenez-le autrement.'
            );
        };

        return $this->bookingAction($request, $work);
    }

    /**
     * POST /mes-locations/creance-reessayer — « Réessayer » (#1966, D12 a):
     * asks Finance again for the amount it did not confirm. Idempotent:
     * nothing pending is a success, the same amount asked twice the same
     * receivable. The flash says what Finance now reads, never more.
     *
     * @param array<string, string> $params
     */
    public function retryReceivable(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking): void {
            if ($this->paymentService === null) {
                throw new RentalException("Les Finances ne sont pas disponibles.");
            }
            if (!$this->paymentService->retryPendingReceivable($booking, $this->actorMemberId())) {
                throw new RentalException(
                    "La créance n'a toujours pas pu être mise à jour dans les Finances — vérifiez le compte "
                    . 'financier configuré pour les locations, puis réessayez.'
                );
            }
            FlashMessage::set('success', 'Créance mise à jour dans les Finances.');
        });
    }

    /**
     * POST /mes-locations/lien-suivi — mints a fresh tracking link and
     * mails it to the renter (§8.52).
     *
     * Revocability is what makes a capability token acceptable at all, and
     * until now nothing on any screen could exercise it: a renter who
     * forwarded their link to the wrong person had no way back. The token
     * itself never reaches the manager — regenerating it and sending it are
     * one action for that reason, not two — a few times an hour at most,
     * and a refusal leaves the current link working (issue #2037).
     *
     * @param array<string, string> $params
     */
    public function regenerateTrackingLink(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking, RentalAsset $asset): void {
            if ($this->bookingService === null || $this->mailService === null) {
                throw new RentalException("Le lien de suivi ne peut pas être régénéré ici.");
            }

            $bookingService = $this->bookingService;
            $sent = $this->mailService->replaceTrackingLink(
                $booking,
                $asset,
                static fn(): string => $bookingService->regenerateTrackingToken(
                    $booking->id,
                    AuthSession::getUserAccountId()
                ),
                fn(): ?RentalBooking => $this->bookingRepository->findById($booking->id)
            );

            // The old link is dead either way — a failed email must not be
            // reported as though nothing had happened. « Renvoyer » sends the
            // new link again without replacing it, and so without using up
            // another of the hour's few replacements (issue #2037).
            FlashMessage::set(
                $sent ? 'success' : 'warning',
                $sent
                    ? 'Nouveau lien de suivi envoyé au locataire. L\'ancien ne fonctionne plus.'
                    : "L'ancien lien ne fonctionne plus, mais l'email portant le nouveau n'a pas pu partir : "
                        . 'utilisez « Renvoyer » sur cet email, dans l\'onglet « Messages », '
                        . 'sans régénérer le lien.'
            );
        });
    }

    /**
     * POST /mes-locations/adresse-locataire — replaces the renter's address
     * (issue #2076). The confirmation page tells a visitor who typed it
     * wrong to contact the unit; since the link goes only by e-mail
     * (#2024), this is the one way back to their file.
     *
     * **The old address is told nothing and keeps nothing**: the link it
     * received dies, the new one goes to the new address only, and mail
     * from the old one no longer reaches the booking. Through
     * `replaceTrackingLink()`, so the hour's ceiling of #2037 counts it and
     * a refusal changes nothing — neither the address nor the link.
     *
     * @param array<string, string> $params
     */
    public function replaceRenterEmail(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking, RentalAsset $asset) use (
            $request
        ): void {
            if ($this->bookingService === null || $this->mailService === null) {
                throw new RentalException("L'adresse du locataire ne peut pas être changée ici.");
            }

            $bookingService = $this->bookingService;
            $email = $bookingService->checkReplacementRenterEmail(
                $booking,
                (string) $request->getBody('renter_email', '')
            );
            $sent = $this->mailService->replaceTrackingLink(
                $booking->withRenterEmail($email),
                $asset,
                static fn(): string => $bookingService->replaceRenterEmail(
                    $booking,
                    $email,
                    AuthSession::getUserAccountId()
                ),
                fn(): ?RentalBooking => $this->bookingRepository->findById($booking->id)
            );

            FlashMessage::set(
                $sent ? 'success' : 'warning',
                $sent
                    ? 'Adresse du locataire remplacée. Un nouveau lien de suivi lui a été envoyé à cette '
                        . "adresse ; l'ancien ne fonctionne plus, et rien n'a été envoyé à l'ancienne adresse."
                    : "Adresse du locataire remplacée et ancien lien désactivé, mais l'email portant le nouveau "
                        . "n'a pas pu partir : utilisez « Renvoyer » sur cet email, dans l'onglet « Messages »."
            );
        });
    }

    /**
     * POST /mes-locations/document-reclasser — say what a document actually
     * is (§6.24, §7.8).
     *
     * The counterpart of an email attachment arriving as `Non classé`: it
     * is never presumed to be the signed contract, and this is how a
     * manager says that it is.
     *
     * @param array<string, string> $params
     */
    public function reclassifyDocument(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking, RentalAsset $asset) use (
            $request
        ): void {
            if ($this->documentService === null) {
                throw new RentalException('Les documents ne sont pas disponibles.');
            }

            $type = DocumentType::tryFrom((string) $request->getBody('document_type', ''));
            if ($type === null) {
                throw new RentalException('Type de document inconnu.');
            }

            // An e-mail's attachment that is the renter's signed copy holds
            // the dates firmly once it is one: through the same guard as a
            // copy the renter sends (#927, chantier §2.1).
            $document = $this->documentService->find((int) $request->getBody('document_id', 0));
            if ($type === DocumentType::SIGNED_COPY && $this->signedContractService !== null
                && $document !== null && $document->bookingId === $booking->id
                && !$document->type->isGenerated() && $document->type !== DocumentType::SIGNED_COPY
            ) {
                $this->signedContractService->fileCopyFromManager(
                    $booking,
                    $asset,
                    null,
                    $document->id,
                    $request->getBody('is_for_renter') !== null,
                    $this->actorMemberId()
                );
                FlashMessage::set('success', 'Document reclassé.');

                return;
            }

            $this->documentService->reclassify(
                $booking,
                (int) $request->getBody('document_id', 0),
                $type,
                $request->getBody('is_for_renter') !== null,
                $this->actorMemberId()
            );

            FlashMessage::set('success', 'Document reclassé.');
        });
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/document/{type} — the
     * booking's own copy of a contract or invoice template (§6.25, level 2).
     *
     * @param array<string, string> $params
     */
    public function documentEditor(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->documentService === null) {
            return $this->notFound();
        }

        $booking = $this->bookingOfAsset($asset, (int) ($params['id'] ?? 0));
        $type = DocumentType::tryFrom((string) ($params['type'] ?? ''));
        if ($booking === null || $type === null || !$type->hasEditableText()) {
            return $this->notFound();
        }

        $body = $this->documentService->bookingText($booking, $asset, $type);

        return $this->render('@rental/management/document_editor.html.twig', [
            'asset' => $asset,
            'booking' => $booking,
            'document_type' => $type,
            'breadcrumb_current' => $type->label(),
            'breadcrumb_trail' => $this->bookingTrail($asset, $booking),
            'body_html' => $body,
            // Sending is what locks (§22.6). The page shows the text either
            // way — a manager still has to be able to read what went out.
            'is_locked' => $this->documentService->textIsLocked($booking, $type),
            'locked_reason' => RentalDocumentService::lockedRefusal($type),
            // Level 1 for reference, so a manager can see what they are
            // diverging from without leaving the page.
            'asset_template' => $this->documentService->template($asset, $type),
            'keywords' => DocumentKeywords::catalogue(),
            // Reported while there is still time to fix them: a keyword
            // nobody recognises must never survive into a signed contract
            // as literal braces (§6.25).
            'unknown_keywords' => DocumentKeywords::unknownIn($body),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'bookings',
        ]);
    }

    /**
     * POST /mes-locations/document-texte
     *
     * @param array<string, string> $params
     */
    public function saveDocumentText(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->documentService === null) {
                throw new RentalException('Les documents ne sont pas disponibles.');
            }

            $type = DocumentType::tryFrom((string) $request->getBody('document_type', ''));
            if ($type === null || !$type->hasEditableText()) {
                throw new RentalException("Ce type de document ne se rédige pas.");
            }

            $unknown = $this->documentService->saveBookingText(
                $booking,
                $type,
                (string) $request->getBody('body', ''),
                $this->actorMemberId()
            );

            FlashMessage::set(
                $unknown === [] ? 'success' : 'warning',
                $unknown === []
                    ? 'Texte enregistré.'
                    : 'Texte enregistré, mais ces mots-clés ne sont pas reconnus et resteront tels quels '
                        . 'dans le document : ' . implode(', ', $unknown) . '.'
            );
        });
    }

    /**
     * POST /mes-locations/document-generer — a new version, never an
     * overwrite (§6.25).
     *
     * @param array<string, string> $params
     */
    public function generateDocument(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            if ($this->documentService === null) {
                throw new RentalException('Les documents ne sont pas disponibles.');
            }

            $type = DocumentType::tryFrom((string) $request->getBody('document_type', ''));
            if ($type === null || !$type->isGenerated()) {
                throw new RentalException("Ce type de document ne se génère pas.");
            }
            if ($type === DocumentType::INVOICE && $this->invoiceWaits($booking, $asset)) {
                throw new RentalException("La facture se génère une fois l'état des lieux de sortie complété.");
            }

            // Refused before the receivable is raised (issue #977): a
            // contract that cannot be generated leaves nothing behind.
            if ($type === DocumentType::CONTRACT) {
                $this->documentService->assertContractCanBeGenerated($booking, $asset);
                $this->signedContractService?->assertNoNewContractWhileACopyWaits($booking->id);
            }

            $settings = $this->paymentService?->settingsFor($asset->id) ?? new PaymentSettings();
            // A contract prints the real communication: the receivable is
            // raised first, and the generation refused when payments are on
            // but it cannot be (issue #927).
            $communication = $type === DocumentType::CONTRACT
                ? $this->paymentService?->communicationForContract($booking, $settings, $this->actorMemberId())
                : ($this->paymentService?->statusFor($booking, $settings)['communication'] ?? null);

            $document = $this->documentService->generate(
                $booking,
                $asset,
                $type,
                $settings,
                $communication,
                $this->actorMemberId(),
                // What the invoice bills, for a later supplementary invoice
                // to bill only the difference (#980, chantier decision 2.8).
                $type === DocumentType::INVOICE ? $this->stayService?->latestValidatedSettlement($booking->id) : null
            );

            // A missing landlord address is printed as « — » on the page a
            // renter signs; say so now rather than let it be found by them
            // (issue #497). The page above the list names the setting.
            $landlord = $this->documentService->landlordFor($asset);
            FlashMessage::set(
                $landlord->address === null ? 'warning' : 'success',
                $type->label() . ' v' . $document->version . ' généré. '
                . 'Les versions précédentes sont conservées.'
                . ($landlord->address === null
                    ? " Attention : l'adresse du bailleur est vide, le document imprime « — » à sa place."
                    : '')
            );
        });
    }

    /**
     * POST /mes-locations/document-envoyer — email it to the renter
     * (§6.24, §6.26).
     *
     * @param array<string, string> $params
     */
    public function sendDocument(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            if ($this->documentService === null || $this->mailService === null) {
                throw new RentalException("L'envoi de documents n'est pas disponible.");
            }

            $document = $this->documentService->find((int) $request->getBody('document_id', 0));
            // The booking check is the guard that matters: a document id
            // alone must not let a manager mail another booking's contract.
            if ($document === null || $document->bookingId !== $booking->id) {
                throw new RentalException("Ce document n'existe pas.");
            }
            // A void contract (#708, IT-20) describes a booking that no
            // longer exists: sending it again would put the renter to work
            // on the wrong terms, and take the booking back to « Contrat
            // envoyé ».
            if ($document->isSuperseded()) {
                throw new RentalException(
                    'Ce document a été remplacé : la réservation a changé depuis. '
                        . 'Générez-en une nouvelle version.'
                );
            }

            // A supplementary invoice bills one settlement (#980): once a
            // later one is validated, its difference is no longer the one
            // owed, and it is not sent for a first time.
            if ($document->type === DocumentType::SUPPLEMENTARY_INVOICE && !$document->hasBeenSent()
                && $document->settlementId !== $this->stayService?->latestValidatedSettlement($booking->id)?->id
            ) {
                throw new RentalException(
                    'Cette facture complémentaire ne correspond plus au dernier décompte validé : '
                        . 'générez celle de ce décompte depuis la page « Facture ».'
                );
            }

            $path = $this->documentService->readablePath($document);
            if ($path === null) {
                throw new RentalException("Le fichier de ce document est introuvable. Régénérez-le.");
            }

            $now = new \DateTimeImmutable();
            if ($document->type === DocumentType::CONTRACT && $document->modificationId === null
                && !$document->hasBeenSent()
            ) {
                // A version the renter never had, while they wait on the
                // answer to their copy of the one before (#1966, N6).
                $this->signedContractService?->assertNoNewContractWhileACopyWaits($booking->id);
            }
            if ($document->type === DocumentType::CONTRACT) {
                // Never a contract for dates somebody else holds since this
                // booking's hold lapsed (#927, chantier §2.1).
                $this->operationsService->assertContractMayHold(
                    $booking,
                    $asset,
                    $now,
                    $this->contractHoldMinDays()
                );
                // What to do with it, and by when (#708, IT-16).
                $this->mailService->sendContract(
                    $booking,
                    $asset,
                    $document->label(),
                    $path,
                    $document->originalName ?? 'contrat.pdf',
                    $document->hasBeenSent(),
                    $this->bookingService?->trackingTokenFor($booking->id),
                    $this->operationsService->contractHoldUntil($booking, $now, $this->contractHoldMinDays()),
                    $document->id
                );
            } else {
                $this->mailService->sendDocument(
                    $booking,
                    $asset,
                    $document->label(),
                    $path,
                    $document->originalName ?? 'document.pdf',
                    $document->hasBeenSent(),
                    $document->type,
                    $document->id
                );
            }
            $this->documentService->markSent($document->id, $now);

            // The contract is the unit's answer (#708, IT-13): « Contrat
            // envoyé », and the dates held while the renter signs.
            $held = true;
            if ($document->type === DocumentType::CONTRACT) {
                $held = $this->operationsService->contractSent(
                    $booking,
                    $asset,
                    $this->actorMemberId(),
                    $now,
                    $this->contractHoldMinDays()
                );
            }

            FlashMessage::set(
                $held ? 'success' : 'warning',
                $document->label() . ' envoyé au locataire par email.'
                    . ($held ? '' : ' Ses dates ont été prises entre-temps : elles ne sont pas bloquées.')
            );
        });
    }

    /**
     * POST /mes-locations/document-ajouter — a manager uploads a file
     * (§6.24).
     *
     * @param array<string, string> $params
     */
    public function uploadDocument(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking, RentalAsset $asset) use (
            $request
        ): void {
            if ($this->documentService === null || $this->uploadHandler === null) {
                throw new RentalException("L'ajout de documents n'est pas disponible.");
            }

            $type = DocumentType::tryFrom((string) $request->getBody('document_type', ''))
                ?? DocumentType::UNSORTED;
            if ($type->isGenerated()) {
                throw new RentalException('Un contrat ou une facture se génèrent, ils ne se téléversent pas.');
            }

            $uploaded = $request->getFile('document');
            if ($uploaded === null) {
                throw new RentalException('Aucun fichier reçu.');
            }

            try {
                // UploadHandler does the real work: true MIME check,
                // regenerated file name, EXIF stripped, size cap, stored
                // outside public/.
                $fileId = $this->uploadHandler->handle(
                    $uploaded,
                    RentalDocumentService::STORAGE_SUBDIRECTORY,
                    self::ALLOWED_DOCUMENT_MIMES,
                    self::MAX_DOCUMENT_BYTES,
                    RentalDocumentService::FILE_ROLE_MIN,
                    'rental',
                    AuthSession::getUserAccountId(),
                    RentalDocumentService::OWNER_TYPE,
                    $booking->id,
                    // A photo or a reading stays in clear (issue #1733).
                    encryptAtRest: $type->isEncryptedAtRest()
                );
            } catch (UploadException $e) {
                // Narrow on purpose. UploadException's messages are French
                // and user-facing (« Le fichier dépasse la taille maximale
                // autorisée (10 Mo). »), so forwarding one is the point —
                // it is the only thing that tells the manager what to do.
                // A \Throwable from anywhere else has nothing to say to
                // them and must not be dressed up as if it did; it now
                // reaches the error handler instead. This method's callers
                // catch RentalException, hence the re-throw.
                throw new RentalException($e->getMessage(), 0, $e);
            }

            // A signed copy holds the dates firmly and answers a contract:
            // filed through the same guard as the renter's own (#927,
            // chantier §2.1), never around it.
            if ($type === DocumentType::SIGNED_COPY && $this->signedContractService !== null) {
                try {
                    $this->signedContractService->fileCopyFromManager(
                        $booking,
                        $asset,
                        $fileId,
                        null,
                        $request->getBody('is_for_renter') !== null,
                        $this->actorMemberId()
                    );
                } catch (RentalException $e) {
                    $this->documentService->discardUnusedUpload($fileId);
                    throw $e;
                }
            } else {
                $this->documentService->attachUploaded(
                    $booking,
                    $fileId,
                    $type,
                    $request->getBody('is_for_renter') !== null,
                    $this->actorMemberId()
                );
            }

            FlashMessage::set('success', 'Document ajouté.');
        });
    }

    /**
     * POST /mes-locations/document-supprimer
     *
     * @param array<string, string> $params
     */
    public function deleteDocument(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->documentService === null) {
                throw new RentalException('Les documents ne sont pas disponibles.');
            }

            $document = $this->documentService->find((int) $request->getBody('document_id', 0));
            if ($document === null || $document->bookingId !== $booking->id) {
                throw new RentalException("Ce document n'existe pas.");
            }

            $this->documentService->delete($document, $this->actorMemberId());
            FlashMessage::set('success', 'Document supprimé.');
        });
    }

    /**
     * POST /mes-locations/facturation — the renter's billing identity
     * (§6.27).
     *
     * @param array<string, string> $params
     */
    public function saveBillingIdentity(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $this->operationsService->saveRenterCoordinates(
                $booking->id,
                BillingIdentity::fromPosted(static fn(string $field): mixed => $request->getBody($field)),
                // The same form names the group's responsible person on site
                // (issue #977); a post without the fields leaves it as it was.
                $request->getBody('on_site_contact_name') === null ? null : [
                    'name' => Support::optionalString($request->getBody('on_site_contact_name')),
                    'phone' => Support::optionalString($request->getBody('on_site_contact_phone')),
                ]
            );

            FlashMessage::set('success', 'Coordonnées de facturation enregistrées.');
        });
    }

    /**
     * Where this booking's money is (§6.19, §6.20), or a flat "not
     * available" when Finance is off — the template then renders one honest
     * sentence rather than a dead panel.
     *
     * @return array<string, mixed>
     */
    private function paymentStatus(RentalBooking $booking, RentalAsset $asset): array
    {
        return $this->journeyService()->payment($booking, $asset);
    }

    /**
     * What « Finances » renders (chantier #927, §2.4), in the page's order:
     * the summary, the movements reconciled with the booking's receivable,
     * and how to pay — or, once something is owed back, how to refund and
     * the debits that could be that refund.
     *
     * The movements and the candidates come from Finance's `Api\` and
     * nothing else (ARCHITECTURE.md §7.5): this booking's share of each
     * movement, and of a candidate only when, how much and to whom.
     *
     * @return array<string, mixed>
     */
    private function financesContext(RentalBooking $booking, RentalAsset $asset): array
    {
        $payment = $this->paymentStatus($booking, $asset);
        $settings = $this->paymentService?->settingsFor($asset->id);
        $settlement = $this->stayService?->latestSettlement($booking->id);
        $overpaid = (int) ($payment['overpaid_cents'] ?? 0);
        $movements = $this->paymentService?->movementsFor($booking) ?? [];

        $role = Role::fromString(AuthSession::getRole());

        return [
            'payment' => $payment,
            'settlement' => $settlement !== null && $settlement->isValidated ? $settlement : null,
            // The deposit stays held while a damage is assessed (#980).
            'damage_under_assessment' => $this->stayService?->hasIncidentUnderAssessment($booking->id) ?? false,
            'movements' => $movements,
            'instructions' => $settings !== null
                ? $this->paymentService->paymentInstructions($booking, $settings, $payment)
                : null,
            // Read only when something is owed back: the candidates are
            // movements of the unit's account that belong to nobody yet.
            'refund_since' => $overpaid > 0 ? $this->refundSince($booking) : null,
            'refund_candidates' => $overpaid > 0
                ? $this->paymentService?->refundCandidates($booking, $this->refundSince($booking), $role) ?? []
                : [],
            'treasurer_only_refund_cents' => $overpaid > 0
                ? $this->paymentService?->treasurerOnlyRefundCents($booking, $role) ?? 0
                : 0,
            // The same part whoever reads: a treasurer is told what to check.
            'unchecked_refund_cents' => $overpaid > 0
                ? $this->paymentService?->treasurerOnlyRefundCents($booking) ?? 0
                : 0,
        ] + $this->transferContext($booking, $payment, $settings, $movements);
    }

    /**
     * Since when a debit may be this booking's refund — worked out here,
     * from the booking and its settlement, on the page and again on the
     * POST, never taken from the form.
     */
    private function refundSince(RentalBooking $booking): \DateTimeImmutable
    {
        $settlement = $this->stayService?->latestSettlement($booking->id);

        return RentalPaymentService::refundSince(
            $booking,
            $settlement !== null && $settlement->isValidated ? $settlement->validatedAt : null
        );
    }

    /**
     * POST /mes-locations/remboursement-rapprocher — « Rapprocher le
     * remboursement » (chantier #927, §2.6): the debit a manager picked,
     * made from the bank without the booking's communication, becomes the
     * refund of its surplus. Finance re-checks the candidate under its
     * locks; nothing is sent to anybody.
     *
     * @param array<string, string> $params
     */
    public function reconcileRefund(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->paymentService === null) {
                throw new RentalException("Le module « Finances » n'est pas actif.");
            }

            $transactionId = (int) $request->getBody('transaction_id', 0);
            if ($transactionId <= 0) {
                throw new RentalException('Choisissez le débit qui rembourse le locataire.');
            }

            $this->paymentService->reconcileRefund(
                $booking,
                $transactionId,
                $this->refundSince($booking),
                AuthSession::getUserAccountId(),
                $this->actorMemberId(),
                Role::fromString(AuthSession::getRole())
            );

            FlashMessage::set('success', 'Remboursement rapproché.');
        });
    }

    // ── « Rapprocher un virement » (#980, chantier §2.6) ────────────────

    /**
     * What « Rapprocher un virement » and the movements' « Détacher » need
     * on « Finances »: since when a credit can be the booking's payment,
     * how far the account is known, who reconciled each movement by hand,
     * and which of them may still be detached (Q11). Nothing is searched
     * here — the candidates are somebody's money, and only a manager who
     * typed an amount is shown any (searchTransfer()).
     *
     * @param array<string, mixed> $payment
     * @param list<\Modules\Finance\Api\ReceivableMovement> $movements
     * @return array{
     *   transfer_available: bool, transfer_since: ?\DateTimeImmutable, transfer_announced_cents: ?int,
     *   transfer_statement_at: ?\DateTimeImmutable, movement_authors: array<int, string>,
     *   detachable_transactions: list<int>
     * }
     */
    private function transferContext(
        RentalBooking $booking,
        array $payment,
        ?\Modules\Rental\Payment\PaymentSettings $settings,
        array $movements
    ): array {
        $available = $this->paymentService !== null && ($payment['tracked'] ?? false) === true;
        $lastValidatedAt = $available ? $this->lastSettlementValidatedAt($booking) : null;

        $authors = [];
        $detachable = [];
        foreach ($movements as $movement) {
            if ($movement->transactionId === null) {
                continue;
            }
            if ($movement->reconciledAt !== null) {
                $authors[$movement->transactionId] = $this->signerName?->forAccount($movement->reconciledBy)
                    ?? 'un gestionnaire';
            }
            if ($available && RentalPaymentService::canDetach($movement, $lastValidatedAt)) {
                $detachable[] = $movement->transactionId;
            }
        }

        $payments = $available ? $this->paymentService : null;

        return [
            'transfer_available' => $available,
            'transfer_since' => $payments?->transferSince($booking),
            'transfer_announced_cents' => $payments?->announcedCents($booking),
            'transfer_statement_at' => $settings !== null ? $payments?->lastStatementImportedAt($settings) : null,
            'movement_authors' => $authors,
            'detachable_transactions' => $detachable,
        ];
    }

    /**
     * When the most recent of the booking's validated settlements was
     * validated — what « Détacher » is measured against (Q11) — or null
     * while none is.
     */
    private function lastSettlementValidatedAt(RentalBooking $booking): ?\DateTimeImmutable
    {
        $last = null;
        foreach ($this->stayService?->settlementsFor($booking->id) ?? [] as $settlement) {
            if ($settlement->isValidated && $settlement->validatedAt !== null
                && ($last === null || $settlement->validatedAt > $last)) {
                $last = $settlement->validatedAt;
            }
        }

        return $last;
    }

    /**
     * POST /mes-locations/virement-chercher — the search of « Rapprocher
     * un virement »: the credits of the asset's account, reconciled with
     * nothing, since the first contract went out, of exactly the amount
     * typed. The payer name does not narrow the list (#1930): it only
     * decides whether a candidate shows its counterparty, which it does when
     * the name concords. The session's role is handed to Finance, which
     * lets a treasurer or an administrator search beyond what is still due.
     *
     * **POST and JSON only.** The amount and the name never travel in a
     * URL (a history, a log, a referrer), and the answer is the dialog's
     * list, rendered from Twig like every other panel of the page and
     * placed by public/assets/js/rental-transfer-reconcile.js. A browser
     * posting the form itself is told the search needs that script.
     *
     * @param array<string, string> $params
     */
    public function searchTransfer(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): array {
            if ($this->paymentService === null) {
                throw new RentalException("Le module « Finances » n'est pas actif.");
            }
            if (!self::wantsJson($request)) {
                throw new RentalException(
                    'La recherche d\'un virement a besoin de JavaScript : activez-le et réessayez.'
                );
            }

            $amount = (string) $request->getBody('amount', '');
            $amountCents = RentalPricingService::parseAmountToCents($amount);
            if ($amountCents === null || $amountCents <= 0) {
                throw new RentalException('Indiquez le montant reçu, par exemple 1000 ou 1000,50.');
            }
            $since = $this->paymentService->transferSince($booking);
            $candidates = $this->paymentService->paymentCandidates(
                $booking,
                $amountCents,
                Support::optionalString($request->getBody('payer_name')),
                $since,
                AuthSession::getUserAccountId(),
                Role::fromString(AuthSession::getRole())
            );

            return ['html' => $this->renderToString('@rental/management/_finance_transfer_candidates.html.twig', [
                'asset' => $asset,
                'booking' => $booking,
                'booking_page' => BookingPage::FINANCES,
                'amount_cents' => $amountCents,
                'candidates' => $candidates,
                'transfer_since' => $since,
                'transfer_statement_at' => $this->paymentService->lastStatementImportedAt(
                    $this->paymentService->settingsFor($asset->id)
                ),
            ])];
        });
    }

    /**
     * POST /mes-locations/virement-rapprocher — « Rapprocher un virement »:
     * the credit a manager picked becomes a payment of the booking — what
     * it still expects for a property manager, the whole credit for a
     * treasurer or an administrator (Q1, #1930); the role is the session's
     * and Finance decides. The date is worked out again here and Finance
     * re-checks the credit under its locks; no e-mail is sent.
     *
     * @param array<string, string> $params
     */
    public function reconcileTransfer(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->paymentService === null) {
                throw new RentalException("Le module « Finances » n'est pas actif.");
            }

            $transactionId = (int) $request->getBody('transaction_id', 0);
            $amountCents = (int) $request->getBody('amount_cents', 0);
            if ($transactionId <= 0 || $amountCents <= 0) {
                throw new RentalException('Choisissez le virement à rapprocher.');
            }

            $this->paymentService->reconcilePayment(
                $booking,
                $transactionId,
                $amountCents,
                $this->paymentService->transferSince($booking),
                AuthSession::getUserAccountId(),
                $this->actorMemberId(),
                Role::fromString(AuthSession::getRole())
            );

            FlashMessage::set('success', 'Virement rapproché.');
        });
    }

    /**
     * POST /mes-locations/virement-detacher — « Détacher »: a credit
     * attached by hand by mistake goes back to the account's unreconciled
     * credits, unless a settlement validated since has counted it (Q11).
     *
     * @param array<string, string> $params
     */
    public function detachTransfer(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->paymentService === null) {
                throw new RentalException("Le module « Finances » n'est pas actif.");
            }

            $transactionId = (int) $request->getBody('transaction_id', 0);
            if ($transactionId <= 0) {
                throw new RentalException('Choisissez le virement à détacher.');
            }

            $this->paymentService->detachPayment(
                $booking,
                $transactionId,
                $this->lastSettlementValidatedAt($booking),
                $this->actorMemberId(),
                AuthSession::getUserAccountId()
            );

            FlashMessage::set('success', 'Virement détaché.');
        });
    }

    /**
     * POST /mes-locations/caution — records what was actually given back
     * (§6.20), on a booking whose money Finances does not follow: the
     * module off, or payments off on the asset. With Finances, the refund
     * is a bank transfer the account shows, and the service refuses this.
     *
     * @param array<string, string> $params
     */
    public function recordSecurityDeposit(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            if ($this->paymentService === null) {
                throw new RentalException("Le module « Finances » n'est pas actif.");
            }

            $returnedAt = DateInput::iso((string) $request->getBody('returned_at', ''))
                ?? new \DateTimeImmutable('today');

            $this->paymentService->recordSecurityDepositReturn(
                $booking,
                RentalPricingService::parseAmountToCents((string) $request->getBody('returned', '')) ?? 0,
                Support::optionalString($request->getBody('note')),
                $returnedAt,
                $this->actorMemberId(),
                $this->paymentService->settingsFor($asset->id)
            );

            FlashMessage::set('success', 'Restitution de la caution enregistrée.');
        });
    }

    /**
     * GET /mes-locations/{slug}/calendrier — the private calendar (§6.18).
     *
     * Unlike the public one it **distinguishes** bookings, options and
     * manual blocks, and it pages into the past: half a manager's work is
     * about stays that already happened.
     *
     * @param array<string, string> $params
     */
    public function calendar(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $today = new \DateTimeImmutable('today');
        $window = MonthWindow::resolve(
            (string) $request->getQuery('month', ''),
            $today,
            self::MONTHS_BACK,
            self::MONTHS_AHEAD
        );

        $pricing = $this->pricingService->loadSettings($asset->id);
        $states = $this->availabilityService->monthDayStates(
            $asset,
            $pricing->billingUnit,
            $window->year,
            $window->month,
            $today,
            // A manager's grid, not a visitor's form. Occupancy outranks the
            // bookable window here: this page can page 24 months back, and
            // the public precedence greyed every one of those days out as
            // "Date passée" — hiding the very bookings the calendar exists
            // to show. Same for a day inside the notice period, which is not
            // in the past at all.
            discloseOccupancy: true,
            // The unit's own blocks are laid over the bookings rather than
            // merged into them, so a day shows both and a gesture can tell
            // which days the unit holds (#708, IT-07).
            withoutUnitBlocks: true,
            // The same instant as every other check (#927, chantier §2.1).
            now: new \DateTimeImmutable()
        );

        $from = $window->firstDay()->modify('-7 days');
        $to = $window->lastDay()->modify('+7 days');
        $states = (new ManagedCalendarDays())->decorate(
            $states,
            $this->blockService->between($asset->id, $from, $to),
            $window->year,
            $window->month,
            $today
        );

        return $this->render('@rental/management/calendar.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Disponibilité',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            'calendar' => $this->gridBuilder->build(
                $window->year,
                $window->month,
                $states,
                // Every unmapped day still needs an accessible label; the
                // calculator maps the whole rendered window, so this is a
                // belt-and-braces default rather than a normal path.
                new DayState(DayState::STATE_UNSELECTABLE, 'Indisponible'),
                $today
            ),
            'calendar_label' => $window->label(),
            'calendar_month' => sprintf('%04d-%02d', $window->year, $window->month),
            'today' => $today->format('Y-m-d'),
            'previous_month' => $window->previous(),
            'next_month' => $window->next(),
            // The three are listed separately rather than merged into one
            // "occupied" list: to the public they are indistinguishable by
            // design, but a manager needs to know which is which before
            // deciding anything (§6.18).
            'bookings' => $this->bookingRepository->findOccupyingBetween(
                $asset->id,
                $from->format('Y-m-d'),
                $to->format('Y-m-d')
            ),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'calendar',
        ]);
    }

    /**
     * GET /mes-locations/{slug}/informations — the three texts of the
     * asset's public page, edited by its managers (issue #1891).
     *
     * **Here because the configuration mode is not theirs.** Those texts
     * used to be writable only from the public page in the site's
     * configuration mode, which a manager who is not unit staff does not
     * have — the person who lets the hall could not describe it. Same
     * reasoning, and same shape, as Gabarits › Conditions de location.
     *
     * **One source of truth.** The form opens on what a visitor sees today
     * (Document\AssetPresentation::textFor(), the stored row or the very
     * default `editable()` prints), and saving writes those same entries:
     * the configuration mode keeps working on them, unchanged.
     *
     * @param array<string, string> $params
     */
    public function information(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $fields = [];
        foreach (AssetPresentation::FIELDS as $field => $definition) {
            $fields[] = [
                'name' => $field,
                'label' => $definition['label'],
                'value' => AssetPresentation::textFor($this->editableContentService, $asset->id, $field),
            ];
        }

        return $this->render('@rental/management/information.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Informations',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            'fields' => $fields,
            'nav_page' => 'information',
        ]);
    }

    /**
     * POST /mes-locations/{slug}/informations — save the three texts.
     *
     * **The server decides what is written.** The asset is the one the URL
     * resolves to and its managers may manage (a 404 otherwise, like every
     * page of this space), the keys are built here from that asset's id,
     * and only the fields of AssetPresentation::FIELDS are read: a body
     * naming a key, an asset id or another field changes nothing. The
     * generic `/api/editable-content` endpoints keep their own floor; this
     * route does not widen them, it is a second door to three known rows
     * of one asset.
     *
     * The rich text is sanitised by EditableContentService::set() itself,
     * the single write path of that store (SECURITY.md §7). A field left
     * out of the body is left as it is rather than emptied. An emptied
     * field is stored empty, which the public page shows as no text — the
     * manager removed it on purpose.
     *
     * @param array<string, string> $params
     */
    public function saveInformation(Request $request, array $params): Response
    {
        $page = '/mes-locations/' . rawurlencode((string) ($params['slug'] ?? '')) . '/informations';
        if (($guard = $this->guardCsrf($request, $page)) !== null) {
            return $guard;
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $userId = AuthSession::getUserAccountId() ?? 0;
        foreach (array_keys(AssetPresentation::FIELDS) as $field) {
            $value = $request->getBody($field);
            if (!is_string($value)) {
                continue;
            }

            $this->editableContentService->set(
                AssetPresentation::key($asset->id, $field),
                $value,
                AssetPresentation::CONTENT_TYPE,
                $userId
            );
        }

        FlashMessage::set('success', 'Les informations du bien ont été enregistrées.');

        return $this->redirect('/mes-locations/' . $asset->slug . '/informations');
    }

    /**
     * GET /mes-locations/{slug}/gabarits — the asset's contract and invoice
     * templates (§6.25, level 1).
     *
     * **In the managed space, not in the configuration one.** The wording a
     * unit lets its hall under is the managers' business, and they are not
     * necessarily chiefs (§6.4). Unit staff reach it too, being implicit
     * managers of every asset.
     *
     * @param array<string, string> $params
     */
    public function templates(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->documentService === null) {
            return $this->notFound();
        }

        // The editable documents as a LIST (#708, IT-10): their state, a
        // signal when a keyword is not recognised, and a pencil to their own
        // page — never the three editors stacked on one screen.
        $documents = [];
        foreach ([DocumentType::CONTRACT, DocumentType::INVOICE] as $type) {
            $body = $this->documentService->templateOrStandard($asset, $type);
            $documents[] = [
                'id' => self::TEMPLATE_DOCUMENT_SLUGS[$type->value],
                'label' => $type->label(),
                'state' => self::isStandardBody($body, StandardTemplates::forType($type))
                    ? 'Modèle standard'
                    : 'Personnalisé',
                'since' => null,
                'has_previous' => $this->documentService->previousTemplate($asset, $type) !== null,
                'has_unknown_keywords' => DocumentKeywords::unknownIn($body) !== [],
            ];
        }

        $conditionsHtml = AssetConditions::textFor($this->editableContentService, $asset->id);
        $documents[] = [
            'id' => 'conditions',
            'label' => 'Conditions de location',
            'state' => AssetConditions::isStandard($conditionsHtml) ? 'Conditions standard' : 'Personnalisées',
            // The conditions are versioned, not copied: the date of the
            // version in force is what tells a manager which text a renter
            // is accepting today.
            'since' => $this->conditionsService?->current($asset->id)->createdAt,
            'has_unknown_keywords' => false,
        ];

        return $this->render('@rental/management/templates.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Gabarits',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            'documents' => $documents,
            // Meters and the inventory checklist share this page because
            // all three are "what this asset needs before a stay can be
            // settled" (§6.22, §6.23).
            'meters' => $this->stayService?->metersFor($asset->id) ?? [],
            'meter_kinds' => \Modules\Rental\Stay\MeterKind::all(),
            'meter_fees' => $this->meterFees($asset->id),
            'inventory_template' => $this->stayService?->inventoryTemplateFor($asset->id) ?? [],
            'inventory_kinds' => InventoryKind::cases(),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'templates',
        ]);
    }

    /**
     * GET /mes-locations/{slug}/gabarits/{document} — one editable document
     * on its own page (#708, IT-10), on the model of a booking's document
     * page: the editor, and the keywords that document can use shown open.
     *
     * `contrat` and `facture` are templates a booking copies; `conditions`
     * are published and versioned, take no keywords, and are saved by
     * Controller\RentalPricingController::saveConditions().
     *
     * @param array<string, string> $params
     */
    public function templateDocument(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        $slug = (string) ($params['document'] ?? '');
        $trail = array_merge($this->assetSubPageTrail($asset), [
            ['label' => 'Gabarits', 'url' => '/mes-locations/' . $asset->slug . '/gabarits'],
        ]);

        if ($slug === 'conditions') {
            $conditionsHtml = AssetConditions::textFor($this->editableContentService, $asset->id);

            return $this->render('@rental/management/template_conditions.html.twig', [
                'asset' => $asset,
                'breadcrumb_current' => 'Conditions de location',
                'breadcrumb_trail' => $trail,
                // Never empty: the shipped standard Belgian body is the
                // default, and the page says which of the two is in force.
                'conditions_html' => $conditionsHtml,
                'conditions_are_standard' => AssetConditions::isStandard($conditionsHtml),
                'standard_conditions' => StandardTemplates::conditions(),
                'current_version' => $this->conditionsService?->current($asset->id),
                'csrf_token' => CsrfGuard::generateToken(),
                'nav_page' => 'templates',
            ]);
        }

        $typeValue = array_search($slug, self::TEMPLATE_DOCUMENT_SLUGS, true);
        $type = is_string($typeValue) ? DocumentType::tryFrom($typeValue) : null;
        if ($type === null || $this->documentService === null) {
            return $this->notFound();
        }

        // The editor shows the text generation would actually use: the
        // asset's own wording, or the shipped standard while nobody has
        // written any — never an empty surface asking a volunteer to write
        // a rental contract from nothing.
        $body = $this->documentService->templateOrStandard($asset, $type);

        return $this->render('@rental/management/template_document.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => $type->label(),
            'breadcrumb_trail' => $trail,
            'document_type' => $type,
            'body' => $body,
            // Drives the note vs. the "réinitialiser" button. Compared
            // ignoring whitespace: the sanitizer may reflow what a reset
            // stored, and a no-op reset button on a standard template is the
            // harmless direction to fail in.
            'is_standard' => self::isStandardBody($body, StandardTemplates::forType($type)),
            'standard' => StandardTemplates::forType($type),
            'unknown_keywords' => DocumentKeywords::unknownIn($body),
            'keywords' => DocumentKeywords::catalogue(),
            'vat_note' => $asset->vatExemptionNote,
            'previous_version' => $this->previousTemplateContext($asset, $type, $body),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'templates',
        ]);
    }

    /**
     * The wording before the last change (issue #1921). Every manager is told
     * that it exists, and from when and whom; only the Staff d'U reads it.
     *
     * @return array<string, mixed>|null
     */
    private function previousTemplateContext(RentalAsset $asset, DocumentType $type, string $current): ?array
    {
        $previous = $this->documentService?->previousTemplate($asset, $type);
        if ($previous === null) {
            return null;
        }

        $readable = $this->authorizationService->hasUnitWideAuthority(AuthSession::getEmail(), $this->scoutYearId());
        $row = $this->decorateWithAuthors([$previous], 'replaced_by_member_id', 'replaced_by_account_id')[0];

        return [
            'replaced_at' => $previous['replaced_at'],
            'author_name' => $row['author_name'],
            'readable' => $readable,
            'body' => $readable ? $previous['body_html'] : null,
            'diff' => $readable ? TemplateDiff::lines($previous['body_html'], $current) : [],
        ];
    }

    /**
     * The fees a meter may be priced by: those of nature « relevé de
     * compteur ».
     *
     * @return \Modules\Rental\Pricing\RentalFee[]
     */
    private function meterFees(int $assetId): array
    {
        return array_values(array_filter(
            $this->pricingService->loadSettings($assetId)->fees,
            static fn($fee) => $fee->nature === \Modules\Rental\Pricing\RentalFee::NATURE_METER
        ));
    }

    /**
     * Whether $body still is the shipped standard template, whitespace
     * aside. The sanitizer may reflow markup on the way into storage, so an
     * exact string comparison would misread a freshly reset template as a
     * customised one; comparing without whitespace errs the other way — at
     * worst the reset button shows on a standard template and resetting is
     * a no-op.
     */
    private static function isStandardBody(string $body, ?string $standard): bool
    {
        if ($standard === null) {
            return false;
        }

        $strip = static fn(string $html): string => (string) preg_replace('/\s+/u', '', $html);

        return $strip($body) === $strip($standard);
    }

    /**
     * POST /mes-locations/{slug}/gabarits/compteurs — adds a meter,
     * without reloading the page (#708, IT-10): JSON in, the new row's HTML
     * out, which the list inserts in place.
     *
     * In the managed space, like the contract templates: what is metered on
     * a hall is its managers' business, and they are not necessarily chiefs
     * (§6.4).
     *
     * @param array<string, string> $params
     */
    public function addMeter(Request $request, array $params): Response
    {
        return $this->assetSetupJson($request, $params, function (RentalAsset $asset, array $data): Response {
            $feeId = (int) ($data['fee_id'] ?? 0);
            $meterId = $this->requireStayService()->addMeter(
                $asset->id,
                (string) ($data['label'] ?? ''),
                \Modules\Rental\Stay\MeterKind::tryFrom((string) ($data['kind'] ?? ''))
                    ?? \Modules\Rental\Stay\MeterKind::OTHER,
                (string) ($data['unit'] ?? ''),
                $feeId > 0 ? $feeId : null
            );

            $meters = array_values(array_filter(
                $this->requireStayService()->metersFor($asset->id),
                static fn($meter) => $meter->id === $meterId
            ));

            return $this->json([
                'success' => true,
                'message' => 'Compteur ajouté.',
                'html' => $this->renderToString('@rental/management/_meter_list.html.twig', [
                    'asset' => $asset,
                    'meters' => $meters,
                    'meter_kinds' => \Modules\Rental\Stay\MeterKind::all(),
                    'meter_fees' => $this->meterFees($asset->id),
                ]),
            ]);
        });
    }

    /**
     * POST /mes-locations/{slug}/gabarits/compteurs/retirer — retires a
     * meter rather than deleting it: readings already taken are evidence.
     *
     * @param array<string, string> $params
     */
    public function retireMeter(Request $request, array $params): Response
    {
        return $this->assetSetupJson($request, $params, function (RentalAsset $asset, array $data): Response {
            $this->requireStayService()->retireMeter($asset->id, (int) ($data['id'] ?? 0));

            return $this->json([
                'success' => true,
                'message' => 'Compteur retiré. Les relevés déjà pris restent, ils servent de preuve.',
            ]);
        });
    }

    /**
     * POST /mes-locations/{slug}/gabarits/etat-des-lieux — adds an item at
     * the end of the asset's checklist (#708, IT-10).
     *
     * @param array<string, string> $params
     */
    public function addInventoryItem(Request $request, array $params): Response
    {
        return $this->assetSetupJson($request, $params, function (RentalAsset $asset, array $data): Response {
            $kind = InventoryKind::tryFrom((string) ($data['kind'] ?? '')) ?? InventoryKind::QUANTITY;
            $itemId = $this->requireStayService()->addInventoryItem(
                $asset->id,
                (string) ($data['label'] ?? ''),
                $kind,
                self::countFrom($data['expected_count'] ?? null)
            );
            $item = $this->requireStayService()->inventoryItem($asset->id, $itemId);

            return $this->json([
                'success' => true,
                'message' => 'Élément ajouté au modèle.',
                'html' => $this->renderToString('@rental/management/_inventory_list.html.twig', [
                    'asset' => $asset,
                    'inventory_template' => $item !== null ? [$item] : [],
                    'inventory_kinds' => InventoryKind::cases(),
                ]),
            ]);
        });
    }

    /**
     * POST /mes-locations/{slug}/gabarits/etat-des-lieux/modifier — an
     * item's sort or expected count, edited in place in its row.
     *
     * @param array<string, string> $params
     */
    public function updateInventoryItem(Request $request, array $params): Response
    {
        return $this->assetSetupJson($request, $params, function (RentalAsset $asset, array $data): Response {
            $kind = InventoryKind::tryFrom((string) ($data['kind'] ?? ''));
            if ($kind === null) {
                throw new RentalException('Choisissez « Quantité » ou « Oui / Non ».');
            }

            $this->requireStayService()->updateInventoryItem(
                $asset->id,
                (int) ($data['id'] ?? 0),
                $kind,
                self::countFrom($data['expected_count'] ?? null)
            );

            return $this->json(['success' => true]);
        });
    }

    /**
     * POST /mes-locations/{slug}/gabarits/etat-des-lieux/ordre — the order
     * the manager dragged the checklist into, saved in the background.
     *
     * @param array<string, string> $params
     */
    public function reorderInventory(Request $request, array $params): Response
    {
        return $this->assetSetupJson($request, $params, function (RentalAsset $asset, array $data): Response {
            $ids = IntegerInput::idList(is_array($data['ids'] ?? null) ? $data['ids'] : []);
            if ($ids === null) {
                throw new RentalException('Ordre invalide.');
            }

            $this->requireStayService()->reorderInventory($asset->id, $ids);

            return $this->json(['success' => true]);
        });
    }

    /**
     * POST /mes-locations/{slug}/gabarits/etat-des-lieux/retirer
     *
     * @param array<string, string> $params
     */
    public function removeInventoryItem(Request $request, array $params): Response
    {
        return $this->assetSetupJson($request, $params, function (RentalAsset $asset, array $data): Response {
            $this->requireStayService()->removeInventoryItem($asset->id, (int) ($data['id'] ?? 0));

            return $this->json([
                'success' => true,
                'message' => 'Élément retiré du modèle. Les états des lieux déjà figés ne changent pas.',
            ]);
        });
    }

    /**
     * The shared shape of an asset-level setup write on the Gabarits page:
     * JSON body, CSRF, authorisation, the work — a refusal in French as a
     * 422 the list shows in a toast.
     *
     * @param array<string, string> $params
     * @param callable(RentalAsset, array<mixed>): Response $work
     */
    private function assetSetupJson(Request $request, array $params, callable $work): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->stayService === null) {
            return $this->json(['success' => false, 'error' => 'Ce bien n\'existe pas.'], 404);
        }

        try {
            return $work($asset, $data);
        } catch (RentalException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }
    }

    private function requireStayService(): RentalStayService
    {
        // assetSetupJson() answers 404 before any work runs without it.
        return $this->stayService ?? throw new \LogicException('The stay service is not wired.');
    }

    /**
     * An expected count as typed: null when the field was left empty, so
     * the sort's default applies; otherwise the integer, which the service
     * checks. A non-number is refused rather than read as zero.
     *
     * @throws RentalException
     */
    private static function countFrom(mixed $value): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $count = filter_var(is_string($value) ? trim($value) : $value, FILTER_VALIDATE_INT);
        if ($count === false) {
            throw new RentalException('Le nombre attendu doit être un nombre entier d\'au moins 1.');
        }

        return $count;
    }

    /**
     * GET /mes-locations/{slug}/visibilite — where the asset's occupancy
     * shows outside this space (issue #1988).
     *
     * @param array<string, string> $params
     */
    public function visibility(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->notFound();
        }

        return $this->render('@rental/management/visibility.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Visibilité',
            'breadcrumb_trail' => $this->assetSubPageTrail($asset),
            // Calendar publication (§6.30). With the module off there is
            // nothing to publish onto, and the section says so.
            'calendar_available' => $this->calendarDirectory !== null,
            // Labels resolved by the calendar module itself
            // (Api\CalendarDirectoryInterface): a section calendar has no
            // name of its own, so rendering `calendar.name` gave a list
            // of blank options with only "Animateurs" readable.
            'calendars' => $this->calendarDirectory?->selectableCalendars() ?? [],
            'publish_from_options' => PublishFrom::all(),
            'csrf_token' => CsrfGuard::generateToken(),
            'nav_page' => 'visibility',
        ]);
    }

    /**
     * POST /mes-locations/calendrier-publication — where this asset's
     * occupancy is published (§6.30).
     *
     * @param array<string, string> $params
     */
    public function saveCalendarPublication(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/mes-locations')) !== null) {
            return $guard;
        }

        $asset = $this->manageableAssetById((int) $request->getBody('asset_id', 0));
        if ($asset === null || $this->calendarDirectory === null) {
            return $this->notFound();
        }

        $visibilityUrl = '/mes-locations/' . $asset->slug . '/visibilite';

        // The page hides the rest of the form then, so whatever it posted is
        // no new choice: the saved calendars and starting point stay.
        if ($request->getBody('publication_enabled') === null) {
            $this->assetRepository->stopCalendarPublication($asset->id);
            FlashMessage::set('success', 'Publication désactivée.');

            return $this->redirect($visibilityUrl);
        }

        // Several, not one: a hall is very often both the unit's business
        // and one section's, and the old single choice meant the other
        // group simply never saw it. Cross-checked against the calendars
        // that actually exist, so a stale id in a posted form cannot create
        // a row pointing at nothing.
        $existingIds = array_map(
            static fn(\Modules\Calendar\Api\SelectableCalendar $calendar): int => $calendar->id,
            $this->calendarDirectory->selectableCalendars()
        );
        $postedCalendarIds = IntegerInput::idList((array) ($request->getBody('calendar_ids') ?? []));
        if ($postedCalendarIds === null) {
            FlashMessage::set('error', 'Un des calendriers choisis n\'est pas valide.');

            return $this->redirect($visibilityUrl);
        }
        $calendarIds = array_values(array_intersect($postedCalendarIds, $existingIds));

        if ($calendarIds === []) {
            // Half-configured is worse than off: an asset that says
            // "publish" but has nowhere to publish to looks like it works.
            FlashMessage::set('error', 'Choisissez au moins un calendrier sur lequel publier cette occupation.');

            return $this->redirect($visibilityUrl);
        }

        $this->assetRepository->saveCalendarPublication(
            $asset->id,
            true,
            $calendarIds,
            PublishFrom::tryFrom((string) $request->getBody('publish_from', '')) ?? $asset->calendarPublishFrom
        );

        FlashMessage::set(
            'success',
            "Publication activée. L'occupation apparaît comme événement calculé : rien n'est écrit dans le calendrier."
        );

        return $this->redirect($visibilityUrl);
    }

    /**
     * POST /mes-locations/gabarit
     *
     * @param array<string, string> $params
     */
    public function saveTemplate(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/mes-locations')) !== null) {
            return $guard;
        }

        $asset = $this->manageableAssetById((int) $request->getBody('asset_id', 0));
        if ($asset === null || $this->documentService === null) {
            return $this->notFound();
        }

        $type = DocumentType::tryFrom((string) $request->getBody('document_type', ''));
        if ($type === null || !$type->hasEditableText()) {
            return $this->notFound();
        }

        $unknown = $this->documentService->saveTemplate(
            $asset,
            $type,
            (string) $request->getBody('body', ''),
            AuthSession::getUserAccountId(),
            $this->actorMemberId()
        );

        // The VAT-exemption sentence lives with the invoice template
        // because that is the only place it is ever read (§6.27).
        if ($type === DocumentType::INVOICE) {
            $this->assetRepository->saveVatExemptionNote(
                $asset->id,
                Support::optionalString($request->getBody('vat_exemption_note'))
            );
        }

        FlashMessage::set(
            $unknown === [] ? 'success' : 'warning',
            $unknown === []
                ? 'Gabarit enregistré.'
                : 'Gabarit enregistré, mais ces mots-clés ne sont pas reconnus et resteront tels quels '
                    . 'dans les documents : ' . implode(', ', $unknown) . '.'
        );

        return $this->redirect('/mes-locations/' . $asset->slug . '/gabarits');
    }

    /**
     * What « État des lieux » renders (#708, IT-17): one inventory at a
     * time — the arrival until it is validated, then the departure, then a
     * read-only summary with both PDFs — its lines with what each is
     * checked against, the meters, and the incidents. On an asset with
     * nothing to walk (`inventory_kept` false), the phase open is a
     * minimal inventory (#989, lot G): only the way to its signing screen.
     *
     * @return array<string, mixed>
     */
    private function inventoryContext(RentalBooking $booking, RentalAsset $asset): array
    {
        if ($this->stayService === null) {
            return [];
        }

        $validations = $this->stayService->inventoryValidations($booking->id);
        $kept = $this->stayService->keepsInventoryFor($booking);
        // A validated departure freezes the arrival too (frozenBy): no form
        // reopens under it, whatever the arrival's own row says.
        $phase = match (true) {
            !isset($validations['arrival']) && !isset($validations['departure']) => ReadingPhase::ARRIVAL,
            !isset($validations['departure']) => ReadingPhase::DEPARTURE,
            default => null,
        };

        $lines = [];
        foreach ($this->stayService->inventoryFor($booking->id) as $line) {
            $lines[] = $line + [
                'reference' => $phase !== null ? \Modules\Rental\Stay\InventoryReport::reference($line, $phase) : null,
                'value' => $phase !== null ? \Modules\Rental\Stay\InventoryReport::value($line, $phase) : null,
                'note' => $phase !== null ? \Modules\Rental\Stay\InventoryReport::note($line, $phase) : null,
            ];
        }

        $documents = [];
        foreach ($validations as $validatedPhase => $validation) {
            $documents[$validatedPhase] = $validation['document_id'] !== null
                ? $this->documentService?->find($validation['document_id'])
                : null;
        }

        return [
            'inventory_kept' => $kept,
            'inventory_phase' => $phase,
            'inventory_lines' => $lines,
            'inventory_validations' => $validations,
            'inventory_documents' => $documents,
            // What a minimal inventory says without a remark (#989, lot G).
            'fixed_statement' => $phase !== null
                ? \Modules\Rental\Stay\InventoryScope::fixedStatement(
                    $phase,
                    $phase === ReadingPhase::DEPARTURE && $this->stayService->incidentsFor($booking->id) !== []
                )
                : null,
            'unchecked_count' => $phase !== null
                ? \Modules\Rental\Stay\InventoryReport::uncheckedCount($lines, $phase)
                : 0,
            'missing_readings' => $phase !== null
                ? ($this->inventoryValidation?->missingReadings($booking, $asset->id, $phase) ?? [])
                : [],
            'consumptions' => $this->stayService->consumptionsFor($booking, $asset->id),
            'meter_phases' => $phase !== null && $kept ? [$phase] : [],
            'incidents' => $this->stayService->incidentsFor($booking->id),
            'incident_decisions' => IncidentDecision::decidable(),
            'incidents_open' => !isset($validations['departure']),
            // The « + Photo » tile says and holds the service's own limit (#989).
            'max_incident_photos' => RentalStayService::MAX_INCIDENT_PHOTOS,
        ];
    }

    /**
     * What « Facture » renders (#708, IT-18): the billing details, the
     * final settlement with the incidents decided on « État des lieux »,
     * and the latest invoice.
     *
     * @return array<string, mixed>
     */
    private function invoiceContext(RentalBooking $booking, RentalAsset $asset): array
    {
        // The count from the last settlement if one exists, else what was
        // announced — a manager correcting a figure should not have to
        // retype the one they already recorded.
        $latestSettlement = $this->stayService?->latestSettlement($booking->id);
        $finalPersons = $latestSettlement !== null && $latestSettlement->finalPersons !== null
            ? $latestSettlement->finalPersons
            : $booking->estimatedPersons;
        // The gesture too, for the same reason — and so the preview counts
        // it, as the next version would.
        $gesture = $latestSettlement?->gesture();

        $invoice = null;
        // Newest first, as the repository lists them (#980).
        $supplements = [];
        foreach ($this->documentService?->forBooking($booking->id) ?? [] as $document) {
            if ($document->type === DocumentType::INVOICE
                && !$document->isSuperseded()
                && ($invoice === null || $document->version > $invoice->version)
            ) {
                $invoice = $document;
            }
            if ($document->type === DocumentType::SUPPLEMENTARY_INVOICE) {
                $supplements[] = $document;
            }
        }

        // The page that changes a decision exists wherever the stay
        // features do (bookingPagesOffered()): the incidents live there.
        $keepsInventory = $this->stayService !== null;
        $settlements = $this->stayService?->settlementsFor($booking->id) ?? [];
        // A damage still assessed holds every version back (#980): « Valider »
        // gives way to a link to the oldest one, on « État des lieux ».
        $pendingIncidentId = $this->stayService?->pendingIncidentIds($booking->id)[0] ?? null;

        return [
            'billing' => $this->operationsService->billingIdentity($booking->id),
            'on_site_contact' => $this->operationsService->onSiteContact($booking->id),
            'settlements' => $settlements,
            'pending_incident_url' => $pendingIncidentId !== null
                ? BookingPage::INVENTORY->url($this->bookingUrl($asset, $booking)) . '#incident-' . $pendingIncidentId
                : null,
            'outdated_settlement_ids' => $this->stayService?->outdatedSettlementIds($booking->id, $settlements) ?? [],
            'final_persons' => $finalPersons,
            'gesture' => $gesture,
            // Recomputed live, so the figure a manager sees is the one the
            // next version would record — looking never creates a version.
            'preview' => $this->stayService?->previewSettlement(
                $booking,
                $asset->id,
                $finalPersons,
                $gesture !== null ? [$gesture] : []
            ),
            'decided_incidents' => array_values(array_filter(
                $this->stayService?->incidentsFor($booking->id) ?? [],
                static fn(\Modules\Rental\Stay\Incident $incident): bool
                    => $incident->decision !== IncidentDecision::PENDING
            )),
            'inventory_url' => $keepsInventory
                ? BookingPage::INVENTORY->url($this->bookingUrl($asset, $booking))
                : null,
            'invoice' => $invoice,
            // A decision taken after the validation (#980, chantier decision 2.8):
            // the banner, then the supplementary invoice once validated.
            'settlement_revision' => $this->stayService?->decisionAfterValidation($booking->id, $settlements),
            'supplement_offer' => $this->documentService?->supplementOffer($booking, $settlements),
            'supplementary_invoices' => $supplements,
            'latest_validated_settlement_id' => $this->stayService
                ?->latestValidatedSettlement($booking->id, $settlements)?->id,
            'invoice_waits_for' => $this->invoiceWaits($booking, $asset)
                ? BookingPage::INVENTORY->url($this->bookingUrl($asset, $booking))
                : null,
        ];
    }

    /**
     * Whether the invoice still waits for the departure inventory (#708,
     * IT-18): until it is validated, what it would bill — the
     * consumptions, the incidents — is not known. A booking with nothing
     * to walk waits for nothing (keepsInventoryFor(): its own copied
     * checklist, not the asset's current template): its incidents are
     * billed from « État des lieux » whenever they are decided.
     */
    private function invoiceWaits(RentalBooking $booking, RentalAsset $asset): bool
    {
        if ($this->stayService === null || !$this->stayService->keepsInventoryFor($booking)) {
            return false;
        }

        return !isset($this->stayService->inventoryValidations($booking->id)['departure']);
    }

    /**
     * POST /mes-locations/etat-des-lieux/ligne — what was found on one line
     * (#708, IT-17), saved as it is typed: the page answers in JSON and
     * stays where it is.
     *
     * @param array<string, string> $params
     */
    public function saveInventoryLine(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $phase = ReadingPhase::tryFrom((string) $request->getBody('phase', ''));
            if ($phase === null || $this->stayService === null) {
                throw new RentalException("Cet état des lieux n'existe pas.");
            }

            $this->stayService->setInventoryValue(
                $booking,
                (int) $request->getBody('inventory_id', 0),
                $phase,
                (string) $request->getBody('value', ''),
                Support::optionalString($request->getBody('note'))
            );

            FlashMessage::set('success', 'Enregistré.');
        });
    }

    /**
     * The prefix of the renter's fields on the signing screen (#989, lot
     * E): `renter_signer_name`, `renter_signature_data`, … — the manager's
     * fields carry none, and neither read ever falls back on the other's.
     */
    private const RENTER_SIGNATURE_PREFIX = 'renter_';

    /** The field the signing screen posts the photo of a sheet signed on paper in (#989, lot F). */
    private const PAPER_SHEET_FIELD = 'paper_sheet';

    /** Said when « Signé sur papier » comes without the photo of the sheet. */
    public const PAPER_SHEET_MISSING = 'Joignez la photo de la feuille signée par les deux parties : '
        . "sans elle, l'état des lieux signé sur papier ne se valide pas.";

    /**
     * Stores the photo of the sheet signed on paper (#989, lot F), through
     * the same normaliser and `UploadHandler` as every photo of the stay.
     * Required: without it, nothing records that either party signed.
     *
     * @throws RentalException
     */
    private function storePaperSheet(Request $request, RentalBooking $booking): int
    {
        $file = $request->getFile(self::PAPER_SHEET_FIELD);
        if (!is_array($file) || is_array($file['name'] ?? null)
            || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
        ) {
            throw new RentalException(self::PAPER_SHEET_MISSING);
        }

        return $this->storePhotoFiles([$file], $booking)[0]
            ?? throw new RentalException("La photo de la feuille signée n'a pas pu être enregistrée.");
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/etat-des-lieux/liste.pdf?phase=
     * — « Imprimer la liste à vérifier » (#989, lot F): the blank checklist
     * of a phase, to walk through on site and, when the inventory is
     * « Signé sur papier », to sign by hand (`Stay\BlankInventorySheet`).
     *
     * For the asset's managers only, like the inventory page itself
     * (`manageableAsset()`): it names the renter. Generated on request and
     * never stored, so `FileAccessGuard` is not involved — it is not a file
     * — and answered `private, no-store`.
     *
     * @param array<string, string> $params
     */
    public function inventorySheet(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->stayService === null || $this->inventoryValidation === null) {
            return $this->notFound();
        }
        $booking = $this->bookingOfAsset($asset, (int) ($params['id'] ?? 0));
        $phase = ReadingPhase::tryFrom((string) $request->getQuery('phase', ''));
        if ($booking === null || $phase === null) {
            return $this->notFound();
        }

        return (new Response($this->inventoryValidation->blankSheet($booking, $asset, $phase)))
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader(
                'Content-Disposition',
                'inline; filename="liste-etat-des-lieux-' . ($phase === ReadingPhase::ARRIVAL ? 'entree' : 'sortie')
                    . '-' . $booking->reference . '.pdf"'
            )
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/etat-des-lieux/signer?phase=
     * — « Valider, signer et envoyer » (#989, lot E): the screen the
     * renter and the manager sign on, on the manager's phone.
     *
     * **The renter reads it.** It shows what the PDF will say about the
     * phase — the gaps or the differences, the readings, at the departure
     * the incidents with their date and their photos — and never an
     * amount, a decision, what an assessment waits for, its reference or
     * a reason: the incidents reach the template as a date, a description
     * and photo ids, nothing else.
     *
     * `private, no-store`, and not in the offline list: it is a write
     * page, and the manager's stored signature is fetched into it by
     * `signature-dialog.js`, never written into it. A phase that is not
     * the one open — validated meanwhile, or not started — goes back to
     * « État des lieux ».
     *
     * On an asset with nothing to walk it is the minimal inventory (#989,
     * lot G), reached straight from the dashboard's step: no lines and no
     * readings, a free remark instead — the fixed sentence when left
     * blank — and, at the departure, the incidents.
     *
     * @param array<string, string> $params
     */
    public function signInventory(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->stayService === null || $this->inventoryValidation === null) {
            return $this->notFound();
        }
        $booking = $this->bookingOfAsset($asset, (int) ($params['id'] ?? 0));
        if ($booking === null) {
            return $this->notFound();
        }

        $bookingUrl = $this->bookingUrl($asset, $booking);
        $inventoryUrl = BookingPage::INVENTORY->url($bookingUrl);
        $phase = ReadingPhase::tryFrom((string) $request->getQuery('phase', ''));
        $open = $this->inventoryContext($booking, $asset)['inventory_phase'] ?? null;
        if ($phase === null || $open !== $phase) {
            return $this->redirect($inventoryUrl);
        }
        $missing = $this->inventoryValidation->missingReadings($booking, $asset->id, $phase);
        if ($missing !== []) {
            FlashMessage::set(
                'error',
                'Il manque le relevé de : ' . implode(', ', $missing)
                    . ". L'état des lieux ne se signe qu'avec tous ses relevés."
            );

            return $this->redirect($inventoryUrl);
        }

        $lines = $this->stayService->inventoryFor($booking->id);
        $consumptions = $this->stayService->consumptionsFor($booking, $asset->id);
        $readings = [];
        foreach ($consumptions as $consumption) {
            $readings[] = [
                'label' => $consumption->meter->label,
                'arrival' => $consumption->arrival?->formatted(),
                'departure' => $phase === ReadingPhase::DEPARTURE ? $consumption->departure?->formatted() : null,
            ];
        }
        // Only what the renter may read of an incident (§2.7 of #980):
        // when, what, and its photos.
        $incidents = [];
        if ($phase === ReadingPhase::DEPARTURE) {
            foreach ($this->stayService->incidentsFor($booking->id) as $incident) {
                $incidents[] = [
                    'reported_at' => $incident->createdAt,
                    'description' => $incident->description,
                    'photo_file_ids' => array_map(
                        static fn(\Modules\Rental\Stay\IncidentPhoto $photo): int => $photo->fileId,
                        $incident->photos
                    ),
                ];
            }
        }

        $account = AuthSession::getUserAccountId();
        $signingUrl = $inventoryUrl . '/signer?phase=' . $phase->value;
        $minimal = !$this->stayService->keepsInventoryFor($booking);

        return $this->render('@rental/management/booking_inventory_sign.html.twig', [
            'asset' => $asset,
            'booking' => $booking,
            'phase' => $phase,
            'minimal' => $minimal,
            'fixed_statement' => \Modules\Rental\Stay\InventoryScope::fixedStatement($phase, $incidents !== []),
            'remark_max' => \Modules\Rental\Stay\InventoryScope::REMARK_MAX,
            'findings' => $phase === ReadingPhase::ARRIVAL
                ? \Modules\Rental\Stay\InventoryReport::arrivalGaps($lines)
                : \Modules\Rental\Stay\InventoryReport::departureDifferences($lines),
            'has_lines' => $lines !== [],
            'unchecked_count' => \Modules\Rental\Stay\InventoryReport::uncheckedCount($lines, $phase),
            'readings' => $readings,
            'incidents' => $incidents,
            // A minimal inventory has no checklist to print, so it is never
            // signed on paper (#989, lots F and G).
            'renter_choices' => array_filter(
                \Modules\Rental\Stay\RenterSigning::cases(),
                static fn(\Modules\Rental\Stay\RenterSigning $choice): bool
                    => !$minimal || $choice !== \Modules\Rental\Stay\RenterSigning::PAPER
            ),
            'renter_prefix' => self::RENTER_SIGNATURE_PREFIX,
            'has_stored_signature' => $account !== null && ($this->personalSignatures?->has($account) ?? false),
            'signing_url' => $signingUrl,
            'inventory_url' => $inventoryUrl,
            'breadcrumb_current' => $phase === ReadingPhase::ARRIVAL
                ? "Signer l'état des lieux d'entrée"
                : "Signer l'état des lieux de sortie",
            'breadcrumb_trail' => [
                ...$this->bookingTrail($asset),
                ['label' => $booking->reference, 'url' => $bookingUrl],
                ['label' => BookingPage::INVENTORY->label(), 'url' => $inventoryUrl],
            ],
            'nav_page' => 'bookings',
        ])->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * POST /mes-locations/etat-des-lieux/valider — « Valider, signer et
     * envoyer » (#708, IT-17; #989, lot E): the phase frozen, its PDF
     * signed by the manager and, unless absent or refusing, the renter,
     * filed and sent to the renter.
     *
     * Both signatures are read here, inside `bookingAction()` — after the
     * CSRF check and the manager check, before the service takes any lock:
     * the manager's with the SESSION's account (`forSigning()`; a posted
     * `user_account_id` is never read), the renter's as a witness under
     * its own prefix, and only when they sign on the spot. A refusal goes
     * back to the signing screen, which the signatures must be traced on
     * again: neither is kept anywhere in between.
     *
     * « Signé sur papier » (#989, lot F, decision Q3) reads neither: the
     * photo of the signed sheet is required instead, stored like every
     * photo of the stay, and discarded again when the validation does not
     * happen.
     *
     * @param array<string, string> $params
     */
    public function validateInventory(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): string {
            $phase = ReadingPhase::tryFrom((string) $request->getBody('phase', ''));
            if ($phase === null || $this->inventoryValidation === null) {
                throw new RentalException("Cet état des lieux n'existe pas.");
            }
            $account = AuthSession::getUserAccountId();
            if ($this->personalSignatures === null || $account === null) {
                throw new RentalException("La signature de l'état des lieux n'est pas disponible.");
            }
            $inventoryUrl = BookingPage::INVENTORY->url($this->bookingUrl($asset, $booking));

            try {
                $choice = \Modules\Rental\Stay\RenterSigning::tryFrom((string) $request->getBody('renter_signing', ''));
                if ($choice === null) {
                    throw new RentalException(
                        'Dites si le locataire signe ici, est absent, refuse de signer, '
                            . 'ou si vous avez signé sur papier.'
                    );
                }
                $manager = null;
                $sheetFileId = null;
                if ($choice->isOnPaper()) {
                    // Signed on paper (decision Q3): no electronic
                    // signature is read, whatever the form carried — the
                    // photo of the sheet is the signatures, and the
                    // session's account the one that validated.
                    $sheetFileId = $this->storePaperSheet($request, $booking);
                    $renter = \Modules\Rental\Stay\InventorySigning::onPaper(
                        new \Modules\Rental\Stay\PaperSheet($sheetFileId, $account)
                    );
                } else {
                    try {
                        // The manager traces or applies the account's
                        // signature; no import on the spot.
                        $manager = $this->personalSignatures->forSigning(
                            $account,
                            \Core\Signature\SignatureSubmission::fromRequest($request, false, true)
                        );
                        $renter = $choice->renterSigns()
                            ? \Modules\Rental\Stay\InventorySigning::onSite(
                                $this->personalSignatures->witnessFromRequest($request, self::RENTER_SIGNATURE_PREFIX)
                            )
                            : \Modules\Rental\Stay\InventorySigning::without($choice);
                    } catch (\Core\Signature\SignatureException $e) {
                        // bookingAction() answers a RentalException, and
                        // only that: the core's sentence is already the
                        // visitor's.
                        throw new RentalException($e->getMessage(), 0, $e);
                    }
                }

                try {
                    $result = $this->inventoryValidation->validate(
                        $booking,
                        $asset,
                        $phase,
                        $this->actorMemberId(),
                        $renter,
                        $manager,
                        new \DateTimeImmutable(),
                        // A minimal inventory's (#989, lot G); a full one
                        // ignores it.
                        Support::optionalString($request->getBody('remark'))
                    );
                } catch (\Throwable $e) {
                    // A sheet stored for a validation that did not happen
                    // is referenced by nothing, and never will be.
                    if ($sheetFileId !== null) {
                        $this->discardUploads([$sheetFileId]);
                    }
                    throw $e;
                }
            } catch (RentalException $e) {
                FlashMessage::set('error', $e->getMessage());

                return $inventoryUrl . '/signer?phase=' . $phase->value;
            }

            FlashMessage::set(
                $result['sent'] ? 'success' : 'warning',
                ($phase === ReadingPhase::ARRIVAL ? "État des lieux d'entrée" : 'État des lieux de sortie')
                . ($manager === null
                    ? ' signé sur papier et rangé dans les documents avec la photo de la feuille'
                    : ' signé et rangé dans les documents')
                . ($result['sent']
                    ? ', puis envoyé au locataire.'
                    : ". Il n'a pas pu être envoyé : renvoyez-le depuis la page Documents.")
                . ($manager?->willBeRemembered() === true ? ' Votre signature est enregistrée dans Mon compte.' : '')
            );

            return $inventoryUrl;
        });
    }

    /**
     * POST /mes-locations/releve — one meter reading (§6.22).
     *
     * @param array<string, string> $params
     */
    public function recordReading(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            $phase = ReadingPhase::tryFrom((string) $request->getBody('phase', ''));
            if ($phase === null) {
                throw new RentalException("Cette phase n'existe pas.");
            }

            $readAt = DateInput::parse(DateInput::ISO_DATETIME_LOCAL, (string) $request->getBody('read_at', ''))
                ?? new \DateTimeImmutable();

            $record = fn(array $fileIds) => $this->stayService?->recordReading(
                $booking,
                $asset->id,
                (int) $request->getBody('meter_id', 0),
                $phase,
                Support::optionalString($request->getBody('value')),
                $readAt,
                $fileIds[0] ?? null,
                Support::optionalString($request->getBody('comment')),
                $this->actorMemberId()
            );
            // One photo per reading (#989): a new one replaces the old.
            $this->withPhotos($request, $booking, 1, $record);

            FlashMessage::set('success', 'Relevé enregistré.');
        });
    }

    /**
     * POST /mes-locations/releve/photo/retirer — takes the photo off a
     * reading (#989), until its phase is validated.
     *
     * @param array<string, string> $params
     */
    public function removeReadingPhoto(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            $phase = ReadingPhase::tryFrom((string) $request->getBody('phase', ''));
            if ($phase === null) {
                throw new RentalException("Cette phase n'existe pas.");
            }

            $this->requireStayService()->removeReadingPhoto(
                $booking,
                $asset->id,
                (int) $request->getBody('meter_id', 0),
                $phase
            );

            FlashMessage::set('success', 'Photo du relevé retirée.');
        });
    }

    /**
     * POST /mes-locations/incident — report a damage (§6.23), with up to
     * five photos (#989).
     *
     * @param array<string, string> $params
     */
    public function reportIncident(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $report = fn(array $fileIds) => $this->stayService?->reportIncident(
                $booking,
                (string) $request->getBody('description', ''),
                RentalPricingService::parseAmountToCents((string) $request->getBody('amount', '')),
                $fileIds,
                $this->actorMemberId()
            );
            $this->withPhotos($request, $booking, RentalStayService::MAX_INCIDENT_PHOTOS, $report);

            FlashMessage::set(
                'success',
                'Incident enregistré. Rien n\'est facturé tant que vous n\'avez pas tranché.'
            );
        });
    }

    /**
     * POST /mes-locations/incident/photo — adds photos to an incident
     * already observed (#989, decision Q5), until the departure inventory
     * is validated, five in all.
     *
     * @param array<string, string> $params
     */
    public function addIncidentPhotos(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $stay = $this->requireStayService();
            $add = fn(array $fileIds) => $stay->addIncidentPhotos(
                $booking,
                (int) $request->getBody('incident_id', 0),
                $fileIds,
                $this->actorMemberId()
            );
            $this->withPhotos($request, $booking, RentalStayService::MAX_INCIDENT_PHOTOS, $add);

            FlashMessage::set('success', 'Photo ajoutée à l\'incident.');
        });
    }

    /**
     * POST /mes-locations/incident/photo/retirer — removes one photo of an
     * incident (#989, decision Q5), until the departure inventory is
     * validated.
     *
     * @param array<string, string> $params
     */
    public function removeIncidentPhoto(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $this->requireStayService()->removeIncidentPhoto($booking, (int) $request->getBody('photo_id', 0));

            FlashMessage::set('success', 'Photo retirée de l\'incident.');
        });
    }

    /**
     * POST /mes-locations/incident-decision — the human decision (§6.23),
     * one of the three states (#980), with what an assessment waits for,
     * its reference and the reason for not billing, all optional.
     *
     * @param array<string, string> $params
     */
    public function decideIncident(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $decision = IncidentDecision::tryFrom((string) $request->getBody('decision', ''));
            if ($decision === null) {
                throw new RentalException("Cette décision n'existe pas.");
            }

            $this->stayService?->decideIncident(
                $booking,
                (int) $request->getBody('incident_id', 0),
                $decision,
                RentalPricingService::parseAmountToCents((string) $request->getBody('amount', '')),
                $this->actorMemberId(),
                (string) $request->getBody('awaiting', ''),
                (string) $request->getBody('reference', ''),
                (string) $request->getBody('waive_reason', '')
            );

            FlashMessage::set('success', 'Décision enregistrée : ' . $decision->label() . '.');
        });
    }

    /**
     * POST /mes-locations/decompte — record a settlement version (§6.21).
     *
     * @param array<string, string> $params
     */
    public function recordSettlement(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            if ($this->stayService === null) {
                throw new RentalException('Le décompte final n\'est pas disponible.');
            }

            // The goodwill gesture after the stay (issue #927): a line of the
            // settlement, never a change to the agreed price.
            $gesture = SettlementLine::gesture(
                Support::optionalString($request->getBody('gesture_label')),
                RentalPricingService::parseAmountToCents((string) $request->getBody('gesture_amount', ''))
            );

            $settlement = $this->stayService->recordSettlement(
                $booking,
                $asset->id,
                self::optionalInt($request->getBody('final_persons')),
                $gesture !== null ? [$gesture] : [],
                $this->actorMemberId()
            );

            FlashMessage::set(
                'success',
                'Décompte v' . $settlement->version . ' enregistré. '
                . 'Le prix convenu n\'est pas modifié.'
            );
        });
    }

    /**
     * POST /mes-locations/decompte-valider (§6.21).
     *
     * @param array<string, string> $params
     */
    public function validateSettlement(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $this->stayService?->validateSettlement(
                $booking,
                (int) $request->getBody('settlement_id', 0),
                $this->actorMemberId()
            );

            // The invoice already sent bills another amount (#980): the
            // supplementary invoice is offered on the page, and said here.
            $offer = $this->stayService !== null
                ? $this->documentService?->supplementOffer($booking, $this->stayService->settlementsFor($booking->id))
                : null;
            FlashMessage::set(
                'success',
                'Décompte validé. Il ne peut plus être modifié.'
                . ($offer !== null
                    ? ' La facture a déjà été envoyée : générez la facture complémentaire, qui porte la différence.'
                    : '')
            );
        });
    }

    // ── A decision after validation, the supplementary invoice (#980) ───

    /**
     * POST /mes-locations/decompte-actualiser — a version that takes the
     * latest validated settlement's lines and the incidents as decided now
     * (chantier decision 2.8, Q12). The validated version stays as it is.
     *
     * @param array<string, string> $params
     */
    public function recordSettlementFromValidated(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking, RentalAsset $asset): void {
            if ($this->stayService === null) {
                throw new RentalException('Le décompte final n\'est pas disponible.');
            }

            $settlement = $this->stayService->recordSettlementFromValidated(
                $booking,
                $asset->id,
                $this->actorMemberId()
            );

            FlashMessage::set(
                'success',
                'Décompte v' . $settlement->version . ' enregistré, avec les incidents tels qu\'ils sont tranchés. '
                . 'Le décompte validé reste tel quel.'
            );
        });
    }

    /**
     * POST /mes-locations/facture-complementaire — the difference between
     * the latest validated settlement and what the invoice sent billed
     * (chantier decision 2.8). Nothing is e-mailed: it is sent like any document.
     *
     * @param array<string, string> $params
     */
    public function generateSupplementaryInvoice(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking, RentalAsset $asset): void {
            if ($this->documentService === null || $this->stayService === null) {
                throw new RentalException('Les documents ne sont pas disponibles.');
            }

            $document = $this->documentService->generateSupplementaryInvoice(
                $booking,
                $asset,
                $this->paymentService?->settingsFor($asset->id) ?? new PaymentSettings(),
                $this->stayService->settlementsFor($booking->id),
                $this->actorMemberId()
            );

            FlashMessage::set(
                'success',
                $document->label() . ' générée. Relisez-la, puis envoyez-la au locataire. '
                . 'La facture d\'origine reste telle qu\'elle a été envoyée.'
            );
        });
    }

    // ── Write actions ───────────────────────────────────────────────────

    /**
     * POST /mes-locations/statut
     *
     * @param array<string, string> $params
     */
    public function changeStatus(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            $target = BookingStatus::tryFrom((string) $request->getBody('status', ''));
            if ($target === null) {
                throw new RentalException("Cet état n'existe pas.");
            }

            $now = new \DateTimeImmutable();
            $word = Support::optionalString($request->getBody('message'));

            if ($target === BookingStatus::CONFIRMED) {
                // The journey the page shows: confirming waits for the
                // agreement to be complete (#708, IT-13).
                $this->operationsService->confirm(
                    $booking,
                    $asset,
                    $this->actorMemberId(),
                    $now,
                    $this->milestonesOf(
                        $booking,
                        $asset,
                        $this->documentService?->forBooking($booking->id),
                        $this->paymentStatus($booking, $asset),
                        $now
                    )
                );
                FlashMessage::set(
                    'success',
                    'Réservation confirmée.'
                    . $this->tellRenter($booking, $asset, RenterDecision::CONFIRMED, $word)
                );

                return;
            }

            $this->operationsService->changeStatus($booking, $target, $this->actorMemberId(), $now);
            $pending = $target->isAbandoned() && $this->paymentService?->pendingReceivable($booking) !== null;
            FlashMessage::set(
                $pending ? 'warning' : 'success',
                'Réservation « ' . $target->label() . ' ».'
                . $this->tellRenter($booking, $asset, RenterDecision::forStatus($target), $word)
                . $this->outstandingMoneyWarning($booking, $asset, $target)
            );
        });
    }

    /**
     * POST /mes-locations/cloturer-non-recouvre — « Clôturer avec un solde
     * non recouvré » (#980, CHANTIER-locations-incidents.md §2.9).
     *
     * The amount is the one the dialog showed: the service reads it again
     * under the asset's lock and refuses when it moved. The reason is
     * required. No e-mail leaves, and the flash says so.
     *
     * @param array<string, string> $params
     */
    public function closeUnrecovered(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            if ($this->closureService === null) {
                throw new RentalException("La clôture avec un solde non recouvré n'est pas disponible ici.");
            }

            $settlement = $this->closureService->closeUnrecovered(
                $booking,
                (int) $request->getBody('unrecovered_cents', 0),
                Support::optionalString($request->getBody('reason')),
                $this->actorMemberId(),
                new \DateTimeImmutable()
            );

            FlashMessage::set(
                'success',
                'Réservation clôturée avec un solde non recouvré de '
                . Support::euros($settlement->unrecoveredCents ?? 0) . ' (décompte v' . $settlement->version
                . '). Aucun e-mail n\'a été envoyé au locataire.'
            );
        });
    }

    /**
     * The sentence a manager needs about the money when a booking ends.
     *
     * Refused, cancelled or expired, its receivable has just been brought
     * to 0 and kept (issue #927): said, because what the renter already
     * paid is now theirs to get back, and nothing computes a refund for
     * the unit (§6.17). A booking is no longer closed while money is still
     * due: `RentalClosureService` refuses it first (#980).
     */
    private function outstandingMoneyWarning(
        RentalBooking $booking,
        RentalAsset $asset,
        BookingStatus $target
    ): string {
        if (!$target->isAbandoned() || $this->paymentService === null) {
            return '';
        }

        // Said only once Finance read it back (#1966, D12 a).
        if ($this->paymentService->pendingReceivable($booking) !== null) {
            return " La créance n'a pas pu être ramenée à 0 € dans les Finances : « Réessayer » sur la "
                . 'réservation, ou corrigez-la depuis Finances.';
        }

        return ($this->paymentStatus($booking, $asset)['communication'] ?? null) !== null
            ? ' La créance de cette réservation est ramenée à 0 € : un paiement déjà reçu apparaît en '
                . 'trop-perçu dans les Finances.'
            : '';
    }

    /**
     * POST /mes-locations/option — a manager's hold with a deadline.
     *
     * The hold itself is `specifications.md` §22.5. What a manager's own
     * deadline adds to it — an option is a promise, so letting it lapse
     * expires the booking rather than merely freeing the dates — no section
     * states, and it is written where it is enforced:
     * `RentalOperationsService::placeOption()`.
     *
     * @param array<string, string> $params
     */
    public function placeOption(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): void {
            $until = (string) $request->getBody('until', '');

            if ($until === '') {
                // The deadline the page showed (#1966, N14): a hold changed
                // since is not the one the manager meant to lift, and a form
                // that names none is refused rather than read as the hold now.
                $shown = $request->getBody('shown_hold_until');
                $this->operationsService->clearHold(
                    $booking,
                    $this->actorMemberId(),
                    is_string($shown) ? DateInput::fromStorage($shown) : null
                );
                FlashMessage::set('success', 'Blocage levé.');

                return;
            }

            $deadline = DateInput::parse(DateInput::ISO_DATETIME_LOCAL, $until)
                ?? DateInput::iso($until);

            if ($deadline === null) {
                throw new RentalException("L'échéance n'est pas une date valide.");
            }

            $this->operationsService->placeOption(
                $booking,
                $asset,
                $deadline,
                $this->actorMemberId(),
                new \DateTimeImmutable()
            );
            FlashMessage::set('success', "Option posée jusqu'au " . $deadline->format('d/m/Y à H\hi') . '.');
        });
    }

    /**
     * POST /mes-locations/commentaire — an internal comment (§6.6).
     *
     * @param array<string, string> $params
     */
    public function addComment(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            $this->operationsService->addComment(
                $booking,
                $this->actorMemberId(),
                (string) $request->getBody('body', '')
            );
            FlashMessage::set('success', 'Commentaire enregistré. Il reste invisible du locataire.');
        });
    }

    /**
     * POST /mes-locations/messages/ecrire — « Écrire au locataire » (#1966,
     * lot C): an e-mail of the module, signed reply address, kept in the
     * booking's mail with who wrote it.
     *
     * @param array<string, string> $params
     */
    public function writeToRenter(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): array {
            if ($this->threadService === null) {
                throw new RentalException('L\'envoi de messages au locataire n\'est pas disponible.');
            }
            $body = (string) $request->getBody('body', '');
            $submission = MessageSubmission::of($booking->id, $request->getBody(MessageSubmission::FIELD), $body);
            $answer = $submission->alreadyAnswered();
            if ($answer === null) {
                $answer = $this->sendWritten($booking, $asset, $body, self::wantsJson($request));
                $submission->answered($answer['type'], $answer['message']);
            }
            FlashMessage::set($answer['type'], $answer['message']);

            // Kept, sent or not: the page empties its field and shows the
            // message — a failed one is sent again with « Renvoyer », never
            // by writing it twice.
            return ['message_kept' => true];
        });
    }

    /**
     * @return array{type: string, message: string} what to say of a message now in the thread
     * @throws RentalException refused, and kept nowhere
     */
    private function sendWritten(RentalBooking $booking, RentalAsset $asset, string $body, bool $staysOnPage): array
    {
        $memberId = $this->actorMemberId();
        $accountId = $memberId === null ? AuthSession::getUserAccountId() : null;
        $authorName = $this->authorNameOf($memberId, $accountId) ?? '';
        try {
            $this->threadService?->writeToRenter(
                $booking,
                $asset,
                new WrittenBy($body, $memberId, $accountId),
                $authorName,
                new \DateTimeImmutable()
            );
        } catch (RentalException $e) {
            // Refused before anything left (an empty message, the hourly
            // ceiling): the words come back in the composer, unless the page
            // that sent them still shows them.
            if (!$staysOnPage) {
                SessionStore::set(self::WRITTEN_DRAFT_KEY, ['booking_id' => $booking->id, 'body' => $body]);
            }
            throw $e;
        } catch (\Throwable) {
            // Recorded as « Non envoyé », with « Renvoyer », on Messages.
            return [
                'type' => 'error',
                'message' => 'Le message n\'a pas pu partir : il est gardé dans les messages, vous pouvez le renvoyer.',
            ];
        }

        return ['type' => 'success', 'message' => 'Message envoyé au locataire.'];
    }

    /**
     * The message « Écrire au locataire » refused for this booking, read
     * once: the composer shows it again instead of an empty field.
     */
    private function takeWrittenDraft(RentalBooking $booking): string
    {
        $draft = SessionStore::get(self::WRITTEN_DRAFT_KEY);
        if (!is_array($draft) || ($draft['booking_id'] ?? null) !== $booking->id) {
            return '';
        }
        SessionStore::remove(self::WRITTEN_DRAFT_KEY);

        return is_string($draft['body'] ?? null) ? $draft['body'] : '';
    }

    /**
     * POST /mes-locations/messages/marquer-lu — one renter message read,
     * for the whole unit (#1966, D7).
     *
     * @param array<string, string> $params
     */
    public function markMessageRead(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            [$source, $messageId] = $this->messageOf($request);
            $this->threadService?->markRead($booking, $source, $messageId);
            FlashMessage::set('success', 'Message marqué comme lu.');
        });
    }

    /**
     * POST /mes-locations/messages/marquer-non-lu — one renter message back
     * to unread, for the whole unit (#1966, D7). Back to the booking's
     * dashboard rather than to Messages, whose opening reads everything.
     *
     * @param array<string, string> $params
     */
    public function markMessageUnread(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): string {
            [$source, $messageId] = $this->messageOf($request);
            $this->threadService?->markUnread($booking, $source, $messageId, new \DateTimeImmutable());
            FlashMessage::set('success', 'Message marqué comme non lu.');

            return BookingPage::DASHBOARD->url($this->bookingUrl($asset, $booking));
        });
    }

    /**
     * POST /mes-locations/messages/visibilite — « Afficher au locataire » or
     * « Masquer au locataire » (#1998): one message of the thread, decided
     * for the whole unit. Which of the two is in the form, not deduced from
     * the current state: a page left open says what its button said.
     *
     * @param array<string, string> $params
     */
    public function decideMessageVisibility(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (RentalBooking $booking) use ($request): void {
            [$source, $messageId] = $this->messageOf($request);
            $visible = match ($request->getBody('visible', '')) {
                '1' => true,
                '0' => false,
                default => throw new RentalException('Choisissez d\'afficher ou de masquer le message.'),
            };
            if ($this->threadService === null) {
                throw new RentalException('La visibilité des messages n\'est pas modifiable ici.');
            }
            $this->threadService->decideVisibility(
                $booking,
                $source,
                $messageId,
                $visible,
                new \DateTimeImmutable(),
                AuthSession::getUserAccountId()
            );
            $outcome = $visible
                ? 'Le locataire voit maintenant ce message sur sa page de suivi.'
                : 'Le locataire ne voit plus ce message sur sa page de suivi.';
            FlashMessage::set('success', $outcome);
        });
    }

    /**
     * The message a form of the thread names — checked against the
     * booking by the service, never trusted here.
     *
     * @return array{0: MessageSource, 1: int}
     */
    private function messageOf(Request $request): array
    {
        $source = MessageSource::tryFrom((string) $request->getBody('source', ''));
        $messageId = (int) $request->getBody('message_id', 0);
        if ($source === null || $messageId <= 0) {
            throw new RentalException('Ce message n\'appartient pas à cette réservation.');
        }

        return [$source, $messageId];
    }

    /** Who wrote an « Écrire au locataire » e-mail, as the history names them. */
    private function authorNameOf(?int $memberId, ?int $accountId): ?string
    {
        $rows = $this->decorateWithAuthors([['author_member_id' => $memberId, 'author_account_id' => $accountId]]);

        return $rows[0]['author_name'] ?? null;
    }

    /**
     * The authors of the « Écrire au locataire » e-mails, by sent e-mail id.
     *
     * @param list<SentEmail> $written
     * @return array<int, string>
     */
    private function writtenAuthorNames(array $written): array
    {
        $rows = $this->decorateWithAuthors(array_map(static fn(SentEmail $e): array => [
            'id' => $e->id,
            'author_member_id' => $e->authorMemberId,
            'author_account_id' => $e->authorAccountId,
        ], $written));

        $names = [];
        foreach ($rows as $row) {
            if (is_string($row['author_name'] ?? null)) {
                $names[(int) $row['id']] = $row['author_name'];
            }
        }

        return $names;
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/modifications/nouvelle —
     * the form that changes a booking (#927, chantier §2.3): « Modifier la
     * réservation » while no contract has gone out, a new modification
     * after.
     *
     * @param array<string, string> $params
     */
    public function newModification(Request $request, array $params): Response
    {
        return $this->modificationPage($params, null);
    }

    /**
     * GET /mes-locations/{slug}/reservations/{id}/modifications/{modificationId}
     * — one modification on its own page (#927, chantier §2.4): its steps,
     * today against proposed, its price, and the actions of its step. One
     * no longer in progress is read only.
     *
     * @param array<string, string> $params
     */
    public function modification(Request $request, array $params): Response
    {
        return $this->modificationPage($params, (int) ($params['modificationId'] ?? 0));
    }

    /**
     * POST /mes-locations/modification — « Enregistrer »: applied at once
     * before the first contract is sent, saved as a modification after
     * (#927, chantier §2.3). Its price is the tariff's for the new terms,
     * plus one discount.
     *
     * @param array<string, string> $params
     */
    public function saveModification(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): string {
            $service = $this->requireModificationService();
            $modificationId = self::optionalInt($request->getBody('modification_id'));
            // Refused, the manager goes back to the form they were on,
            // with the reason — never to the dashboard.
            $form = $modificationId !== null
                ? $this->modificationUrl($asset, $booking, $modificationId)
                : BookingPage::CHANGES->url($this->bookingUrl($asset, $booking)) . '/nouvelle';
            try {
                return $this->saveModificationTerms($service, $booking, $asset, $modificationId, $request);
            } catch (RentalException $e) {
                FlashMessage::set('error', $e->getMessage());

                return $form;
            }
        });
    }

    /**
     * @throws RentalException
     */
    private function saveModificationTerms(
        RentalModificationService $service,
        RentalBooking $booking,
        RentalAsset $asset,
        ?int $modificationId,
        Request $request
    ): string {
        $terms = $service->termsFor(
            $booking,
            $asset,
            Support::optionalString($request->getBody('arrival')),
            Support::optionalString($request->getBody('departure')),
            self::optionalInt($request->getBody('persons')),
            self::optionalInt($request->getBody('units')),
            Support::optionalString($request->getBody('discount_label')),
            Support::optionalString($request->getBody('discount_amount'))
        );
        $saved = $service->save(
            $booking,
            $asset,
            $modificationId,
            $terms,
            $this->actorMemberId(),
            new \DateTimeImmutable()
        );

        if ($saved->status->isApplied()) {
            FlashMessage::set('success', 'Réservation modifiée. Le locataire n\'est pas prévenu.');

            return BookingPage::CHANGES->url($this->bookingUrl($asset, $booking));
        }

        FlashMessage::set(
            'success',
            $modificationId === null
                ? ($saved->movesTheOccupation()
                    ? 'Modification enregistrée : ses nouvelles dates sont bloquées tant qu\'elle est en cours.'
                    : 'Modification enregistrée.')
                : 'Modification enregistrée.'
        );

        return $this->modificationUrl($asset, $booking, $saved->id);
    }

    /**
     * POST /mes-locations/modification-envoyer — « Générer et envoyer le
     * contrat de remplacement », or « Renvoyer » it once it has gone
     * (#927, chantier §2.3).
     *
     * @param array<string, string> $params
     */
    public function sendModification(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): string {
            $service = $this->requireModificationService();
            $modificationId = (int) $request->getBody('modification_id', 0);
            $now = new \DateTimeImmutable();
            $modification = $service->find($booking, $modificationId)
                ?? throw new RentalException("Cette modification n'existe pas.");

            try {
                $mailed = $modification->isEditable()
                    ? $service->sendReplacementContract($booking, $asset, $modificationId, $this->actorMemberId(), $now)
                    : $service->resendReplacementContract($booking, $asset, $modificationId, $now);
            } catch (RentalException $e) {
                FlashMessage::set('error', $e->getMessage());

                return $this->modificationUrl($asset, $booking, $modificationId);
            }

            FlashMessage::set(
                $mailed ? 'success' : 'warning',
                $mailed
                    ? 'Contrat de remplacement envoyé au locataire par e-mail.'
                    : "Le contrat de remplacement est prêt, mais l'e-mail au locataire n'a pas pu partir : "
                        . 'renvoyez-le depuis cette page.'
            );

            return $this->modificationUrl($asset, $booking, $modificationId);
        });
    }

    /**
     * POST /mes-locations/modification-annuler — abandons a modification
     * in progress (#927, chantier §2.3): its new dates are released, the
     * booking is untouched, and the renter is told only when its
     * replacement contract had gone out.
     *
     * @param array<string, string> $params
     */
    public function cancelModification(Request $request, array $params): Response
    {
        return $this->bookingAction($request, function (
            RentalBooking $booking,
            RentalAsset $asset
        ) use ($request): string {
            $mailed = $this->requireModificationService()->cancel(
                $booking,
                $asset,
                (int) $request->getBody('modification_id', 0),
                $this->actorMemberId(),
                new \DateTimeImmutable()
            );

            FlashMessage::set(
                $mailed === false ? 'warning' : 'success',
                'Modification annulée : ses nouvelles dates sont libérées.' . match ($mailed) {
                    true => ' Le locataire a été prévenu par e-mail.',
                    false => " L'e-mail au locataire n'a pas pu partir : prévenez-le autrement.",
                    null => '',
                }
            );

            return BookingPage::CHANGES->url($this->bookingUrl($asset, $booking));
        });
    }

    /**
     * The « Modifications » page and the dedicated page share one shape:
     * the booking, whether a contract has gone out, and the modification
     * in progress with its paperwork.
     *
     * @param array<string, string> $params
     */
    private function modificationPage(array $params, ?int $modificationId): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || $this->modificationService === null) {
            return $this->notFound();
        }
        $booking = $this->bookingOfAsset($asset, (int) ($params['id'] ?? 0));
        if ($booking === null) {
            return $this->notFound();
        }

        $service = $this->modificationService;
        $modification = null;
        if ($modificationId !== null) {
            $modification = $service->find($booking, $modificationId);
            if ($modification === null) {
                return $this->notFound();
            }
        } elseif ($booking->status->isFinal()) {
            // Nothing changes on a booking that has ended: no form to offer.
            return $this->notFound();
        } elseif (($active = $service->active($booking->id)) !== null) {
            // One project at a time: « Créer une modification » while one
            // runs lands on that one.
            return $this->redirect($this->modificationUrl($asset, $booking, $active->id));
        }

        $direct = $modification === null && !$service->contractHasGoneOut($booking->id);
        $bookingUrl = $this->bookingUrl($asset, $booking);
        $current = $this->operationsService->workingQuote($booking, $asset);
        // What the form shows: the project's own terms, or — for a new one
        // — the booking's, priced as the tariff prices them today.
        $proposed = $modification->price ?? $this->tariffFor($booking, $asset, $current);

        return $this->render('@rental/management/booking_modification.html.twig', [
            'asset' => $asset,
            'booking' => $booking,
            'booking_url' => $bookingUrl,
            'modification' => $modification,
            'progress' => $modification !== null ? $service->progressOf($modification) : null,
            'is_direct' => $direct,
            'current_quote' => $current,
            'proposed_quote' => $proposed,
            'discount' => \Modules\Rental\Pricing\QuoteEditor::discountLine($modification->price ?? $current),
            'max_discount_label_length' => RentalModificationService::MAX_DISCOUNT_LABEL_LENGTH,
            'breadcrumb_current' => $modification === null
                ? ($direct ? 'Modifier la réservation' : 'Nouvelle modification')
                : 'Modification du ' . $modification->createdAt->format('d/m/Y'),
            'breadcrumb_trail' => [
                ...$this->bookingTrail($asset),
                ['label' => $booking->reference, 'url' => $bookingUrl],
                ['label' => BookingPage::CHANGES->label(), 'url' => BookingPage::CHANGES->url($bookingUrl)],
            ],
            'nav_page' => 'bookings',
        ]);
    }

    /**
     * The booking's own terms as the tariff prices them now, with the
     * discount its price carries — what a new modification starts from.
     */
    private function tariffFor(
        RentalBooking $booking,
        RentalAsset $asset,
        \Modules\Rental\Pricing\PriceQuote $current
    ): \Modules\Rental\Pricing\PriceQuote {
        $discount = \Modules\Rental\Pricing\QuoteEditor::discountLine($current);
        try {
            return $this->requireModificationService()->termsFor(
                $booking,
                $asset,
                $booking->arrivalDate,
                $booking->departureDate,
                $booking->estimatedPersons,
                $booking->units,
                $discount?->label,
                $discount !== null ? number_format($discount->amountCents / 100, 2, ',', '') : null
            )->price;
        } catch (RentalException) {
            return $current;
        }
    }

    /**
     * What the « Modifications » page renders (#927, chantier §2.4): the
     * modification in progress — or the way to create one — and the
     * history.
     *
     * @return array<string, mixed>
     */
    private function changesContext(RentalBooking $booking): array
    {
        $service = $this->modificationService;
        $modifications = $service?->history($booking->id) ?? [];
        // « Par » — who made each one: the member who created it, the one
        // who applied or cancelled it when somebody did. A superadmin is
        // their account, never a member (issue #1418).
        $authors = [];
        foreach ($this->decorateWithAuthors(array_map(
            static fn($m): array => $m->closedByMemberId !== null || $m->closedByAccountId !== null
                ? ['id' => $m->id, 'author_member_id' => $m->closedByMemberId,
                    'author_account_id' => $m->closedByAccountId]
                : ['id' => $m->id, 'author_member_id' => $m->createdByMemberId,
                    'author_account_id' => $m->createdByAccountId],
            $modifications
        )) as $row) {
            $authors[$row['id']] = $row['author_name'];
        }

        return [
            'modification_available' => $service !== null,
            'contract_has_gone_out' => $service?->contractHasGoneOut($booking->id) ?? false,
            'progress' => $service?->progress($booking->id),
            'modifications' => $modifications,
            'modification_authors' => $authors,
        ];
    }

    /**
     * The contract in force and, beside it, a modification's replacement
     * contract (#927, chantier §2.4) — the « Contrat » box of Documents and
     * its banner.
     *
     * @return array<string, mixed>
     */
    private function contractsContext(RentalBooking $booking): array
    {
        $account = AuthSession::getUserAccountId();
        $progress = $this->modificationService?->progress($booking->id);

        return [
            // Their documents read « Modification annulée » in the list.
            'cancelled_modification_ids' => array_values(array_map(
                static fn($m): int => $m->id,
                array_filter(
                    $this->modificationService?->history($booking->id) ?? [],
                    static fn($m): bool => $m->status === \Modules\Rental\Booking\ModificationStatus::CANCELLED
                )
            )),
            'contract_in_force' => $this->signedContractService?->sentContract($booking->id),
            'final_contract' => $this->signedContractService?->finalContract($booking->id),
            'progress' => $progress,
            'has_signature' => $account !== null && ($this->personalSignatures?->has($account) ?? false),
            // What the countersignature asks the manager to confirm, as on
            // the dashboard's step (#1532, #1947). Null when nothing.
            'review_confirmation' => $progress?->pendingCopy !== null
                ? $this->signedContractService?->reviewConfirmation($progress->pendingCopy)
                : null,
            // What the replacement's countersignature script starts from (#1947).
            'review' => $progress?->pendingCopy !== null
                ? $this->signedContractService?->reviewState($progress->pendingCopy)
                : null,
            'max_refusal_length' => \Modules\Rental\Service\RentalSignedContractService::MAX_REFUSAL_LENGTH,
        ];
    }

    private function modificationUrl(RentalAsset $asset, RentalBooking $booking, int $modificationId): string
    {
        return BookingPage::CHANGES->url($this->bookingUrl($asset, $booking)) . '/' . $modificationId;
    }

    /** @throws RentalException */
    private function requireModificationService(): RentalModificationService
    {
        return $this->modificationService
            ?? throw new RentalException('Les modifications ne sont pas disponibles.');
    }

    /**
     * POST /mes-locations/{slug}/calendrier/jours — block or release days
     * straight on the calendar (#708, IT-07), as JSON.
     *
     * One request per gesture, at release: the days and the mode. The
     * service turns them back into periods and answers with what actually
     * changed, which the page counts in its confirmation. Changing one's
     * mind is another gesture (#1657): nothing here undoes.
     *
     * @param array<string, string> $params
     */
    public function calendarDays(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null) {
            return $this->json(['success' => false, 'error' => 'Ce bien n\'existe pas.'], 404);
        }

        $days = array_values(array_filter(
            is_array($data['days'] ?? null) ? $data['days'] : [],
            'is_string'
        ));
        try {
            $changed = $this->blockService->applyDays(
                $asset->id,
                $days,
                (string) ($data['mode'] ?? ''),
                new \DateTimeImmutable('today'),
                $this->actorMemberId()
            );
        } catch (RentalException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json([
            'success' => true,
            // An object, even when empty: the page reads its keys.
            'changed' => (object) $changed,
        ]);
    }

    // ── Internals ───────────────────────────────────────────────────────

    /**
     * For each transition offered, the question and the note label of the
     * email it would send — or nothing at all for the ones that write to
     * nobody.
     *
     * @param list<BookingStatus> $targets
     * @return array<string, array{question: string, note_label: string}>
     */
    private static function renterDecisionPrompts(array $targets): array
    {
        $prompts = [];
        foreach ($targets as $target) {
            $decision = RenterDecision::forStatus($target);
            if ($decision !== null) {
                $prompts[$target->value] = [
                    'question' => $decision->question(),
                    'note_label' => $decision->noteLabel(),
                ];
            }
        }

        return $prompts;
    }

    /**
     * Tells the renter what was just decided, and says so in the flash.
     *
     * Returns the sentence to append to the manager's own confirmation —
     * « … Le locataire a été prévenu par email. » — because the manager
     * needs to know whether the message left. Silence would leave them
     * guessing, and guessing here ends with a second phone call.
     *
     * A null decision means nothing was decided that the renter should
     * hear about (a booking put back on hold, a hold that lapsed) — see
     * RenterDecision::forStatus(). Nothing is sent and nothing is added to
     * the flash.
     *
     * Never throws. A decision is already recorded by the time this runs,
     * and an SMTP timeout must not turn a confirmed booking into a red
     * error page suggesting it failed.
     */
    private function tellRenter(
        RentalBooking $booking,
        RentalAsset $asset,
        ?RenterDecision $decision,
        ?string $managerWord
    ): string {
        if ($decision === null || $this->mailService === null) {
            return '';
        }

        $sent = $this->mailService->sendDecision(
            $booking,
            $asset,
            $decision,
            $decision->carriesTheTrackingLink()
                ? $this->bookingRepository->trackingTokenOf($booking->id)
                : null,
            $managerWord
        );

        return $sent
            ? ' Le locataire a été prévenu par email.'
            : " L'email au locataire n'a pas pu partir : prévenez-le autrement.";
    }

    /**
     * The shared shape of every booking write: CSRF, authorisation, the
     * booking, the work, the redirect.
     *
     * Written once because every one of those steps is a place a missing
     * check would be invisible — an action that forgot the authorisation
     * would work perfectly for the person who wrote it.
     *
     * `$work` may return where to go back to — a URL this controller
     * built, never one from the request — for a form that does not sit on
     * one of the booking's pages (a modification's own page) — or, for
     * the page's own fetch, an array added to the JSON answer.
     *
     * @param callable(RentalBooking, RentalAsset): (string|array<string, mixed>|null|void) $work
     */
    private function bookingAction(Request $request, callable $work): Response
    {
        // The JSON twin for the asynchronous path: a 302 to /mes-locations
        // would reach the page's fetch as an HTML body it cannot read, and
        // the manager would be told "erreur réseau" for what is really an
        // expired session.
        $guard = self::wantsJson($request)
            ? $this->guardCsrfJson($request)
            : $this->guardCsrf($request, '/mes-locations');
        if ($guard !== null) {
            return $guard;
        }

        $asset = $this->manageableAssetById((int) $request->getBody('asset_id', 0));
        if ($asset === null) {
            return $this->notFound();
        }

        $booking = $this->bookingOfAsset($asset, (int) $request->getBody('booking_id', 0));
        if ($booking === null) {
            return $this->notFound();
        }

        $back = null;
        try {
            $back = $work($booking, $asset);
            $this->recheckContract($booking->id, $asset);
        } catch (RentalException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        if (self::wantsJson($request)) {
            // A handler answering with more than a flash — the list of
            // « Rapprocher un virement » — returns it as an array, added to
            // the flash's three keys.
            return $this->json(is_array($back) ? self::flashAsJson() + $back : self::flashAsJson());
        }
        if (is_string($back)) {
            return $this->redirect($back);
        }

        // Back to the page the form was on, when it says which: a manager
        // recording a payment without JavaScript lands on Finances, not on
        // the dashboard. Read against the closed enum, so the value can
        // only ever name one of this booking's own pages — never a URL.
        $page = BookingPage::fromForm((string) $request->getBody('booking_page', '')) ?? BookingPage::DASHBOARD;

        return $this->redirect($page->url($this->bookingUrl($asset, $booking)));
    }

    /**
     * Whether this POST came from the booking page's own fetch rather than
     * from a browser submitting the form (public/assets/js/rental-booking.js
     * sets the header). Same signal as Modules\Groups\Controller\
     * ReplyController::wantsJson().
     *
     * Every button on that page posts through bookingAction(), which is why
     * this lives here and not in sixteen handlers: one branch turns the whole
     * page asynchronous, and each handler goes on doing exactly what it did —
     * work, then a flash — with no idea who is listening.
     */
    private static function wantsJson(Request $request): bool
    {
        return $request->getServer('HTTP_X_REQUESTED_WITH') === 'XMLHttpRequest';
    }

    /**
     * The flash the handler just set, as the JSON body the page reads.
     *
     * Consumed here rather than left in the session: nothing is going to
     * render it — the caller stays on the page it is already on — and a
     * flash left behind would surface on whatever page the manager opened
     * next, minutes later and out of context.
     *
     * A handler that set no flash at all answers success with no message,
     * and the page says nothing rather than inventing a confirmation.
     *
     * @return array{success: bool, type: string, message: ?string}
     */
    private static function flashAsJson(): array
    {
        $flash = FlashMessage::get();
        $type = (string) ($flash['type'] ?? 'success');

        return [
            'success' => $type !== 'error',
            'type' => $type,
            'message' => isset($flash['message']) ? (string) $flash['message'] : null,
        ];
    }

    /**
     * An integer a form actually carried, or null for a field left empty.
     *
     * `(int) ''` is `0`, and zero participants is a real answer — a group
     * that cancelled on the day — so an empty field has to stay
     * distinguishable from a typed zero.
     */
    private static function optionalInt(mixed $value): ?int
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return (int) trim($value);
    }

    /**
     * One row per reminder for the « Rappels » section of the settings
     * screen (§6.29).
     *
     * @return list<array{
     *     key: string, label: string, days: int|null, default_days: int,
     *     active: bool, repeats: bool, internal: bool
     * }>
     */
    private function reminderRows(int $assetId): array
    {
        $overrides = $this->assetReminderRepository?->findForAsset($assetId) ?? [];
        $schedule = ReminderSchedule::of($this->unitReminderDefaults(), $overrides);

        $rows = [];
        foreach (ReminderKind::cases() as $kind) {
            $rows[] = [
                'key' => $kind->value,
                'label' => $kind->label(),
                // The asset's OWN value, or null — never the resolved one.
                // Pre-filling the inherited number is how a screen ends up
                // freezing a default the day somebody presses « Enregistrer »
                // without changing anything.
                'days' => $schedule->isOverridden($kind) ? $schedule->daysFor($kind) : null,
                'default_days' => $schedule->defaultDaysFor($kind),
                'active' => $schedule->isActive($kind),
                'repeats' => $kind->repeatAfterDays($schedule->daysFor($kind)) !== null,
                // Who it is for (issue #1355, D15), from the reminder's own
                // definition. Without a reachable manager the internal ones
                // still go to the Staff d'U (ManagerRecipientResolver); the
                // screen does not say so.
                'internal' => $kind->isInternal(),
            ];
        }

        return $rows;
    }

    /**
     * How long, at least, the dates stay held once the contract is out
     * (#708, IT-13): the `contract_hold_min_days` setting, 15 by default.
     */
    private function contractHoldMinDays(): int
    {
        $stored = $this->settingService?->get('contract_hold_min_days', 'rental');

        return is_string($stored) && is_numeric(trim($stored))
            ? max(0, (int) trim($stored))
            : RentalOperationsService::DEFAULT_CONTRACT_HOLD_MIN_DAYS;
    }

    /**
     * @return array<string, int>
     */
    private function unitReminderDefaults(): array
    {
        $defaults = [];
        foreach (ReminderKind::cases() as $kind) {
            // Scoped, for the reason spelled out in
            // `RentalReminderService::scheduleFor()`: unscoped, this reads a
            // `_core_` row that does not exist, and the screen would show
            // shipped values while claiming to show the unit's.
            $stored = $this->settingService?->get($kind->settingKey(), 'rental');
            if (is_string($stored) && trim($stored) !== '' && is_numeric(trim($stored))) {
                $defaults[$kind->value] = max(0, (int) trim($stored));
            }
        }

        return $defaults;
    }

    /**
     * The asset named in the URL, or null — **404, never 403**, for one the
     * visitor may not manage (§6.6).
     *
     * @param array<string, string> $params
     */
    private function manageableAsset(array $params): ?RentalAsset
    {
        $asset = $this->assetRepository->findBySlug((string) ($params['slug'] ?? ''));

        return $asset !== null && $this->mayManage($asset) ? $asset : null;
    }

    private function manageableAssetById(int $assetId): ?RentalAsset
    {
        $asset = $assetId > 0 ? $this->assetRepository->findById($assetId) : null;

        return $asset !== null && $this->mayManage($asset) ? $asset : null;
    }

    private function mayManage(RentalAsset $asset): bool
    {
        return $this->authorizationService->canManageAsset(
            AuthSession::getEmail(),
            $this->scoutYearId(),
            $asset
        );
    }

    /**
     * A booking, but only if it belongs to $asset.
     *
     * The asset check is the one that matters: bookings are numbered across
     * the whole installation, so without it a manager of one asset could
     * read every booking of every other by walking the ids.
     */
    private function bookingOfAsset(RentalAsset $asset, int $bookingId): ?RentalBooking
    {
        $booking = $bookingId > 0 ? $this->bookingRepository->findById($bookingId) : null;

        return $booking !== null && $booking->assetId === $asset->id ? $booking : null;
    }

    /**
     * The acting member's id, for the history's "who did this".
     *
     * Null for a unit chief with no member row of their own in this year —
     * the action still happens, it is simply recorded without an author,
     * which is honest rather than inventing one.
     */
    /**
     * The template of each page of a booking's file.
     */
    private const BOOKING_PAGE_TEMPLATES = [
        'dashboard' => '@rental/management/booking.html.twig',
        'changes' => '@rental/management/booking_changes.html.twig',
        'finances' => '@rental/management/booking_finances.html.twig',
        'documents' => '@rental/management/booking_documents.html.twig',
        'inventory' => '@rental/management/booking_inventory.html.twig',
        'invoice' => '@rental/management/booking_invoice.html.twig',
        'messages' => '@rental/management/booking_messages.html.twig',
    ];

    /**
     * The management URL of one booking. Assembled here rather than at each
     * redirect, so the four or five places that end on this page cannot
     * drift apart.
     */
    private function bookingUrl(RentalAsset $asset, RentalBooking $booking): string
    {
        return '/mes-locations/' . $asset->slug . '/reservations/' . $booking->id;
    }

    /**
     * The fil d'Ariane for a page inside one asset's managed space.
     *
     * The managed space is several levels deep — an asset, its bookings,
     * one booking, that booking's stay or one of its documents — and the
     * menu has ONE entry for the whole of it, so none of those ancestors
     * is reachable from the nav. That is exactly what
     * partials/breadcrumb_bar.html.twig's `breadcrumb_trail` is for: real
     * links to real ancestor PAGES, resolved by the controller that knows
     * the asset's slug and the booking's id.
     *
     * These three replace a hand-rolled "← Réservations" link that used to
     * sit above the title of every page in the module — a pattern nothing
     * else on the site used, which is what made the module feel foreign.
     *
     * @return array<int, array{label: string, url: string}>
     */
    private function assetTrail(): array
    {
        return [['label' => 'Gérer mes locations', 'url' => '/mes-locations']];
    }

    /**
     * One level deeper: a page belonging to an asset (its calendar, its
     * bookings, its templates, its compliance register).
     *
     * @return array<int, array{label: string, url: string}>
     */
    private function assetSubPageTrail(RentalAsset $asset): array
    {
        return array_merge($this->assetTrail(), [
            ['label' => $asset->name, 'url' => '/mes-locations/' . $asset->slug],
        ]);
    }

    /**
     * Deeper still: one booking, and — with $booking given — a page
     * belonging to that booking (its stay, one of its documents).
     *
     * @return array<int, array{label: string, url: string}>
     */
    private function bookingTrail(RentalAsset $asset, ?RentalBooking $booking = null): array
    {
        $trail = array_merge($this->assetSubPageTrail($asset), [
            [
                'label' => 'Réservations',
                'url' => '/mes-locations/' . $asset->slug . '/reservations',
            ],
        ]);

        if ($booking !== null) {
            $trail[] = [
                'label' => $booking->reference,
                'url' => '/mes-locations/' . $asset->slug . '/reservations/' . $booking->id,
            ];
        }

        return $trail;
    }

    private function actorMemberId(): ?int
    {
        $email = AuthSession::getEmail();
        if ($email === null || $email === '') {
            return null;
        }

        // A superadmin acts as their account, with no member (issue #1355,
        // D3): the first member linked to their address may be a child they
        // are the parent of, and the history would then name that child.
        // Every `*_by_member_id` column stays empty; the `*_by_account_id`
        // beside it and the booking's history name the account instead
        // (issue #1418, ActingAccount).
        if ($this->authorizationService->isSuperAdmin($email)) {
            $this->bookingAudit?->attributeUnnamedChangesTo(AuthSession::getUserAccountId());

            return null;
        }

        $members = $this->memberService->getLinkedMembers($email, $this->scoutYearId());

        return $members === [] ? null : $members[0]->memberId;
    }

    /**
     * The year every authorization question on this page is asked in:
     * the year the caller is SERVED, preview excluded
     * (ScoutYearResolver::getAuthorizationYear()). It used to be the
     * date-computed year, which is nobody's year between 1 September and
     * the day a unit runs its transition, and which answers only one of
     * the two animateurs of a transition.
     */
    private function scoutYearId(): int
    {
        return $this->scoutYearResolver->getAuthorizationYear()->id;
    }

    /**
     * Attaches a display name to rows carrying a member id — or, when no
     * member, an account id (issue #1418).
     *
     * Resolved here rather than in a template, and in one batch rather than
     * per row: a booking with forty history entries must not mean forty
     * member lookups.
     *
     * @template TKey of array-key
     * @param array<TKey, array<string, mixed>> $rows
     * @return array<TKey, array<string, mixed>>
     */
    private function decorateWithAuthors(
        array $rows,
        string $key = 'author_member_id',
        string $accountKey = 'author_account_id'
    ): array {
        $memberIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row) => isset($row[$key]) && is_int($row[$key]) ? $row[$key] : null,
            $rows
        ))));

        $names = $memberIds === []
            ? []
            : $this->memberService->findDisplayNamesByMemberIds($memberIds, $this->scoutYearId());

        // An action no member did is its account's — a superadmin's, who
        // acts as no member (issue #1418, D3 of #1355). Named the way the
        // booking's history names it, by the account's own name; one
        // whose name is blank is still somebody, never « Auteur inconnu ».
        $accountIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row) => (!isset($row[$key]) || !is_int($row[$key]))
                && isset($row[$accountKey]) && is_int($row[$accountKey]) ? $row[$accountKey] : null,
            $rows
        ))));
        $accountNames = $accountIds === [] || $this->accountNames === null
            ? []
            : $this->accountNames->findNamesByIds($accountIds);

        foreach ($rows as $index => $row) {
            $memberId = isset($row[$key]) && is_int($row[$key]) ? $row[$key] : null;
            $accountId = isset($row[$accountKey]) && is_int($row[$accountKey]) ? $row[$accountKey] : null;
            $rows[$index]['author_name'] = match (true) {
                $memberId !== null => $names[$memberId] ?? null,
                $accountId !== null && isset($accountNames[$accountId]) => self::accountName($accountNames[$accountId]),
                default => null,
            };
        }

        return $rows;
    }

    /**
     * @param array{first_name: ?string, last_name: ?string} $name
     */
    private static function accountName(array $name): string
    {
        $full = trim(($name['first_name'] ?? '') . ' ' . ($name['last_name'] ?? ''));

        return $full !== '' ? $full : 'Compte sans nom';
    }

    /**
     * @param RentalAsset[] $assets
     * @return array<int, RentalAsset>
     */
    private function indexById(array $assets): array
    {
        $indexed = [];
        foreach ($assets as $asset) {
            $indexed[$asset->id] = $asset;
        }

        return $indexed;
    }
}
