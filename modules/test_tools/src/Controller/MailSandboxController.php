<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\TestTools\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Modules\TestTools\Service\MailSandboxFilters;
use Modules\TestTools\Service\MailSandboxService;
use Twig\Environment;

/**
 * `/test-tools/mail-sandbox` (`role_min: superadmin`) — the captured
 * messages, the switch that decides whether mail leaves the server at all,
 * and the two exceptions that switch admits: the sign-in links, and the
 * allowed recipients (ARCHITECTURE.md §8.63, issue #1702).
 */
class MailSandboxController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private MailSandboxService $sandboxService
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return $this->renderIndex($request);
    }

    /**
     * The page, with — after a refused save — the list the operator
     * submitted and why it was refused, so the dialog reopens on their own
     * list rather than throwing it away.
     *
     * @param list<string>|null $recipientDraft
     * @param list<string> $recipientErrors
     */
    private function renderIndex(Request $request, ?array $recipientDraft = null, array $recipientErrors = []): Response
    {
        $filters = MailSandboxFilters::fromQuery($request->getQueryAll());
        $allowedRecipients = $this->sandboxService->readableAllowedRecipients();

        // The body scan is opt-in and bounded: it decrypts each candidate
        // to read it, so it narrows the id set the ordinary query then
        // pages over rather than becoming a second listing path.
        $ids = $filters->scansBodies()
            ? $this->sandboxService->searchBodies($filters->subject, MailSandboxFilters::BODY_SEARCH_BOUND)
            : null;

        $total = $this->sandboxService->count(
            $filters->scansBodies() ? null : $filters->subjectFilter(),
            $filters->recipientFilter(),
            $ids
        );

        return $this->render('@test_tools/mail_sandbox.html.twig', [
            'armed' => $this->sandboxService->armed(),
            'magic_links_delivered' => $this->sandboxService->magicLinksDelivered(),
            'allowed_recipients' => $allowedRecipients ?? [],
            'allowed_recipient_count' => count($allowedRecipients ?? []),
            'allowed_recipients_unreadable' => $allowedRecipients === null,
            'recipient_draft' => $recipientDraft,
            'recipient_errors' => $recipientErrors,
            'max_allowed_recipients' => MailSandboxService::MAX_ALLOWED_RECIPIENTS,
            'filters' => $filters,
            'emails' => $this->sandboxService->page(
                MailSandboxFilters::PAGE_SIZE,
                $filters->offset(),
                $filters->scansBodies() ? null : $filters->subjectFilter(),
                $filters->recipientFilter(),
                $ids
            ),
            'total' => $total,
            'page_size' => MailSandboxFilters::PAGE_SIZE,
            'page_count' => max(1, (int) ceil($total / MailSandboxFilters::PAGE_SIZE)),
            'body_search_bound' => MailSandboxFilters::BODY_SEARCH_BOUND,
            'confirmation_word' => MailSandboxService::CONFIRMATION_WORD,
        ]);
    }

    /**
     * `GET /test-tools/mail-sandbox/{id}` — one captured message, in five
     * tabs.
     *
     * The HTML half is handed to the template as a plain string and
     * rendered into a sandboxed iframe's `srcdoc`; it is never written into
     * the page itself. Twig's auto-escaping handles the attribute.
     *
     * @param array<string, string> $params
     */
    public function detail(Request $request, array $params): Response
    {
        $email = $this->sandboxService->find((int) ($params['id'] ?? 0));
        if ($email === null) {
            return new Response('', 404);
        }

        return $this->render('@test_tools/mail_detail.html.twig', [
            'email' => $email,
            'html_body' => $this->sandboxService->htmlBody($email),
            'text_body' => $this->sandboxService->textBody($email),
            'headers' => $this->sandboxService->headers($email),
            'raw_message' => $this->sandboxService->rawMessage($email),
        ]);
    }

    /**
     * `POST /test-tools/mail-sandbox/empty` — the danger zone: delete every
     * captured message and every encrypted file behind them.
     *
     * The operator has to type the confirmation word, and it is compared
     * **here**, server-side, exactly like every other destructive action in
     * this codebase (ARCHITECTURE.md §8.18). A JavaScript check may only
     * gate the button's disabled state — a confirmation a caller can skip
     * is not a control at all.
     *
     * @param array<string, string> $params
     */
    public function empty(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/test-tools/mail-sandbox')) !== null) {
            return $guard;
        }

        if ((string) $request->getBody('confirmation', '') !== MailSandboxService::CONFIRMATION_WORD) {
            return new Response('Mot de confirmation incorrect.', 400);
        }

        $this->sandboxService->empty(AuthSession::getUserAccountId());

        return $this->redirect('/test-tools/mail-sandbox');
    }

    /**
     * `POST /test-tools/mail-sandbox/capture` — arm or disarm.
     *
     * The switch reads the submitted state rather than toggling blind, so
     * two tabs open on the page cannot flip each other's intent.
     *
     * @param array<string, string> $params
     */
    public function toggleCapture(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/test-tools/mail-sandbox')) !== null) {
            return $guard;
        }

        $this->sandboxService->setArmed(
            (string) $request->getBody('armed', '0') === '1',
            AuthSession::getUserAccountId()
        );

        return $this->redirect('/test-tools/mail-sandbox');
    }

    /**
     * `POST /test-tools/mail-sandbox/magic-links` — the category exception the
     * capture admits: let the sign-in e-mail out, or capture it like
     * everything else.
     *
     * A checkbox, so an unchecked box submits nothing at all: the absent
     * field is read as "off", which is the same reading the browser gives
     * it. Nothing here toggles blind either — the setting is set to the
     * submitted state, not flipped.
     *
     * @param array<string, string> $params
     */
    public function toggleMagicLinks(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/test-tools/mail-sandbox')) !== null) {
            return $guard;
        }

        $this->sandboxService->setMagicLinksDelivered(
            (string) $request->getBody('deliver_magic_links', '0') === '1',
            AuthSession::getUserAccountId()
        );

        return $this->redirect('/test-tools/mail-sandbox');
    }

    /**
     * `POST /test-tools/mail-sandbox/recipients` — the dialog's
     * « Enregistrer »: the whole list, as one decision.
     *
     * Validated and decided in MailSandboxService, never here; this only
     * reads the request. A refused list is not saved at all and the page
     * is rendered again with the dialog open on what was submitted, so the
     * operator corrects one line instead of retyping the list.
     *
     * @param array<string, string> $params
     */
    public function saveRecipients(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/test-tools/mail-sandbox')) !== null) {
            return $guard;
        }

        $submitted = $request->getBody('recipients', []);
        if (!is_array($submitted)) {
            $submitted = [$submitted];
        }

        $errors = $this->sandboxService->saveAllowedRecipients($submitted, AuthSession::getUserAccountId());
        if ($errors !== []) {
            $draft = array_values(array_filter(
                array_map(static fn(mixed $value): string => is_string($value) ? trim($value) : '', $submitted),
                static fn(string $value): bool => $value !== ''
            ));

            return $this->renderIndex($request, $draft, $errors)->setStatusCode(422);
        }

        FlashMessage::set('success', 'Liste des destinataires autorisés enregistrée.');

        return $this->redirect('/test-tools/mail-sandbox');
    }
}
