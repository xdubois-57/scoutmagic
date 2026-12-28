<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\View;

use Core\Creation\CreationToken;
use Core\File\FilePublicIds;
use Core\Maintenance\VersionFile;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

class TwigFactory
{
    /**
     * @param array<string, string> $moduleTemplateDirs Namespace => path mapping for modules
     */
    public static function create(string $templateDir, bool $debug = false, array $moduleTemplateDirs = []): Environment
    {
        $loader = new FilesystemLoader($templateDir);

        // Register module template namespaces
        foreach ($moduleTemplateDirs as $namespace => $path) {
            if (is_dir($path)) {
                $loader->addPath($path, $namespace);
            }
        }

        $cacheDir = self::cacheDirectory(dirname(__DIR__, 2));

        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        $environment = new Environment($loader, [
            'cache' => $debug ? false : $cacheDir,
            'debug' => $debug,
            // ALWAYS on, deliberately — not `$debug`, which is what it was.
            //
            // Without it Twig never re-reads a template it has already
            // compiled: it loads the cached class and does not so much as
            // stat the source. The compiled files are namespaced by
            // VERSION (see cacheDirectory()), so a numbered release does
            // get a fresh directory — but VersionFile::read() falls back
            // to the constant 'dev' when there is no VERSION file, which
            // is exactly what a site deployed from a checkout has. On
            // such an install the namespace NEVER changes, so every
            // deploy after the first served the previous deploy's
            // templates: new controllers passing new variables into old
            // compiled markup, for as long as storage/temp survived.
            // That is a deployment defect, not a caching trade-off.
            //
            // The cost is one filemtime() per template actually used by
            // the request — a handful — against a page that already opens
            // a database connection and runs the schema-hash check. The
            // version namespace stays: it still isolates releases and
            // still lets the updater wipe one cleanly
            // (Task\InstallUpdateHandler::clearCompiledTemplateCache()).
            'auto_reload' => true,
            // HTML everywhere, EXCEPT the plain-text half of an email.
            //
            // Escaping is right for every page and for the HTML body of a
            // message; in a text/plain part it is simply wrong, and
            // silently so — nothing renders it back. A renter called
            // O'Brien read « Bonjour O&#039;Brien », and « c&#039;est
            // votre seul accès » sat in the acknowledgement of every
            // rental request. The templates cannot fix it one variable at
            // a time either: |raw on each of them is the same decision
            // made repeatedly, and forgotten once.
            'autoescape' => static fn (string $name): string|false
                => str_ends_with($name, '.text.twig') ? false : 'html',
        ]);

        // csrf_field(), csrf_token() and get_flash() read the visitor's
        // session, and live in their own extension for that reason: it is
        // what lets Tests\TestTwig replace exactly those on top of this
        // environment (Core\View\SessionFunctionExtension, issue #465).
        $environment->addExtension(new SessionFunctionExtension());

        // creation_field(): the single-use token of a creation form, one
        // more hidden input beside csrf_field() (Core\Creation\CreationGuard).
        $environment->addFunction(new TwigFunction(
            'creation_field',
            [CreationToken::class, 'field'],
            ['is_safe' => ['html']]
        ));

        // Register file_url() function. $variant, when given, must be one
        // of Core\Photo\ImageVariantService's fixed vocabulary ('thumb',
        // 'md') — it's a plain string here (Twig call sites, not user
        // input) rather than re-validated against the service, since the
        // actual security boundary is FileController::variant()'s own
        // check on the URL segment, not this URL-building helper.
        // asset() — a static asset's URL with the release version as a
        // cache-busting query (?v=…), the same mechanism base.html.twig
        // already used for /sw.js. This is what lets the web server give
        // /assets/** a far-future lifetime: the reference changes when a
        // release changes the file, so a year-long cache can never serve
        // a stale script against a new page. Every template reference to
        // /assets/ must go through it — pinned by
        // Tests\Core\View\AssetVersioningTest.
        // `asset_version` rather than `app_version`: the release version
        // does not change between two deploys of the same release, and
        // `main` sits at one release across dozens of merges — so this
        // query string stopped busting anything at all. See
        // Core\Maintenance\AssetVersion. The fallback chain keeps a
        // test-built environment (which sets neither global) working.
        $environment->addFunction(new TwigFunction('asset', function (string $path) use ($environment): string {
            $globals = $environment->getGlobals();
            $version = (string) ($globals['asset_version'] ?? $globals['app_version'] ?? 'dev');

            return $path . '?v=' . rawurlencode($version);
        }));

        $environment->addFunction(new TwigFunction('file_url', function (
            int|string|null $id,
            ?string $variant = null
        ): string {
            // The opaque address (Core\File\FilePublicIds, issue #1109):
            // callers keep passing the numeric id they have.
            return FilePublicIds::urlFor($id, $variant);
        }));

        // Register editable() function — renders editable content.
        //
        // A rich-text block always comes out inside a `.rich-text`
        // element, in configuration mode and outside it alike. That
        // class is what bounds an image nobody sized (app.css § Rich
        // text): the stored HTML is printed with `|raw`, so a 4000px
        // photo pasted into an editable block would otherwise push the
        // page sideways exactly as it did on a news article. Wrapping
        // here rather than at the ten call sites is deliberate — a
        // future template calling editable() gets the rule without
        // having to know it exists. An empty block still renders
        // nothing at all: several call sites (a section's text, the
        // federation blurb) are empty on most installs, and an empty
        // <div> would be a box in a layout for no reason.
        $environment->addFunction(new TwigFunction('editable', function (
            string $key,
            string $default = '',
            string $type = 'rich_text'
        ) use ($environment): string {
            /** @var EditableContentService|null $service */
            $service = $environment->getGlobals()['_editable_content_service'] ?? null;
            $configMode = $environment->getGlobals()['config_mode'] ?? false;

            $value = $service !== null ? $service->get($key, $default) : $default;
            $value = $value ?? $default;

            $richTextClass = $type === 'rich_text' ? ' rich-text' : '';

            if ($configMode) {
                return '<div class="editable-content' . $richTextClass . '"'
                    . ' data-key="' . htmlspecialchars($key, ENT_QUOTES) . '"'
                    . ' data-type="' . htmlspecialchars($type, ENT_QUOTES) . '">'
                    . '<div class="editable-overlay"><button class="btn btn-sm btn-outline-primary '
                    . 'editable-edit-btn"><i class="bi bi-pencil"></i> Modifier</button></div>'
                    . $value
                    . '</div>';
            }

            $value = (string) $value;
            if ($richTextClass === '' || trim($value) === '') {
                return $value;
            }

            return '<div class="rich-text">' . $value . '</div>';
        }, ['is_safe' => ['html']]));

        // Register editable_image() function — renders editable image.
        // The "no image yet" case must still render the same overlay/
        // editable-edit-btn as the "already has an image" case (same
        // pattern already followed by member_photo()/section_photo()
        // below) — a bare placeholder box with no button was a real bug:
        // clicking it did nothing, since editable.js only wires up
        // .editable-edit-btn elements.
        $environment->addFunction(new TwigFunction('editable_image', function (
            string $key,
            string $alt = '',
            string $cssClass = 'img-fluid rounded'
        ) use ($environment): string {
            /** @var EditableContentService|null $service */
            $service = $environment->getGlobals()['_editable_content_service'] ?? null;
            $configMode = $environment->getGlobals()['config_mode'] ?? false;

            $fileId = $service !== null ? $service->get($key) : null;
            // The stored value is a bare id with no foreign key: it can
            // outlive its file (#1109). No address means no image — the
            // placeholder, never an `<img src="">` pointing at this page.
            $url = $fileId !== null && $fileId !== '' ? FilePublicIds::urlFor((int) $fileId, 'md') : '';
            $hasImage = $url !== '';

            if ($configMode) {
                $img = $hasImage
                    ? '<img src="' . $url . '" alt="' . htmlspecialchars(
                        $alt,
                        ENT_QUOTES
                    ) . '" class="' . htmlspecialchars($cssClass, ENT_QUOTES) . '">'
                    : '<div class="d-flex align-items-center justify-content-center bg-body-secondary rounded" '
                        . 'style="min-height:200px;">'
                        . '<span class="text-body-secondary"><i class="bi bi-image"></i> '
                        . 'Cliquer pour ajouter une image</span>'
                        . '</div>';
                $buttonLabel = $hasImage ? 'Changer' : 'Ajouter';

                return '<div class="editable-image" data-key="' . htmlspecialchars(
                    $key,
                    ENT_QUOTES
                ) . '" data-type="image">'
                    . '<div class="editable-overlay"><button class="btn btn-sm btn-outline-primary '
                    . 'editable-edit-btn"><i class="bi bi-camera"></i> ' . $buttonLabel . '</button></div>'
                    . $img
                    . '</div>';
            }

            if ($hasImage) {
                // Deliberately NOT loading="lazy": this renders the home
                // page's hero — usually the largest paint on the page —
                // and lazy-loading the LCP image delays it for no saving
                // (there is one editable image per page, not dozens).
                return '<img src="' . $url . '" alt="' . htmlspecialchars(
                    $alt,
                    ENT_QUOTES
                ) . '" class="' . htmlspecialchars($cssClass, ENT_QUOTES) . '" decoding="async">';
            }

            return '';
        }, ['is_safe' => ['html']]));

        // Register member_photo() function — core "photo per person per year"
        // component (ARCHITECTURE.md §8): resolves the member's photo for the
        // site's current scout year (with fallback to the most recent earlier
        // photo — see Core\Photo\MemberPhotoService). When none exists, falls
        // back to the same "initials in a filled circle" avatar used for the
        // logged-in account menu (partials/nav.html.twig), sized to the same
        // box as a real photo so grids stay aligned. In configuration mode,
        // renders the same click-to-replace overlay as editable_image().
        // The $editable parameter is an explicit opt-in for the one other
        // place a non-config-mode user may replace their own photo (the
        // member page, outside configuration mode) — config_mode remains
        // the trigger everywhere else. Server-side authorization for the
        // resulting upload is enforced by UploadController, never by this
        // flag alone (see Core\Http\Controller\UploadController::store()).
        $environment->addFunction(new TwigFunction('member_photo', function (
            int $memberId,
            string $alt = '',
            string $cssClass = 'rounded-circle',
            bool $editable = false
        ) use ($environment): string {
            /** @var \Core\Photo\MemberPhotoService|null $service */
            $service = $environment->getGlobals()['_member_photo_service'] ?? null;
            $scoutYearId = (int) ($environment->getGlobals()['effective_scout_year_id'] ?? 0);
            $configMode = $environment->getGlobals()['config_mode'] ?? false;

            $fileId = ($service !== null && $scoutYearId > 0) ? $service->resolveFileId($memberId, $scoutYearId) : null;

            if ($fileId !== null) {
                // loading="lazy": the trombinoscope and rosters render one
                // of these per member, each /files/… request a full
                // application boot — only the visible ones should fire.
                $img = '<img src="' . FilePublicIds::urlFor((int) $fileId, 'thumb') . '" alt="' . htmlspecialchars(
                    $alt,
                    ENT_QUOTES
                ) . '" class="' . htmlspecialchars($cssClass, ENT_QUOTES) . '" loading="lazy" decoding="async">';
            } else {
                $initials = mb_strtoupper(mb_substr(trim($alt), 0, 2));
                $img = '<div class="' . htmlspecialchars(
                    $cssClass,
                    ENT_QUOTES
                ) . ' member-photo-placeholder" title="' . htmlspecialchars($alt, ENT_QUOTES) . '">'
                    . '<span class="member-photo-initials d-inline-flex align-items-center justify-content-center '
                    . 'rounded-circle bg-primary text-white fw-bold">'
                    . htmlspecialchars($initials, ENT_QUOTES)
                    . '</span></div>';
            }

            if (($configMode || $editable) && $scoutYearId > 0) {
                $key = $memberId . ':' . $scoutYearId;
                return '<div class="editable-image" data-key="' . htmlspecialchars(
                    $key,
                    ENT_QUOTES
                ) . '" data-context="member_photo">'
                    . '<div class="editable-overlay"><button class="btn btn-sm btn-outline-primary '
                    . 'editable-edit-btn"><i class="bi bi-pencil"></i></button></div>'
                    . $img
                    . '</div>';
            }

            return $img;
        }, ['is_safe' => ['html']]));

        // Register person_avatar() function — THE way this site draws a
        // person: a circle holding their photo if one is known, their
        // initials if not (Core\View\PersonAvatar, which owns the
        // markup). One component behind the member entries in the mobile
        // menu, the connected person in the header and in that menu, and
        // the author of a message in a discussion group.
        //
        // Which photo depends on WHICH IDENTITY the avatar stands for,
        // and the two are never mixed: `member_id` resolves the member's
        // photo for the effective scout year (Core\Photo\
        // MemberPhotoService, editable on the member page), `account_id`
        // resolves the login's own (Core\Photo\AccountPhotoService,
        // editable on "Mon compte"). Passing a member id and falling
        // back to the account's photo would put a parent's face on their
        // child's menu entry, so it does not.
        //
        // `editable: true` only OFFERS the click-to-replace overlay —
        // Controller\UploadController re-authorises every upload on its
        // own, and a flag in a template is never sufficient.
        $environment->addFunction(new TwigFunction('person_avatar', function (
            string $name,
            array $options = []
        ) use ($environment): string {
            $memberId = (int) ($options['member_id'] ?? 0);
            $accountId = (int) ($options['account_id'] ?? 0);
            $size = (int) ($options['size'] ?? 40);
            $editable = (bool) ($options['editable'] ?? false);
            $extraClass = (string) ($options['class'] ?? '');

            $globals = $environment->getGlobals();
            $scoutYearId = (int) ($globals['effective_scout_year_id'] ?? 0);

            $fileId = null;
            $editableTarget = null;

            if ($memberId > 0) {
                /** @var \Core\Photo\MemberPhotoService|null $memberPhotos */
                $memberPhotos = $globals['_member_photo_service'] ?? null;
                $fileId = ($memberPhotos !== null && $scoutYearId > 0)
                    ? $memberPhotos->resolveFileId($memberId, $scoutYearId)
                    : null;
                if ($editable && $scoutYearId > 0) {
                    $editableTarget = ['context' => 'member_photo', 'key' => $memberId . ':' . $scoutYearId];
                }
            } elseif ($accountId > 0) {
                /** @var \Core\Photo\AccountPhotoService|null $accountPhotos */
                $accountPhotos = $globals['_account_photo_service'] ?? null;
                $fileId = $accountPhotos?->resolveFileId($accountId);
                if ($editable) {
                    $editableTarget = ['context' => 'account_photo', 'key' => (string) $accountId];
                }
            }

            return \Core\View\PersonAvatar::render($name, $fileId, $size, $editableTarget, $extraClass);
        }, ['is_safe' => ['html']]));

        // Register section_photo() function — "photo of the staff" (all
        // chiefs of a section, together) shown on the Staffs page. Same
        // per-year-with-fallback resolution and config-mode click-to-
        // replace overlay as member_photo() above, keyed by section
        // instead of member — see Core\Photo\SectionPhotoService. Unlike
        // member_photo(), there's no per-person initials fallback: with no
        // photo and outside config mode this renders nothing at all
        // (matches editable_image()'s own "nothing to show" behavior), so
        // an ordinary member sees no empty box for a section that's never
        // had one uploaded. The image is always already cropped to a 4:3
        // landscape rendition by Core\Photo\SectionPhotoProcessor before
        // it's ever stored — the inline aspect-ratio/object-fit here is
        // just a display-time safety net, not the actual crop.
        // The empty placeholder (config mode, no photo yet) takes its fill and
        // its text from the theme — `bg-body-secondary` + `text-body-secondary`
        // — never from `bg-light`, which is a fixed pale colour: with the
        // theme's own `text-muted` going pale in dark mode the instruction
        // was unreadable (#1767). editable_image() follows the same rule.
        $environment->addFunction(new TwigFunction('section_photo', function (
            int $sectionId,
            string $alt = '',
            string $cssClass = 'w-100 rounded'
        ) use ($environment): string {
            /** @var \Core\Photo\SectionPhotoService|null $service */
            $service = $environment->getGlobals()['_section_photo_service'] ?? null;
            $scoutYearId = (int) ($environment->getGlobals()['effective_scout_year_id'] ?? 0);
            $configMode = $environment->getGlobals()['config_mode'] ?? false;

            $fileId = ($service !== null && $scoutYearId > 0)
                ? $service->resolveFileId($sectionId, $scoutYearId)
                : null;
            $imgStyle = 'aspect-ratio:4/3;object-fit:cover;';

            if ($configMode && $scoutYearId > 0) {
                $key = $sectionId . ':' . $scoutYearId;
                if ($fileId !== null) {
                    $img = '<img src="' . FilePublicIds::urlFor((int) $fileId, 'md') . '" alt="' . htmlspecialchars(
                        $alt,
                        ENT_QUOTES
                    ) . '" class="' . htmlspecialchars($cssClass, ENT_QUOTES) . '" style="' . $imgStyle . '">';
                } else {
                    $img = '<div class="d-flex align-items-center justify-content-center bg-body-secondary rounded '
                        . htmlspecialchars(
                            $cssClass,
                            ENT_QUOTES
                        ) . '" style="' . $imgStyle . '">'
                        . '<span class="text-body-secondary"><i class="bi bi-image"></i> '
                        . 'Cliquer pour ajouter la photo du staff</span></div>';
                }
                return '<div class="editable-image" data-key="' . htmlspecialchars(
                    $key,
                    ENT_QUOTES
                ) . '" data-context="section_photo">'
                    . '<div class="editable-overlay"><button class="btn btn-sm btn-outline-primary '
                    . 'editable-edit-btn"><i class="bi bi-camera"></i> Changer</button></div>'
                    . $img
                    . '</div>';
            }

            if ($fileId !== null) {
                // loading="lazy" is safe against layout shift here: the
                // aspect-ratio style reserves the box before the bytes land.
                return '<img src="' . FilePublicIds::urlFor((int) $fileId, 'md') . '" alt="' . htmlspecialchars(
                    $alt,
                    ENT_QUOTES
                ) . '" class="' . htmlspecialchars(
                    $cssClass,
                    ENT_QUOTES
                ) . '" style="' . $imgStyle . '" loading="lazy" decoding="async">';
            }

            return '';
        }, ['is_safe' => ['html']]));

        // Register text normalization filters (normalize_name/totem/phone/address)
        $environment->addExtension(new TextNormalizerExtension());
        // phone() (Core\View\PhoneExtension) — a phone number that can be
        // called, texted or copied (docs/chantiers/CHANTIER-telephone.md).
        $environment->addExtension(new PhoneExtension());

        // compact_html (Core\View\CompactHtmlExtension) — the navigation
        // partial's indentation stripper.
        $environment->addExtension(new CompactHtmlExtension());
        // Every way a template may render a stored date, in one place —
        // so a test environment gets the real filters in one line rather
        // than stubbing the one it noticed (Core\View\DateFilterExtension).
        $environment->addExtension(new DateFilterExtension());

        // How a person is named — the totem, the legal identity, or both
        // (Core\View\MemberNameFilterExtension).
        $environment->addExtension(new MemberNameFilterExtension());
        // Money and file sizes, in the forms a Belgian reader expects
        // (Core\View\FormatFilterExtension).
        $environment->addExtension(new FormatFilterExtension());
        // The three filters that hand Twig HTML it must not escape, and
        // therefore owe the escaping themselves
        // (Core\View\RichTextFilterExtension).
        $environment->addExtension(new RichTextFilterExtension());

        // Six extensions, and NO addFilter() call anywhere in this
        // method — that is the point of the three above, not a tidying.
        // Every filter a template may use now comes from an extension, so
        // a test that renders a production template gets the real list in
        // six lines instead of re-implementing the one filter it noticed
        // it was missing.
        //
        // The functions that read the session are an extension too; the
        // others stay closures here, and Tests\TestTwig renders them for
        // real — no test may register its own copy of any of them.
        // `Tests\Core\View\TestEnvironmentsUseTheRealFactoryTest` holds
        // both rules (issue #465).

        return $environment;
    }

