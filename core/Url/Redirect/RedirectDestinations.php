<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

use Core\Http\Router;

/**
 * Whether a redirection may lead somewhere: to a page this site really has.
 *
 * Asked when a rule is saved and again when it is followed, so a row written
 * by hand cannot send a visitor off the site, into a loop, or to a page that
 * is gone.
 */
final class RedirectDestinations
{
    public function __construct(private readonly Router $router)
    {
    }

    /**
     * The name of the page at this destination, or null when there is none.
     *
     * A page is a GET route with a breadcrumb label (Router::pageServing()):
     * an API call, a download or a stream is not a place to send somebody.
     */
    public function pageLabel(string $destination): ?string
    {
        // What is stored is what goes out in a `Location` header.
        if (preg_match('/^[!-~]+$/D', $destination) !== 1 || str_contains($destination, '#')) {
            return null;
        }
        $path = AddressParts::path(explode('?', $destination, 2)[0]);

        return $path === null || $this->carriesToken($destination)
            ? null
            : ($this->router->pageServing($path)['label'] ?? null);
    }

    /**
     * Whether the address is itself a key — a private link, a short link —
     * that a public redirection would hand to anybody.
     */
    public function carriesToken(string $destination): bool
    {
        [$path, $query] = [...explode('?', $destination, 2), ''];
        foreach (array_keys(AddressParts::query($query)) as $name) {
            if (AddressParts::namesAToken((string) $name)) {
                return true;
            }
        }
        $declared = $this->router->declaredPathFor($path);

        return $declared !== null && preg_match('/\{(?:token|code)\}/', $declared) === 1;
    }
}
