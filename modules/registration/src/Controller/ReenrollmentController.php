<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Controller;

use Core\Config\ScoutYearService;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Modules\Registration\Repository\ReenrollmentAnswer;
use Modules\Registration\Service\ReenrollmentCampaignService;
use Modules\Registration\Service\ReenrollmentFormService;
use Modules\Registration\Service\ReenrollmentSubmissionService;
use Twig\Environment;

/**
 * « Réinscription {année} » in the Espace des animés — where a family says
 * whether their child comes back next year (spec §11).
 *
 * **No member id in the URL, and none trusted from the body either.** The
 * page's cards come from the signed-in address's own linked members, and
 * a save re-derives that list before writing anything: a forged request
 * naming somebody else's child fails on the list, not on a hidden field.
 * `role_min: identified` is the floor and never the whole answer
 * (ARCHITECTURE.md §3).
 *
 * Anchored on the PUBLIC year + 1, exactly like Controller\PassageController
 * and Controller\ForecastController and for the same reason: a family is
 * answering about a specific real upcoming year, not about whatever year
 * an administrator happens to be previewing.
 *
 * **A family may change their mind as often as they like** while the
 * campaign is open. There is one row per child and per year, so answering
 * again replaces the answer rather than adding one.
 */
class ReenrollmentController extends AbstractController
{
    private const PAGE_URL = '/reinscription';

    public function __construct(
        protected Environment $twig,
        private ReenrollmentFormService $formService,
        private ReenrollmentSubmissionService $submissionService,
        private ScoutYearResolver $scoutYearResolver,
        private ScoutYearService $scoutYearService,
        private ReenrollmentCampaignService $campaign
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        [$publicYear, $targetYear] = $this->resolveYears();
        $email = AuthSession::getEmail() ?? '';

        $cards = $this->formService->cardsFor(
            $email,
            (int) $publicYear['id'],
            (string) $publicYear['label'],
            (int) $targetYear['id']
        );

        return $this->page($publicYear, $targetYear, $cards);
    }

    /**
     * POST /reinscription — every child's answer at once (#2153).
     *
     * An ordinary form post, not JSON: a redirect and a flash when it is
     * saved, the page again with everything typed when it is not.
     *
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE_URL)) !== null) {
            return $guard;
        }

        // The window is enforced on the server, not by the absence of a
        // button: a form left open in a tab across the closing date must
        // not still write. And it is the window of the year the answer is
        // about: a switch left on for the year before the public year
        // changed opens nothing, so no answer and no departure are written
        // for a year whose campaign nobody opened (issue #1435).
        [$publicYear, $targetYear] = $this->resolveYears();
        if (!$this->campaign->isOpenFor((string) $targetYear['label'])) {
            $state = $this->campaign->stateFor((string) $targetYear['label'], new \DateTimeImmutable());
            FlashMessage::set(
                'error',
                ($state['state'] ?? null) === 'not_started'
                    ? "La campagne de réinscription n'est pas encore ouverte."
                    : "La campagne de réinscription est clôturée. Contactez le Staff d'U pour toute modification."
            );

            return $this->redirect(self::PAGE_URL);
        }

        $email = AuthSession::getEmail() ?? '';
        $publicYearId = (int) $publicYear['id'];
        $entries = ReenrollmentSubmissionService::read($request->getBody('children'));
        // A form drawn before an update carries no `children`: say so rather
        // than answer « rien n'a changé » over what was typed.
        if ($entries === []) {
            FlashMessage::set('error', "Rien n'a été enregistré. Saisissez à nouveau vos réponses.");

            return $this->redirect(self::PAGE_URL);
        }

        // The one check that matters, and it is a re-derivation rather
        // than a comparison with anything the request supplied. One child
        // that is not theirs refuses the whole submission.
        foreach (array_keys($entries) as $memberId) {
            if ($memberId <= 0 || !$this->formService->mayAnswerFor($email, $memberId, $publicYearId)) {
                return (new Response(
                    "Cette réponse ne concerne aucun de vos animés.",
                    403
                ))->setHeader('Content-Type', 'text/plain; charset=UTF-8');
            }
        }

        // Read, checked and written with no other submission for these
        // children in between.
        $response = $this->submissionService->exclusively(
            $entries,
            fn(): Response => $this->record($email, $publicYear, $targetYear, $entries)
        );

        return $response ?? $this->page(
            $publicYear,
            $targetYear,
            $this->formService->cardsFor($email, $publicYearId, $publicYear['label'], $targetYear['id']),
            $entries,
            busy: true
        )->setStatusCode(422);
    }

    /**
     * @param array{id: int, label: string} $publicYear
     * @param array{id: int, label: string} $targetYear
     * @param array<int, array{
     *   decision: string,
     *   preferred: int,
     *   comment: string,
     *   friends: list<string>,
     *   seen: string
     * }> $entries
     */
    private function record(string $email, array $publicYear, array $targetYear, array $entries): Response
    {
        $cards = $this->formService->cardsFor($email, $publicYear['id'], $publicYear['label'], $targetYear['id']);

        $errors = $this->submissionService->errors($entries, $cards);
        if ($errors !== []) {
            // Rendered, not redirected: everything typed stays on screen.
            return $this->page($publicYear, $targetYear, $cards, $entries, $errors)->setStatusCode(422);
        }

        $saved = $this->submissionService->save(
            $entries,
            $cards,
            $publicYear['id'],
            $publicYear['label'],
            $targetYear['id'],
            AuthSession::getUserAccountId()
        );
        $this->confirm($saved, $cards, $entries);

        return $this->redirect(self::PAGE_URL);
    }

