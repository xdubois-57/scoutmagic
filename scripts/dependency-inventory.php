<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/**
 * Print every dependency this project ships or relies on, with its version
 * and its licence, as French Markdown.
 *
 *   php scripts/dependency-inventory.php [<repository root>]
 *
 * Written for scripts/release.sh, which appends the output to the release
 * notes. The point is that somebody reading a Release can see exactly what
 * shipped — and under which terms — without cloning the tag and running two
 * package managers.
 *
 * Four surfaces, and all four matter for different reasons:
 *
 *  - PHP, production. These are IN the deployable zip (vendor/). Their
 *    versions are what runs on the host.
 *  - PHP, development. Not deployed, but they are the tools whose verdict
 *    the release rests on. A release that says "PHPUnit passed" is worth
 *    knowing the PHPUnit version for.
 *  - JavaScript, development. Same reasoning: Vitest, Playwright and tsc
 *    are what judged the browser code. Nothing here reaches a browser —
 *    production JavaScript is plain, unbundled and Node-free (AGENTS.md
 *    § CSS / frontend).
 *  - The vendored front-end libraries under public/assets/vendor/. The ones
 *    no package manager installs and everybody forgets: a minified file
 *    committed by hand, with its version in a leading banner. They reach the
 *    browser of every visitor, so leaving them out would leave out the only
 *    third-party code a visitor actually executes.
 *
 * Versions are read from the LOCK files and the banners, never from
 * composer.json or package.json — a constraint like `^3.1` is not a version,
 * and the whole value of this list is that it says what shipped rather than
 * what was allowed.
 *
 * The licence column is not decoration. This project is AGPL-3.0-or-later,
 * the strongest copyleft in common use, and whether a dependency may be
 * combined with it at all depends entirely on that column. The last section
 * says, licence by licence, why each one present may be — and a licence this
 * file has never seen is printed as "à examiner" rather than quietly listed,
 * so adding a dependency under an unfamiliar licence is a decision somebody
 * has to write down here (AGENTS.md § CSS / frontend for the vendored ones).
 *
 * Tested by tests/Core/System/DependencyInventoryTest.php, which is why the
 * work is in functions and the side effects in inventoryMain(): the test
 * defines DEPENDENCY_INVENTORY_TEST and includes this file for its functions.
 */

/**
 * The vendored front-end libraries, and how to read each one's version.
 *
 * Hand-maintained, unavoidably: nothing downloads these, so there is no
 * lock file to read them out of. Two things keep the map honest. The
 * regexes are the same ones scripts/release.sh's dependency freshness gate
 * uses, so a banner that changes shape breaks both at once rather than one
 * silently; and inventoryVendoredLibraries() lists every directory under
 * public/assets/vendor/ and reports one missing from this map as "à
 * déclarer" instead of omitting it.
 *
 * @var array<string, array{
 *     name: string, file: string, pattern: string, licence: string, upstream: string, npm: string
 * }>
 */
const INVENTORY_VENDORED_LIBRARIES = [
    'bootstrap' => [
        'name' => 'Bootstrap',
        'file' => 'bootstrap/js/bootstrap.bundle.min.js',
        'pattern' => '/Bootstrap v([0-9]+\.[0-9]+\.[0-9]+)/',
        'licence' => 'MIT',
        'upstream' => 'twbs/bootstrap',
        'npm' => 'bootstrap',
    ],
    'bootstrap-icons' => [
        'name' => 'Bootstrap Icons',
        'file' => 'bootstrap-icons/bootstrap-icons.min.css',
        'pattern' => '/Bootstrap Icons v([0-9]+\.[0-9]+\.[0-9]+)/',
        'licence' => 'MIT',
        'upstream' => 'twbs/icons',
        'npm' => 'bootstrap-icons',
    ],
    'chartjs' => [
        'name' => 'Chart.js',
        'file' => 'chartjs/chart.umd.min.js',
        'pattern' => '/Chart\.js v([0-9]+\.[0-9]+\.[0-9]+)/',
        'licence' => 'MIT',
        'upstream' => 'chartjs/Chart.js',
        'npm' => 'chart.js',
    ],
    'leaflet' => [
        'name' => 'Leaflet',
        'file' => 'leaflet/leaflet.js',
        'pattern' => '/Leaflet ([0-9]+\.[0-9]+\.[0-9]+)/',
        'licence' => 'BSD-2-Clause',
        'upstream' => 'Leaflet/Leaflet',
        'npm' => 'leaflet',
    ],
    'html5-qrcode' => [
        'name' => 'html5-qrcode',
        'file' => 'html5-qrcode/html5-qrcode.min.js',
        'pattern' => '/html5-qrcode v([0-9]+\.[0-9]+\.[0-9]+)/',
        'licence' => 'Apache-2.0',
        'upstream' => 'mebjas/html5-qrcode',
        'npm' => 'html5-qrcode',
    ],
];

