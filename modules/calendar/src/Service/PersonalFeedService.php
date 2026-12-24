<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Member\MemberService;
use Core\Member\SectionContactAccess;
use Core\Member\SectionService;
use Core\ScoutYear\AuthorizationYears;
use Core\ScoutYear\AuthorizationYearService;
use Core\Security\Role;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Modules\Calendar\Api\VirtualEventViewer;
use Modules\Calendar\Repository\CalendarEvent;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Presences\Api\PresenceSheetLinkLookupInterface;
use Modules\Retro\Api\RetroEventLinkLookupInterface;

/**
 * The personal ICS feed: a per-user_account bearer token (see
 * calendar_personal_tokens) that resolves — at fetch time, never
 * pre-computed — to the events of the sections where the visitor has
 * linked animés, plus every supplementary calendar visible to their
 * effective role (not just the one flagged "default"). See
 * resolveCalendarIdsForEmail() for the shared resolution logic, also used
 * directly by the chefs calendar page's "Mes évènements" entry.
 */
class PersonalFeedService
{
    public function __construct(
        private CalendarPersonalTokenRepository $tokenRepository,
        private CalendarService $calendarService,
        private CalendarEventRepository $eventRepository,
        private RoleResolver $roleResolver,
        private MemberService $memberService,
        private UserAccountRepository $userAccountRepository,
        private SectionService $sectionService,
        private ?RetroEventLinkLookupInterface $retroEventLinkLookup = null,
        private ?PresenceSheetLinkLookupInterface $presenceSheetLinkLookup = null,
        /**
         * A token is the one reader here with no session at all, so
         * nothing has resolved which scout year they belong to. Access
         * questions about them are therefore asked over the whole
         * authorization set — see resolveVirtualEvents(). Null leaves the
         * feed on the single year it is generated for, which is what it
         * did before this existed.
         */
        private ?AuthorizationYearService $authorizationYearService = null,
        /**
         * The modules that add lines to real events' descriptions
         * (Api\EventDescriptionEnricherInterface). Read HERE and nowhere
         * else: this is the only feed with an identified reader.
         */
        private ?EventDescriptionEnricherRegistry $descriptionEnrichers = null
    ) {
    }

    public function getOrCreateToken(int $userAccountId): string
    {
        $existing = $this->tokenRepository->findTokenByUserAccountId($userAccountId);
        if ($existing !== null) {
            return $existing;
        }

        $token = $this->calendarService->generateToken();
        $this->tokenRepository->setToken($userAccountId, $token);
        return $token;
    }

    public function regenerateToken(int $userAccountId): string
    {
        $token = $this->calendarService->generateToken();
        $this->tokenRepository->setToken($userAccountId, $token);
        return $token;
    }

    /**
     * Note that the personal feed of $token was just served (#1867), so the
     * home page's « Bien démarrer » card can presume an agenda subscribed
     * once two fetches are far enough apart
     * (CalendarPersonalTokenRepository::PRESUMED_SUBSCRIPTION_SECONDS).
     *
     * Called only once the feed has been generated. Counts nothing for a
     * token that matches no link, or a link whose account is gone — those
     * are served an empty calendar too, and nobody is behind them. A valid
     * link whose feed is empty counts: a real subscriber may well have no
     * event to see yet.
     *
     * **Never in the way of the feed.** The calendar has already been built
     * when this runs; a database that refuses the write loses one
     * observation, never the subscriber's agenda.
     */
    public function recordFeedFetch(string $token, ?\DateTimeImmutable $now = null): void
    {
        try {
            $userAccountId = $this->tokenRepository->findUserAccountIdByToken($token);
            if ($userAccountId === null || $this->userAccountRepository->findById($userAccountId) === null) {
                return;
            }

            $this->tokenRepository->recordFeedFetch($userAccountId, $token, $now ?? new \DateTimeImmutable());
        } catch (\PDOException) {
            // Deliberately silent: no journal line per fetch (#1867), and
            // the next refresh records the same fact.
        }
    }

    /**
     * The account behind a token and the role its feed is built with, or
     * null when there is nothing to serve.
     *
     * A token has no session, so SessionRevalidator never asks the login
     * question for it: it is asked here, on every fetch (issue #2043). A
     * deactivated account gets nothing — its role alone would still say
     * `superadmin`. An account whose address reaches no member any more
     * could not sign in either, and reads what an anonymous visitor would:
     * `email` is null, so that no other module takes them for an identified
     * reader and names somebody or shows their own trips.
     *
     * @return array{email: string|null, role: Role}|null
     */
    private function readerOf(string $token, int $scoutYearId): ?array
    {
        $userAccountId = $this->tokenRepository->findUserAccountIdByToken($token);
        $account = $userAccountId === null ? null : $this->userAccountRepository->findById($userAccountId);
        if ($account === null || !$account->isActive) {
            return null;
        }

        $years = $this->authorizationYearService?->resolve() ?? new AuthorizationYears($scoutYearId, [$scoutYearId]);

        if (!$this->roleResolver->isEmailAuthorizedToLoginAcrossYears($account->email, $years)) {
            return ['email' => null, 'role' => Role::PUBLIC];
        }

        return [
            'email' => $account->email,
            'role' => Role::fromString($this->roleResolver->resolve($account->email, $scoutYearId)),
        ];
    }

