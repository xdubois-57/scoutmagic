<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\MemberYearRepository;
use Core\Security\AuthSession;
use Core\Security\MemberSignInOutcome;
use Core\Security\MemberSignInRefusedException;
use Core\Security\MemberSignInService;
use Core\Security\RecentAuthentication;
use Core\Security\Role;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRequirementService;
use Twig\Environment;

/**
 * The unit staff's side of the connexion renforcée (issue #2261, part D):
 *
 * - **Membres › Sécurité de la connexion** (`/admin/members/securite`,
 *   decision D7): the roles it is required of, and the counter of what
 *   ticking or unticking one does, before it is saved;
 * - the two actions of a member page's « Connexion » card (D16): remove a
 *   lost phone's authenticator app, reset the password.
 *
 * Every route is `admin` (the unit staff and the super-admin). Each write
 * asks for a recent sign-in (RecentAuthentication), like the holder's own
 * security settings: an unattended staff session must not unlock somebody
 * else's account.
 */
class MemberSignInController extends AbstractController
{
    public const REQUIREMENT_PATH = '/admin/members/securite';

    public function __construct(
        protected Environment $twig,
        private StrongAuthRequirementService $requirement,
        private MemberSignInService $signIn,
        private MemberYearRepository $memberYears
    ) {
    }

    /** @param array<string, string> $params */
    public function requirement(Request $request, array $params): Response
    {
        return $this->render('admin/members/security.html.twig', [
            'roles' => StrongAuthPolicy::REQUIRABLE_ROLES,
            'required' => $this->requirement->requiredRoleValues(),
            'tally' => $this->requirement->tally(),
        ])->setHeader('Cache-Control', 'private, no-store');
    }

    /** @param array<string, string> $params */
    public function saveRequirement(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::REQUIREMENT_PATH)) !== null) {
            return $guard;
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::REQUIREMENT_PATH));
        }
        $actorId = AuthSession::getUserAccountId();
        if ($actorId === null) {
            return $this->redirect('/login');
        }

        $roles = $request->getBody('roles', []);
        $roles = is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
        $lifted = $this->requirement->save($roles, $actorId);

        if ($lifted === null) {
            FlashMessage::set('warning', 'Rien n\'a changé : les rôles cochés étaient déjà ceux-là.');
        } elseif ($lifted === 0) {
            FlashMessage::set('success', 'Rôles enregistrés.');
        } else {
            $lines = $lifted === 1
                ? '1 compte repasse en connexion normale et reçoit un e-mail.'
                : $lifted . ' comptes repassent en connexion normale et reçoivent un e-mail.';
            FlashMessage::set('success', 'Rôles enregistrés. ' . $lines);
        }

        return $this->redirect(self::REQUIREMENT_PATH);
    }

    /** @param array<string, string> $params */
    public function removeApp(Request $request, array $params): Response
    {
        return $this->act($request, $params, function (int $memberId, int $accountId, int $actorId): string {
            $outcome = $this->signIn->removeApp($memberId, $accountId, $actorId, $this->actorIsSuperAdmin());

            return 'Application d\'authentification retirée, sessions fermées. '
                . match ($outcome) {
                    MemberSignInOutcome::LinkBack => 'La connexion renforcée qu\'elle avait choisie est désactivée : '
                        . 'le lien de connexion revient. ',
                    MemberSignInOutcome::GuidedToTheApp => 'Son rôle exige la connexion renforcée : à sa prochaine '
                        . 'connexion, elle sera guidée pour ajouter une application. ',
                    MemberSignInOutcome::Unchanged => 'Aucun code ne lui sera plus demandé après son mot de passe. ',
                }
                . 'Un e-mail lui a été envoyé.';
        });
    }

    /** @param array<string, string> $params */
    public function resetPassword(Request $request, array $params): Response
    {
        return $this->act($request, $params, function (int $memberId, int $accountId, int $actorId): string {
            $sent = $this->signIn->resetPassword($memberId, $accountId, $actorId, $this->actorIsSuperAdmin());

            return 'Mot de passe réinitialisé, sessions fermées. '
                . ($sent
                    ? 'Un lien pour en choisir un nouveau a été envoyé.'
                    : 'Le lien n\'a pas pu partir : trop de liens ont été demandés pour ce compte dans la dernière '
                        . 'heure. Elle peut en demander un elle-même plus tard, depuis « Mot de passe oublié ».');
        });
    }

    /**
     * The guards both actions share, then $action; its sentence, or the
     * refusal's, is flashed on the member's page.
     *
     * @param array<string, string> $params
     * @param \Closure(int, int, int): string $action member id, account id, actor id
     */
    private function act(Request $request, array $params, \Closure $action): Response
    {
        $memberYearId = (int) ($params['id'] ?? 0);
        $row = $memberYearId > 0 ? $this->memberYears->findById($memberYearId) : null;
        if ($row === null) {
            return $this->notFound();
        }
        $page = '/admin/members/' . $memberYearId . '#member-sign-in';
        if (($guard = $this->guardCsrf($request, $page)) !== null) {
            return $guard;
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl($page));
        }
        $actorId = AuthSession::getUserAccountId();
        if ($actorId === null) {
            return $this->redirect('/login');
        }

        try {
            $done = $action((int) $row['member_id'], (int) ($params['account_id'] ?? 0), $actorId);
            FlashMessage::set('success', $done);
        } catch (MemberSignInRefusedException $refused) {
            FlashMessage::set('error', $refused->getMessage());
        }

        return $this->redirect($page);
    }

    private function actorIsSuperAdmin(): bool
    {
        return Role::fromString(AuthSession::getRole()) === Role::SUPERADMIN;
    }
}
