<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\ScoutYearService;
use Core\Cookie\CookieConsentService;
use Core\ExternalSource\ExternalSources;
use Core\GettingStarted\GettingStartedService;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Module\HomeBannerProvider;
use Core\Module\HomeGroupActivityProvider;
use Core\Module\HomePaymentDueProvider;
use Core\Module\HomeNewsProvider;
use Core\Module\HookRegistry;
use Core\Module\SectionResponsableProvider;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\View\SectionRepository;
use Twig\Environment;

class PageController extends AbstractController
{
    private const HOME_NEWS_LIMIT = 5;

    /**
     * The five optional module contributions this controller renders (the
     * home page's banner, news, group-activity and payment bands, and the
     * sections page's responsable names) resolve through the hook
     * registry AT REQUEST TIME (ARCHITECTURE.md §7.4): the controller is
     * constructed once, before any module block ran, and still sees every
     * hook a later block registered — the property that removed this
     * class's six construction sites from the composition root.
     */
    public function __construct(
        protected Environment $twig,
        private SectionRepository $sectionRepository,
        private PrivacyPolicyService $privacyPolicy,
        private SectionService $sectionService,
        private UnitStaffSectionService $unitStaffSectionService,
        private ScoutYearService $scoutYearService,
        private ?HookRegistry $hooks = null,
        // « Bien démarrer dans votre unité » (§8.131, #1812). Optional only
        // so the tests that never look at it keep their construction; the
        // composition root always passes it.
        private ?GettingStartedService $gettingStarted = null
    ) {
    }

    /**
     * GET / — home page.
     *
     * @param array<string, string> $params
     */
    public function home(Request $request, array $params): Response
    {
        // The home page shows ONE band, and this is the order that
        // decides which: what the family still owes, then what happened
        // in their groups, then the unit's editorial banner as a
        // fallback. That order is a BUSINESS RULE, not an optimisation —
        // pages/home.html.twig renders the same three candidates as an
        // if/elseif chain in exactly this sequence, and the two must stay
        // in step.
        //
        // Asking only until one of them answers is what that rule buys:
        // each provider resolves the caller from the session itself and
        // goes to the database to do it, so a band that could no longer
        // be rendered costs nothing. A provider is also free to have
        // side effects the visitor would not understand (marking
        // something seen, for instance), which is a second reason not to
        // ask one whose answer is already unusable.
        $paymentDue = $this->hooks?->getOptional(HomePaymentDueProvider::class)?->getHomePaymentSummaryForCurrentUser();

        // Each provider answers null for a visitor it has nothing to say
        // to — an anonymous one included — so there is nothing to gate on
        // here beyond the priority order itself.
        $groupActivity = $paymentDue !== null
            ? null
            : $this->hooks?->getOptional(HomeGroupActivityProvider::class)?->getHomeActivitySummaryForCurrentUser();

        $bannerHtml = ($paymentDue !== null || $groupActivity !== null)
            ? null
            : $this->hooks?->getOptional(HomeBannerProvider::class)?->getRandomBannerHtml(AuthSession::getRole());

        return $this->render('pages/home.html.twig', [
            'banner_html' => $bannerHtml,
            'news_articles' => $this->hooks?->getOptional(HomeNewsProvider::class)?->getLatestVisibleArticles(
                self::HOME_NEWS_LIMIT,
                AuthSession::getRole()
            ) ?? [],
            'group_activity' => $groupActivity,
            'payment_due' => $paymentDue,
            // Not part of the band above and not in its priority order: a
            // card of its own, under the band, that never pushes aside what
            // the family owes or what happened in their groups.
            'getting_started' => $this->gettingStarted?->cardForCurrentUser(),
        ]);
    }

