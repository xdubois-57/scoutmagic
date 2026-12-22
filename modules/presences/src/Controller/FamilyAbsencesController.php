<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Controller;

use Core\Config\AppClock;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Modules\Presences\Family\FamilyAbsenceFilter;
use Modules\Presences\Family\FamilyAbsencePageService;
use Modules\Presences\Family\FamilyAbsenceService;
use Modules\Presences\Family\FamilyChangeResult;
use Modules\Presences\Repository\FamilyNoteRepository;
use Twig\Environment;

/**
 * « Absences », the families' page of the presences module (#1713): a
 * parent excuses a child from a meeting and leaves a word for the staff.
 *
 * The router has refused anyone below `identified`. Everything narrower —
 * which children, which meetings — is FamilyAbsenceService's, re-derived
 * from the account's e-mail on every call: nothing the page sends is taken
 * as a right. A child the account does not reach, a meeting of another
 * section and an id that does not exist all answer the same 404.
 *
 * The two writes save on their own, without a button (D11, design.md
 * §7.13), and always answer with the row as the server now holds it, so a
 * refusal — the deadline passed while the page sat open — puts the screen
 * back rather than leaving it claiming something that was not saved.
 */
class FamilyAbsencesController extends AbstractController
{
    /**
     * The one sentence a refused id gets, whatever the reason: it names
     * neither the meeting nor the child, so it cannot tell which exist.
     */
    private const NOT_FOUND = 'Cette réunion ne concerne aucun de vos enfants.';

    private const INVALID = 'Requête invalide.';

    /** D14: said after the change's own toast, only when the staff was told. */
    private const LATE_CHANGE_NOTICE = 'Changement tardif : le staff de la section est notifié.';

    /** D5, refused on the server: what the toast says. */
    private const REFUSALS = [
        FamilyChangeResult::TOO_LATE_TO_EXCUSE => 'Trop tard pour excuser en ligne : le délai est passé.',
        FamilyChangeResult::STARTED => 'La réunion a commencé : l\'excuse ne peut plus changer.',
        FamilyChangeResult::OVER => 'La réunion est terminée : plus rien ne peut changer.',
        FamilyChangeResult::TOO_MANY_CHANGES => 'Vous avez changé cette absence trop souvent. '
            . 'Réessayez dans une heure, ou prévenez directement les animateurs.',
    ];

    private \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock the application clock; a test passes a fixed one
     */
    public function __construct(
        protected Environment $twig,
        private FamilyAbsenceService $absences,
        private FamilyAbsencePageService $page,
        private ScoutYearResolver $scoutYearResolver,
        ?\Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn(): \DateTimeImmutable => AppClock::now();
    }

    /**
     * GET /presences/absences — the next two meetings of each child (D9),
     * or what `?evenement=`, `?enfant=` or `?section=` narrows to (D10).
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $page = $this->page->build(
            AuthSession::getEmail() ?? '',
            $this->yearId(),
            FamilyAbsenceFilter::fromQuery($request->getQueryAll()),
            $this->now()
        );
        if ($page === null) {
            return $this->notFound();
        }

        return $this->render('@presences/absences.html.twig', [
            'page' => $page,
            'comment_max_length' => FamilyNoteRepository::MAX_COMMENT_LENGTH,
        ]);
    }

    /**
     * GET /presences/absences/recherche — the page's one search field, as
     * JSON, limited to the account's own children and their sections.
     *
     * @param array<string, string> $params
     */
    public function search(Request $request, array $params): Response
    {
        $query = $request->getQuery('q');

        return $this->json([
            'success' => true,
            ...$this->page->search(
                AuthSession::getEmail() ?? '',
                $this->yearId(),
                is_string($query) ? $query : '',
                $this->now()
            ),
        ]);
    }