/**
 * The vendored front-end libraries that are DOWNLOADED at build time rather
 * than committed, keyed by their directory under public/assets/vendor/.
 *
 * scripts/fetch-vendored-assets.sh writes them, at the version and tarball
 * integrity package-lock.json pins (issue #1947: MuPDF.js, a 10 MB
 * WebAssembly engine the maintainer chose to keep out of git history). So
 * their version is read from that lock — what every artifact ships — and
 * not from a banner in a working tree that may never have fetched them;
 * scripts/release.sh's freshness gate checks the same pin against the npm
 * registry with check_fetched_asset_freshness. They are listed with the
 * vendored libraries, not with the development tooling, because they reach
 * a visitor's browser; package.json declares them under `dependencies`.
 * Keep this map and FETCHED_ASSETS in scripts/fetch-vendored-assets.sh in
 * step — DependencyInventoryTest compares them.
 *
 * `native` names the file of the npm package that carries a compiled
 * engine, when there is one: MuPDF.js is a thin JavaScript layer over the
 * C library MuPDF compiled to WebAssembly (issue #1955), and the advisories
 * that matter are filed against that engine, not against the npm package —
 * so the inventory names its version too, read from the WebAssembly module
 * itself by inventoryNativeEngineVersion(). scripts/check-native-advisories.php
 * checks that version against the published advisories at every release.
 *
 * @var array<string, array{name: string, licence: string, npm: string, native?: string}>
 */
const INVENTORY_FETCHED_LIBRARIES = [
    'mupdf' => [
        'name' => 'MuPDF.js',
        'licence' => 'AGPL-3.0-or-later',
        'npm' => 'mupdf',
        'native' => 'dist/mupdf-wasm.wasm',
    ],
];

/**
 * Why each licence may be combined with this project's AGPL-3.0-or-later.
 *
 * Keyed by SPDX identifier exactly as composer.lock and package-lock.json
 * spell it. A licence absent from this map is not assumed compatible: it is
 * printed as "à examiner", which is the whole reason the map is here rather
 * than a single reassuring paragraph. The reasoning is deliberately short
 * and specific — a reader checking it wants the clause, not a lecture.
 *
 * @var array<string, string>
 */
const INVENTORY_LICENCE_COMPATIBILITY = [
    'MIT' => 'Licence permissive : compatible.',
    'ISC' => 'Licence permissive : compatible.',
    'BSD-2-Clause' => 'Licence permissive : compatible.',
    'BSD-3-Clause' => 'Licence permissive : compatible.',
    'Apache-2.0' => 'Compatible dans un seul sens : du code Apache-2.0 peut entrer dans une œuvre AGPL-3.0 '
        . '(la FSF la déclare compatible avec la GPLv3, et l\'AGPLv3 §13 étend cette compatibilité), pas l\'inverse.',
    'LGPL-2.1' => 'LGPL v2.1 : la bibliothèque reste sous ses propres termes ; sa section 3 permet en outre '
        . 'de la placer sous la GPL (v2 ou ultérieure), d\'où l\'AGPLv3 via la GPLv3 §13.',
    'LGPL-2.1-only' => 'LGPL v2.1 : la bibliothèque reste sous ses propres termes ; sa section 3 permet en outre '
        . 'de la placer sous la GPL (v2 ou ultérieure), d\'où l\'AGPLv3 via la GPLv3 §13.',
    'LGPL-2.1-or-later' => 'LGPL v2.1 ou ultérieure : la bibliothèque reste sous ses propres termes ; la LGPLv3 '
        . 'est la GPLv3 assortie d\'exceptions, elle-même combinable avec l\'AGPLv3 (§13).',
    'LGPL-3.0' => 'LGPL v3 : la GPLv3 assortie d\'exceptions supplémentaires, combinable avec l\'AGPLv3 (GPLv3 §13).',
    'LGPL-3.0-only' => 'LGPL v3 : la GPLv3 assortie d\'exceptions supplémentaires, combinable avec l\'AGPLv3 '
        . '(GPLv3 §13).',
    'LGPL-3.0-or-later' => 'LGPL v3 ou ultérieure : la GPLv3 assortie d\'exceptions supplémentaires, combinable '
        . 'avec l\'AGPLv3 (GPLv3 §13).',
    'GPL-3.0-or-later' => 'GPL v3 ou ultérieure : la GPLv3 §13 autorise explicitement la combinaison avec une '
        . 'œuvre AGPLv3 ; la partie GPL reste sous GPL, la partie AGPL sous AGPL.',
    'GPL-3.0-only' => 'GPL v3 : la GPLv3 §13 autorise explicitement la combinaison avec une œuvre AGPLv3 ; '
        . 'la partie GPL reste sous GPL, la partie AGPL sous AGPL.',
    'AGPL-3.0-or-later' => 'La licence du projet lui-même.',
    'AGPL-3.0-only' => 'La licence du projet lui-même.',
    'MIT-0' => 'Licence permissive : compatible.',
    'CC0-1.0' => 'Domaine public : compatible.',
    'BlueOak-1.0.0' => 'Licence permissive : compatible.',
    'Unlicense' => 'Domaine public : compatible.',
];

