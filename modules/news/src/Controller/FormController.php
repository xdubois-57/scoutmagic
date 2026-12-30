<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Controller;

use Core\Config\ScoutYearService;
use Core\Exception\UserFacingException;
use Core\Exception\UserFacingMessage;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\HumanCheck\HumanCheckService;
use Core\Security\Role;
use Core\Security\SessionStore;
use Core\Http\FlashMessage;
use Core\Service\IntegerInput;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\Finance\Api\StatementImportStatusInterface;
use Modules\News\Repository\Article;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormResponse;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ArticleService;
use Modules\News\Service\FieldAnswerException;
use Modules\News\Service\FormService;
use Modules\News\Service\NewsException;
use Modules\News\Service\ResponseColumn;
use Modules\News\Service\ResponseColumns;
use Modules\News\Service\ResponseService;
use Modules\News\Service\TicketQrTokenService;
use Modules\News\Service\TicketService;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Modules\MassMail\Api\MassMailDraftInterface;
use Twig\Environment;

class FormController extends AbstractController
{
    /**
     * The two refusals a reader can be handed here, in French: an
     * article whose visibility is above them, and the responses of a
     * form whose own `response_role_min` is.
     */
    private const ARTICLE_NOT_VISIBLE_MESSAGE = "Cet article n'est pas visible avec votre compte.";
    /**
     * Before publication a form takes no response, from anybody — its
     * managers included (issue #845): a test response would create a
     * receivable or a ticket for nothing, and the editor's preview already
     * shows the form.
     */
    private const NOT_LIVE_MESSAGE = "Cette actualité n'est pas encore en ligne : son formulaire n'accepte "
        . 'aucune réponse avant la publication.';
    private const RESPONSES_RESERVED_MESSAGE = 'Les réponses à ce formulaire sont réservées à un '
        . 'rôle que votre compte ne porte pas.';

    /**
     * Core\Security\HumanCheck form key — must match
     * NewsController::HUMAN_CHECK_FORM_KEY (a signature made with one is
     * rejected against the other).
     */
    private const HUMAN_CHECK_FORM_KEY = 'news_form_response';

    /**
     * Responses one signed-in account may send in an hour (issue #1536) —
     * wide, by the maintainer's decision, so that a parent answering for
     * several children never meets it.
     */
    public const MAX_RESPONSES_PER_ACCOUNT_PER_HOUR = 100;

    /**
     * Its own count for the edit of a response (issue #1914), under a form
     * key of its own: an edit can send a confirmation to the address typed,
     * and it is as wide as a submission's for the same reason.
     */
    private const HUMAN_CHECK_EDIT_FORM_KEY = 'news_form_response_edit';

    /**
     * The one definition of this form's response columns, consumed by
     * the export and by the mail-merge variables alike (Service\
     * ResponseColumns). Derived from three dependencies this controller
     * already holds rather than injected: it is a stateless reader over
     * them, and a thirteenth constructor argument in every composition
     * root would say nothing a reader does not already see here.
     */
    private ResponseColumns $responseColumns;

    public function __construct(
        protected Environment $twig,
        private ArticleService $articleService,
        private FormService $formService,
        private ResponseService $responseService,
        private ScoutYearService $scoutYearService,
        private JournalService $journalService,
        private ?ExpectedReceivableInterface $expectedReceivable = null,
        private ?HumanCheckService $humanCheck = null,
        // Optional-module dependency (ARCHITECTURE.md §7.5): null when
        // mass_mail is disabled, and the "Écrire aux répondants" button
        // then does not exist. Never an error — this module works exactly
        // as before without it, and it is the composition root, never this
        // controller, that decides whether mass_mail is on.
        private ?MassMailDraftInterface $massMailDraft = null,
        private string $baseUrl = '',
        // Finance again, and optional again: the one date that stops
        // somebody sending a reminder to people who have already paid.
        // Without it the « entrés sans paiement » warning still names the
        // consequence, it just cannot name the day.
        private ?StatementImportStatusInterface $statementStatus = null,
        // This module's own, and trailing-optional only so a caller that
        // never writes to anybody (the responses screen's read path) need
        // not build it.
        private ?TicketQrTokenService $ticketQrTokens = null,
        // Finance's accounts, for the beneficiary and the IBAN a payment
        // reminder names (issue #1630). Optional like the rest of finance.
        ?FinanceAccountInterface $financeAccount = null
    ) {
        $this->responseColumns = new ResponseColumns($expectedReceivable, $ticketQrTokens, $baseUrl, $financeAccount);
    }

    /**
     * The cross filter — the whole of IT-05's screen half.
     *
     * Two questions get asked the morning after, and neither can be
     * answered by the payment state or the ticket state alone. « Entré et
     * impayé » is the list somebody reads to know who to write to; « payé
     * et jamais venu » explains a discrepancy in the count.
     */
    /**
     * How many responses one page of the responses screen shows.
     *
     * The screen used to show every response there was, each one costing
     * its own query for its answers. Fifty is what the other listing
     * screens of this site use, and it keeps the query, the decryption
     * and the HTML all bounded by the same number.
     */
    private const RESPONSES_PER_PAGE = 50;

    /**
     * Where a submission leaves the response its confirmation page will
     * describe, for the length of one redirect (Post/Redirect/Get).
     *
     * Kept rather than consumed on read, so a refresh of the confirmation
     * page still shows the confirmation instead of dropping the visitor
     * back on the form — the whole point of the redirect.
     */
    private const CONFIRMATION_SESSION_KEY = 'news_form_confirmation';

    private const FILTER_ALL = 'all';
    private const FILTER_IN_UNPAID = 'in_unpaid';
    private const FILTER_PAID_ABSENT = 'paid_absent';

    /**
     * Who « Écrire aux répondants » is for — asked at the click, in the
     * short dialog the button opens (specifications.md §29.7).
     *
     * Two usages, both frequent and genuinely different: the practical
     * information before the event, and the payment reminder. Guessing
     * between them from the screen's own filter would be guessing.
     *
     * « Pas fini de payer » is deliberately NOT « rien payé »: a partial
     * payment is somebody who still owes, and folding them in with the
     * paid would quietly drop them from the list they belong on — the
     * same rule the screen's cross filter already applies.
     */
    private const AUDIENCE_ALL = 'all';
    private const AUDIENCE_UNPAID = 'unpaid';

