<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\AppClock;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Privacy\PrivacyPolicyService;
use Core\Privacy\Register\PrivacyRegisterService;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Security\AuthSession;
use Twig\Environment;

/**
 * Configuration › RGPD › Revue (chantier RGPD #1672, IT-09): the date of
 * the last review of the register and of the policy, what changed in the
 * register since, and the explicit confirmation « Le registre des
 * activités de traitement et la politique RGPD ont été revus et, si
 * nécessaire, mis à jour. ». Every route is `superadmin`, like the rest of
 * Configuration › RGPD.
 *
 * Nothing here changes the register or the policy: the page points to
 * them, and records that somebody looked.
 */
class PrivacyReviewController extends AbstractController
{
    public const PATH = '/config/rgpd/revue';

    public function __construct(
        protected Environment $twig,
        private readonly PrivacyReviewService $review,
        private readonly PrivacyRegisterService $register,
        private readonly PrivacyPolicyService $policy,
        private readonly JournalService $journal
    ) {
    }

    /**
     * GET /config/rgpd/revue
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $now = AppClock::now();
        $last = $this->review->lastReview();
        $changes = $this->review->pendingChanges();

        return $this->render('config/rgpd/review.html.twig', [
            'last_review' => $last,
            'last_review_author' => $last !== null ? $this->review->authorName($last) : null,
            'due' => $this->review->isDue($now),
            'due_year' => $this->review->dueYear($now),
            'review_month' => PrivacyReviewService::MONTHS[$this->review->reviewMonth()],
            'changes' => $this->review->pendingChangeRows($this->register->register()),
            'changes_unnamed' => $changes->more,
            'changes_token' => $this->review->changesToken(),
            // The unit's text no longer follows the declared facts: when
            // they changed, « Politique » asks for its own rereading.
            'policy_review_reason' => $this->policy->currentText()['unitText'] ? $this->policy->reviewReason() : null,
        ]);
    }

    /**
     * POST /config/rgpd/revue/confirmer — the explicit confirmation, kept
     * with its date and its author. Refused without the box ticked, and
     * when the register changed since the page was shown.
     *
     * @param array<string, string> $params
     */
    public function confirm(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect(self::PATH);
        }
        if ((string) $request->getBody('reviewed', '') !== '1') {
            FlashMessage::set('error', 'Cochez la confirmation pour enregistrer la revue : rien n\'a été enregistré.');

            return $this->redirect(self::PATH);
        }

        $review = $this->review->confirm(
            $userId,
            AppClock::now(),
            (string) $request->getBody('changes_token', '')
        );
        if ($review === null) {
            FlashMessage::set(
                'warning',
                'Le registre a changé pendant votre revue : rien n\'a été enregistré. Relisez les changements '
                    . 'affichés, puis confirmez à nouveau.'
            );

            return $this->redirect(self::PATH);
        }

        $this->journal->log(
            'core',
            'privacy_review_confirmed',
            'info',
            'Revue annuelle du registre et de la politique RGPD confirmée',
            ['year' => $review->year],
            $userId
        );
        FlashMessage::set('success', 'Revue ' . $review->year . ' enregistrée.');

        return $this->redirect(self::PATH);
    }
}
