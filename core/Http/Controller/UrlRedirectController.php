<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Url\Redirect\RedirectException;
use Core\Url\Redirect\RedirectRule;
use Core\Url\Redirect\RedirectRuleService;
use Twig\Environment;

/**
 * Configuration > Redirections d'URL — an old link to this site, and the
 * page it should lead to.
 *
 * **This controller checks no role**: every one of its routes is declared
 * `superadmin` in `public/index.php`, and the guard runs before any of these
 * methods. What a rule may say is {@see RedirectRuleService}'s.
 *
 * The journal keeps the rule's number and the page it leads to, never the
 * old address: a link of the former site may have been a private one.
 */
class UrlRedirectController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private readonly RedirectRuleService $redirects,
        private readonly JournalService $journal
    ) {
    }

    /**
     * GET /config/redirections
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return $this->render('config/redirections.html.twig', [
            'site_prefix' => $this->redirects->sitePrefix(),
            'redirects' => array_map(
                static fn (array $entry): array => [
                    'id' => $entry['rule']->id,
                    'source_path' => $entry['rule']->sourcePath,
                    'query_label' => $entry['rule']->queryLabel(),
                    'destination' => $entry['rule']->destination,
                    'is_active' => $entry['rule']->isActive,
                    'use_count' => $entry['rule']->useCount,
                    'last_used_on' => $entry['rule']->lastUsedOn,
                    'conflict' => $entry['conflict'],
                    'warning' => $entry['warning'],
                    'form' => self::describe($entry['rule']),
                ],
                $this->redirects->listWithState()
            ),
        ]);
    }

    /**
     * POST /config/redirections/lien — an old link pasted whole, taken apart.
     *
     * @param array<string, string> $params
     */
    public function readLink(Request $request, array $params): Response
    {
        return $this->answer($request, function (array $data): array {
            $link = $this->redirects->readLink(self::text($data, 'link'));

            return ['source' => $link['path'], 'params' => self::paramList($link['params'])];
        });
    }

    /**
     * POST /config/redirections/verification — what saving would answer,
     * with nothing written.
     *
     * @param array<string, string> $params
     */
    public function check(Request $request, array $params): Response
    {
        return $this->answer($request, function (array $data): array {
            $rule = $this->ruleFrom($data);

            return [
                'destination' => $rule->destination,
                'destination_label' => $this->redirects->destinationLabel($rule),
            ];
        });
    }

    /**
     * POST /config/redirections/enregistrement — creates, or updates the rule
     * whose `id` is given.
     *
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        return $this->answer($request, function (array $data): array {
            $rule = $this->ruleFrom($data);
            $id = $this->redirects->save($rule);
            $this->log(
                $rule->id === 0 ? 'url_redirect_created' : 'url_redirect_updated',
                $rule->id === 0 ? 'Redirection d\'URL ajoutée' : 'Redirection d\'URL modifiée',
                $id,
                $rule
            );
            FlashMessage::set('success', $rule->id === 0 ? 'Redirection ajoutée.' : 'Redirection modifiée.');

            return [];
        });
    }

    /**
     * POST /config/redirections/activation
     *
     * @param array<string, string> $params
     */
    public function toggleActive(Request $request, array $params): Response
    {
        return $this->answer($request, function (array $data): array {
            $active = ($data['active'] ?? null) === true;
            $rule = $this->redirects->setActive(self::id($data), $active);
            $this->log(
                $active ? 'url_redirect_activated' : 'url_redirect_deactivated',
                $active ? 'Redirection d\'URL activée' : 'Redirection d\'URL désactivée',
                $rule->id,
                $rule
            );
            FlashMessage::set('success', $active ? 'Redirection activée.' : 'Redirection désactivée.');

            return [];
        });
    }

    /**
     * POST /config/redirections/suppression
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        return $this->answer($request, function (array $data): array {
            $rule = $this->redirects->delete(self::id($data));
            $this->log('url_redirect_deleted', 'Redirection d\'URL supprimée', $rule->id, $rule);
            FlashMessage::set('success', 'Redirection supprimée.');

            return [];
        });
    }

    /**
     * The shape every POST of this screen shares: a JSON body, its CSRF
     * token, and a refusal that names the field it is about.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $action
     */
    private function answer(Request $request, \Closure $action): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }
        if (($guard = $this->guardCsrfJson($request, self::text($data, '_csrf_token'))) !== null) {
            return $guard;
        }

        try {
            return $this->json(['success' => true] + $action($data));
        } catch (RedirectException $e) {
            return $this->json(['success' => false, 'field' => $e->field, 'error' => $e->getMessage()], 422);
        }
    }

    /** @param array<string, mixed> $data */
    private function ruleFrom(array $data): RedirectRule
    {
        $params = [];
        foreach (is_array($data['params'] ?? null) ? $data['params'] : [] as $param) {
            if (is_array($param)) {
                $params[] = ['name' => self::text($param, 'name'), 'value' => self::text($param, 'value')];
            }
        }

        return $this->redirects->check(
            self::id($data),
            self::text($data, 'source'),
            $params,
            self::text($data, 'destination'),
            ($data['active'] ?? null) === true
        );
    }

    private function log(string $event, string $message, int $id, RedirectRule $rule): void
    {
        $this->journal->log(
            'core',
            $event,
            'info',
            $message,
            ['url_redirect_id' => $id, 'destination' => $rule->destinationPath()],
            AuthSession::getUserAccountId()
        );
    }

    /** @return array<string, mixed> what the dialog is filled with */
    private static function describe(RedirectRule $rule): array
    {
        return [
            'id' => $rule->id,
            'source' => $rule->sourcePath,
            'params' => self::paramList($rule->params),
            'destination' => $rule->destination,
            'active' => $rule->isActive,
        ];
    }

    /**
     * @param array<string, string> $params
     * @return list<array{name: string, value: string}>
     */
    private static function paramList(array $params): array
    {
        $list = [];
        foreach ($params as $name => $value) {
            $list[] = ['name' => (string) $name, 'value' => $value];
        }

        return $list;
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $data */
    private static function id(array $data): int
    {
        $id = $data['id'] ?? 0;

        return is_int($id) && $id > 0 ? $id : 0;
    }
}