    /**
     * POST /news/{id}/form/submit — in-controller: article visibility +
     * form access intersection (module spec §10). Renders the
     * confirmation page directly (module spec §11.10: a distinct page,
     * not a flash message).
     *
     * @param array<string, string> $params
     */
    public function submit(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/news/' . (int) ($params['id'] ?? 0))) !== null) {
            return $guard;
        }

        $article = $this->articleService->findById((int) $params['id']);
        if ($article === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        if (!$this->articleService->canView($article, $role)) {
            return $this->forbidden(self::ARTICLE_NOT_VISIBLE_MESSAGE, $request);
        }
        // Checked on its own rather than folded into the visibility gate:
        // canView() lets a manager read a draft, and this must refuse the
        // manager too.
        if (!$this->articleService->isLive($article)) {
            return $this->forbidden(self::NOT_LIVE_MESSAGE, $request);
        }
        // An imported article's form is history (D11): closed, and refused
        // here whatever its row says — Service\ResponseService refuses again.
        if ($article->isImported()) {
            return $this->forbidden(ArticleService::IMPORTED_FORM_MESSAGE, $request);
        }

        $form = $this->formService->findByArticleId($article->id);
        if ($form === null) {
            return new Response('Not Found', 404);
        }

        $fields = $this->formService->getFields($form->id);
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $accountId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        $memberYearId = $request->getBody('member_year_id') !== null && $request->getBody('member_year_id') !== ''
            ? (int) $request->getBody('member_year_id') : null;

        // Core\Security\HumanCheck: only applies to a non-identified
        // session (ARCHITECTURE.md §8 — an identified session's response
        // is never anonymous spam). A rejection re-renders the form with
        // a fresh challenge rather than a dead-end error page, same
        // pattern as the NewsException catch below — a legitimate slow
        // human never has to retype anything.
        //
        // An identified session still answers to a ceiling per account
        // (issue #1536): each response sends an acknowledgement to an address
        // it typed. Wide, so a parent answering for several children never
        // meets it.
        $humanCheckResult = $this->humanCheck?->verify(
            self::HUMAN_CHECK_FORM_KEY,
            AuthSession::isAuthenticated(),
            $request->getBodyAll(),
            (string) $request->getServer('REMOTE_ADDR', ''),
            sessionAccountId: $accountId,
            accountMaxPerHour: self::MAX_RESPONSES_PER_ACCOUNT_PER_HOUR
        );
        if ($humanCheckResult !== null && !$humanCheckResult->accepted) {
            return $this->rerenderFormWithError(
                $request,
                $article,
                $form,
                $fields,
                $email,
                $scoutYearId,
                $humanCheckResult->reason === HumanCheckService::ACCOUNT_RATE_LIMITED
                    ? 'Trop de réponses envoyées depuis votre compte cette dernière heure. '
                        . 'Merci de réessayer plus tard.'
                    : 'Une erreur est survenue. Veuillez réessayer.'
            );
        }

        try {
            $response = $this->responseService->submit(
                $article,
                $form,
                $fields,
                $accountId,
                $email,
                $scoutYearId,
                (string) $request->getBody('contact_email', ''),
                $this->extractAnswers($request, $fields),
                $memberYearId
            );
        } catch (NewsException $e) {
            return $this->rerenderFormWithError(
                $request,
                $article,
                $form,
                $fields,
                $email,
                $scoutYearId,
                $e->getMessage(),
                self::fieldErrors($e)
            );
        }

        $this->journalService->log(
            'news',
            'form_response_submitted',
            'info',
            "Réponse soumise pour l'article « {$article->title} »",
            ['article_id' => $article->id, 'form_id' => $form->id, 'response_id' => $response->id],
            $accountId
        );

        // Post/Redirect/Get. This used to RENDER the confirmation, so the
        // browser's address bar still held the POST: a refresh, a « back »
        // then « forward », or an application woken from the background
        // re-sent it — and nothing on the way in stopped the second one.
        // On a paying form that is a second response, a second receivable
        // and a second ticket.
        $this->rememberConfirmation($article->id, $response->id);

        return $this->redirect('/news/' . $article->id . '/form/confirmation');
    }

    /**
     * GET /news/{id}/form/confirmation — the page a submission lands on.
     *
     * The response it describes is named by the SESSION, never by the
     * URL: this route is `public`, and an id in the address would let
     * anybody read anybody's answers by counting. Nothing to show (a
     * direct visit, a refresh long after) simply goes back to the
     * article, which is where the form is.
     *
     * @param array<string, string> $params
     */
    public function confirmation(Request $request, array $params): Response
    {
        $article = $this->articleService->findById((int) $params['id']);
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        if ($article === null || $form === null) {
            return new Response('Not Found', 404);
        }

        $responseId = $this->rememberedConfirmation($article->id);
        $response = $responseId !== null ? $this->responseService->findById($responseId) : null;
        if ($response === null || $response->formId !== $form->id) {
            return $this->redirect('/news/' . $article->id);
        }

        $fields = $this->formService->getFields($form->id);
        $storedAnswers = $this->responseService->getAnswers($response->id);
        $total = $this->responseService->computeTotal($fields, $storedAnswers);
        $readableAnswers = $this->responseService->readableAnswers($fields, [$response->id => $storedAnswers]);

        return $this->render('@news/confirmation.html.twig', [
            'article' => $article,
            'breadcrumb_current' => $article->title,
            'response' => $response,
            'answers' => $this->answerLines($fields, $readableAnswers[$response->id]),
            'payment' => $this->responseService->buildPaymentSummary($form, $response, $total),
            'amount_owed_back' => $this->responseService->amountOwedBackCents($response),
            // Shown on their own when nothing is left to pay — the payment
            // card, with its QR, appears only for an amount still due.
            'amount_total' => $total,
            'amount_received' => $this->responseService->amountReceivedCents($response),
            'edit_url' => ($response->userAccountId !== null && $form->isOpen())
                ? '/news/' . $article->id . '/form/responses/' . $response->id . '/edit'
                : null,
        ]);
    }

    /**
     * The response a just-made submission left for its confirmation page,
     * kept in the session for the length of one redirect.
     *
     * **Through SessionStore, never `$_SESSION` directly**, and the
     * distinction is not style: `public/index.php` calls
     * `session_write_close()` early, before the database connection, so
     * that a slow request does not hold the session file's lock for its
     * whole duration (ARCHITECTURE.md §8.20). From then on
     * `session_status()` is `PHP_SESSION_NONE` for the rest of the
     * request while `$_SESSION` stays readable in memory — so a write
     * guarded on `PHP_SESSION_ACTIVE` never runs, and an unguarded one is
     * never persisted. Either way the confirmation page found nothing and
     * bounced the family back to the article, having taken their answer.
     *
     * The unit tests could not see it: they call this controller
     * directly, with a session nobody closed. The browser tier did, on
     * the first run — which is the division of labour docs/quality
     * -pipeline.md describes.
     */
    private function rememberConfirmation(int $articleId, int $responseId): void
    {
        $remembered = SessionStore::get(self::CONFIRMATION_SESSION_KEY, []);
        $remembered = is_array($remembered) ? $remembered : [];
        $remembered[$articleId] = $responseId;

        SessionStore::set(self::CONFIRMATION_SESSION_KEY, $remembered);
    }

