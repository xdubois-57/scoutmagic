<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Controller;

use Core\Config\ScoutYearService;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\Role;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Core\Service\IntegerInput;
use Core\View\DateFilterExtension;
use Core\View\SearchPickerResult;
use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\ImposedCommunication;
use Modules\Finance\Api\ImposedCommunicationInterface;
use Modules\News\Repository\Article;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormResponse;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ArticleService;
use Modules\News\Service\CommunicationRefusedException;
use Modules\News\Service\FieldAnswerException;
use Modules\News\Service\FormService;
use Modules\News\Service\ManualResponse;
use Modules\News\Service\NewsException;
use Modules\News\Service\ResponseService;
use Twig\Environment;

/**
 * « Ajouter une réponse » — a superadmin enters a response in somebody's
 * name, from the responses page (issue #2201). A door of its own rather
 * than a mode of FormController::submit(): nothing posted to the public
 * form can reach it.
 *
 * Superadmin on every route (D1), said by the manifest's `role_min` and
 * said again here: the check of a communication reads the movements of
 * every account, and the account search every account's name.
 */
class ManualResponseController extends AbstractController
{
    private const RESERVED_MESSAGE = 'Ajouter une réponse est réservé au superadministrateur.';
    private const NOT_LIVE = 'Cette actualité n\'est pas en ligne : publiez-la avant d\'ajouter une réponse.';
    private const NO_PAYMENT = 'Ce formulaire n\'attend aucun paiement.';

    private const SEARCH_MIN_LENGTH = 2;
    private const SEARCH_LIMIT = 10;

    public function __construct(
        protected Environment $twig,
        private ArticleService $articleService,
        private FormService $formService,
        private ResponseService $responseService,
        private ScoutYearService $scoutYearService,
        private UserAccountRepository $accounts,
        private JournalService $journalService,
        // Finance, optional as everywhere in this module: without it no
        // form asks for a payment and the dialog has no payment block.
        private ?ImposedCommunicationInterface $imposedCommunication = null,
        private ?ExpectedReceivableInterface $expectedReceivable = null
    ) {
    }

    /**
     * GET /news/{id}/form/responses/manual/fields — the dialog's content:
     * read when it opens, so the places left are today's, and again when
     * the respondent's account is chosen, whose members it offers.
     *
     * @param array<string, string> $params
     */
    public function fields(Request $request, array $params): Response
    {
        [$article, $form, $refusal] = $this->load($params);
        if ($article === null || $form === null) {
            return $refusal ?? $this->notFound();
        }

        $account = $this->respondent($form, $request->getQuery('account_id'));
        $identified = $form->access === NewsForm::ACCESS_IDENTIFIED;
        $memberOptions = $account !== null
            ? $this->responseService->resolveMemberOptions($account->email, $this->scoutYearId())
            : [];
        $fields = $this->formService->getFields($form->id);
        $shownFields = array_map(
            fn (FormField $field): array => [
                'field' => $field,
                'options' => $this->responseService->optionsFor($field, $memberOptions),
                'remaining_capacity' => $this->responseService->remainingCapacity($field),
            ],
            $fields
        );

        return $this->render('@news/partials/_manual_response.html.twig', [
            'article_id' => $article->id,
            'token' => bin2hex(random_bytes(16)),
            'identified' => $identified,
            'account' => $account !== null
                ? ['id' => $account->id, 'label' => self::accountLabel($account)]
                : null,
            'asks_member' => $account !== null
                && $form->responseLimit === NewsForm::RESPONSE_LIMIT_ONE_PER_MEMBER,
            'member_options' => $memberOptions,
            'show_fields' => !$identified || $account !== null,
            'fields' => $shownFields,
            'takes_payment' => $form->hasPaymentDestination() && $this->responseService->isPaymentAvailable()
                && array_filter($fields, static fn (FormField $field): bool => $field->isPriced()) !== [],
            'can_impose' => $this->imposedCommunication !== null,
            'issues_ticket' => $form->issuesTicket,
        ]);
    }

    /**
     * GET /news/{id}/form/responses/manual/accounts?q= — the respondent's
     * account, on a form that asks for one.
     *
     * @param array<string, string> $params
     */
    public function searchAccounts(Request $request, array $params): Response
    {
        [, $form, $refusal] = $this->load($params);
        if ($form === null) {
            return $refusal ?? $this->notFound();
        }

        $query = $request->getQuery('q', '');
        $query = is_string($query) ? trim($query) : '';
        $found = mb_strlen($query) < self::SEARCH_MIN_LENGTH || $form->access !== NewsForm::ACCESS_IDENTIFIED
            ? []
            : $this->accounts->searchActive($query, self::SEARCH_LIMIT);

        return $this->json(SearchPickerResult::payload(array_map(
            static fn (UserAccount $account): SearchPickerResult
                => new SearchPickerResult($account->id, self::accountLabel($account)),
            $found
        )));
    }

