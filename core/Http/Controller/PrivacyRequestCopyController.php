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
use Core\Privacy\PersonalDataReport;
use Core\Privacy\Request\Copy\PersonalDataFingerprint;
use Core\Privacy\Request\Copy\PrivacyExport;
use Core\Privacy\Request\Copy\PrivacyExportException;
use Core\Privacy\Request\Copy\PrivacyExportReview;
use Core\Privacy\Request\Copy\PrivacyExportService;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Privacy\Request\PrivacyRequestSubjects;
use Core\Security\AuthSession;
use Core\Service\IntegerInput;
use Twig\Environment;

/**
 * Configuration › RGPD › Demandes › Copie des données (chantier RGPD
 * #1672, IT-11): the review of what the site holds on the person an access
 * or portability request names, the preparation of the encrypted copy, its
 * state while the task writes it, its one download and its deletion.
 *
 * Every route is `superadmin`, the status and the download included. Every
 * page is `Cache-Control: no-store`: it shows a person's data, or the
 * password. The password is in the answer to the POST that prepared the
 * copy — rendered there, never a redirect, a flash, a URL or a log — and
 * nowhere else. The download is a POST: it is single-use, and it changes
 * the copy.
 */
class PrivacyRequestCopyController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private readonly PrivacyRequestService $requests,
        private readonly PrivacyExportService $exports,
        private readonly JournalService $journal
    ) {
    }

    /**
     * GET /config/rgpd/demandes/{id}/copie — the review.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }

        return $this->renderPage($privacyRequest, null, null, true);
    }

    /**
     * POST /config/rgpd/demandes/{id}/copie — prepares the copy as reviewed,
     * and shows its password, once.
     *
     * @param array<string, string> $params
     */
    public function prepare(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }
        $path = $this->pathOf($privacyRequest);
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }
        $fingerprint = $request->getBody('fingerprint', '');
        $form = [
            'discard_block' => $request->getBody('discard_block', []),
            'discard_record' => $request->getBody('discard_record', []),
            'discard_file' => $request->getBody('discard_file', []),
            'masks' => $request->getBody('masks', ''),
        ];

        try {
            $password = $this->exports->prepare(
                $privacyRequest->id,
                is_string($fingerprint) ? $fingerprint : '',
                $form,
                AuthSession::getUserAccountId(),
                AppClock::now()
            );
        } catch (PrivacyExportException $e) {
            return $this->renderPage($privacyRequest, $e->getMessage(), null, false)->setStatusCode(422);
        }

        return $this->renderPage($privacyRequest, null, $password, false);
    }

    /**
     * GET /config/rgpd/demandes/{id}/copie/etat — the copy's state, for the
     * page waiting for it.
     *
     * @param array<string, string> $params
     */
    public function status(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }

        return $this->json($this->exports->status($privacyRequest->id, AuthSession::getUserAccountId(), AppClock::now()))
            ->setHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /config/rgpd/demandes/{id}/copie/telecharger — the archive,
     * streamed once and deleted.
     *
     * @param array<string, string> $params
     */
    public function download(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }
        $path = $this->pathOf($privacyRequest);
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }
        $actor = AuthSession::getUserAccountId();
        if ($actor === null) {
            return $this->forbidden();
        }

        try {
            $file = $this->exports->download($privacyRequest->id, $actor, AppClock::now());
        } catch (PrivacyExportException $e) {
            FlashMessage::set('warning', $e->getMessage());

            return $this->redirect($path);
        }
        $size = @filesize($file);

        $response = (new Response())
            ->setBodyFile($file, true)
            ->setHeader('Content-Type', 'application/zip')
            ->setHeader('Content-Disposition', 'attachment; filename="copie-donnees-demande-' . $privacyRequest->id . '.zip"')
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('X-Content-Type-Options', 'nosniff');
        if ($size !== false) {
            $response->setHeader('Content-Length', (string) $size);
        }

        return $response;
    }

    /**
     * POST /config/rgpd/demandes/{id}/copie/supprimer — deletes the copy,
     * whatever its state.
     *
     * @param array<string, string> $params
     */
    public function discard(Request $request, array $params): Response
    {
        $privacyRequest = $this->privacyRequest($params);
        if ($privacyRequest === null) {
            return $this->notFound();
        }
        $path = $this->pathOf($privacyRequest);
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }
        $existed = $this->exports->discard($privacyRequest->id, AuthSession::getUserAccountId());
        FlashMessage::set(
            $existed ? 'success' : 'warning',
            $existed ? 'La copie a été supprimée du serveur.' : 'Il n\'y avait plus de copie à supprimer.'
        );

        return $this->redirect($path);
    }

    /** @param array<string, string> $params */
    private function privacyRequest(array $params): ?PrivacyRequest
    {
        $id = IntegerInput::id($params['id'] ?? '');

        return $id === null ? null : $this->requests->request($id);
    }

    private function pathOf(PrivacyRequest $privacyRequest): string
    {
        return PrivacyRequestController::PATH . '/' . $privacyRequest->id . '/copie';
    }

    private function renderPage(PrivacyRequest $privacyRequest, ?string $error, ?string $password, bool $journalReview): Response
    {
        $now = AppClock::now();
        $allowed = PrivacyRequestSubjects::allowsCopy($privacyRequest) && $privacyRequest->isOpen();
        $report = $allowed && $password === null ? $this->exports->report($privacyRequest) : null;
        if ($report !== null && $journalReview) {
            // A read of one person's data, whole: journaled, in numbers.
            $this->journal->log(
                'core',
                'privacy_export_reviewed',
                'info',
                'Relecture de la copie des données d\'une demande RGPD affichée',
                ['request_id' => $privacyRequest->id, 'modules' => count($report->modules), 'failures' => count($report->failures)],
                AuthSession::getUserAccountId()
            );
        }
        $export = $this->exports->current($privacyRequest->id);
        $actor = AuthSession::getUserAccountId();

        return $this->render('config/rgpd/request_copy.html.twig', [
            'privacy_request' => $privacyRequest,
            'allowed' => $allowed,
            'encryption_supported' => $this->exports->encryptionSupported(),
            'subject_found' => $report !== null,
            'review' => $report !== null ? self::reviewOf($report) : null,
            'fingerprint' => $report !== null ? PersonalDataFingerprint::of($privacyRequest->id, $report) : null,
            'export' => $export !== null && !$export->isExpired($now) ? $export : null,
            'export_status' => $this->exports->status($privacyRequest->id, $actor, $now),
            'downloadable' => $export !== null && $export->isDownloadableBy($actor, $now),
            'error' => $error,
            'password' => $password,
            'lifetime_hours' => PrivacyExport::LIFETIME_HOURS,
            'mask' => PrivacyExportReview::MASK,
            'mask_min' => PrivacyExportReview::MASK_MIN_LENGTH,
            'mask_max' => PrivacyExportReview::MASK_MAX_LENGTH,
            'max_masks' => PrivacyExportReview::MAX_MASKS,
        ])->setHeader('Cache-Control', 'no-store');
    }

    /**
     * The report as the review shows it: every value as text, every block,
     * line and file under the position its checkbox posts.
     *
     * @return array{
     *     modules: list<array{name: string, blocks: list<array{position: string, title: string, note: string|null,
     *         records: list<array{position: string, values: array<string, string|null>}>}>,
     *         files: list<array{position: string, label: string}>}>,
     *     failures: list<array{name: string, message: string}>
     * }
     */
    private static function reviewOf(PersonalDataReport $report): array
    {
        $modules = [];
        foreach ($report->modules as $m => $module) {
            $blocks = [];
            foreach ($module->export->blocks as $b => $block) {
                $records = [];
                foreach ($block->records as $r => $record) {
                    $values = [];
                    foreach ($record as $label => $value) {
                        $values[(string) $label] = PrivacyExportReview::textOf($value);
                    }
                    $records[] = ['position' => $m . '.' . $b . '.' . $r, 'values' => $values];
                }
                $blocks[] = ['position' => $m . '.' . $b, 'title' => $block->title, 'note' => $block->note, 'records' => $records];
            }
            $files = [];
            foreach ($module->export->files as $f => $file) {
                $files[] = ['position' => $m . '.' . $f, 'label' => $file->label];
            }
            $modules[] = ['name' => $module->moduleName, 'blocks' => $blocks, 'files' => $files];
        }
        $failures = [];
        foreach ($report->failures as $failure) {
            $failures[] = ['name' => $failure->moduleName, 'message' => $failure->message()];
        }

        return ['modules' => $modules, 'failures' => $failures];
    }
}
