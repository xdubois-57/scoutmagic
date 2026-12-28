<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Controller;

use Core\Config\SettingService;
use Core\Creation\CreationClaim;
use Core\Creation\CreationGuard;
use Core\Creation\CreationOwner;
use Core\Creation\CreationToken;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Module\ModuleManager;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Modules\Retro\Repository\Board;
use Modules\Retro\Repository\BoardRepository;
use Modules\Retro\Service\BoardService;
use Modules\Retro\Service\RetroException;
use Twig\Environment;

/**
 * Chief-facing board management — list/create/edit/close/regenerate-link,
 * all reached via internal numeric board ids (never exposed to anonymous
 * participants, unlike Controller\RetroBoardController's token-based
 * routes). module.json's route role_min is deliberately the loosest legal
 * value for each action ('intendant' for create/edit, 'chief' for
 * close/regenerate) — the module spec makes both thresholds configurable
 * (retro_role_min_create_board/retro_role_min_close_board), so the real
 * check happens at runtime against the setting via hasRequiredRole().
 */
class RetroChiefController extends AbstractController
{
    /**
     * The two refusals this controller can hand an animateur, in
     * French. Both thresholds are settings a chef d'U can move
     * (`retro_role_min_create_board`, `retro_role_min_close_board`),
     * so the page an animateur reaches from the list can refuse
     * them on an installation where it would have let them in — the
     * reason has to be readable rather than the bare word
     * "Forbidden" this used to answer.
     */
    private const CREATE_RESERVED_MESSAGE = 'La création et la modification des rétrospectives '
        . "sont réservées à un rôle que votre compte ne porte pas.";
    private const CLOSE_RESERVED_MESSAGE = 'La clôture des rétrospectives est réservée à un rôle '
        . "que votre compte ne porte pas.";

    public function __construct(
        Environment $twig,
        private BoardRepository $boardRepository,
        private BoardService $boardService,
        private SettingService $settingService,
        private ScoutYearResolver $scoutYearResolver,
        private ModuleManager $moduleManager,
        private CreationGuard $creations = new CreationGuard()
    ) {
        parent::__construct($twig);
    }

    /**
     * How many archived boards the list shows. With auto-created retros
     * (one per calendar event that asks for one) the archive grows by
     * ~weekly forever; the open/closed half stays naturally small, so
     * only the archive needs a cap.
     */
    private const ARCHIVED_BOARDS_SHOWN = 100;

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $toEntry = fn(Board $b) => ['board' => $b, 'public_url' => $this->boardService->publicUrl($b)];
        $archivedTotal = $this->boardRepository->countArchived();

        return $this->render('@retro/list.html.twig', [
            'boards' => array_map($toEntry, $this->boardRepository->findUnarchivedOrderedByCreated()),
            'archived_boards' => array_map(
                $toEntry,
                $this->boardRepository->findRecentArchived(self::ARCHIVED_BOARDS_SHOWN)
            ),
            'archived_total' => $archivedTotal,
            'can_create' => $this->hasRequiredRole('retro_role_min_create_board', 'intendant'),
            'can_close' => $this->hasRequiredRole('retro_role_min_close_board', 'chief'),
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        if (!$this->hasRequiredRole('retro_role_min_create_board', 'intendant')) {
            return $this->forbidden(self::CREATE_RESERVED_MESSAGE, $request);
        }

        return $this->render('@retro/config.html.twig', $this->formContext(null));
    }

    /**
     * @param array<string, string> $params
     */
    public function store(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_create_board', 'intendant')) {
            return $this->forbidden(self::CREATE_RESERVED_MESSAGE, $request);
        }

        $created = function (): Response {
            FlashMessage::set('success', 'Rétrospective créée.');

            return $this->redirect('/retro');
        };

        // A double tap is one board (#2144).
        return $this->creations->once(
            'retro.board',
            CreationOwner::account(AuthSession::getUserAccountId()),
            $request->getBody(CreationToken::FIELD),
            fn (CreationClaim $claim): Response => $this->createBoard($request, $claim, $created),
            $created,
            fn (): Response => $this->creationStillRunning('/retro')
        );
    }