    /**
     * How far the personal feed reaches, either way — the same bound the
     * public feeds use (§6.31).
     */
    private const FEED_MONTHS_BACK = 12;
    private const FEED_MONTHS_AHEAD = 24;

    /**
     * The virtual events another module contributes to this reader's feed
     * (§6.32).
     *
     * **Enriches the existing personal feed rather than adding a second
     * one.** Two feeds would mean two links to subscribe to and two chances
     * to end up with the same booking twice; one feed with a stable UID per
     * booking means a client that already has an event updates it in place.
     *
     * This is the only ICS path with a real, identified reader, so it is
     * the only one where a provider may build its detailed rendering — and
     * the rights behind that are recomputed here, at generation time, never
     * cached from when the token was issued. A manager who lost their grant
     * yesterday must stop seeing the detail today, and a token that
     * remembered their old rights would be a permanent leak.
     *
     * @return \Modules\Calendar\Api\VirtualEvent[]
     */
    public function getVirtualEventsForToken(
        string $token,
        int $scoutYearId,
        ?VirtualEventRegistry $registry
    ): array {
        if ($registry === null || !$registry->hasProviders()) {
            return [];
        }

        $reader = $this->readerOf($token, $scoutYearId);
        if ($reader === null) {
            return [];
        }
        ['email' => $email, 'role' => $role] = $reader;

        $today = new \DateTimeImmutable('today');

        return $registry->collect(
            $today->modify('-' . self::FEED_MONTHS_BACK . ' months'),
            $today->modify('+' . self::FEED_MONTHS_AHEAD . ' months'),
            new VirtualEventViewer(
                $role,
                $email,
                $scoutYearId,
                $this->calendarIdsFor($email, $role, $scoutYearId),
                // The years a provider may establish this reader's rights
                // in. The feed's own CONTENT stays on $scoutYearId — one
                // year, as every list does; this only says which years may
                // prove that the reader manages something. During a
                // transition an ICS token carries no year of its own, and
                // a manager recruited for the year being prepared would
                // otherwise get a busy block where their colleague gets
                // the booking.
                $this->authorizationYearService?->resolve()->ids() ?? []
            )
        );
    }

    /**
     * Resolve a personal ICS token to its events. Returns an empty array
     * (never an error) for an unknown token or a visitor with no linked
     * animés and no visible supplementary calendars — the ICS feed must
     * still be a syntactically valid, empty calendar in that case.
     *
     * @return CalendarEvent[]
     */
    public function getEventsForToken(string $token, int $scoutYearId): array
    {
        $reader = $this->readerOf($token, $scoutYearId);
        if ($reader === null) {
            return [];
        }
        ['email' => $email, 'role' => $role] = $reader;

        $calendarIds = $this->calendarIdsFor($email, $role, $scoutYearId);
        if (count($calendarIds) === 0) {
            return [];
        }

        $events = $this->eventRepository->findByCalendarIds($calendarIds);
        if ($email === null) {
            // Nobody identified: the events alone, as on the public feeds.
            return $events;
        }

        $enrichers = $this->descriptionEnrichers !== null && $this->descriptionEnrichers->hasEnrichers()
            ? $this->descriptionEnrichers
            : null;
        if ($this->retroEventLinkLookup === null && $this->presenceSheetLinkLookup === null && $enrichers === null) {
            return $events;
        }

        // The only ICS feed with a real, identified viewer — calendarFeed()/
        // unitFeed() have no viewer at all, so neither the retro link
        // (whatever a board's configured link_visibility) nor the
        // attendance-sheet link must ever appear there. Both are resolved
        // HERE, at generation time, for this reader: a token that
        // remembered yesterday's rights would be a permanent leak.
        // One call per enricher for the whole feed (§7.6's first rule),
        // with the reader's rights resolved here, at generation time.
        $enrichedLines = $enrichers?->linesFor(
            array_values(array_map(static fn(CalendarEvent $event): int => $event->id, $events)),
            new VirtualEventViewer(
                $role,
                $email,
                $scoutYearId,
                $calendarIds,
                $this->authorizationYearService?->resolve()->ids() ?? []
            )
        ) ?? [];

        return array_map(function (CalendarEvent $event) use (
            $role,
            $email,
            $scoutYearId,
            $enrichedLines
        ): CalendarEvent {
            $lines = [];

            $board = $this->retroEventLinkLookup?->findLinkedBoardLink(
                $event->id,
                $role,
                $email,
                $scoutYearId
            );
            if ($board !== null) {
                $lines[] = 'Rétrospective : ' . $board->url;
            }

            $sheet = $this->presenceSheetLinkLookup?->findSheetLink(
                $event->id,
                $role,
                $email,
                $scoutYearId
            );
            if ($sheet !== null) {
                $lines[] = 'Prendre les présences : ' . $sheet->url;
            }

            foreach ($enrichedLines[$event->id] ?? [] as $line) {
                $lines[] = $line;
            }

            return $lines === [] ? $event : $this->withAppendedLines($event, $lines);
        }, $events);
    }