/** What the compatibility table says about a licence this file has never seen. */
const INVENTORY_LICENCE_UNKNOWN = '**À examiner** — licence absente de la table de compatibilité de '
    . '`scripts/dependency-inventory.php`.';

/** A dependency that has published nothing for longer than this is reported, and assessed. */
const INVENTORY_STALE_DAYS = 365;

/**
 * Why a dependency that has published nothing for a year is, or is not, a
 * problem — one sentence each, and whether to consider replacing it in a
 * later version. Written by a person, like the licence verdicts above, and
 * for the same reason: « silent for a year » is a signal, and what it means
 * depends on what the code does and who still maintains the package that
 * pulls it in.
 *
 * A stale package with no entry here is printed as « à examiner » rather
 * than left blank, so a new dependency going quiet is a decision somebody
 * has to write down. Keyed by the name the tables print.
 *
 * @var array<string, string>
 */
const INVENTORY_STALE_ASSESSMENT = [
    'psr/log' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'psr/container' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'psr/http-message' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'psr/http-client' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'psr/http-factory' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'psr/clock' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'psr/simple-cache' => 'Interface figée de quelques lignes : aucun risque, pas de remplacement.',
    'markbaker/complex' => 'Calcul pur, tiré par PhpSpreadsheet (actif) : risque faible, suivre PhpSpreadsheet.',
    'markbaker/matrix' => 'Calcul pur, tiré par PhpSpreadsheet (actif) : risque faible, suivre PhpSpreadsheet.',
    'spomky-labs/base64url' => 'Petit utilitaire tiré par minishlink/web-push (actif) : risque faible, '
        . 'pas de remplacement.',
    'php-http/httplug' => 'Abstraction stable tirée par minishlink/web-push (actif) : risque faible, '
        . 'pas de remplacement.',
    'php-http/promise' => 'Abstraction stable tirée par minishlink/web-push (actif) : risque faible, '
        . 'pas de remplacement.',
    'dasprid/enum' => 'Tiré par bacon/bacon-qr-code : risque faible, pas de remplacement.',
    'aws/aws-crt-php' => 'Tiré par aws/aws-sdk-php (publié très régulièrement) : risque faible, pas de remplacement.',
    'webklex/php-imap' => 'Dépendance directe qui lit des courriels venus de l\'extérieur, sans publication '
        . 'depuis plus d\'un an : une faille y resterait sans correctif ; envisager un remplacement dans une '
        . 'prochaine version.',
    'phar-io/manifest' => 'Outil de développement, non livré : sans effet sur la production.',
    'phar-io/version' => 'Outil de développement, non livré : sans effet sur la production.',
    'staabm/side-effects-detector' => 'Outil de développement, non livré : sans effet sur la production.',
];

/** What the assessment column says about a stale package nobody has written a verdict for. */
const INVENTORY_STALE_UNASSESSED = '**À examiner** — sans publication depuis plus d\'un an et absente de '
    . '`INVENTORY_STALE_ASSESSMENT` dans `scripts/dependency-inventory.php`.';

// Guarded the same way scripts/authz-support.php is: the test suite defines
// DEPENDENCY_INVENTORY_TEST and includes this file for its functions, and
// the command must not run when it does. scripts/check-dependency-age.php
// includes it too, for the same functions — the dependency list it dates
// has to be exactly the one this inventory publishes — and defines
// DEPENDENCY_INVENTORY_LIBRARY for the same reason.
if (!defined('DEPENDENCY_INVENTORY_TEST') && !defined('DEPENDENCY_INVENTORY_LIBRARY')) {
    inventoryMain($argv);
}

/**
 * Every side effect this file has: reads argv, reads the repository, writes
 * to stdout, exits.
 *
 * @param string[] $argv
 */