    /** @see self::rememberConfirmation() */
    private function rememberedConfirmation(int $articleId): ?int
    {
        $remembered = SessionStore::get(self::CONFIRMATION_SESSION_KEY, []);
        $responseId = is_array($remembered) ? ($remembered[$articleId] ?? null) : null;

        return is_int($responseId) ? $responseId : null;
    }

    /**
     * GET /news/{id}/form/responses — in-controller: role vs response_role_min.
     *
     * @param array<string, string> $params
     */
    public function responses(Request $request, array $params): Response
    {
        $article = $this->articleService->findById((int) $params['id']);
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        if ($article === null || $form === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        if (!ArticleService::mayReadResponses($article, $form, $role)) {
            return $this->forbidden(self::RESPONSES_RESERVED_MESSAGE, $request);
        }

        $fields = $this->formService->getFields($form->id);
        $accountId = (int) AuthSession::getUserAccountId();

        // The rows WITHOUT their answers first: the filter and its
        // counters read the response and its payment, never the answers,
        // and the answers are the expensive half — one query and one
        // decryption per response.
        $allRows = array_map(function (FormResponse $response) use ($form, $role, $accountId) {
            return [
                'response' => $response,
                'answers' => [],
                'payment' => $this->buildReceivableStatus($response),
                'can_edit' => $this->responseService->canEditResponse($response, $form, $role, $accountId),
            ];
        }, $this->responseService->findByFormId($form->id));

        $filter = self::normalizeFilter((string) $request->getQuery('filter', self::FILTER_ALL));
        $filtered = self::applyFilter($allRows, $filter);

        // Paginated, because a unit party's form gathers hundreds of
        // responses and this page used to render every one of them, each
        // costing its own query. The answers are then read for the page
        // alone, in ONE query (Service\ResponseService::getAnswersFor()).
        $totalPages = max(1, (int) ceil(count($filtered) / self::RESPONSES_PER_PAGE));
        $page = max(1, min($totalPages, (int) $request->getQuery('page', 1)));
        $rows = array_slice($filtered, ($page - 1) * self::RESPONSES_PER_PAGE, self::RESPONSES_PER_PAGE);

        // Readable in the same batch: a « Membres » answer is Desk ids,
        // and the page names the members (ResponseService::readableAnswers()).
        $storedAnswers = $this->responseService->getAnswersFor(
            array_map(static fn (array $row): int => $row['response']->id, $rows)
        );
        $answersByResponse = $this->responseService->readableAnswers($fields, $storedAnswers);
        foreach ($rows as $index => $row) {
            $rows[$index]['answers'] = $this->answerLines(
                $fields,
                $answersByResponse[$row['response']->id] ?? []
            );
        }

        return $this->render('@news/responses.html.twig', [
            'article' => $article,
            'form' => $form,
            // A genuinely dynamic ancestor, so a controller trail rather
            // than the route's static `breadcrumb.ancestors`: these are
            // the responses to THIS article's form, and the article is
            // where the reader came from. Its own route is `public`, so
            // the step survives for every role that reaches this page —
            // which the management list, `chief`, would not have done for
            // the intendants this page is open to.
            'breadcrumb_trail' => [
                ['label' => $article->title, 'url' => '/news/' . $article->id],
            ],
            'fields' => $fields,
            'rows' => $rows,
            'page' => $page,
            'total_pages' => $totalPages,
            // What the export and « Écrire » cover: the whole filter, not
            // the page on screen. The two were the same number until this
            // screen was paginated, and telling a chief they are writing
            // to fifty people when they are writing to three hundred is
            // the kind of difference that only shows after the send.
            'filtered_count' => count($filtered),
            // Over the whole filter too, never the page's rows.
            'totals' => $this->totalsOf($fields, $filtered),
            // The ticket column and the cross filter only mean anything
            // on a form that delivers a ticket; on one that does not,
            // this screen is exactly what it was.
            'issues_ticket' => $form->issuesTicket,
            'filter' => $filter,
            'filter_counts' => [
                self::FILTER_ALL => count($allRows),
                self::FILTER_IN_UNPAID => count(self::applyFilter($allRows, self::FILTER_IN_UNPAID)),
                self::FILTER_PAID_ABSENT => count(self::applyFilter($allRows, self::FILTER_PAID_ABSENT)),
            ],
            // Named on the « entrés sans paiement » list, because that
            // list contains, alongside the real ones, everybody who paid
            // after the last statement was imported. Without this
            // caption somebody sends them a reminder.
            'last_statement_imported_at' => $form->financeAccountId !== null
                ? $this->statementStatus?->lastStatementImportedAt($form->financeAccountId)
                : null,
            'finance_available' => $this->expectedReceivable !== null,
            // A superadmin only, on any form but one of the former site's
            // (issue #2201); ManualResponseController refuses the others.
            'can_add_manually' => $role->hasAccess(Role::SUPERADMIN) && !$article->isImported()
                && $this->articleService->isLive($article),
            // The nav rail's last tab, pushed to the far end because it
            // leaves the module — null hides it (FormService::
            // receivablesLinkFor()). It used to be a button in this
            // page's own action row, which is where it made the row
            // overflow on a 375-pixel screen.
            'finance_link' => $this->formService->receivablesLinkFor(
                $form,
                $this->expectedReceivable !== null,
                $role
            ),
            // Presentation only, and both halves matter: the mail merge
            // does not exist below `chief`, and it does not exist at all
            // when mass_mail is disabled. Hiding the button is a courtesy —
            // the route's own `chief` floor and mass_mail's own rules are
            // what actually refuse the request (SECURITY.md §3).
            'mail_draft_available' => $this->massMailDraft !== null && $role->hasAccess(Role::CHIEF),
            // The audience dialog only has something to ask when the form
            // expects money. Without that, « tous les répondants » is the
            // only answer there is, and a dialog offering one option is a
            // click that decides nothing.
            'mail_draft_asks_audience' => $this->responseColumns->hasPayment($fields),
            'mail_draft_unpaid_count' => count(self::applyAudience($rows, self::AUDIENCE_UNPAID)),
            'csrf_token' => CsrfGuard::generateToken(),
        ]);
    }

    /**
     * The « Total » row of the responses page (issue #2247): every number
     * field, and the two money columns where the screen shows them, over
     * the responses of the active filter. Null when the table has nothing
     * to add up.
     *
     * The money is summed in cents from the very figures the rows print; a
     * response without a receivable adds nothing.
     *
     * @param FormField[] $fields
     * @param array<
     *     int,
     *     array{response: FormResponse, payment: ?array{amount_due: int, amount_received: int, status: string}}
     * > $rows
     * @return array{fields: array<int, string>, amount_due: int, amount_received: int}|null
     */
    private function totalsOf(array $fields, array $rows): ?array
    {
        $numbers = $this->responseService->numberTotals(
            $fields,
            array_map(static fn (array $row): int => $row['response']->id, $rows)
        );
        if ($numbers === [] && $this->expectedReceivable === null) {
            return null;
        }

        $payments = array_filter(array_column($rows, 'payment'));

        return [
            'fields' => array_map(ResponseColumns::quantity(...), $numbers),
            'amount_due' => array_sum(array_column($payments, 'amount_due')),
            'amount_received' => array_sum(array_column($payments, 'amount_received')),
        ];
    }

    /**
     * The rows the filter is applied to, carrying only what it reads —
     * the response and its payment state. The screen builds a richer row
     * on top of the same set; the export and the mail draft need no more
     * than this.
     *
     * @return array<
     *     int,
     *     array{response: FormResponse, payment: ?array{amount_due: int, amount_received: int, status: string}}
     * >
     */
    private function filterableRows(NewsForm $form): array
    {
        return array_map(
            fn (FormResponse $response) => [
                'response' => $response,
                'payment' => $this->buildReceivableStatus($response),
            ],
            $this->responseService->findByFormId($form->id)
        );
    }

    private static function normalizeFilter(string $filter): string
    {
        return in_array($filter, [self::FILTER_ALL, self::FILTER_IN_UNPAID, self::FILTER_PAID_ABSENT], true)
            ? $filter
            : self::FILTER_ALL;
    }

    /**
     * The cross of the two states, and the one place it is written.
     *
     * The screen, the export and the mail draft all read the same filter
     * from the same query parameter, so what a chief sees, downloads and
     * writes to cannot describe three different sets of people.
     *
     * « Impayé » is deliberately « not fully paid » — a partial payment
     * is somebody who still owes, and folding it in with « payé » would
     * quietly drop them from the list they belong on.
     *
     * @template TRow of array{
     *     response: FormResponse,
     *     payment: ?array{amount_due: int, amount_received: int, status: string}
     * }
     * @param array<int, TRow> $rows
     * @return array<int, TRow>
     */
    private static function applyFilter(array $rows, string $filter): array
    {
        if ($filter === self::FILTER_ALL) {
            return $rows;
        }

        return array_values(array_filter($rows, static function (array $row) use ($filter): bool {
            $used = $row['response']->isTicketUsed();
            $paid = ($row['payment']['status'] ?? null) === 'paid';

            return $filter === self::FILTER_IN_UNPAID ? ($used && !$paid) : ($paid && !$used);
        }));
    }

    /**
     * The audience « Écrire aux répondants » was asked for, applied to
     * the rows the screen's own filter already selected.
     *
     * Built HERE, on the news side, and never named in
     * `MassMailDraftInterface`: the mail-merge contract says nothing
     * about a form, an article or a payment, which is exactly what keeps
     * it reusable by the next module. mass_mail receives a list of
     * people and their values, as it always did.
     *
     * @template TRow of array{
     *     response: FormResponse,
     *     payment: ?array{amount_due: int, amount_received: int, status: string}
     * }
     * @param array<int, TRow> $rows
     * @return array<int, TRow>
     */
    private static function applyAudience(array $rows, string $audience): array
    {
        if ($audience !== self::AUDIENCE_UNPAID) {
            return $rows;
        }

        // Only what is still owed (issue #1630): a receivable that exists
        // and still expects money. A response without one — a free option
        // — or one paid or waived would receive a payment reminder with
        // empty values and a QR answering 404.
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['payment'] !== null
                && in_array($row['payment']['status'], ['unpaid', 'partial'], true)
                && $row['payment']['amount_due'] > 0
        ));
    }

    /**
     * POST /news/{id}/form/responses/mail-draft — hands the respondents to
     * the mail-merge composer as a ready-made draft, and redirects there.
     *
     * The four manual steps this replaces were: export to Excel, open the
     * mail merge, re-import the file just downloaded as an audience,
     * start writing.
     *
     * **The role gap is real and is checked here, twice.** This page is
     * `role_min: intendant`; the mail merge is `chief`. The route below
     * therefore declares `chief` — the guard is the boundary — and the
     * button is hidden below that, which is presentation only. mass_mail
     * then re-checks its own rules a third time (which section may send,
     * which lists may be targeted): a hidden button is not a boundary
     * (SECURITY.md §3), and neither is a route's floor on its own.
     *
     * Nothing is sent. The user lands in the ordinary composition screen
     * with an empty body.
     *
     * @param array<string, string> $params
     */
    public function createMailDraft(Request $request, array $params): Response
    {
        $articleId = (int) ($params['id'] ?? 0);
        if (($guard = $this->guardCsrf($request, '/news/' . $articleId . '/form/responses')) !== null) {
            return $guard;
        }

        $article = $this->articleService->findById($articleId);
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        if ($article === null || $form === null) {
            return new Response('Not Found', 404);
        }

        // Disabled module: the feature is not offered, which is a 404 and
        // not an error page — the route exists only because manifests are
        // static, and there is nothing here to reach.
        if ($this->massMailDraft === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        if (!ArticleService::mayReadResponses($article, $form, $role)) {
            return $this->forbidden(self::RESPONSES_RESERVED_MESSAGE, $request);
        }

        $fields = $this->formService->getFields($form->id);
        // Two selections, and they are not the same question. The screen's
        // filter is what the chief is looking at; the audience is what the
        // dialog asked at the click. A chief who filtered to « payé,
        // jamais venu » and pressed « Écrire » means those people, and may
        // then narrow them to the ones who still owe.
        $audience = (string) $request->getBody('audience', self::AUDIENCE_ALL) === self::AUDIENCE_UNPAID
            ? self::AUDIENCE_UNPAID
            : self::AUDIENCE_ALL;
        $responses = array_map(
            static fn (array $row) => $row['response'],
            self::applyAudience(
                self::applyFilter(
                    $this->filterableRows($form),
                    self::normalizeFilter((string) $request->getBody('filter', self::FILTER_ALL))
                ),
                $audience
            )
        );

        // The draft follows the audience (issue #1630): those who still
        // owe get a payment reminder, everybody else what they always got.
        $reminder = $audience === self::AUDIENCE_UNPAID && $this->responseColumns->hasPayment($fields);
        $title = ($reminder ? 'Rappel de paiement — ' : 'Réponses — ') . $article->title;

        try {
            $url = $this->massMailDraft->createMergeDraft(
                $title,
                $title,
                $this->mergeColumnLabels($fields, $form),
                $this->responseMergeRows($fields, $responses, $form),
                AuthSession::getRole(),
                AuthSession::getEmail() ?? '',
                (int) AuthSession::getUserAccountId(),
                $reminder ? self::paymentReminderDraftBody($article->title) : $this->ticketDraftBody($form)
            );
        } catch (\Throwable $e) {
            // A refusal the mass-mail module meant for the screen says so
            // itself (UserFacingException) and passes as written; anything
            // else — a SQL error naming a table — becomes our sentence. The
            // real cause goes to the journal as its class only: a message
            // may carry personal data (AGENTS.md).
            if (!$e instanceof UserFacingException) {
                try {
                    $this->journalService->log(
                        'news',
                        'mail_draft_failed',
                        'warning',
                        "Le brouillon de courrier des réponses n'a pas pu être créé.",
                        ['article_id' => $article->id, 'error' => $e::class],
                        (int) AuthSession::getUserAccountId()
                    );
                } catch (\Throwable) {
                    // The journal shares the connection that just failed: the
                    // chief still gets the recovery message below.
                }
            }
            $message = UserFacingMessage::from(
                $e,
                "Le brouillon de courrier n'a pas pu être créé. Réessayez dans un instant."
            );
            FlashMessage::set('error', $message);
            return $this->redirect('/news/' . $article->id . '/form/responses');
        }

        $this->journalService->log(
            'news',
            'form_responses_mail_draft',
            'info',
            "Brouillon d'e-mail créé vers les répondants de l'article « {$article->title} »",
            [
                'article_id' => $article->id,
                'form_id' => $form->id,
                'response_count' => count($responses),
                'audience' => $audience
            ],
            (int) AuthSession::getUserAccountId()
        );

        return $this->redirect($url);
    }

    /**
     * The audience's column headers — the SAME list, in the same order,
     * that the XLSX export writes (Service\ResponseColumns).
     *
     * The two surfaces used to build their own, and the docblock here
     * claimed they could not disagree while they already did: the export
     * carried the four payment columns and the variables did not. One
     * list, one place to add the next column.
     *
     * @param FormField[] $fields
     * @return string[]
     */
    private function mergeColumnLabels(array $fields, NewsForm $form): array
    {
        return array_map(
            static fn(ResponseColumn $column): string => $column->label,
            $this->responseColumns->forForm($fields, $form)
        );
    }

    /**
     * The starting body of a payment reminder, for « ceux qui n'ont pas
     * payé » (issue #1630), in the shape issue #1765 set for every payment
     * e-mail: what the payment is for, then everything needed to pay in
     * text — amount, beneficiary, IBAN, communication — then a plain link
     * to the page with the QR. **No QR image**: in a bulk mailing it is the
     * strongest « quishing » signal a filter knows, and it cannot be
     * scanned on the phone the e-mail is read on. Never a link alone
     * either — that is the shape of phishing itself.
     *
     * **Payment only.** Never the ticket block, even on a form that
     * delivers tickets: the ticket went out with the confirmation. The
     * text is a starting point the staff can change.
     */
    public static function paymentReminderDraftBody(string $eventTitle): string
    {
        $remaining = '{{' . ResponseColumns::AMOUNT_REMAINING . '}}';

        return '<p>Bonjour,</p>'
            . '<p>Pour finaliser votre inscription à '
            . htmlspecialchars($eventTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . ', il reste ' . $remaining . ' à régler.</p>'
            . '<p>Bénéficiaire : {{' . ResponseColumns::BENEFICIARY . '}}<br>'
            . 'IBAN : {{' . ResponseColumns::IBAN . '}}<br>'
            . 'Communication : {{' . ResponseColumns::STRUCTURED_COMMUNICATION . '}}<br>'
            . 'Montant : ' . $remaining . '</p>'
            . '<p><strong>Un virement par réservation, s\'il vous plaît</strong>, avec cette communication : '
            . "c'est ce qui nous permet d'identifier chaque paiement à son arrivée.</p>"
            . '<p><a href="{{' . ResponseColumns::PAYMENT_LINK . '}}">Voir le QR code et l\'état du paiement</a></p>'
            . '<p>Merci !</p>';
    }

    /**
     * The ticket block's starting body, or null — the composer opens empty
     * for a form that delivers no ticket, exactly as it always has.
     *
     * **A starting block, not a written message.** The rest is still the
     * staff's to write, and this block can be deleted; what it exists for
     * is the QR, which a chief cannot insert by hand — the composer's own
     * image button takes a URL, and this one is a merge variable that
     * only resolves per recipient.
     *
     * Wrapped in a section (`{{#…}} … {{/…}}`, mass_mail's MergeRenderer)
     * so a response that has no reference yet — one recorded before the
     * switch was raised and not yet backfilled — receives the message
     * without an empty frame and a blank reference.
     */
    private function ticketDraftBody(NewsForm $form): ?string
    {
        if (!$form->issuesTicket) {
            return null;
        }

        $reference = '{{' . ResponseColumns::TICKET_REFERENCE . '}}';
        $qr = '{{' . ResponseColumns::TICKET_QR . '}}';

        return '{{#' . ResponseColumns::TICKET_REFERENCE . '}}'
            . '<p>Voici votre billet, à présenter à l\'entrée :</p>'
            . '<p><strong>' . $reference . '</strong></p>'
            . '<p><img src="' . $qr . '" alt="QR du billet" width="200" height="200"></p>'
            . '<p>Si l\'image ne s\'affiche pas, la référence ci-dessus suffit : nous pouvons la saisir à la main.</p>'
            . '{{/' . ResponseColumns::TICKET_REFERENCE . '}}';
    }

    /**
     * One row per response, keyed by the headers above and valued by the
     * same reader the export uses — so « Statut paiement » says « Payé »
     * on both, and a switch says « Oui », and neither surface can grow a
     * value the other does not have.
     *
     * @param FormField[] $fields
     * @param FormResponse[] $responses
     * @return list<array{email: string, values: array<string, string>}>
     */
    private function responseMergeRows(array $fields, array $responses, NewsForm $form): array
    {
        $columns = $this->responseColumns->forForm($fields, $form);

        $answersByResponse = $this->readableAnswersFor($fields, $responses);

        $rows = [];
        foreach ($responses as $response) {
            $answers = $answersByResponse[$response->id] ?? [];
            $values = [];
            foreach ($columns as $column) {
                $values[$column->label] = $this->responseColumns->valueFor($column, $response, $answers);
            }

            $rows[] = ['email' => (string) $response->contactEmail, 'values' => $values];
        }

        return $rows;
    }

    /**
     * GET /news/{id}/form/responses/export — XLSX (module spec §9).
     *
     * @param array<string, string> $params
     */
    public function exportResponses(Request $request, array $params): Response
    {
        $article = $this->articleService->findById((int) $params['id']);
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        if ($article === null || $form === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        if (!ArticleService::mayReadResponses($article, $form, $role)) {
            return $this->forbidden(self::RESPONSES_RESERVED_MESSAGE, $request);
        }

        $fields = $this->formService->getFields($form->id);
        // The same filter the screen is showing — « dans l'ordre affiché,
        // filtre compris ». A download that quietly held more people than
        // the list above it would be worse than no filter at all.
        $responses = array_map(
            static fn (array $row) => $row['response'],
            self::applyFilter(
                $this->filterableRows($form),
                self::normalizeFilter((string) $request->getQuery('filter', self::FILTER_ALL))
            )
        );
        $xlsx = $this->buildXlsx($fields, $responses, $form);

        $this->journalService->log(
            'news',
            'form_responses_exported',
            'info',
            "Export des réponses de l'article « {$article->title} »",
            ['article_id' => $article->id, 'form_id' => $form->id, 'response_count' => count($responses)],
            (int) AuthSession::getUserAccountId()
        );

        return \Core\Http\SpreadsheetResponse::download($xlsx, 'reponses-' . $article->id . '.xlsx');
    }

    /**
     * GET /news/{id}/form/responses/{response_id}/edit — in-controller
     * access check (module spec §11.9).
     *
     * @param array<string, string> $params
     */
    public function editResponse(Request $request, array $params): Response
    {
        [$article, $form, $response, $error] = $this->loadResponseContext($params);
        if ($error !== null) {
            return $error;
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = AuthSession::getUserAccountId();
        if (!$this->responseService->canEditResponse($response, $form, $role, $accountId)) {
            // 404, never 403 — the same answer loadResponseContext() gives
            // for a response that is not this article's. These routes are
            // `public`, so two different answers let anyone count the
            // responses each form received and learn which id belongs to
            // which article, including articles whose page they may not
            // open. Core\Http\Controller\AuditController::page() states
            // the rule; RentalManagementController says "404, never 403"
            // in as many words.
            return new Response('Not Found', 404);
        }

        $fields = $this->formService->getFields($form->id);
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $memberOptions = $form->access === NewsForm::ACCESS_IDENTIFIED
            ? $this->responseService->resolveMemberOptions(AuthSession::getEmail(), $scoutYearId)
            : [];
        $existingAnswers = $this->responseService->getAnswers($response->id);

        return $this->render('@news/response_edit.html.twig', [
            'article' => $article,
            'form' => $form,
            'response' => $response,
            'fields' => $this->fieldsForTemplate($fields, $memberOptions, $response->id, $existingAnswers),
            'existing_answers' => $this->responseService->formValues($fields, $existingAnswers, $memberOptions),
            'member_options' => $memberOptions,
            'csrf_token' => CsrfGuard::generateToken(),
        ]);
    }

    /**
     * POST /news/{id}/form/responses/{response_id}/edit
     *
     * @param array<string, string> $params
     */
    public function updateResponse(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf(
            $request,
            '/news/' . (int) ($params['id'] ?? 0) . '/form/responses/' . (int) ($params['response_id'] ?? 0) . '/edit'
        )) !== null) {
            return $guard;
        }

        [$article, $form, $response, $error] = $this->loadResponseContext($params);
        if ($error !== null) {
            return $error;
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = AuthSession::getUserAccountId();
        if (!$this->responseService->canEditResponse($response, $form, $role, $accountId)) {
            // 404, never 403 — see editResponse() above.
            return new Response('Not Found', 404);
        }

        $fields = $this->formService->getFields($form->id);
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];

        // The ceiling per account of a submission (issue #1536) applies to
        // an edit as well (issue #1914): it can send a confirmation to the
        // address it carries. Counted only for somebody allowed to edit.
        $humanCheckResult = $this->humanCheck?->verify(
            self::HUMAN_CHECK_EDIT_FORM_KEY,
            true,
            $request->getBodyAll(),
            (string) $request->getServer('REMOTE_ADDR', ''),
            sessionAccountId: $accountId,
            accountMaxPerHour: self::MAX_RESPONSES_PER_ACCOUNT_PER_HOUR
        );
        if ($humanCheckResult !== null && !$humanCheckResult->accepted) {
            return $this->renderResponseEditError(
                $request,
                $article,
                $form,
                $response,
                $fields,
                $scoutYearId,
                'Trop de modifications envoyées depuis votre compte cette dernière heure. '
                    . 'Merci de réessayer plus tard.',
                []
            );
        }

        try {
            $this->responseService->update(
                $response,
                $form,
                $fields,
                (string) $request->getBody('contact_email', ''),
                $this->extractAnswers($request, $fields),
                AuthSession::getEmail(),
                $scoutYearId,
                $article
            );
        } catch (NewsException $e) {
            return $this->renderResponseEditError(
                $request,
                $article,
                $form,
                $response,
                $fields,
                $scoutYearId,
                $e->getMessage(),
                self::fieldErrors($e)
            );
        }

        $this->journalService->log(
            'news',
            'form_response_updated',
            'info',
            "Réponse modifiée pour l'article « {$article->title} »",
            ['article_id' => $article->id, 'form_id' => $form->id, 'response_id' => $response->id],
            $accountId
        );

        // The respondent editing their own response lands on the
        // confirmation page, as after a submission: the edit may have moved
        // what is owed (issue #1525), and that page shows what is left to
        // pay — or what the unit owes back — with the communication and the
        // QR. A member of staff correcting somebody else's response goes
        // back to the responses list instead: that page is the family's,
        // and remembering a foreign response in the staff member's session
        // would overwrite their own confirmation.
        if ($accountId !== null && $response->userAccountId === $accountId) {
            $this->rememberConfirmation($article->id, $response->id);

            return $this->redirect('/news/' . $article->id . '/form/confirmation');
        }

        FlashMessage::set('success', 'La réponse a été modifiée.');

        return $this->redirect('/news/' . $article->id . '/form/responses');
    }

    /**
     * The edit page again, with a refusal and what was just posted (a
     * refused edit costs nothing to retype, issue #1486).
     *
     * @param FormField[] $fields
     * @param array<int, string> $fieldErrors field id => the sentence shown next to it
     */
    private function renderResponseEditError(
        Request $request,
        Article $article,
        NewsForm $form,
        FormResponse $response,
        array $fields,
        int $scoutYearId,
        string $message,
        array $fieldErrors
    ): Response {
        $memberOptions = $form->access === NewsForm::ACCESS_IDENTIFIED
            ? $this->responseService->resolveMemberOptions(AuthSession::getEmail(), $scoutYearId)
            : [];
        $existingAnswers = $this->responseService->getAnswers($response->id);

        return $this->render('@news/response_edit.html.twig', [
            'article' => $article,
            'form' => $form,
            'response' => $response,
            // The stored answers still decide which members stay
            // offered; the VALUES shown are what was just posted, so a
            // refused edit costs nothing to retype (issue #1486) — the
            // same contract as rerenderFormWithError().
            'fields' => $this->fieldsForTemplate($fields, $memberOptions, $response->id, $existingAnswers),
            'existing_answers' => $this->extractAnswers($request, $fields),
            'contact_email_value' => (string) $request->getBody('contact_email', ''),
            'member_options' => $memberOptions,
            'submit_error' => $message,
            'field_errors' => $fieldErrors,
            'csrf_token' => CsrfGuard::generateToken(),
        ])->setStatusCode(422);
    }

    /**
     * PATCH /news/{id}/form/fields/reorder
     *
     * @param array<string, string> $params
     */
    public function reorderFields(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $article = $this->articleService->findById((int) $params['id']);
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        if ($article === null || $form === null) {
            return $this->json(['success' => false, 'error' => 'Introuvable.'], 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = (int) AuthSession::getUserAccountId();
        if (!$this->articleService->canEdit($article, $role, $accountId)) {
            return $this->json(['success' => false, 'error' => 'Accès refusé.'], 403);
        }
        if ($article->isImported()) {
            return $this->json(['success' => false, 'error' => ArticleService::IMPORTED_READ_ONLY_MESSAGE], 409);
        }

        $ids = IntegerInput::idList($data['ids'] ?? []);
        if ($ids === null) {
            return $this->json(['success' => false, 'error' => 'Identifiant invalide.'], 400);
        }

        try {
            $this->formService->reorderFields($form->id, $ids);
        } catch (NewsException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true]);
    }

    /**
     * Re-renders the submission form with an error message and a fresh
     * Core\Security\HumanCheck challenge — shared by the human-check
     * rejection path and the NewsException catch in submit(). Never a
     * dead-end error page: every field is prefilled with the values the
     * visitor just posted (checkbox arrays included), along with their
     * contact email and member selection — nothing to retype, same
     * value-injection contract as response_edit.html.twig.
     *
     * @param FormField[] $fields
     * @param array<int, string> $fieldErrors field id => the sentence shown next to it
     */
    private function rerenderFormWithError(
        Request $request,
        Article $article,
        NewsForm $form,
        array $fields,
        ?string $email,
        int $scoutYearId,
        string $errorMessage,
        array $fieldErrors = []
    ): Response
    {
        $memberOptions = $form->access === NewsForm::ACCESS_IDENTIFIED
            ? $this->responseService->resolveMemberOptions($email, $scoutYearId)
            : [];

        return $this->render('@news/detail.html.twig', [
            'article' => $article,
            'breadcrumb_current' => $article->title,
            // Only an online article takes a submission at all (submit()).
            'is_live' => true,
            'form' => $form,
            'fields' => $this->fieldsForTemplate($fields, $memberOptions),
            'has_real_input' => (bool) array_filter($fields, fn(FormField $f) => !$f->isNonInput()),
            'form_availability' => $form->availability(),
            'already_responded' => false,
            'requires_login' => false,
            'requires_member_selector' => $form->responseLimit === NewsForm::RESPONSE_LIMIT_ONE_PER_MEMBER,
            'payment_available' => false,
            'contact_email_default' => (string) $request->getBody('contact_email', $email ?? ''),
            'submitted_answers' => $this->extractAnswers($request, $fields),
            'member_year_id_selected' => (string) $request->getBody('member_year_id', ''),
            'member_options' => $memberOptions,
            'submit_error' => $errorMessage,
            'field_errors' => $fieldErrors,
            'csrf_token' => CsrfGuard::generateToken(),
            'human_check' => $this->humanCheck !== null && !AuthSession::isAuthenticated()
                ? $this->humanCheck->generateChallenge(self::HUMAN_CHECK_FORM_KEY)
                : null,
        ])->setStatusCode(422);
    }

    /**
     * The refusal's sentence keyed by the field it is about, when it is
     * about one — what puts it next to that field (issue #1486). Empty for a
     * refusal of the whole form, which is shown above it only.
     *
     * @return array<int, string>
     */
    private static function fieldErrors(NewsException $e): array
    {
        return $e instanceof FieldAnswerException ? [$e->fieldId => $e->getMessage()] : [];
    }

    /**
     * @param array<string, string> $params
     * @return array{0: ?\Modules\News\Repository\Article, 1: ?NewsForm, 2: ?FormResponse, 3: ?Response}
     */
    private function loadResponseContext(array $params): array
    {
        $article = $this->articleService->findById((int) $params['id']);
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        $response = $form !== null ? $this->responseService->findById((int) $params['response_id']) : null;

        if ($article === null || $form === null || $response === null || $response->formId !== $form->id) {
            return [null, null, null, new Response('Not Found', 404)];
        }

        // Editing a response is answering the form again: refused while the
        // article is not online (issue #845), with the same 404 as above —
        // these routes are public, and a different answer would tell anyone
        // which articles exist unpublished.
        if (!$this->articleService->isLive($article)) {
            return [null, null, null, new Response('Not Found', 404)];
        }

        // An imported form took no response here and none was imported
        // (D11); should a row exist all the same, it is not edited. The same
        // 404, for the same reason as above.
        if ($article->isImported()) {
            return [null, null, null, new Response('Not Found', 404)];
        }

        return [$article, $form, $response, null];
    }

    /**
     * @param FormField[] $fields
     * @return array<int, string|string[]>
     */
    private function extractAnswers(Request $request, array $fields): array
    {
        $answers = [];
        foreach ($fields as $field) {
            if ($field->isNonInput()) {
                continue;
            }
            $answers[$field->id] = $request->getBody(
                'field_' . $field->id,
                $field->fieldType === FormField::TYPE_CHECKBOX ? [] : ''
            );
        }
        return $answers;
    }

    /**
     * @param FormField[] $fields
     * @param array<int, \Modules\News\Service\MemberOption> $memberOptions
     * @param array<int, string> $storedAnswers the answers being edited, whose
     *        members stay offered even when this account can no longer name them
     * @return array<int, array<string, mixed>>
     */
    private function fieldsForTemplate(
        array $fields,
        array $memberOptions,
        ?int $excludeResponseId = null,
        array $storedAnswers = []
    ): array {
        return array_map(function (FormField $field) use ($memberOptions, $excludeResponseId, $storedAnswers) {
            return [
                'field' => $field,
                'options' => $this->responseService->optionsFor(
                    $field,
                    $memberOptions,
                    $storedAnswers[$field->id] ?? null
                ),
                'remaining_capacity' => $this->responseService->remainingCapacity($field, $excludeResponseId),
            ];
        }, $fields);
    }

    /**
     * Every response's answers, readable (ResponseService::readableAnswers()),
     * read and resolved in one batch for the export and the mail merge.
     *
     * @param FormField[] $fields
     * @param FormResponse[] $responses
     * @return array<int, array<int, string>> response id => field id => answer
     */
    private function readableAnswersFor(array $fields, array $responses): array
    {
        return $this->responseService->readableAnswers(
            $fields,
            $this->responseService->getAnswersFor(array_map(static fn(FormResponse $r): int => $r->id, $responses))
        );
    }

    /**
     * @param FormField[] $fields
     * @param array<int, string> $answers readable answers (ResponseService::readableAnswers())
     * @return array<int, array{label: ?string, value: string}>
     */
    private function answerLines(array $fields, array $answers): array
    {
        $lines = [];
        foreach ($fields as $field) {
            if ($field->isNonInput()) {
                continue;
            }
            // Always one entry per field (even if this response predates
            // the field, e.g. it was added to the form after this
            // response was submitted) so the responses table's columns
            // never shift out of alignment row to row.
            $value = $answers[$field->id] ?? '';
            if ($field->fieldType === FormField::TYPE_SWITCH) {
                $value = $value === '1' ? 'Oui' : 'Non';
            }
            $lines[] = ['label' => $field->label, 'value' => $value];
        }
        return $lines;
    }

    /**
     * @return array{amount_due: int, amount_received: int, status: string}|null
     */
    private function buildReceivableStatus(FormResponse $response): ?array
    {
        return $this->responseColumns->paymentOf($response);
    }

    /**
     * The responses as a spreadsheet, from the same column definition
     * the merge variables read (Service\ResponseColumns).
     *
     * Two cells are not text, and that is the whole of what this method
     * knows beyond the definition: « Montant attendu » is a live formula
     * so a treasurer sees how it is built and can adjust it, and
     * « Montant reçu » a real number so a column of them can be summed.
     *
     * Everything else is explicitly string-typed. Without that,
     * PhpSpreadsheet's DefaultValueBinder promotes a value beginning with
     * '=' (or +, -, @) to a live formula — and form answers are submitted
     * by anyone (POST /news/{id}/form/submit is public), so a crafted
     * answer like =HYPERLINK(...) would execute in the staff member's
     * spreadsheet when they open the export: the CSV/XLSX
     * formula-injection class. Same treatment Core\Member\Export\
     * MemberExportService already applies throughout.
     *
     * @param FormField[] $fields
     * @param FormResponse[] $responses
     */
    private function buildXlsx(array $fields, array $responses, NewsForm $form): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $columns = $this->responseColumns->forForm($fields, $form);
        $pricedFields = array_values(array_filter($fields, fn(FormField $f) => $f->isPriced()));

        /** @var array<int, string> $fieldColumnLetters field id => spreadsheet column letter */
        $fieldColumnLetters = [];
        foreach ($columns as $index => $column) {
            $sheet->setCellValueExplicit([$index + 1, 1], $column->label, DataType::TYPE_STRING);
            if ($column->fieldId !== null) {
                $fieldColumnLetters[$column->fieldId] = Coordinate::stringFromColumnIndex($index + 1);
            }
        }

        $answersByResponse = $this->readableAnswersFor($fields, $responses);

        $rowNum = 2;
        foreach ($responses as $response) {
            $answers = $answersByResponse[$response->id] ?? [];
            $payment = $this->responseColumns->paymentOf($response);

            foreach ($columns as $index => $column) {
                $cell = [$index + 1, $rowNum];
                if ($column->kind === ResponseColumn::KIND_AMOUNT_DUE) {
                    $sheet->setCellValue($cell, self::amountDueFormula($pricedFields, $fieldColumnLetters, $rowNum));
                    continue;
                }
                if ($column->kind === ResponseColumn::KIND_AMOUNT_RECEIVED) {
                    $sheet->setCellValue($cell, $payment !== null ? $payment['amount_received'] / 100 : 0);
                    continue;
                }
                $sheet->setCellValueExplicit(
                    $cell,
                    $this->responseColumns->valueFor($column, $response, $answers),
                    DataType::TYPE_STRING
                );
            }

            $rowNum++;
        }

        return $spreadsheet;
    }

    /**
     * « quantité × prix unitaire », summed over every priced field, as a
     * formula pointing at this row's own cells.
     *
     * @param FormField[] $pricedFields
     * @param array<int, string> $fieldColumnLetters
     */
    private static function amountDueFormula(array $pricedFields, array $fieldColumnLetters, int $rowNum): string
    {
        $parts = [];
        foreach ($pricedFields as $priced) {
            $letter = $fieldColumnLetters[$priced->id] ?? null;
            if ($letter !== null) {
                $parts[] = $letter . $rowNum . '*' . $priced->pricePerUnit;
            }
        }

        return $parts === [] ? '0' : '=' . implode('+', $parts);
    }

}
