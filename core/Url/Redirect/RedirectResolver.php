<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

use Core\Http\Request;

/**
 * The last resort of the front controller: an address no route recognises,
 * whatever its method, may be an old one the superadmin described.
 *
 * It never sees a request a route answered — so a page that says « not
 * found », « forbidden » or « sign in first » keeps saying it — and it asks
 * {@see OccupiedPaths} again before answering, so even a row written straight
 * into the database hides nothing.
 */
final class RedirectResolver
{
    private ?int $followed = null;

    public function __construct(
        private readonly RedirectRuleRepository $rules,
        private readonly OccupiedPaths $occupied,
        private readonly RedirectDestinations $destinations,
        private readonly SiteOrigin $origin,
    ) {
    }

    /**
     * Where to send this visitor, or null to answer 404 as usual.
     *
     * Never throws: this stands between a visitor and an error page, and the
     * error page needs nothing the database could fail to give.
     */
    public function locationFor(Request $request): ?string
    {
        $this->followed = null;
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }

        try {
            $rule = $this->ruleFor($request);
        } catch (\Throwable $e) {
            error_log('ScoutMagic URL redirections unavailable: ' . $e->getMessage());

            return null;
        }
        if ($rule === null) {
            return null;
        }
        $this->followed = $rule->id;

        return $this->origin->prefix() . $rule->destination;
    }

    /**
     * Counts the redirection this request followed, if any, once the answer
     * has been sent. Under PHP-FPM the connection is closed by then; another
     * host may keep it open until the script ends, and the visitor then
     * waits for this one UPDATE by primary key. A counter that cannot be
     * written never changes the answer.
     */
    public function recordUse(\DateTimeImmutable $now): void
    {
        if ($this->followed === null) {
            return;
        }
        try {
            $this->rules->countUse($this->followed, $now->format('Y-m-d'));
        } catch (\Throwable $e) {
            error_log('ScoutMagic URL redirection counter not written: ' . $e->getMessage());
        }
        $this->followed = null;
    }

    private function ruleFor(Request $request): ?RedirectRule
    {
        $path = AddressParts::path($request->getPath());
        if ($path === null) {
            return null;
        }
        $rules = $this->rules->findActiveByPath($path);
        if ($rules === []) {
            return null;
        }

        $query = AddressParts::query((string) $request->getServer('QUERY_STRING', ''));
        $matching = array_values(array_filter(
            $rules,
            static fn (RedirectRule $rule): bool => $rule->matchesQuery($query)
        ));
        // Two answers to one address are no answer: the screen refuses to
        // write such a pair, so one of them came from somewhere else.
        if (count($matching) !== 1) {
            return null;
        }

        return $this->occupied->occupantOf($path) === null
            && $this->destinations->pageLabel($matching[0]->destination) !== null
                ? $matching[0]
                : null;
    }
}