    /**
     * GET /contact — contact page. This route is public (role_min:
     * 'public', no login required) — unlike /trombinoscope, which shows
     * similar chief info but requires at least 'identified'. Shows the
     * Staff d'U's group photo and roster (name + totem) here anyway
     * (module spec), on the theory that a prospective parent/member needs
     * to know who to reach out to before they've even registered.
     *
     * @param array<string, string> $params
     */
    public function contact(Request $request, array $params): Response
    {
        $staffduSectionId = $this->unitStaffSectionService->ensureSection();
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];

        return $this->render('pages/contact.html.twig', [
            'staffdu_section_id' => $staffduSectionId,
            'staffdu_staff' => $this->sectionService->getSectionStaff($staffduSectionId, $scoutYearId),
            // From the register of external sources (issue #355), which the
            // weekly check and the release gate watch.
            'federation_url' => ExternalSources::FEDERATION_PAGE,
        ]);
    }

    /**
     * GET /sections — sections list. Public route (role_min: 'public'),
     * same precedent as /contact: each card shows the section's staff
     * photo and its designated "responsable" name, already shown publicly
     * elsewhere (/contact, /trombinoscope) for the same audience reason —
     * prospective parents/members browsing before they've registered.
     *
     * @param array<string, string> $params
     */
    public function sections(Request $request, array $params): Response
    {
        $groups = $this->sectionRepository->findAllGroupedByBranch();
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];

        // Resolved once for the whole page, in one pass for every section:
        // the per-section version hydrated the whole staff of each section
        // (151 statements for twelve sections) to show one name apiece.
        $responsableProvider = $this->hooks?->getOptional(SectionResponsableProvider::class);
        $sectionIds = [];
        foreach ($groups as $group) {
            foreach ($group['sections'] as $section) {
                $sectionIds[] = (int) $section['id'];
            }
        }
        $responsables = $responsableProvider !== null && $sectionIds !== []
            ? $responsableProvider->getResponsables($sectionIds, $scoutYearId)
            : [];
        foreach ($groups as &$group) {
            foreach ($group['sections'] as &$section) {
                $section['responsable'] = $responsables[(int) $section['id']] ?? null;
            }
            unset($section);
        }
        unset($group);

        return $this->render('pages/sections.html.twig', [
            'section_groups' => $groups,
            // Where to sew the insignia (issue #473), once for the whole
            // page: the question comes before a family even has an account.
            // From the register of external sources, like the contact page's
            // federation link.
            'insignia_placement_url' => ExternalSources::INSIGNIA_PLACEMENT_PAGE,
        ]);
    }

    /**
     * GET /rgpd — the privacy policy in force (chantier RGPD, IT-06): read
     * through PrivacyPolicyService, archived on this read if it is new,
     * dated by its version.
     *
     * @param array<string, string> $params
     */
    public function rgpd(Request $request, array $params): Response
    {
        return $this->renderPolicy($this->privacyPolicy->current(), false);
    }

    /**
     * GET /rgpd/{version} — one archived version of the privacy policy,
     * the one in force included: a member's page links to the version they
     * took note of. 404 for a version that does not exist. Only a version
     * that is no longer in force says so, with a link to the current one.
     *
     * @param array<string, string> $params
     */
    public function rgpdVersion(Request $request, array $params): Response
    {
        $version = $this->privacyPolicy->find((string) ($params['version'] ?? ''));
        if ($version === null) {
            return $this->notFound();
        }

        // Compared on the hash of the live text, never through current():
        // serving an archive must not depend on archiving another text.
        return $this->renderPolicy($version, !$this->privacyPolicy->isInForce($version));
    }

    /**
     * @param bool $superseded whether $shown is no longer the version in
     *        force — the page then says so
     */
    private function renderPolicy(PrivacyPolicyVersion $shown, bool $superseded): Response
    {
        return $this->render('pages/rgpd.html.twig', [
            'rgpd_content' => $shown->renderedHtml(),
            'policy_version' => $shown->version,
            // A text without the date placeholder still shows its date.
            'policy_date' => $shown->carriesItsDate() ? null : $shown->displayDate(),
            'superseded' => $superseded,
        ]);
    }
}
