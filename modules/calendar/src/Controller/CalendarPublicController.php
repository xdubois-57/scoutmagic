<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Core\View\MonthGrid\MonthGridBuilder;
use Modules\Calendar\Service\CalendarFeedLabelService;
use Modules\Calendar\Service\CalendarPickerService;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Service\IcsBuilder;
use Modules\Calendar\Service\PersonalFeedService;
use Modules\Calendar\Api\VirtualEventViewer;
use Modules\Calendar\Service\VirtualEventRegistry;
use Twig\Environment;

class CalendarPublicController extends AbstractController
{
    /**
     * How far an ICS feed reaches, either way.
     *
     * Bounded on purpose (§6.31): a subscribed client re-fetches these
     * every few hours forever, and "every event ever" is not a thing to
     * ask a provider to enumerate. A year back covers the history anybody
     * scrolls to; two years ahead covers any booking anybody has made.
     */
    private const FEED_MONTHS_BACK = 12;
    private const FEED_MONTHS_AHEAD = 24;

    public function __construct(
        protected Environment $twig,
        private CalendarService $calendarService,
        private CalendarPickerService $calendarPickerService,
        private MonthGridBuilder $monthGridBuilder,
        private PersonalFeedService $personalFeedService,
        private IcsBuilder $icsBuilder,
        private CalendarFeedLabelService $feedLabels,
        private ScoutYearResolver $scoutYearResolver,
        private JournalService $journalService,
        /**
         * Where other modules plug in computed events (§7.6). Optional so
         * the controller stays constructible without one; in practice
         * `public/index.php` always passes the shared registry, which the
         * rental block appends to further down — see
         * Service\VirtualEventRegistry for why that ordering works.
         */
        private ?VirtualEventRegistry $virtualEventRegistry = null,
        /**
         * The unit's name as the site configures it (`site_name`, with the
         * fallback every page uses): what a calendar app lists the
         * subscription under (`X-WR-CALNAME`, #1344), so one among several
         * calendars on a phone says whose it is. Optional, after the
         * registry, so a construction site that does not pass one is intact.
         */
        private string $unitName = 'Unité scoute'
    ) {
    }

