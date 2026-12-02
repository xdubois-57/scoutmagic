<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Controller;

use Core\File\FileRepository;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\RecentAuthentication;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\FinanceAttentionProvider;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\OpenPaymentRequests;

/**
 * GET+POST /config/finance/accounts — same auto-save-list pattern as the
 * calendar module's config page. A single POST route dispatches on
 * data['action'] since the module spec's route list only names one POST
 * endpoint for the whole section (create/update/activate/archive).
 */
class ConfigAccountController extends AbstractController
{
    private const PAGE_PATH = '/config/finance/accounts';

    public function __construct(
        protected \Twig\Environment $twig,
        private FinanceService $financeService,
        private SectionService $sectionService,
        private AttachmentRepository $attachmentRepository,
        private FileRepository $fileRepository,
        private JournalService $journalService,
        private CampaignRepository $campaignRepository,
        private ?OpenPaymentRequests $openPaymentRequests = null
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $this->financeService->ensureDefaultAccountsForSections();

        $sectionsById = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            $sectionsById[$section['id']] = $section;
        }

        return $this->render('@finance/config/accounts.html.twig', [
            'accounts' => $this->financeService->getAllAccountsForConfig(),
            'sections_by_id' => $sectionsById,
            'account_types' => [Account::TYPE_BANK => 'Compte bancaire', Account::TYPE_CASH => 'Caisse'],
            'role_min_options' => ['intendant' => 'Intendant', 'chief' => 'Chef', 'admin' => 'Admin'],
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        $data = $this->decodeAndAuthorize($request);
        if ($data instanceof Response) {
            return $data;
        }

        $action = (string) ($data['action'] ?? 'create');

        try {
            switch ($action) {
                case 'create':
                    $account = $this->financeService->createAccount(
                        (string) ($data['name'] ?? ''),
                        (string) ($data['account_type'] ?? ''),
                        isset($data['section_id']) && $data['section_id'] !== '' ? (int) $data['section_id'] : null,
                        !empty($data['iban']) ? (string) $data['iban'] : null,
                        !empty($data['holder_name']) ? (string) $data['holder_name'] : null,
                        (string) ($data['role_min_view'] ?? 'intendant')
                    );
                    $this->journalService->log(
                        'finance',
                        'account_created',
                        'info',
                        "Compte « {$account->name} » créé",
                        ['account_id' => $account->id],
                        AuthSession::getUserAccountId()
                    );
                    return $this->json(['success' => true, 'account_id' => $account->id]);

                case 'update':
                    $id = (int) ($data['id'] ?? 0);
                    $accountType = (string) ($data['account_type'] ?? '');
                    $iban = !empty($data['iban']) ? (string) $data['iban'] : null;
                    $holderName = !empty($data['holder_name']) ? (string) $data['holder_name'] : null;
                    // The comparison, the write and the journal line under the
                    // account's row lock, as one transaction: a concurrent
                    // update cannot slip an old IBAN back in unseen, and a
                    // journal line that cannot be written undoes the change, so
                    // a retry sees it again (issue #1544).
                    return $this->financeService->withAccountLocked($id, function () use (
                        $id,
                        $data,
                        $accountType,
                        $iban,
                        $holderName
                    ): Response {
                        // Where the payments go (issue #1544): every QR code of a
                        // payment request is drawn from the account as it is when
                        // displayed, so a new IBAN re-routes the requests already
                        // in families' mailboxes. Such a change asks for a recent
                        // login, a second confirmation when requests are still
                        // open, and leaves a `security` line and an attention point.
                        $changes = $this->financeService->paymentDetailsChanges($id, $accountType, $iban, $holderName);
                        $paymentDetailsChanged = $changes['iban'] || $changes['holder'];
                        $openRequests = 0;
                        if ($paymentDetailsChanged) {
                            if (!RecentAuthentication::isRecent()) {
                                return $this->json(RecentAuthentication::jsonRefusal(self::PAGE_PATH), 403);
                            }
                            $openRequests = $this->openPaymentRequests?->countOnAccount($id) ?? 0;
                            if ($openRequests > 0 && ($data['confirm_payment_details'] ?? false) !== true) {
                                return $this->json([
                                    'success' => false,
                                    'confirm_required' => true,
                                    'open_payment_requests' => $openRequests,
                                    'error' => sprintf(
                                        'Ce compte a %d demande(s) de paiement encore ouverte(s). Leur code QR suivra '
                                            . 'les nouvelles coordonnées, y compris dans les e-mails déjà envoyés.',
                                        $openRequests
                                    ),
                                ], 409);
                            }
                        }

                        $account = $this->financeService->updateAccount(
                            $id,
                            (string) ($data['name'] ?? ''),
                            $accountType,
                            isset($data['section_id']) && $data['section_id'] !== '' ? (int) $data['section_id'] : null,
                            $iban,
                            $holderName,
                            (string) ($data['role_min_view'] ?? 'intendant')
                        );
                        $this->syncReceiptFilesRoleMin($account->id, $account->roleMinView);
                        if ($paymentDetailsChanged) {
                            // Whether each changed, never the values (SECURITY.md §11).
                            $this->journalService->log(
                                'finance',
                                FinanceAttentionProvider::PAYMENT_DETAILS_CHANGED,
                                'security',
                                sprintf(
                                    'Coordonnées bancaires du compte « %s » modifiées '
                                        . '(IBAN modifié : %s, titulaire modifié : %s)',
                                    $account->name,
                                    $changes['iban'] ? 'oui' : 'non',
                                    $changes['holder'] ? 'oui' : 'non'
                                ),
                                [
                                    'account_id' => $account->id,
                                    'iban_changed' => $changes['iban'],
                                    'holder_changed' => $changes['holder'],
                                    'open_payment_requests' => $openRequests,
                                ],
                                AuthSession::getUserAccountId()
                            );
                        } else {
                            $this->journalService->log(
                                'finance',
                                'account_updated',
                                'info',
                                "Compte « {$account->name} » modifié",
                                ['account_id' => $account->id],
                                AuthSession::getUserAccountId()
                            );
                        }
                        return $this->json(['success' => true]);
                    });

                case 'activate':
                    $id = (int) ($data['id'] ?? 0);
                    $this->financeService->setAccountActive($id, true);
                    $this->journalService->log(
                        'finance',
                        'account_activated',
                        'info',
                        'Compte activé',
                        ['account_id' => $id],
                        AuthSession::getUserAccountId()
                    );
                    return $this->json(['success' => true]);

                case 'deactivate':
                    $id = (int) ($data['id'] ?? 0);
                    $this->financeService->setAccountActive($id, false);
                    $this->journalService->log(
                        'finance',
                        'account_deactivated',
                        'info',
                        'Compte désactivé',
                        ['account_id' => $id],
                        AuthSession::getUserAccountId()
                    );
                    return $this->json(['success' => true]);

                default:
                    return $this->json(['success' => false, 'error' => 'Action inconnue.'], 400);
            }
        } catch (FinanceException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 400);
        }
    }

    /**
     * A receipt's underlying file's role_min is set from its account's
     * role_min_view at upload time (Service\ReceiptService) — whenever an
     * admin changes that floor here, every existing receipt for the
     * account (active or archived) must follow, or an already-uploaded
     * receipt would keep enforcing a stale, no-longer-correct floor.
     */
    private function syncReceiptFilesRoleMin(int $accountId, string $roleMinView): void
    {
        // A campaign's source workbook is the account's other file, under
        // the same rule since issue #1111 — it follows too.
        $fileIds = [
            ...$this->attachmentRepository->findFileIdsForAccount($accountId),
            ...$this->campaignRepository->findSourceFileIdsForAccount($accountId),
        ];
        foreach ($fileIds as $fileId) {
            $this->fileRepository->updateRoleMin($fileId, $roleMinView);
        }
    }

    /**
     * @return array<string, mixed>|Response
     */
    private function decodeAndAuthorize(Request $request): array|Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $csrf = (string) ($data['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrf)) !== null) {
            return $guard;
        }

        return $data;
    }
}