    /**
     * Compiled-template cache directory, namespaced by the installed
     * version (`storage/temp/twig_cache/{version}`).
     *
     * Outside debug mode `auto_reload` is off, so Twig never re-checks a
     * compiled template against its `.twig` source — and Twig's cache key
     * derives from the template *name*, not its contents, so an updated
     * template maps to the exact same cache entry as the old one. With a
     * single flat directory that meant a deployment could change a
     * template on disk and the site would keep serving the previous
     * version's compiled class indefinitely, silently — a real production
     * incident (a nav/layout change that installed correctly and never
     * appeared).
     *
     * Scoping the directory by `Core\Maintenance\VersionFile` makes that
     * self-healing: every deployment path that matters writes VERSION
     * (`scripts/release.sh` commits it; `Task\InstallUpdateHandler` writes
     * it as its last step, for stable releases and `dev-{sha}` builds
     * alike), so the first request after an update simply looks in a
     * directory that doesn't exist yet and compiles fresh. Crucially this
     * needs no cooperation from whatever *installer* performed the
     * update — unlike clearing the cache from `InstallUpdateHandler`,
     * which only helps once the new installer is itself the one running.
     *
     * The one case this deliberately does not cover: editing a `.twig`
     * file in place without changing VERSION (a hand-edit over FTP). That
     * is what `debug` mode is for.
     */
    private static function cacheDirectory(string $basePath): string
    {
        // VERSION is developer-controlled, never user input, but it ends up
        // in a filesystem path — keep it to characters that cannot escape
        // the cache root regardless of what a future release writes there.
        $namespace = preg_replace('/[^A-Za-z0-9._-]/', '_', VersionFile::read($basePath)) ?? '';
        $namespace = trim($namespace, '.');

        return $basePath . '/storage/temp/twig_cache/' . ($namespace !== '' ? $namespace : 'unknown');
    }
}
