<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\GettingStarted\GettingStartedRepository;
use Core\GettingStarted\GettingStartedStep;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthSession;
use Twig\Environment;

/**
 * The two answers the « Bien démarrer dans votre unité » card records
 * (ARCHITECTURE.md §8.131, #1812): « Ne plus afficher » for the whole card,
 * and « C'est fait » / « Pas utile » for one of the two steps the site
 * cannot see the end of.
 *
 * Plain form POSTs, answered with a redirect to the home page: the card is
 * a handful of buttons, and a form works with a keyboard, without a script
 * and on a page restored from the back button. role_min identified, the
 * account is always the session's — never a value in the form — and the
 * CSRF token is mandatory (SECURITY.md §4).
 *
 * No flash message: the answer IS the page the visitor comes back to, a
 * line or a card fewer. No journaling either — display preferences
 * (GettingStartedRepository).
 */
class GettingStartedController extends AbstractController
{
    private const HOME = '/';

    public function __construct(
        Environment $twig,
        private readonly GettingStartedRepository $repository,
    ) {
        parent::__construct($twig);
    }

    /**
     * POST /getting-started/hide — « Ne plus afficher ».
     *
     * @param array<string, string> $params
     */
    public function hide(Request $request, array $params): Response
    {
        $accountId = AuthSession::getUserAccountId();
        if ($accountId === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, self::HOME)) !== null) {
            return $guard;
        }

        $this->repository->hide($accountId);

        return $this->redirect(self::HOME);
    }

    /**
     * POST /getting-started/steps/{step} — « C'est fait » or « Pas utile »:
     * both settle the step, and neither is told apart from the other.
     *
     * The step is read against the closed list of steps that can be
     * marked: a code a page never offered is a 404, not a row.
     *
     * @param array<string, string> $params
     */
    public function settle(Request $request, array $params): Response
    {
        $accountId = AuthSession::getUserAccountId();
        if ($accountId === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, self::HOME)) !== null) {
            return $guard;
        }

        $step = GettingStartedStep::tryFrom($params['step'] ?? '');
        if ($step === null) {
            return $this->notFound();
        }

        $this->repository->settle($accountId, $step);

        return $this->redirect(self::HOME);
    }
}