    /**
     * GET /calendar — public calendar page. Calendar picker is the same
     * component the chiefs page uses (Service\CalendarPickerService):
     * "Mes évènements" (default) resolves via the visitor's own session
     * email — for an anonymous visitor that degrades gracefully to public
     * calendars only — plus one entry per calendar visible to their role.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $this->calendarService->ensureSectionCalendars();
        $this->calendarService->ensureDefaultCalendar();

        $role = Role::fromString(AuthSession::getRole());
        $effectiveYear = $this->scoutYearResolver->getEffectiveYear(ScoutYearSession::getPreviewId(), $role);
        $email = AuthSession::getEmail() ?? '';

        $eligibleCalendars = $this->calendarService->getVisibleCalendars($role);
        $calendarOptions = $this->calendarPickerService->buildOptions($eligibleCalendars);
        $selectedCalendarId = $this->calendarPickerService->resolveSelectedCalendarId(
            $request->getQuery('calendar'),
            $eligibleCalendars
        );

        // Member page "Link to Calendrier filtered on that section"
        // (§3) — a ?section= query param pre-selects that section's own
        // calendar. It is resolved among the calendars this visitor may
        // SEE, exactly like ?calendar= above: a bogus id, or the id of a
        // section whose calendar is reserved to a higher role, is silently
        // ignored (issue #1928 — resolving it among every section calendar
        // handed an anonymous visitor a chiefs-only calendar).
        $sectionParam = $request->getQuery('section');
        if ($sectionParam !== null && $sectionParam !== '') {
            $requestedSectionId = (int) $sectionParam;
            foreach ($eligibleCalendars as $sectionCalendar) {
                if ($sectionCalendar->sectionId === $requestedSectionId) {
                    $selectedCalendarId = $sectionCalendar->id;
                    break;
                }
            }
        }

        [$year, $month] = $this->resolveRequestedMonth($request->getQuery('month'));

        $calendarIds = $this->calendarPickerService->resolveCalendarIdsForGrid(
            $selectedCalendarId,
            $eligibleCalendars,
            $email,
            // Which calendars « Mes évènements » holds re-resolves the role
            // in this year: the authorization one, never the preview (#1124).
            $this->scoutYearResolver->getAuthorizationYear()->id
        );

        // The reader, as the chiefs' page passes it: a linked retrospective
        // shows its link to the readers its access mode lets in (issue
        // #833). Nobody at all for an anonymous visitor — no access mode
        // publishes its link to one.
        $reader = AuthSession::isAuthenticated()
            ? [$role, $email !== '' ? $email : null, $effectiveYear->id]
            : [null, null, null];

        $events = $this->calendarService->getEventsForGrid($year, $month, $calendarIds);
        $weeks = $this->monthGridBuilder->build(
            $year,
            $month,
            $this->calendarService->toGridEvents($events, ...$reader)
        );

        // Reuses the same GridEvent shape as the grid bars (label, color,
        // and the full data bag incl. calendar-label) so the "Prochains
        // évènements" list and the detail dialog can show which calendar
        // an event belongs to without a separate data structure.
        $upcoming = $this->calendarService->toGridEvents(
            $this->calendarService->getUpcomingEvents($calendarIds, 10),
            ...$reader
        );

        $isAuthenticated = AuthSession::isAuthenticated();
        $personalToken = null;
        if ($isAuthenticated) {
            $userAccountId = AuthSession::getUserAccountId();
            \assert($userAccountId !== null);
            $personalToken = $this->personalFeedService->getOrCreateToken($userAccountId);
        }

        $prevMonth = $month === 1 ? 12 : $month - 1;
        $prevYear = $month === 1 ? $year - 1 : $year;
        $nextMonth = $month === 12 ? 1 : $month + 1;
        $nextYear = $month === 12 ? $year + 1 : $year;

        // The calendar picker changes what this page shows without changing
        // its URL structure (?calendar={id}) — the breadcrumb's own segment
        // must reflect the current selection, same as the chief calendar.
        $selectedCalendarLabel = null;
        foreach ($calendarOptions as $option) {
            if ($option['id'] === $selectedCalendarId) {
                $selectedCalendarLabel = $option['label'];
                break;
            }
        }

        $context = [
            'calendar_options' => $calendarOptions,
            'selected_calendar_id' => $selectedCalendarId,
            'year' => $year,
            'month' => $month,
            'month_label' => $this->monthLabel($year, $month),
            'month_param' => sprintf('%04d-%02d', $year, $month),
            'prev_month_param' => sprintf('%04d-%02d', $prevYear, $prevMonth),
            'next_month_param' => sprintf('%04d-%02d', $nextYear, $nextMonth),
            'weeks' => $weeks,
            'upcoming_events' => $upcoming,
            'is_authenticated' => $isAuthenticated,
            'personal_token' => $personalToken,
            'effective_scout_year_id' => $effectiveYear->id,
        ];
        if ($selectedCalendarLabel !== null) {
            $context['breadcrumb_current'] = 'Calendrier · ' . $selectedCalendarLabel;
        }

        return $this->render('@calendar/public.html.twig', $context);
    }

    /**
     * GET /calendar/feed/{token}.ics — a single supplementary calendar's
     * ICS feed. Reachable by anyone with the link — visibility only
     * restricts display on the public page (see module.json/spec §2).
     *
     * @param array<string, string> $params
     */
    public function calendarFeed(Request $request, array $params): Response
    {
        $calendar = $this->calendarService->findByIcsToken((string) ($params['token'] ?? ''));
        if ($calendar === null) {
            return (new Response('Calendrier introuvable.', 404))->setHeader(
                'Content-Type',
                'text/plain; charset=utf-8'
            );
        }

        // A calendar's own public token has NO identified reader at all, so
        // the viewer carries no email and every provider gives it the
        // least detailed rendering it has (§6.30).
        return $this->icsResponse(
            $calendar->name ?? 'Calendrier',
            $this->calendarService->getAllEventsForCalendar($calendar->id),
            $this->virtualEventsFor([$calendar->id], null)
        );
    }

