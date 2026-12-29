<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Module\ModuleManager;
use Core\Module\ModuleRegistryRepository;
use Core\Page\TextPageRepository;
use Core\Security\Role;
use Core\Url\Redirect\OccupiedPaths;
use Core\Url\Redirect\RedirectDestinations;
use Core\Url\Redirect\RedirectResolver;
use Core\Url\Redirect\RedirectRule;
use Core\Url\Redirect\RedirectRuleRepository;
use Core\Url\Redirect\RedirectRuleService;
use Core\Url\Redirect\SiteOrigin;
use Core\View\MenuBuilder;

/**
 * The parts of public/index.php the redirections are made of, over a small
 * site: an article page, a form that only takes a POST, a private link, and
 * the real manifests of `modules/`, none of them enabled.
 */
final class RedirectSite
{
    public const ORIGIN = 'https://unite.example';

    public readonly Router $router;
    public readonly RedirectRuleRepository $rules;
    public readonly RedirectRuleService $service;
    public readonly RedirectResolver $resolver;
    public readonly OccupiedPaths $occupied;
    public readonly TextPageRepository $textPages;
    public readonly string $publicDirectory;

    public function __construct(public readonly \PDO $pdo, ?string $modulesDirectory = null)
    {
        $this->router = new Router();
        $page = static fn (string $label): array => ['label' => $label, 'parents' => []];
        $this->router->addRoute('GET', '/articles', 'Stub', 'index', 'public', $page('Articles'));
        $this->router->addRoute('GET', '/articles/{id}', 'Stub', 'show', 'public', $page('Article'));
        $this->router->addRoute('GET', '/articles/{id}/export', 'Stub', 'export', 'chief');
        $this->router->addRoute('POST', '/envoi', 'Stub', 'send', 'public');
        $this->router->addRoute('GET', '/prive/{token}', 'Stub', 'open', 'public', $page('Privé'));

        $this->textPages = new TextPageRepository($pdo);
        $this->rules = new RedirectRuleRepository($pdo);
        $this->publicDirectory = dirname(__DIR__, 4) . '/public';
        $this->occupied = new OccupiedPaths(
            $this->router,
            self::modules($pdo, $this->router, $modulesDirectory)->declaredRoutes(...),
            $this->textPages,
            [$this->publicDirectory]
        );
        $destinations = new RedirectDestinations($this->router);
        $origin = new SiteOrigin(self::ORIGIN . '/');
        $this->service = new RedirectRuleService($this->rules, $this->occupied, $destinations, $origin);
        $this->resolver = new RedirectResolver($this->rules, $this->occupied, $destinations, $origin);
    }

    /**
     * A row written as if by hand: no check of any kind.
     *
     * @param array<string, string> $params
     */
    public function insert(
        string $source,
        array $params = [],
        string $destination = '/articles/12',
        bool $active = true
    ): int {
        return $this->rules->insert(new RedirectRule(0, $source, $params, $destination, $active));
    }

    private static function modules(\PDO $pdo, Router $router, ?string $directory): ModuleManager
    {
        return new ModuleManager(
            $directory ?? dirname(__DIR__, 4) . '/modules',
            new SettingService(new SettingRepository($pdo)),
            new CookieConsentService([]),
            new MenuBuilder(Role::fromString('public')),
            new ModuleRegistryRepository($pdo),
            new JournalService(new JournalRepository($pdo)),
            $router
        );
    }
}