function inventoryMain(array $argv): void
{
    if (PHP_SAPI !== 'cli') {
        fwrite(STDERR, "dependency-inventory.php is a CLI script.\n");
        exit(1);
    }

    $root = $argv[1] ?? dirname(__DIR__);

    try {
        echo inventoryRender($root);
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'dependency-inventory: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

/**
 * The whole document, for one repository root.
 *
 * One table per surface, each row carrying the version shipped, the licence,
 * the date of the package's most recent publication and — only for a package
 * silent for more than a year — a sentence saying whether that matters. The
 * dates come from scripts/check-dependency-age.php, which passes them in;
 * run on its own this prints « non vérifiée » rather than leave them out.
 *
 * @param array<string, ?DateTimeImmutable>|null $released the most recent publication of each package by the name
 *        the tables print, null where its source did not answer; null when nothing was dated at all
 * @throws RuntimeException when a lock file is missing or unreadable — an
 *         inventory that silently skips a surface is worse than none.
 */
function inventoryRender(string $root, ?array $released = null, ?DateTimeImmutable $now = null): string
{
    $composerLock = inventoryReadJson($root . '/composer.lock');
    $packageJson = inventoryReadJson($root . '/package.json');
    $packageLock = inventoryReadJson($root . '/package-lock.json');

    $php = inventoryComposerPackages($composerLock, 'packages');
    $phpDev = inventoryComposerPackages($composerLock, 'packages-dev');
    $node = inventoryNpmPackages($packageJson, $packageLock);
    $vendored = inventoryVendoredLibraries($root . '/public/assets/vendor', $packageJson, $packageLock);

    $phpRequirement = (string) ($composerLock['platform']['php'] ?? 'voir composer.json');
    $nodeRequirement = (string) ($packageJson['engines']['node'] ?? 'voir package.json');
    $now ??= new DateTimeImmutable();

    $out = "## Dépendances livrées\n\n";
    $out .= "Versions lues dans les fichiers de verrouillage (`composer.lock`, `package-lock.json`) et dans les "
        . "bannières des bibliothèques vendorisées — ce qui a été livré, pas ce qu'une contrainte autorisait. "
        . "« Dernière publication » est la plus récente de toutes les versions, lue chez Packagist, sur le "
        . "registre npm ou, pour les bibliothèques vendorisées, sur le registre npm de leur projet. Une "
        . "dépendance qui n'a rien publié depuis plus d'un an est marquée ⚠️ et évaluée : sans vulnérabilité "
        . "connue, elle est peut-être abandonnée, et une faille qu'on y trouverait demain n'aurait personne pour "
        . "la corriger. Généré par `scripts/dependency-inventory.php` et `scripts/check-dependency-age.php`.\n\n";
    $out .= '**PHP requis :** `' . $phpRequirement . '` — **Node requis (développement seulement) :** `'
        . $nodeRequirement . "`\n\n";
    $out .= inventoryAgeSummary(array_merge($php, $phpDev, $node, $vendored), $released, $now);

    $out .= '### PHP — production (' . count($php) . ")\n\n";
    $out .= "Présentes dans `vendor/` de l'archive installable : c'est ce qui tourne sur l'hébergement.\n\n";
    $out .= inventoryTable($php, '_Aucune._', $released, $now);

    $out .= "\n### PHP — développement (" . count($phpDev) . ")\n\n";
    $out .= "Non livrées. Ce sont les outils dont le verdict fonde cette release.\n\n";
    $out .= inventoryTable($phpDev, '_Aucune._', $released, $now);

    $out .= "\n### JavaScript — développement (" . count($node) . ")\n\n";
    $out .= "Outillage de test et d'analyse uniquement. Le JavaScript de production est du code navigateur "
        . "simple, sans bundler ni Node : rien d'ici n'atteint un visiteur.\n\n";
    $out .= inventoryTable($node, '_Aucune._', $released, $now);

    $out .= "\n### Bibliothèques front-end vendorisées (" . count($vendored) . ")\n\n";
    $out .= "Des fichiers minifiés commités sous `public/assets/vendor/`, version lue dans leur bannière, et "
        . "ceux que `scripts/fetch-vendored-assets.sh` télécharge à la construction de l'archive (MuPDF.js), "
        . "version et empreinte figées dans `package-lock.json`. Ce sont les seules dépendances tierces que "
        . "le navigateur d'un visiteur exécute réellement.\n\n";
    $out .= inventoryTable(
        $vendored,
        '_Aucune trouvée — vérifier le balayage dans `scripts/dependency-inventory.php`._',
        $released,
        $now,
    );
    $out .= inventoryNativeEnginesNote($root, $packageJson);

    $out .= "\n### Compatibilité avec la licence du projet\n\n";
    $out .= "ScoutMagic est publié sous **AGPL-3.0-or-later**. Pour chaque licence rencontrée ci-dessus, "
        . "pourquoi elle peut être combinée avec celle-ci :\n\n";
    $out .= inventoryCompatibilityTable(array_merge($php, $phpDev, $node, $vendored));

    return $out;
}

/** Whole days between a release and now — never negative. */
function inventoryDaysSince(DateTimeImmutable $released, DateTimeImmutable $now): int
{
    return max(0, (int) floor(($now->getTimestamp() - $released->getTimestamp()) / 86400));
}

/**
 * The names with nothing published for longer than the threshold, and the
 * ones nobody could date, in table order.
 *
 * @param array<string, mixed> $rows every row of every surface, by name
 * @param array<string, ?DateTimeImmutable> $released
 * @return array{stale: list<string>, unverified: list<string>}
 */
function inventoryAgeFindings(array $rows, array $released, DateTimeImmutable $now): array
{
    $stale = [];
    $unverified = [];
    foreach (array_keys($rows) as $name) {
        $date = $released[$name] ?? null;
        if ($date === null) {
            $unverified[] = (string) $name;
        } elseif (inventoryDaysSince($date, $now) > INVENTORY_STALE_DAYS) {
            $stale[] = (string) $name;
        }
    }

    return ['stale' => $stale, 'unverified' => $unverified];
}

/**
 * The paragraph above the tables: what the dating found, in a sentence, so
 * a reader does not have to scan four tables for the ⚠️.
 *
 * @param array<string, mixed> $rows
 * @param array<string, ?DateTimeImmutable>|null $released
 */
function inventoryAgeSummary(array $rows, ?array $released, DateTimeImmutable $now): string
{
    if ($released === null) {
        return "**Les dates de publication n'ont pas été vérifiées pour cette release** — la colonne reste « non "
            . "vérifiée ».\n\n";
    }

    $findings = inventoryAgeFindings($rows, $released, $now);
    $datedCount = count($rows) - count($findings['unverified']);
    $out = '';
    if ($datedCount === 0) {
        // Nothing dated is nothing verified: « aucune dépendance ancienne »
        // over a run where every registry failed would be a claim about
        // packages nobody looked at.
        $out .= "**Aucune dépendance n'a pu être datée** — rien n'est vérifié ici, à refaire à la main.\n\n";
    } elseif ($findings['stale'] === []) {
        $out .= '**Parmi les ' . $datedCount . " dépendances datées, aucune n'est restée plus d'un an sans "
            . "publication.**\n\n";
    } else {
        $out .= '**Sans publication depuis plus d\'un an (' . count($findings['stale']) . ') :** `'
            . implode('`, `', $findings['stale']) . "`\n\n";
    }
    if ($findings['unverified'] !== []) {
        $out .= '**Non datées (' . count($findings['unverified']) . ') :** `'
            . implode('`, `', $findings['unverified'])
            . "` — la source n'a pas répondu ou ne donnait pas de date.\n\n";
    }

    return $out;
}

/**
 * Read and decode a JSON file, or refuse loudly.
 *
 * @return array<string, mixed>
 * @throws RuntimeException
 */
function inventoryReadJson(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('missing ' . $path);
    }

    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        throw new RuntimeException($path . ' is not valid JSON');
    }

    return $data;
}

