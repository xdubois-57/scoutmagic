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
use Core\Privacy\ErasureAction;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestErasureException;
use Core\Privacy\Request\PrivacyRequestErasurePreview;
use Core\Privacy\Request\PrivacyRequestErasureService;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Privacy\Request\PrivacyRequestSubjects;
use Core\Security\AuthSession;
use Core\Service\IntegerInput;
use Twig\Environment;

/**
 * Configuration › RGPD › Demandes › Effacement (chantier RGPD #1672,
 * IT-11): the preview of what erasing the person an erasure request names
 * would do, then its execution by the engine of IT-04, after a reinforced
 * confirmation — {@see PrivacyRequestErasureService}.
 *
 * `superadmin`, both routes. The preview is journaled in numbers
 * (`privacy_erasure_previewed`, with the request's id); the execution
 * journals through the engine (`privacy_erasure_done`, `origin: request`,
 * `request_id`). A refusal re-renders the preview as it is now, status 422.
 */
class PrivacyRequestErasureController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private readonly PrivacyRequestService $requests,
        private readonly PrivacyRequestErasureService $erasure,
        private readonly JournalService $journal
    ) {
    }

    /**
     * GET /config/rgpd/demandes/{id}/effacement — the preview.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }

        return $this->renderPage($privacyRequest, null);
    }

    /**
     * POST /config/rgpd/demandes/{id}/effacement — executes the erasure the
     * page previewed, exactly that one.
     *
     * @param array<string, string> $params
     */
    public function execute(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }
        $path = PrivacyRequestController::PATH . '/' . $privacyRequest->id . '/effacement';
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }
        $revision = IntegerInput::id($request->getBody('revision', ''));
        $token = $request->getBody('token', '');

        try {
            $outcome = $this->erasure->execute(
                $privacyRequest->id,
                $revision ?? 0,
                is_string($token) ? $token : '',
                $request->getBody('confirmation', ''),
                $request->getBody('acknowledged', ''),
                AuthSession::getUserAccountId(),
                AppClock::now()
            );
        } catch (PrivacyRequestErasureException $e) {
            $current = $this->requests->request($privacyRequest->id);
            if ($current === null) {
                FlashMessage::set('warning', $e->getMessage());

                return $this->redirect(PrivacyRequestController::PATH);
            }

            return $this->renderPage($current, $e->getMessage())->setStatusCode(422);
        }

        FlashMessage::set('success', sprintf(
            'Effacement exécuté : %d donnée(s) supprimée(s) et %d anonymisée(s).%s Répondez à la personne, puis '
                . 'clôturez la demande.',
            $outcome->deleted(),
            $outcome->anonymised(),
            $outcome->filesPending > 0
                ? ' ' . $outcome->filesPending
                    . ' fichier(s) seront supprimés lors du prochain passage de la tâche de rétention.'
                : ''
        ));

        return $this->redirect(PrivacyRequestController::PATH . '/' . $privacyRequest->id);
    }

    /** @param array<string, string> $params */
    private function privacyRequest(array $params): ?PrivacyRequest
    {
        $id = IntegerInput::id($params['id'] ?? '');

        return $id === null ? null : $this->requests->request($id);
    }

    private function renderPage(PrivacyRequest $privacyRequest, ?string $error): Response
    {
        $preview = null;
        $refusal = null;
        if (PrivacyRequestSubjects::allowsErasure($privacyRequest) && $privacyRequest->isOpen()) {
            try {
                $preview = $this->erasure->preview($privacyRequest, AppClock::now());
            } catch (PrivacyRequestErasureException $e) {
                $refusal = $e->getMessage();
            }
        }
        if ($preview !== null) {
            // A read of one person's data at full depth: journaled, in numbers.
            $this->journal->log(
                'core',
                'privacy_erasure_previewed',
                'info',
                'Aperçu de l\'effacement d\'une demande RGPD affiché.',
                [
                    'request_id' => $privacyRequest->id,
                    'rows_to_delete' => $preview->deleted,
                    'rows_to_anonymise' => $preview->anonymised,
                    'rows_kept' => $preview->kept,
                    'complete' => $preview->report->isComplete(),
                ],
                AuthSession::getUserAccountId()
            );
        }

        return $this->render('config/rgpd/request_erasure.html.twig', [
            'privacy_request' => $privacyRequest,
            'allowed' => PrivacyRequestSubjects::allowsErasure($privacyRequest) && $privacyRequest->isOpen(),
            'preview' => $preview,
            'modules' => $preview !== null ? self::modulesOf($preview) : [],
            'expected_confirmation' => $preview !== null
                ? PrivacyRequestErasureService::expectedConfirmation($preview)
                : null,
            'error' => $error ?? $refusal,
        ])->setHeader('Cache-Control', 'no-store');
    }

    /**
     * The preview's lines, per module, as the page lists them.
     *
     * @return list<array{name: string, lines: list<array{label: string, action: string, count: int|null,
     *     reason: string|null, kept_until: \DateTimeImmutable|null, by_hand: bool}>}>
     */
    private static function modulesOf(PrivacyRequestErasurePreview $preview): array
    {
        $modules = [];
        foreach ($preview->report->modules as $module) {
            $lines = [];
            foreach ($module->preview->lines as $line) {
                if ($line->isNothing()) {
                    continue;
                }
                $lines[] = [
                    'label' => $line->label,
                    'action' => $line->action === ErasureAction::Keep && $line->isToCheckByHand()
                        ? 'À vérifier à la main'
                        : $line->action->label(),
                    'count' => $line->count,
                    'reason' => $line->reason,
                    'kept_until' => $line->keptUntil,
                    'by_hand' => $line->isToCheckByHand(),
                ];
            }
            $modules[] = ['name' => $module->moduleName, 'lines' => $lines];
        }

        return $modules;
    }
}