    /**
     * CalendarEvent is a readonly DTO — construct a new instance with the
     * lines appended to its description, in plain unescaped text:
     * IcsBuilder escapes the WHOLE description as one unit when it builds
     * the VEVENT block, so appending here (before it ever reaches
     * IcsBuilder) is the only correct place to do this — appending after
     * escaping would double-escape or bypass folding entirely.
     *
     * @param list<string> $lines already-composed « Libellé : url » lines
     */
    private function withAppendedLines(CalendarEvent $event, array $lines): CalendarEvent
    {
        $appended = implode("\n", $lines);
        $description = $event->description !== null && $event->description !== ''
            ? $event->description . "\n\n" . $appended
            : $appended;

        return new CalendarEvent(
            id: $event->id,
            calendarId: $event->calendarId,
            title: $event->title,
            startDate: $event->startDate,
            endDate: $event->endDate,
            startTime: $event->startTime,
            endTime: $event->endTime,
            location: $event->location,
            description: $description,
            sequence: $event->sequence,
            autoCreateRetro: $event->autoCreateRetro,
            createdBy: $event->createdBy,
            updatedAt: $event->updatedAt,
            point: $event->point,
            pointIsManual: $event->pointIsManual
        );
    }

    /**
     * The sections a personal scope can contain at all: active and visible
     * (SectionService::getAllWithBranches()). A section calendar of any other
     * section is in nobody's « Mes évènements » — EventAudienceLookup reads
     * it as unknown rather than as a level nobody would ever be concerned by
     * (#1893).
     *
     * @return list<int>
     */
    public function scopableSectionIds(): array
    {
        return array_map(
            static fn(array $section): int => (int) $section['id'],
            array_values($this->sectionService->getAllWithBranches())
        );
    }

    /**
     * The calendar ids behind both the personal ICS feed AND the "Mes
     * évènements" entry on the chefs calendar page (same underlying
     * scope, just reached via a token there and via the logged-in
     * session's own email here) — every supplementary calendar visible to
     * the viewer's effective role, plus the calendar(s) of any section
     * where they have a linked member (by email) AND whose visibility their
     * effective role satisfies (issue #1348). A chef d'unité's "Staff
     * d'U" events fall out automatically here with no special-casing:
     * once their function is synced into the real "Staff d'U" section
     * (see Core\Member\UnitStaffSectionService), its desk_code is just
     * another entry in their linked sections, exactly like any real
     * section.
     *
     * @return int[]
     */
    public function resolveCalendarIdsForEmail(string $email, int $scoutYearId): array
    {
        return $this->calendarIdsFor(
            $email,
            Role::fromString($this->roleResolver->resolve($email, $scoutYearId)),
            $scoutYearId
        );
    }

    /**
     * @return int[]
     */
    private function calendarIdsFor(?string $email, Role $role, int $scoutYearId): array
    {
        $linkedMembers = $email === null ? [] : $this->memberService->getLinkedMembers($email, $scoutYearId);

        // The one reading of « which sections concern this account »: the same
        // as the staffs page and the gallery (issue #1348).
        $linkedSectionCodes = SectionContactAccess::linkedSectionCodes($linkedMembers);

        $sectionsById = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            $sectionsById[$section['id']] = $section;
        }

        $calendarIds = [];
        foreach ($this->calendarService->getSectionCalendars() as $calendar) {
            $section = $calendar->sectionId !== null ? ($sectionsById[$calendar->sectionId] ?? null) : null;
            // Linked AND allowed (issue #1348): a section calendar reserved to
            // the chefs or to the administrators is not in the personal scope
            // of the section's parents — the rule the notifications follow.
            if (
                $section !== null
                && in_array($section['desk_code'], $linkedSectionCodes, true)
                && $this->calendarService->isVisibleToRole($calendar, $role)
            ) {
                $calendarIds[] = $calendar->id;
            }
        }

        foreach ($this->calendarService->getSupplementaryCalendars() as $calendar) {
            if ($this->calendarService->isVisibleToRole($calendar, $role)) {
                $calendarIds[] = $calendar->id;
            }
        }

        return array_values(array_unique($calendarIds));
    }
}