    /**
     * POST /news/{id}/form/responses/manual/communication — « Vérifier ».
     * Writes nothing; a POST so that the communication stays out of the
     * address, hence of the server's logs.
     *
     * @param array<string, string> $params
     */
    public function checkCommunication(Request $request, array $params): Response
    {
        $data = self::jsonBody($request);
        if (($guard = $this->guardCsrfJson($request, self::text($data, '_csrf_token'))) !== null) {
            return $guard;
        }
        [, $form, $refusal] = $this->load($params);
        if ($form === null) {
            return $refusal ?? $this->notFound();
        }
        if ($this->imposedCommunication === null || $form->financeAccountId === null) {
            return $this->json(['success' => false, 'error' => self::NO_PAYMENT], 422);
        }

        $found = $this->imposedCommunication->check(self::text($data, 'communication'), $form->financeAccountId);
        $movements = array_map(
            static fn (CarryingMovement $movement): array => [
                'id' => $movement->transactionId,
                'date' => DateFilterExtension::frenchDate($movement->date),
                'amount' => self::euros($movement->amountCents),
                'account' => $movement->accountName,
                'state' => self::stateSentence($movement),
                'attachable' => $movement->isAttachable(),
                'available_cents' => $movement->availableCents,
            ],
            $found->movements
        );

        return $this->json([
            'success' => true,
            'status' => $found->status,
            'communication' => $found->communication,
            'message' => self::statusSentence($found),
            'history_complete' => $found->historyComplete,
            'fingerprint' => $found->fingerprint(),
            'movements' => $movements,
        ]);
    }

    /**
     * POST /news/{id}/form/responses/manual — records the response. JSON
     * both ways: a refusal leaves the dialog open with what was typed.
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        $data = self::jsonBody($request);
        if (($guard = $this->guardCsrfJson($request, self::text($data, '_csrf_token'))) !== null) {
            return $guard;
        }
        [$article, $form, $refusal] = $this->load($params);
        if ($article === null || $form === null) {
            return $refusal ?? $this->notFound();
        }

        $fields = $this->formService->getFields($form->id);
        $account = $this->respondent($form, $data['account_id'] ?? null);
        $actor = (int) AuthSession::getUserAccountId();
        $contact = $account !== null ? $account->email : self::text($data, 'contact_email');
        $ids = $data['attach'] ?? [];
        try {
            $result = $this->responseService->addManually(
                $article,
                $form,
                $fields,
                $account?->id,
                $account?->email,
                $this->scoutYearId(),
                trim($contact),
                self::answers($data, $fields),
                IntegerInput::id($data['member_year_id'] ?? null),
                new ManualResponse(
                    token: self::text($data, 'token'),
                    actorUserAccountId: $actor,
                    sendConfirmation: self::text($data, 'send_confirmation') === '1',
                    communication: self::text($data, 'communication_mode') === 'own'
                        ? self::text($data, 'communication')
                        : null,
                    attach: array_values(array_filter(array_map(
                        static fn (mixed $id): ?int => IntegerInput::id($id),
                        is_array($ids) ? $ids : []
                    ))),
                    fingerprint: self::text($data, 'fingerprint')
                )
            );
        } catch (NewsException $e) {
            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
                'field_id' => $e instanceof FieldAnswerException ? $e->fieldId : null,
                'recheck' => $e instanceof CommunicationRefusedException,
            ], 422);
        }

        if ($result->created) {
            $this->journalService->log(
                'news',
                'form_response_added_manually',
                'info',
                "Réponse ajoutée à la main pour l'article « {$article->title} »",
                ['article_id' => $article->id, 'form_id' => $form->id, 'response_id' => $result->response->id],
                $actor
            );
        }

        // Shown by the page the dialog reloads.
        FlashMessage::set(
            $result->confirmationFailed ? 'warning' : 'success',
            $this->doneSentence($result->response)
                . ($result->confirmationFailed ? ' L\'e-mail de confirmation n\'a pas pu être envoyé.' : '')
        );

        return $this->json(['success' => true]);
    }

    /**
     * The article and its form, when a response may be added to it.
     *
     * @param array<string, string> $params
     * @return array{0: ?Article, 1: ?NewsForm, 2: ?Response}
     */
    private function load(array $params): array
    {
        if (!Role::fromString(AuthSession::getRole())->hasAccess(Role::SUPERADMIN)) {
            return [null, null, $this->json(['success' => false, 'error' => self::RESERVED_MESSAGE], 403)];
        }
        $id = IntegerInput::id($params['id'] ?? '');
        $article = $id !== null ? $this->articleService->findById($id) : null;
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        if ($article === null || $form === null) {
            return [null, null, null];
        }
        if ($article->isImported()) {
            return [null, null, $this->json(
                ['success' => false, 'error' => ArticleService::IMPORTED_FORM_MESSAGE],
                403
            )];
        }
        // As for the public form: nobody answers an article that is not online.
        if (!$this->articleService->isLive($article)) {
            return [null, null, $this->json(['success' => false, 'error' => self::NOT_LIVE], 409)];
        }

        return [$article, $form, null];
    }

