<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Help\Discovery;

/**
 * Where the modules' HelpAudienceProviders are registered, and the one
 * place Core\Help\Discovery\DiscoveryService asks whether an account
 * belongs to a topic's `audience:` (ARCHITECTURE.md §8.95, #1813).
 *
 * A dedicated registry rather than a Core\Module\HookRegistry entry,
 * because several modules may each answer for their own audiences — the
 * same reason Core\View\DynamicMenuRegistrar exists beside it (§7.4).
 * Each module's block of the composition root registers its provider in
 * one line; a disabled module never runs its block, so it never answers.
 *
 * **An audience nobody answers for is a no.** HelpRegistry has already
 * turned off the tips of a topic whose audience no enabled module
 * declares; this is the second line, for a module that declares an
 * audience its block forgot to register — the topic is then offered to
 * nobody rather than to everyone.
 *
 * Answers are kept for the rest of the request, per audience and account:
 * the tips are worked out once per page, but several topics may share an
 * audience, and the provider's question is a query.
 */
final class HelpAudienceRegistry
{
    /** @var array<string, HelpAudienceProvider> moduleId => provider */
    private array $providers = [];

    /** @var array<string, bool> "audience|accountId" => answer */
    private array $answers = [];

    public function register(string $moduleId, HelpAudienceProvider $provider): void
    {
        $this->providers[$moduleId] = $provider;
        $this->answers = [];
    }

    /**
     * @param string $audience `<module>.<name>`, as a topic writes it
     */
    public function includes(string $audience, int $accountId): bool
    {
        $key = $audience . '|' . $accountId;
        if (!isset($this->answers[$key])) {
            $this->answers[$key] = $this->ask($audience, $accountId);
        }

        return $this->answers[$key];
    }

    private function ask(string $audience, int $accountId): bool
    {
        $dot = strpos($audience, '.');
        if ($dot === false) {
            return false;
        }

        $provider = $this->providers[substr($audience, 0, $dot)] ?? null;

        return $provider !== null && $provider->includes(substr($audience, $dot + 1), $accountId);
    }
}