/**
 * The packages of one composer.lock section, at their locked versions.
 *
 * @param array<string, mixed> $lock
 * @return array<string, array{version: string, licence: string}>
 */
function inventoryComposerPackages(array $lock, string $section): array
{
    $rows = [];
    $packages = $lock[$section] ?? [];
    if (!is_array($packages)) {
        return $rows;
    }

    foreach ($packages as $package) {
        if (!is_array($package) || !isset($package['name'], $package['version'])) {
            continue;
        }
        $licence = $package['license'] ?? [];
        $rows[(string) $package['name']] = [
            'version' => (string) $package['version'],
            'licence' => $licence === [] ? '**non déclarée**' : implode(' / ', (array) $licence),
        ];
    }
    ksort($rows);

    return $rows;
}

/**
 * The JavaScript development dependencies, at their locked versions.
 *
 * package-lock.json v3 keys every installed tree under "packages", where the
 * direct dependencies appear as "node_modules/<name>". Only the ones
 * package.json actually asks for are listed: the full tree is several
 * hundred entries and nobody reads it. A declared package the lock does not
 * record is reported as such rather than dropped.
 *
 * @param array<string, mixed> $manifest
 * @param array<string, mixed> $lock
 * @return array<string, array{version: string, licence: string}>
 */
function inventoryNpmPackages(array $manifest, array $lock): array
{
    $dependencies = is_array($manifest['dependencies'] ?? null) ? $manifest['dependencies'] : [];
    $devDependencies = is_array($manifest['devDependencies'] ?? null) ? $manifest['devDependencies'] : [];
    // A downloaded vendored library is declared under `dependencies` for its
    // pin, but it is a browser library, not tooling: it is listed with the
    // vendored ones (inventoryVendoredEntries), once.
    $wanted = array_diff(
        array_merge(array_keys($dependencies), array_keys($devDependencies)),
        array_column(INVENTORY_FETCHED_LIBRARIES, 'npm')
    );
    $packages = is_array($lock['packages'] ?? null) ? $lock['packages'] : [];

    $rows = [];
    foreach ($wanted as $name) {
        $entry = $packages['node_modules/' . $name] ?? null;
        $version = is_array($entry) && isset($entry['version']) ? (string) $entry['version'] : '**absente du lock**';
        $licence = is_array($entry) ? ($entry['license'] ?? null) : null;
        $rows[(string) $name] = [
            'version' => $version,
            'licence' => $licence === null ? '**non déclarée**' : implode(' / ', (array) $licence),
        ];
    }
    ksort($rows);

    return $rows;
}