    /**
     * GET /calendar/feed/unit/{token}.ics — aggregate feed of every
     * configured calendar (sections + supplementary).
     *
     * @param array<string, string> $params
     */
    public function unitFeed(Request $request, array $params): Response
    {
        $token = (string) ($params['token'] ?? '');
        if (!$this->calendarService->isValidUnitFeedToken($token)) {
            return (new Response('Lien invalide.', 404))->setHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        $allCalendarIds = array_map(
            fn($c) => $c->id,
            [...$this->calendarService->getSectionCalendars(), ...$this->calendarService->getSupplementaryCalendars()]
        );

        $events = [];
        foreach ($allCalendarIds as $calendarId) {
            array_push($events, ...$this->calendarService->getAllEventsForCalendar($calendarId));
        }

        return $this->icsResponse(
            $this->unitName . ' — Unité complète',
            $events,
            $this->virtualEventsFor($allCalendarIds, null)
        );
    }

    /**
     * GET /calendar/feed/personal/{token}.ics — personal feed. Always
     * returns a syntactically valid (possibly empty) calendar — an unknown
     * token or a visitor with nothing to show is not an error.
     *
     * @param array<string, string> $params
     */
    public function personalFeed(Request $request, array $params): Response
    {
        $token = (string) ($params['token'] ?? '');
        $effectiveYear = $this->scoutYearResolver->getCurrentPublicYear();

        $events = $this->personalFeedService->getEventsForToken($token, $effectiveYear['id']);

        // The one feed with a real, identified reader — and therefore the
        // only one where a provider may build the detailed rendering
        // (§6.30, §6.32). Enriching the existing personal feed rather than
        // adding a second one is deliberate: two feeds would mean two links
        // to subscribe to and two chances to see the same booking twice.
        $response = $this->icsResponse(
            $this->unitName,
            $events,
            $this->personalFeedService->getVirtualEventsForToken(
                $token,
                $effectiveYear['id'],
                $this->virtualEventRegistry
            )
        );

        // Only once the feed exists: a fetch that failed to build one is
        // nothing a subscribed agenda received (#1867).
        if ($request->getMethod() === 'GET') {
            $this->personalFeedService->recordFeedFetch($token);
        }

        return $response;
    }

    /**
     * POST /calendar/personal-token/regenerate — invalidate the visitor's
     * current personal ICS link and issue a new one (AJAX, JSON).
     *
     * @param array<string, string> $params
     */
    public function regeneratePersonalToken(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $csrf = (string) ($data['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrf)) !== null) {
            return $guard;
        }

        $userAccountId = AuthSession::getUserAccountId();
        if ($userAccountId === null) {
            return $this->json(['success' => false, 'error' => 'Non authentifié.'], 403);
        }

        $token = $this->personalFeedService->regenerateToken($userAccountId);

        $this->journalService->log(
            'calendar',
            'personal_token_regenerated',
            'info',
            'Lien ICS personnel régénéré',
            [],
            $userAccountId
        );

        return $this->json(['success' => true, 'token' => $token]);
    }

    /**
     * @param \Modules\Calendar\Repository\CalendarEvent[] $events
     */
    /**
     * Events other modules compute, for a reader looking at $calendarIds.
     *
     * **The window is bounded**, exactly as the calendar bounds its own
     * feeds: a provider asked for "everything" would be asked to enumerate
     * an unbounded range, and an ICS feed is fetched by a subscribed client
     * every few hours forever.
     *
     * @param int[] $calendarIds
     * @return \Modules\Calendar\Api\VirtualEvent[]
     */
    private function virtualEventsFor(array $calendarIds, ?string $viewerEmail): array
    {
        if ($this->virtualEventRegistry === null || !$this->virtualEventRegistry->hasProviders()) {
            return [];
        }

        $today = new \DateTimeImmutable('today');
        $effectiveYear = $this->scoutYearResolver->getCurrentPublicYear();

        return $this->virtualEventRegistry->collect(
            $today->modify('-' . self::FEED_MONTHS_BACK . ' months'),
            $today->modify('+' . self::FEED_MONTHS_AHEAD . ' months'),
            new VirtualEventViewer(
                Role::fromString('public'),
                $viewerEmail,
                (int) $effectiveYear['id'],
                $calendarIds
            )
        );
    }

    /**
     * @param \Modules\Calendar\Repository\CalendarEvent[] $events
     * @param \Modules\Calendar\Api\VirtualEvent[] $virtualEvents
     */
    private function icsResponse(string $name, array $events, array $virtualEvents = []): Response
    {
        $ics = $this->icsBuilder->build($name, $events, $virtualEvents, $this->feedLabels->current());

        return (new Response($ics))
            ->setHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="calendrier.ics"');
    }

    /**
     * @return array{0: int, 1: int} [year, month]
     */
    private function resolveRequestedMonth(mixed $requested): array
    {
        if (is_string($requested) && preg_match('/^(\d{4})-(\d{2})$/', $requested, $m) === 1) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            if ($month >= 1 && $month <= 12) {
                return [$year, $month];
            }
        }
        return [(int) date('Y'), (int) date('n')];
    }

    private function monthLabel(int $year, int $month): string
    {
        $months = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
            7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
        ];
        return "{$months[$month]} {$year}";
    }
}
