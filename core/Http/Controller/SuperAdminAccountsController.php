<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthSession;
use Core\Security\RecentAuthentication;
use Core\Security\SuperAdminException;
use Core\Security\SuperAdminService;
use Core\Security\UserAccountRepository;
use Twig\Environment;

/**
 * Configuration > Comptes superadmin — the accounts that hold
 * `is_super_admin`, and nothing else.
 *
 * No Desk member is managed from here: a Desk member's access comes from
 * their function in the roster (Core\Security\RoleResolver::resolve()),
 * which this page does not touch. What it manages is the one access that
 * exists outside the roster entirely — the site operators.
 *
 * The refusals live in SuperAdminService, on the server, and the page's
 * JavaScript only greys a button out. A POST that arrives anyway is
 * refused by the service and reported here as a flash message.
 *
 * **Granting, withdrawing and reactivating need a recent login** (issue
 * #1531, SECURITY.md §2): a second operator is the most durable access
 * there is — nothing in Desk takes it away — so a session that last
 * proved who it is more than ten minutes ago, possibly a copied cookie,
 * confirms first. Withdrawing is gated too, although it takes access
 * away: it can take the real holder's colleague out. Deactivating is not
 * — the account keeps its right, and a reactivation gives it back.
 */
class SuperAdminAccountsController extends AbstractController
{
    private const PAGE_PATH = '/config/superadmins';

    public function __construct(
        protected Environment $twig,
        private UserAccountRepository $userAccountRepo,
        private SuperAdminService $superAdminService
    ) {
    }

    /**
     * GET /config/superadmins
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $accounts = $this->userAccountRepo->findSuperAdmins();
        $actorId = AuthSession::getUserAccountId();

        // Whether each row's switch is live. One the server would refuse
        // is drawn disabled and unbound (issue #744: the same switch on
        // every row keeps the column narrow), so nothing is sent from it;
        // a script re-enabling it would still meet the refusal, because
        // the server re-checks on every POST — this decides rendering,
        // never permission.
        $canToggle = [];
        $canRevoke = [];
        foreach ($accounts as $row) {
            $canToggle[$row['account']->id] = $this->superAdminService->canToggleActive($row['account'], $actorId);
            $canRevoke[$row['account']->id] = $this->superAdminService->canRevoke($row['account'], $actorId);
        }

        return $this->render('config/super_admins.html.twig', [
            'accounts' => $accounts,
            'current_account_id' => $actorId,
            'can_toggle' => $canToggle,
            'can_revoke' => $canRevoke,
        ]);
    }

    /**
     * POST /config/superadmins/add — grant the right to an address,
     * creating the account when it does not exist yet.
     *
     * @param array<string, string> $params
     */
    public function add(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE_PATH)) !== null) {
            return $guard;
        }

        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::PAGE_PATH));
        }

        $email = (string) $request->getBody('email', '');

        try {
            $result = $this->superAdminService->grant($email, AuthSession::getUserAccountId());
        } catch (SuperAdminException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect(self::PAGE_PATH);
        }

        if ($result['already']) {
            FlashMessage::set('warning', 'Ce compte est déjà superadmin.');
        } elseif ($result['created']) {
            FlashMessage::set(
                'success',
                'Le compte a été créé et le droit superadmin lui a été accordé. '
                . 'La personne se connecte avec un lien magique depuis la page de connexion.'
            );
        } else {
            FlashMessage::set('success', 'Le droit superadmin a été accordé à ce compte.');
        }

        return $this->redirect(self::PAGE_PATH);
    }

    /**
     * POST /config/superadmins/revoke — withdraw the right. The flag
     * only: the account keeps its password, its passkeys and everything
     * that references it.
     *
     * @param array<string, string> $params
     */
    public function revoke(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE_PATH)) !== null) {
            return $guard;
        }

        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::PAGE_PATH));
        }

        $accountId = (int) $request->getBody('user_account_id', '0');

        try {
            $this->superAdminService->revoke($accountId, AuthSession::getUserAccountId());
        } catch (SuperAdminException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect(self::PAGE_PATH);
        }

        FlashMessage::set('success', 'Le droit superadmin a été retiré.');

        return $this->redirect(self::PAGE_PATH);
    }

    /**
     * POST /config/superadmins/toggle-active — activate or deactivate one
     * account (AJAX, JSON).
     *
     * An independent control, so it saves on change with a toast and no
     * button (design.md §7.13) — which is exactly why the two refusals
     * cannot live in the switch's own JavaScript: it only greys a control
     * out, and a POST that arrives anyway is decided here.
     *
     * @param array<string, string> $params
     */
    public function toggleActive(Request $request, array $params): Response
    {
        $data = $this->decodeJsonBody($request);
        if ($data === null) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }

        $accountId = isset($data['user_account_id']) ? (int) $data['user_account_id'] : 0;
        $shouldBeActive = (bool) ($data['is_active'] ?? false);
        $actorId = AuthSession::getUserAccountId();

        // Reactivating gives a super admin their access back: gated like a
        // grant (issue #1531). Deactivating only takes it away.
        if ($shouldBeActive && !RecentAuthentication::isRecent()) {
            return $this->json(RecentAuthentication::jsonRefusal(self::PAGE_PATH), 403);
        }

        try {
            if ($shouldBeActive) {
                $this->superAdminService->reactivate($accountId, $actorId);
            } else {
                $this->superAdminService->deactivate($accountId, $actorId);
            }
        } catch (SuperAdminException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 400);
        }

        return $this->json([
            'success' => true,
            'message' => $shouldBeActive ? 'Le compte a été réactivé.' : 'Le compte a été désactivé.',
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonBody(Request $request): ?array
    {
        $data = json_decode($request->getRawBody(), true);

        return is_array($data) ? $data : null;
    }
}