/**
 * The vendored front-end libraries, version read from each file's banner —
 * or, for one downloaded at build time, from package-lock.json.
 *
 * Driven by the DIRECTORIES actually present, not by the map alone: a
 * library vendored without an entry in INVENTORY_VENDORED_LIBRARIES is
 * listed with "à déclarer" in every column, which is what turns a
 * forgotten update to this file into something a reader of the release
 * notes sees. A mapped library whose file or banner is missing is reported
 * the same way rather than skipped. A downloaded one is listed whether or
 * not this tree fetched it — every artifact ships it — as soon as
 * package.json declares it, which DependencyInventoryTest requires of the
 * real repository.
 *
 * @param array<string, mixed> $packageJson
 * @param array<string, mixed> $packageLock
 * @return array<string, array{version: string, licence: string}>
 */
function inventoryVendoredLibraries(string $vendorDir, array $packageJson = [], array $packageLock = []): array
{
    $rows = [];
    foreach (inventoryVendoredEntries($vendorDir, $packageJson, $packageLock) as $entry) {
        $rows[$entry['name']] = ['version' => $entry['version'], 'licence' => $entry['licence']];
    }
    ksort($rows, SORT_FLAG_CASE | SORT_STRING);

    return $rows;
}

/**
 * One entry per vendored library, with the npm package that dates it — null
 * for a directory nobody declared, which has no upstream to ask.
 *
 * Shared by the inventory and scripts/check-dependency-age.php, so the list
 * the age gate dates is exactly the one the notes publish.
 *
 * @param array<string, mixed> $packageJson
 * @param array<string, mixed> $packageLock
 * @return list<array{name: string, version: string, licence: string, npm: ?string}>
 */
function inventoryVendoredEntries(string $vendorDir, array $packageJson, array $packageLock): array
{
    $entries = [];
    $directories = is_dir($vendorDir) ? array_filter(
        scandir($vendorDir) ?: [],
        static fn (string $entry): bool => $entry !== '.' && $entry !== '..' && is_dir($vendorDir . '/' . $entry)
            && !isset(INVENTORY_FETCHED_LIBRARIES[$entry])
    ) : [];

    foreach ($directories as $directory) {
        $library = INVENTORY_VENDORED_LIBRARIES[$directory] ?? null;
        if ($library === null) {
            $entries[] = [
                'name' => $directory,
                'version' => '**à déclarer dans `scripts/dependency-inventory.php`**',
                'licence' => '**à déclarer**',
                'npm' => null,
            ];
            continue;
        }

        $entries[] = [
            'name' => $library['name'],
            'version' => inventoryBannerVersion($vendorDir . '/' . $library['file'], $library['pattern']),
            'licence' => $library['licence'],
            'npm' => $library['npm'],
        ];
    }
    // Libraries in the map whose directory is gone are not listed: nothing
    // shipped. The freshness gate in scripts/release.sh is what fails on a
    // missing file, and it does so before any release exists.

    $declared = is_array($packageJson['dependencies'] ?? null) ? $packageJson['dependencies'] : [];
    $packages = is_array($packageLock['packages'] ?? null) ? $packageLock['packages'] : [];
    foreach (INVENTORY_FETCHED_LIBRARIES as $library) {
        if (!array_key_exists($library['npm'], $declared)) {
            continue;
        }
        $locked = $packages['node_modules/' . $library['npm']] ?? null;
        $entries[] = [
            'name' => $library['name'],
            'version' => is_array($locked) && is_string($locked['version'] ?? null)
                ? $locked['version']
                : '**absente du lock**',
            'licence' => $library['licence'],
            'npm' => $library['npm'],
        ];
    }

    return $entries;
}

/**
 * One line per downloaded library that carries a compiled engine: the
 * engine's own version, read from node_modules/ — npm ci installed there
 * the same tarball the lock pins, integrity checked, as
 * fetch-vendored-assets.sh does (issue #1955). Empty when none does.
 *
 * @param array<string, mixed> $packageJson
 */