    /**
     * @param callable(): Response $created
     */
    private function createBoard(Request $request, CreationClaim $claim, callable $created): Response
    {
        try {
            $board = $this->boardService->create(
                (string) $request->getBody('title', ''),
                $this->nullableInt($request->getBody('calendar_event_id', '')),
                $this->nullableString($request->getBody('board_date', '')),
                (string) $request->getBody('access_mode', Board::DEFAULT_ACCESS_MODE),
                (string) $request->getBody('vote_mode', 'unlimited'),
                (int) $request->getBody('vote_budget', '5'),
                $request->getBody('votes_visible', '1') === '1',
                (int) $request->getBody('max_comment_length', '140'),
                (string) $request->getBody('auto_close_delay', '7d'),
                Role::fromString(AuthSession::getRole()),
                AuthSession::getUserAccountId(),
                $request->getBody('close_notify_enabled', '1') === '1',
                $this->nullableString($request->getBody('close_notify_email', '')),
                AuthSession::getEmail()
            );
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
            return $this->redirect('/retro/create');
        }
        $claim->created($board->id);

        return $created();
    }

    /**
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        if (!$this->hasRequiredRole('retro_role_min_create_board', 'intendant')) {
            return $this->forbidden(self::CREATE_RESERVED_MESSAGE, $request);
        }

        $board = $this->boardRepository->findById((int) ($params['id'] ?? 0));
        if ($board === null) {
            return new Response('Not Found', 404);
        }

        // « Espace animateurs / Rétrospectives / <nom> / Configuration »
        // (issue #736): the name leads to the board itself.
        return $this->render('@retro/config.html.twig', $this->formContext($board) + [
            'breadcrumb_trail' => [
                ['label' => $board->title, 'url' => $this->boardService->publicUrl($board)],
            ],
            'breadcrumb_current' => 'Configuration',
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_create_board', 'intendant')) {
            return $this->forbidden(self::CREATE_RESERVED_MESSAGE, $request);
        }

        $id = (int) ($params['id'] ?? 0);
        $existing = $this->boardRepository->findById($id);

        try {
            $this->boardService->update(
                $id,
                (string) $request->getBody('title', ''),
                $this->nullableInt($request->getBody('calendar_event_id', '')),
                $this->nullableString($request->getBody('board_date', '')),
                // A locked mode is a disabled field, which the browser does
                // not send: absent means unchanged, never the default.
                (string) $request->getBody('access_mode', $existing->accessMode ?? Board::DEFAULT_ACCESS_MODE),
                (string) $request->getBody('vote_mode', 'unlimited'),
                (int) $request->getBody('vote_budget', '5'),
                $request->getBody('votes_visible', '1') === '1',
                (int) $request->getBody('max_comment_length', '140'),
                (string) $request->getBody('auto_close_delay', '7d'),
                Role::fromString(AuthSession::getRole()),
                AuthSession::getUserAccountId(),
                $request->getBody('close_notify_enabled', '1') === '1',
                $this->nullableString($request->getBody('close_notify_email', '')),
                AuthSession::getEmail()
            );
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
            return $this->redirect('/retro/' . $id . '/edit');
        }

        FlashMessage::set('success', 'Rétrospective mise à jour.');
        return $this->redirect('/retro');
    }

    /**
     * @param array<string, string> $params
     */
    public function close(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_close_board', 'chief')) {
            return $this->forbidden(self::CLOSE_RESERVED_MESSAGE, $request);
        }

        try {
            $this->boardService->close((int) ($params['id'] ?? 0), AuthSession::getUserAccountId());
            FlashMessage::set('success', 'Rétrospective clôturée.');
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/retro');
    }

    /**
     * @param array<string, string> $params
     */
    public function reopen(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_close_board', 'chief')) {
            return $this->forbidden(self::CLOSE_RESERVED_MESSAGE, $request);
        }

        try {
            $this->boardService->reopen((int) ($params['id'] ?? 0), AuthSession::getUserAccountId());
            FlashMessage::set('success', 'Rétrospective réouverte.');
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/retro');
    }

    /**
     * @param array<string, string> $params
     */
    public function archive(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_close_board', 'chief')) {
            return $this->forbidden(self::CLOSE_RESERVED_MESSAGE, $request);
        }

        try {
            $this->boardService->archive((int) ($params['id'] ?? 0), AuthSession::getUserAccountId());
            FlashMessage::set('success', 'Rétrospective archivée.');
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/retro');
    }