    /** The account chosen, on a form that asks for one; ignored on any other. */
    private function respondent(NewsForm $form, mixed $accountId): ?UserAccount
    {
        $id = $form->access === NewsForm::ACCESS_IDENTIFIED ? IntegerInput::id($accountId) : null;
        $account = $id !== null ? $this->accounts->findById($id) : null;

        return $account !== null && $account->isActive ? $account : null;
    }

    private function scoutYearId(): int
    {
        return $this->scoutYearService->getCurrentYear()['id'];
    }

    private function doneSentence(FormResponse $response): string
    {
        $status = $response->receivableId !== null
            ? $this->expectedReceivable?->getReceivableStatus($response->receivableId)
            : null;
        if ($status === null) {
            return 'Réponse ajoutée.';
        }
        // What a transfer brought beyond the amount due is a trop-perçu.
        $received = min($status['amount_received'], $status['amount_due']);
        $left = $status['amount_due'] - $received;

        return match (true) {
            $received === 0 => 'Réponse ajoutée. Elle attend son paiement.',
            $left <= 0 => 'Réponse ajoutée. ' . self::euros($received) . ' rattachés : elle est payée.',
            default => 'Réponse ajoutée. ' . self::euros($received) . ' rattachés, il reste '
                . self::euros($left) . ' à payer.',
        };
    }

    private static function statusSentence(ImposedCommunication $found): string
    {
        return match ($found->status) {
            ImposedCommunication::STATUS_INVALID => 'Cette communication n\'est pas valide : elle compte douze '
                . 'chiffres, dont les deux derniers contrôlent les dix premiers. Vérifiez-la sur le document donné '
                . 'à la famille.',
            ImposedCommunication::STATUS_TAKEN => 'Cette communication a déjà été attribuée par ce site à une autre '
                . 'demande de paiement : elle ne peut pas servir deux fois.',
            default => $found->movements === []
                ? 'Communication valide et libre. Aucun virement ne la porte encore dans les extraits importés : '
                    . 'les prochains seront rapprochés automatiquement.'
                : 'Communication valide et libre. Ces mouvements la portent déjà ; cochez ceux qui paient cette '
                    . 'réponse :',
        };
    }

    private static function stateSentence(CarryingMovement $movement): string
    {
        return match ($movement->state) {
            CarryingMovement::STATE_DEBIT => 'Débit : jamais un paiement',
            CarryingMovement::STATE_OTHER_ACCOUNT => 'Autre compte : à transférer d\'abord (« Mauvais compte »)',
            CarryingMovement::STATE_NOT_A_PAYMENT => 'Déclaré sans rapport avec une créance',
            CarryingMovement::STATE_FULLY_ALLOCATED => 'Déjà entièrement imputé',
            default => $movement->availableCents < $movement->amountCents
                ? 'Reste ' . self::euros($movement->availableCents) . ' à imputer'
                : 'Non imputé',
        };
    }

    private static function euros(int $cents): string
    {
        return ($cents < 0 ? '−' : '') . number_format(abs($cents) / 100, 2, ',', ' ') . ' €';
    }

    private static function accountLabel(UserAccount $account): string
    {
        $name = trim($account->firstName . ' ' . $account->lastName);

        return $name === '' ? $account->email : $name . ' — ' . $account->email;
    }

    /** @return array<string, mixed> */
    private static function jsonBody(Request $request): array
    {
        $data = json_decode($request->getRawBody(), true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $data
     * @param FormField[] $fields
     * @return array<int, string|string[]>
     */
    private static function answers(array $data, array $fields): array
    {
        $answers = [];
        foreach ($fields as $field) {
            if ($field->isNonInput()) {
                continue;
            }
            $value = $data['field_' . $field->id] ?? '';
            $answers[$field->id] = is_array($value)
                ? array_values(array_filter($value, 'is_string'))
                : (is_scalar($value) ? (string) $value : '');
        }

        return $answers;
    }
}