function inventoryNativeEnginesNote(string $root, array $packageJson): string
{
    $declared = is_array($packageJson['dependencies'] ?? null) ? $packageJson['dependencies'] : [];
    $out = '';
    foreach (INVENTORY_FETCHED_LIBRARIES as $library) {
        if (!isset($library['native']) || !array_key_exists($library['npm'], $declared)) {
            continue;
        }
        $version = inventoryInstalledNativeEngine($root, $library);
        $out .= "\n" . $library['name'] . ' embarque le moteur C **MuPDF '
            . ($version ?? '(version illisible — `npm ci` n\'a pas installé la version du lock)')
            . "** compilé en WebAssembly. Ses avis de sécurité (NVD, suivi Debian) sont vérifiés à chaque release "
            . "par `scripts/check-native-advisories.php`, avec le registre d'applicabilité "
            . "`scripts/native-advisories.json`.\n";
    }

    return $out;
}

/**
 * The engine version of a downloaded library as npm installed it, or null
 * unless node_modules/ holds exactly the version package-lock.json pins —
 * the one scripts/build-artifact.sh downloads and ships. An installation
 * left from another revision of the lock is not taken for it (#1955).
 *
 * @param array{npm: string, native?: string} $library
 */
function inventoryInstalledNativeEngine(string $root, array $library): ?string
{
    if (!isset($library['native'])) {
        return null;
    }
    $installed = $root . '/node_modules/' . $library['npm'];
    $lock = is_file($root . '/package-lock.json')
        ? json_decode((string) file_get_contents($root . '/package-lock.json'), true)
        : null;
    $manifest = is_file($installed . '/package.json')
        ? json_decode((string) file_get_contents($installed . '/package.json'), true)
        : null;
    $pinned = is_array($lock) ? ($lock['packages']['node_modules/' . $library['npm']]['version'] ?? null) : null;
    if (!is_string($pinned) || !is_array($manifest) || ($manifest['version'] ?? null) !== $pinned) {
        return null;
    }

    return inventoryNativeEngineVersion($installed . '/' . $library['native']);
}

/**
 * The version of the C library MuPDF compiled into a WebAssembly module, or
 * null when the file is missing or names none (issue #1955).
 *
 * Read from the module's own bytes, not from the npm package's version: the
 * two have always been equal so far, but the advisories are about the
 * engine, and the engine says what it is. MuPDF writes its FZ_VERSION into
 * every file it saves — the comment `% Written by MuPDF 1.28.6` — so that
 * string is in the compiled data of any build; the bare `MuPDF 1.28.6`
 * (its producer string) is the fallback.
 */
function inventoryNativeEngineVersion(string $file): ?string
{
    if (!is_file($file)) {
        return null;
    }
    $bytes = (string) file_get_contents($file);
    foreach (['/Written by MuPDF ([0-9]+\.[0-9]+\.[0-9]+)/', '/MuPDF ([0-9]+\.[0-9]+\.[0-9]+)/'] as $pattern) {
        if (preg_match($pattern, $bytes, $match) === 1) {
            return $match[1];
        }
    }

    return null;
}

/**
 * The version a vendored file's banner declares, or a message a reader
 * cannot mistake for one.
 */
function inventoryBannerVersion(string $file, string $pattern): string
{
    if (!is_file($file)) {
        return '**fichier introuvable** (`' . basename($file) . '`)';
    }

    // The banner is the first few hundred bytes; reading a 200 KB minified
    // bundle whole to find it would be wasteful, and the freshness gate's
    // `grep | head -1` has the same reach.
    $head = (string) file_get_contents($file, false, null, 0, 4096);
    if (preg_match($pattern, $head, $match) !== 1) {
        return '**version illisible dans la bannière**';
    }

    return $match[1];
}

/**
 * One Markdown table: name, version, licence, last publication and — for a
 * package silent for more than a year — what that means.
 *
 * @param array<string, array{version: string, licence: string}> $rows
 * @param array<string, ?DateTimeImmutable>|null $released
 */