    /**
     * @param array<string, string> $params
     */
    public function unarchive(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_close_board', 'chief')) {
            return $this->forbidden(self::CLOSE_RESERVED_MESSAGE, $request);
        }

        try {
            $this->boardService->unarchive((int) ($params['id'] ?? 0), AuthSession::getUserAccountId());
            FlashMessage::set('success', 'Rétrospective désarchivée.');
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/retro');
    }

    /**
     * @param array<string, string> $params
     */
    public function regenerateLink(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/retro')) !== null) {
            return $guard;
        }
        if (!$this->hasRequiredRole('retro_role_min_close_board', 'chief')) {
            return $this->forbidden(self::CLOSE_RESERVED_MESSAGE, $request);
        }

        $id = (int) ($params['id'] ?? 0);

        try {
            $this->boardService->regenerateLink($id, AuthSession::getUserAccountId());
            FlashMessage::set('success', 'Lien régénéré — l\'ancien lien ne fonctionne plus.');
        } catch (RetroException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/retro/' . $id . '/edit');
    }

    /**
     * @return array<string, mixed>
     */
    private function formContext(?Board $board): array
    {
        $viewerRole = Role::fromString(AuthSession::getRole());
        $isAdmin = $viewerRole->hasAccess(Role::ADMIN);

        $email = AuthSession::getEmail();
        $scoutYearId = $this->scoutYearResolver->getEffectiveYear(ScoutYearSession::getPreviewId(), $viewerRole)->id;
        $sectionId = $email !== null ? $this->boardService->resolvePrincipalSectionId($email, $scoutYearId) : null;

        $events = $this->boardService->listEventsForPicker($sectionId, $isAdmin, $viewerRole);
        $baseUrl = rtrim((string) ($this->settingService->get('base_url') ?: ''), '/');

        return [
            'board' => $board,
            'events' => $events,
            'calendar_enabled' => in_array('calendar', $this->moduleManager->getEnabledModuleIds(), true),
            'default_max_comment_length' => (int) ($this->settingService->get(
                'retro_default_max_comment_length',
                'retro'
            ) ?: 140),
            'default_vote_budget' => (int) ($this->settingService->get('retro_default_vote_budget', 'retro') ?: 5),
            'public_url' => $board !== null ? $baseUrl . $this->boardService->publicUrl($board) : null,
            // Create-form default only — "the email address is the one
            // logged-in at the time the retrospective is created" (module
            // spec). An edit form always shows the board's own stored
            // value instead (via board.closeNotifyEmail).
            'default_notify_email' => $board === null ? ($email ?? '') : '',
            // One setting for who may open the board, who sees its link in
            // the calendar and how votes are deduplicated (issue #833,
            // Service\BoardAccess). Frozen from the first vote on.
            'access_modes' => [
                [
                    'value' => 'animators',
                    'label' => 'Animateurs',
                    'help' => 'Réservée aux animateurs connectés (intendant ou plus). '
                        . 'Le lien apparaît dans leur agenda et leur flux ICS tant que la rétrospective est ouverte.',
                ],
                [
                    'value' => 'identified',
                    'label' => 'Membre identifié',
                    'help' => 'Toute personne connectée, parents compris. Le lien apparaît dans son calendrier et son '
                        . 'flux ICS tant que la rétrospective est ouverte.',
                ],
                [
                    'value' => 'public',
                    'label' => 'Lien public',
                    'help' => "Toute personne qui a le lien ou le QR code, sans connexion. Le lien n'est jamais publié "
                        . 'dans le calendrier ; un cookie anonyme évite les votes en double.',
                ],
            ],
            'default_access_mode' => Board::DEFAULT_ACCESS_MODE,
            'access_mode_locked' => $board !== null && $this->boardService->isAccessModeLocked($board),
            'access_mode_locked_message' => BoardService::ACCESS_MODE_LOCKED_MESSAGE,
        ];
    }

    private function hasRequiredRole(string $settingKey, string $fallback): bool
    {
        $required = (string) ($this->settingService->get($settingKey, 'retro') ?: $fallback);
        return Role::fromString(AuthSession::getRole())->hasAccess(Role::fromString($required));
    }

    private function nullableInt(mixed $value): ?int
    {
        $value = (string) $value;
        return $value !== '' ? (int) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        $value = (string) $value;
        return $value !== '' ? $value : null;
    }
}