    /**
     * Who was saved, and who still has no answer.
     *
     * @param list<string> $saved
     * @param array<int, array{member_id: int, display_name: string, answer: ?ReenrollmentAnswer}> $cards
     * @param array<int, array{decision: string}> $entries
     */
    private function confirm(array $saved, array $cards, array $entries): void
    {
        $missing = [];
        foreach ($cards as $card) {
            $decision = $entries[$card['member_id']]['decision'] ?? '';
            if ($card['answer'] === null && $decision === '') {
                $missing[] = $card['display_name'];
            }
        }

        if ($saved !== []) {
            $message = (count($saved) > 1 ? 'Réponses enregistrées pour ' : 'Réponse enregistrée pour ')
                . self::names($saved) . '.';
        } elseif (count($missing) === count($cards)) {
            $message = "Aucune réponse n'a été enregistrée.";
        } else {
            $message = "Aucune réponse n'a changé.";
        }

        if ($missing !== []) {
            $message .= ' Il manque encore ' . (count($missing) > 1 ? 'les réponses' : 'la réponse') . ' pour '
                . self::names($missing) . '.';
        } elseif ($saved !== []) {
            $message .= ' Merci !';
        }

        FlashMessage::set($saved === [] && $missing !== [] ? 'warning' : 'success', $message);
    }

    /**
     * « Léa », « Léa et Tom », « Léa, Tom et Zoé ».
     *
     * @param list<string> $names
     */
    private static function names(array $names): string
    {
        $last = (string) array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . ' et ' . $last;
    }

    /**
     * @param array{id: int, label: string} $publicYear
     * @param array{id: int, label: string} $targetYear
     * @param array<int, array{
     *   member_id: int,
     *   display_name: string,
     *   asks_section: bool,
     *   asks_friends: bool,
     *   friend_wish_limit: int,
     *   arrival_sections: array<int, array{id: int, label: string}>,
     *   answer: ?ReenrollmentAnswer
     * }> $cards
     * @param array<int, array{
     *   decision: string,
     *   preferred: int,
     *   comment: string,
     *   friends: list<string>,
     *   seen: string
     * }> $submitted
     * @param array<int, string> $errors
     */
    private function page(
        array $publicYear,
        array $targetYear,
        array $cards,
        array $submitted = [],
        array $errors = [],
        bool $busy = false
    ): Response {
        foreach ($cards as $index => $card) {
            $stored = ReenrollmentSubmissionService::fingerprint($card);
            $typed = $submitted[$card['member_id']] ?? null;
            $cards[$index]['seen'] = $stored;
            if ($typed === null || $typed['seen'] === '') {
                continue;
            }
            // A conflict just reported: the next press replaces the answer
            // shown to have changed. Any other error reported nothing of the
            // kind, so the card keeps what it was drawn with.
            $refused = isset($errors[$card['member_id']]);
            if ($refused && ReenrollmentSubmissionService::conflicts($card, $typed)) {
                continue;
            }
            // An untouched card that somebody else saved meanwhile shows
            // their answer; any other keeps the fingerprint it was drawn with.
            if (!$refused && ReenrollmentSubmissionService::untouched($card, $typed)) {
                unset($submitted[$card['member_id']]);
            } else {
                $cards[$index]['seen'] = $typed['seen'];
            }
        }

        return $this->render('@registration/reenrollment.html.twig', [
            'target_year_label' => $targetYear['label'],
            'current_year_label' => $publicYear['label'],
            'cards' => $cards,
            'submitted' => $submitted,
            'errors' => $errors,
            'busy' => $busy,
            // Closed: the page stays, read-only. Making it disappear would
            // tell a family who had answered that their answer went with
            // it (roadmap IT-15).
            'is_open' => $this->campaign->isOpen(),
            'campaign_state' => $this->campaign->stateFor(
                (string) $targetYear['label'],
                new \DateTimeImmutable()
            )['state'] ?? null,
            'csrf_token' => CsrfGuard::generateToken(),
        ]);
    }

    /**
     * @return array{0: array{id: int, label: string}, 1: array{id: int, label: string}}
     */
    private function resolveYears(): array
    {
        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
        $targetLabel = ScoutYearService::nextLabel((string) $publicYear['label']);
        $targetYearId = $this->scoutYearService->ensureYear($targetLabel);
        $targetYear = $this->scoutYearService->findById($targetYearId) ?? $publicYear;

        return [
            ['id' => (int) $publicYear['id'], 'label' => (string) $publicYear['label']],
            ['id' => (int) $targetYear['id'], 'label' => (string) $targetYear['label']],
        ];
    }
}