function inventoryTable(array $rows, string $emptyNote, ?array $released, DateTimeImmutable $now): string
{
    if ($rows === []) {
        return $emptyNote . "\n";
    }

    $out = "| Paquet | Version | Licence | Dernière publication | Évaluation (sans publication depuis plus "
        . "d'un an) |\n|---|---|---|---|---|\n";
    foreach ($rows as $name => $row) {
        $name = (string) $name;
        $date = $released === null ? null : ($released[$name] ?? null);
        $stale = $date !== null && inventoryDaysSince($date, $now) > INVENTORY_STALE_DAYS;

        if ($date === null) {
            $published = $released === null ? 'non vérifiée' : '**non datée**';
        } else {
            $days = inventoryDaysSince($date, $now);
            $published = $date->format('Y-m-d') . ' (' . ($stale ? '⚠️ ' : '') . $days . ' j)';
        }
        $assessment = $stale ? (INVENTORY_STALE_ASSESSMENT[$name] ?? INVENTORY_STALE_UNASSESSED) : '';

        $out .= '| `' . $name . '` | ' . $row['version'] . ' | ' . $row['licence'] . ' | ' . $published . ' | '
            . $assessment . " |\n";
    }

    return $out;
}

/**
 * The licences actually present, each with the reason it may be combined
 * with AGPL-3.0-or-later — or a flag that nobody has written one yet.
 *
 * A package declaring several licences ("MIT / Apache-2.0") is a choice
 * offered to the user of that package, so each alternative is listed on its
 * own and counted once per package.
 *
 * @param array<string, array{version: string, licence: string}> $rows
 */
function inventoryCompatibilityTable(array $rows): string
{
    $counts = [];
    foreach ($rows as $row) {
        foreach (explode(' / ', $row['licence']) as $licence) {
            $counts[$licence] = ($counts[$licence] ?? 0) + 1;
        }
    }
    ksort($counts, SORT_FLAG_CASE | SORT_STRING);

    $out = "| Licence | Paquets | Compatibilité |\n|---|---|---|\n";
    foreach ($counts as $licence => $count) {
        $out .= '| ' . $licence . ' | ' . $count . ' | ' . inventoryLicenceVerdict($licence) . " |\n";
    }

    return $out;
}

/**
 * The compatibility verdict for one declared licence value.
 *
 * npm records an SPDX *expression*, not always a bare identifier: a
 * dual-licensed package declares `MIT OR Apache-2.0`, and one carrying two
 * obligations at once declares `(MIT AND Zlib)`. Looking either up in the
 * map verbatim finds nothing and reports "à examiner" — which would be a
 * false alarm about two licences the map knows perfectly well, and would
 * fail DependencyInventoryTest's "every shipped licence has a written
 * verdict" on a dependency that raises no question at all.
 *
 * The two operators mean opposite things and are read that way:
 *
 *  - **OR** offers a choice, so the expression is acceptable as soon as
 *    ONE operand is, and the verdict names the one taken. That choice is
 *    a real decision, so it is stated rather than implied.
 *  - **AND** imposes every operand at once, so ALL of them must be
 *    classified; one unknown makes the whole expression unknown.
 *
 * Anything mixing both operators is left to a human. Sorting out the
 * precedence of `(MIT OR Apache-2.0) AND Zlib` against the AGPL is
 * exactly the kind of judgement this file exists to surface, not to make.
 */
function inventoryLicenceVerdict(string $expression): string
{
    // "**non déclarée**" and the vendored "**à déclarer**" markers: not a
    // licence, and not something to look up.
    if (str_starts_with($expression, '**')) {
        return '**À examiner** — aucune licence déclarée.';
    }

    if (isset(INVENTORY_LICENCE_COMPATIBILITY[$expression])) {
        return INVENTORY_LICENCE_COMPATIBILITY[$expression];
    }

    $bare = trim($expression);
    if (str_starts_with($bare, '(') && str_ends_with($bare, ')')) {
        $bare = trim(substr($bare, 1, -1));
    }

    $hasOr = str_contains($bare, ' OR ');
    $hasAnd = str_contains($bare, ' AND ');

    if ($hasOr && $hasAnd) {
        return '**À examiner** — expression SPDX composée (`OR` et `AND`), à trancher à la main.';
    }

    if ($hasOr) {
        foreach (array_map('trim', explode(' OR ', $bare)) as $operand) {
            if (isset(INVENTORY_LICENCE_COMPATIBILITY[$operand])) {
                return 'Au choix ; retenu : **' . $operand . '**. ' . INVENTORY_LICENCE_COMPATIBILITY[$operand];
            }
        }

        return INVENTORY_LICENCE_UNKNOWN;
    }

    if ($hasAnd) {
        $verdicts = [];
        foreach (array_map('trim', explode(' AND ', $bare)) as $operand) {
            if (!isset(INVENTORY_LICENCE_COMPATIBILITY[$operand])) {
                return INVENTORY_LICENCE_UNKNOWN;
            }
            $verdicts[] = '**' . $operand . '** : ' . INVENTORY_LICENCE_COMPATIBILITY[$operand];
        }

        return 'Toutes les conditions s\'appliquent. ' . implode(' ', $verdicts);
    }

    return INVENTORY_LICENCE_UNKNOWN;
}