    /**
     * POST /presences/absences/excuse — the « Absent (excusé) » switch.
     * Body: `event_id`, `member_id`, `excused` (boolean).
     *
     * @param array<string, string> $params
     */
    public function excuse(Request $request, array $params): Response
    {
        $data = $this->payload($request);
        if ($data instanceof Response) {
            return $data;
        }
        if (!is_bool($data['excused'] ?? null)) {
            return $this->json(['success' => false, 'error' => self::INVALID], 400);
        }
        $excused = $data['excused'];

        $result = $this->absences->setExcused(
            AuthSession::getEmail() ?? '',
            $this->yearId(),
            AuthSession::getUserAccountId(),
            (int) $data['event_id'],
            (int) $data['member_id'],
            $excused,
            $this->now()
        );
        $name = $result->meeting?->child->displayName() ?? '';

        return $this->answer(
            $result,
            $name . ($excused ? ' : absence signalée.' : ' : excuse retirée.')
        );
    }

    /**
     * POST /presences/absences/mot — the word for the staff, saved after a
     * pause in typing and when the field is left. Body: `event_id`,
     * `member_id`, `comment` (blank or null deletes it; a body without
     * the key is malformed, never a deletion).
     *
     * @param array<string, string> $params
     */
    public function comment(Request $request, array $params): Response
    {
        $data = $this->payload($request);
        if ($data instanceof Response) {
            return $data;
        }
        if (!array_key_exists('comment', $data)) {
            return $this->json(['success' => false, 'error' => self::INVALID], 400);
        }
        $comment = $data['comment'];
        if ($comment !== null && !is_string($comment)) {
            return $this->json(['success' => false, 'error' => self::INVALID], 400);
        }

        $result = $this->absences->saveComment(
            AuthSession::getEmail() ?? '',
            $this->yearId(),
            AuthSession::getUserAccountId(),
            (int) $data['event_id'],
            (int) $data['member_id'],
            $comment,
            $this->now()
        );

        return $this->answer(
            $result,
            FamilyNoteRepository::normalize($comment) !== null ? 'Mot enregistré.' : 'Mot supprimé.'
        );
    }

    /**
     * The JSON body of a write, its CSRF token checked and its two ids
     * present — or the response that refuses it.
     *
     * @return array<string, mixed>|Response
     */
    private function payload(Request $request): array|Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => self::INVALID], 400);
        }
        if (($guard = $this->guardCsrfJson($request, (string) ($data['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }
        if (!is_int($data['event_id'] ?? null) || !is_int($data['member_id'] ?? null)) {
            return $this->json(['success' => false, 'error' => self::INVALID], 400);
        }

        return $data;
    }

    /**
     * The answer to a write: the row as the server now holds it, always —
     * with the toast's text when something changed, the refusal's when a
     * rule of D5 said no (409), and 404 when the pair is not this
     * account's.
     */
    private function answer(FamilyChangeResult $result, string $message): Response
    {
        $row = $this->page->rowAfter($result, $this->yearId(), $this->now());
        if ($row === null) {
            return $this->json(['success' => false, 'error' => self::NOT_FOUND], 404);
        }
        if (!$result->accepted()) {
            return $this->json([
                'success' => false,
                'error' => self::REFUSALS[$result->outcome] ?? self::INVALID,
                'row' => $row->toArray(),
            ], 409);
        }

        return $this->json([
            'success' => true,
            'message' => $result->changed ? $message : null,
            // A second toast after the first, as the mockup has it: the
            // change was late and the section's staff was told (D14).
            'notice' => $result->staffNotified ? self::LATE_CHANGE_NOTICE : null,
            'row' => $row->toArray(),
        ]);
    }

    /**
     * The authorization year, never the previewed one: which children this
     * account speaks for is an access decision, and every write is one
     * (Tests\Architecture\PreviewYearIsDisplayOnlyTest). A parent has no
     * preview anyway; a staff member previewing next year must not excuse
     * a child in a section that year has not started.
     */
    private function yearId(): int
    {
        return $this->scoutYearResolver->getAuthorizationYear()->id;
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->clock)();
    }
}
