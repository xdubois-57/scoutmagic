<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Cookie;

class CookieRegistry
{
    /**
     * Thirteen months, the ePrivacy ceiling — in days, once.
     *
     * The number used to live three times: here as the French « 13 mois »
     * the preferences page shows, and again as a private constant in
     * `CookieConsentService` and in `Core\Security\LastLoginMethodCookie`,
     * which are what the browser actually receives. Nothing tied the three
     * together, so the page could promise one duration while the cookie
     * carried another and every test stayed green (#444, #515).
     *
     * Both writers now read this constant, so the page and the cookies
     * cannot disagree — and `DECLARED_DURATIONS` below says, for the
     * reader, which French wording each lifetime is written as.
     */
    public const THIRTEEN_MONTHS_DAYS = 395;

    /**
     * The French wording each machine-readable lifetime is shown as.
     *
     * Kept beside the durations rather than inside the entries so a test
     * can hold both directions: every lifetime has a wording, and every
     * wording names a lifetime that something actually applies.
     *
     * @var array<int, string>
     */
    public const DECLARED_DURATIONS = [
        self::THIRTEEN_MONTHS_DAYS => '13 mois',
    ];

    /**
     * Returns all cookies declared by the core.
     *
     * `max_age_days` is the lifetime a writer applies, and is absent for
     * an entry whose duration is not a fixed number of days — a session
     * cookie, or the Cache Storage entry that is not an HTTP cookie at
     * all. Where it is present, `duration` is its French wording and the
     * two are held together by
     * `Tests\Core\Cookie\CookieDurationsArePromisedAsAppliedTest`.
     *
     * @return array<int, array{name: string, category: string, purpose: string, duration: string, max_age_days?: int}>
     */
    public static function getCoreCookies(): array
    {
        return [
            [
                'name' => 'PHPSESSID',
                'category' => 'necessary',
                'purpose' => 'Maintien de la connexion et de l\'état de navigation.',
                // Core\Security\SessionManager: 30 days from the sign-in, or
                // 90 after the last use in the installed app (issue #2261).
                'duration' => '30 jours après la connexion ; dans l\'application installée, 90 jours après la '
                    . 'dernière utilisation',
            ],
            [
                'name' => '_csrf_token',
                'category' => 'necessary',
                'purpose' => 'Protection contre les attaques par falsification de requête.',
                'duration' => 'Durée de la session',
            ],
            [
                // Set by bootstrap/bootstrap.php once the installation token
                // has been typed, read by the setup wizard in its place
                // (#719, Core\Security\BootstrapHandoff). Only ever exists
                // before the site is configured; never the token itself.
                'name' => 'scoutmagic_setup_proof',
                'category' => 'necessary',
                'purpose' => 'Preuve, pendant l\'installation du site, que le jeton d\'installation a été saisi, pour '
                    . 'que l\'assistant de configuration ne le redemande pas. Ne contient pas le jeton.',
                'duration' => '2 heures',
            ],
            [
                'name' => 'cookie_consent',
                'category' => 'necessary',
                'purpose' => 'Mémorisation de vos choix concernant les cookies.',
                'duration' => '13 mois',
                'max_age_days' => self::THIRTEEN_MONTHS_DAYS,
            ],
            [
                // Written by public/assets/js/display-mode.js on every page
                // of the installed application, removed in a browser tab
                // (issue #502). Strictly necessary: without it a file opened
                // from the installed app leaves its window with no way back.
                'name' => 'sm_display',
                'category' => 'necessary',
                'purpose' => 'Indique au site que la page est affichée dans l\'application installée, pour qu\'un '
                    . 'fichier ouvert depuis l\'application s\'affiche dans une visionneuse au lieu de bloquer sa '
                    . 'fenêtre.',
                'duration' => 'Durée de la session navigateur',
            ],
            [
                // Core\Security\PasskeyOfferCookie (issue #2261, D15): what
                // this browser answered to « Connectez-vous d'un geste ».
                // Strictly necessary: it only stops the site asking again,
                // and holds « created », « never » or the « Plus tard » date.
                'name' => 'sm_passkey_offer',
                'category' => 'necessary',
                'purpose' => 'Mémorise votre réponse à la proposition de clé numérique après la connexion '
                    . '(« Plus tard », « Ne plus me demander » ou clé déjà créée sur cet appareil), pour ne pas la '
                    . 'reposer. Ne contient aucune donnée personnelle.',
                'duration' => '13 mois',
                'max_age_days' => self::THIRTEEN_MONTHS_DAYS,
            ],
            [
                'name' => 'last_login_method',
                'category' => 'functional',
                'purpose' => 'Mémorisation de la méthode de connexion utilisée la dernière fois, pour la '
                    . 'présélectionner sur la page de connexion.',
                'duration' => '13 mois',
                'max_age_days' => self::THIRTEEN_MONTHS_DAYS,
            ],
            [
                // Not an HTTP cookie (no Set-Cookie header involved) but a
                // Cache Storage API entry — declared here anyway per
                // AGENTS.md's cookie-declaration rule, so the preferences
                // page and consent banner stay a complete picture of the
                // site's local storage footprint. Strictly necessary: this
                // is the app shell only (Bootstrap, the site's own CSS/JS,
                // the icons, the offline page) required for the site to
                // install and open at all — no content, no personal data,
                // no consent gate (that arrives with actual content
                // caching, in a later lot).
                'name' => 'app-shell-{version}',
                'category' => 'necessary',
                'purpose' => 'Stocke localement les fichiers nécessaires à l\'installation et l\'ouverture de '
                    . 'l\'application (mise en page, styles, icônes) — aucune donnée personnelle, aucun contenu du '
                    . 'site.',
                'duration' => 'Jusqu\'à la prochaine mise à jour du site (remplacé automatiquement)',
            ],
            [
                // Not an HTTP cookie but a localStorage entry — declared
                // here anyway, same reasoning as the Cache Storage entries
                // around it: the preferences page and consent banner must
                // stay a complete picture of the site's local storage
                // footprint. Functional, with a real consent gate enforced
                // client-side (public/assets/js/theme.js checks the
                // cookie_consent cookie before writing; without functional
                // consent the theme toggle works for the session only and
                // stores nothing). Only ever holds 'light' or 'dark' —
                // 'automatique' (the default, follows the device setting)
                // is stored as an absence of the entry.
                'name' => 'theme_preference',
                'category' => 'functional',
                'purpose' => 'Mémorisation du thème d\'affichage choisi (clair ou sombre) pour l\'appliquer à chaque '
                    . 'visite.',
                'duration' => 'Jusqu\'au retrait (suppression manuelle ou retour au thème automatique)',
            ],
            [
                // Also a Cache Storage API entry, not an HTTP cookie — the
                // Lot 3 content cache the app-shell entry above's comment
                // anticipated, widened in Lot 4 (ARCHITECTURE §8.25) to a
                // module-aggregated whitelist that now includes the
                // member's own page and Mon compte. Functional, with a
                // real consent gate (Core\Offline, public/sw.js): stores
                // full page copies of a server-declared, per-module-
                // extensible whitelist — never /files/{id} (the original),
                // never finance, member documents, or mass-mail content —
                // plus the exact photo variants those pages render.
                // Scoped per signed-in account so a different member on
                // the same device never inherits the previous one's
                // copies; only ever written to by the installed app (a
                // plain browser tab only ever reads it); emptied on
                // logout or on withdrawing this consent.
                'name' => 'content-{accountScope}-{version}',
                'category' => 'functional',
                'purpose' => 'Conserve localement, depuis l\'application installée, une copie des pages consultables '
                    . 'hors ligne (accueil, contact, sections, protection des données, calendrier, notifications, '
                    . 'trombinoscope, staffs, statistiques, prévisions, votre page personnelle et « Mon compte ») '
                    . 'ainsi '
                    . 'que les photos qu\'elles affichent, pour pouvoir les consulter hors connexion.',
                'duration' => 'Jusqu\'à péremption (durée configurable, 30 jours par défaut), déconnexion, ou retrait '
                    . 'de ce consentement',
            ],
            [
                // The third Cache Storage entry, and the one that was
                // missing from this list while its two siblings above
                // were declared (issue #233). public/sw.js writes it
                // (CONFIG_CACHE_NAME) on every installed client: it is
                // how the worker knows, on a navigation it serves with no
                // page running, which pages the whitelist covers and
                // which account scope names the content cache.
                //
                // Strictly necessary rather than functional, and the
                // distinction is real: the entry holds the CONFIGURATION,
                // never a page and never a photo. The exact list of the
                // account's addresses (#883) sits beside it and is purged
                // with the content caches (sw.js forgetListsExcept()). Without it the worker
                // cannot decide whether offline caching is allowed at
                // all — a functional-consent gate on the thing that
                // carries the consent decision would have nothing to read.
                'name' => 'offline-config',
                'category' => 'necessary',
                'purpose' => 'Conserve les réglages du mode hors ligne (liste des pages consultables hors '
                    . 'connexion, durée de conservation) pour que l\'application installée sache quoi faire '
                    . 'lorsqu\'elle s\'ouvre sans réseau — aucune page, aucune photo. La liste des adresses '
                    . 'gardées pour votre compte est effacée à la déconnexion et quand les cookies fonctionnels '
                    . 'sont refusés.',
                'duration' => 'Jusqu\'à la prochaine mise à jour des réglages (remplacé automatiquement)',
            ],
        ];
    }
}
