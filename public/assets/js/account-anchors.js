/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Sends an old « Mon compte » address on to the sub-page that now holds
// its card (issue #2261, decision D18).
//
// « Mon compte » used to be one page of cards, and a few links point into
// it by fragment: the « Bien démarrer » card's « Configurer » and
// « Activer » (#1812), and whatever a member bookmarked or kept in an old
// message. A fragment never reaches the server, so only the page itself
// can tell /account#account-passkeys from /account — this file, loaded
// by the Profil page (account/index.html.twig) alone.
//
// Every destination is written out below, never assembled from the
// address: the fragment only picks one of them, and a fragment that names
// nothing listed leaves the visitor where they are.
// tests/Core/Http/Controller/AccountSubPagesTest.php reads this map and
// checks that each destination really carries the element its fragment
// names.
(function () {
    /** @type {Record<string, string>} */
    const MOVED = {
        'account-passkeys': '/account/security#account-passkeys',
        'account-authenticator-app': '/account/security#account-authenticator-app',
        'account-notifications': '/account/notifications#account-notifications',
    };

    const fragment = window.location.hash.slice(1);
    if (!Object.hasOwn(MOVED, fragment)) {
        return;
    }

    // replace(), not assign(): the old address leaves no step in the
    // history that « Retour » would bounce straight back through.
    window.location.replace(MOVED[fragment]);
}());
