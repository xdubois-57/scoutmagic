<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Config\AppClock;
use Modules\Calendar\Api\EventDescriptionEnricherInterface;
use Modules\Calendar\Api\SectionEventLookupInterface;
use Modules\Calendar\Api\VirtualEventViewer;
use Modules\Presences\Repository\PresenceEventLinkRepository;
use Modules\Presences\Service\EventLinkCodes;

/**
 * The family's line in a parent's own agenda (issue #1713, D13):
 *
 *     Prévenir d'une absence : https://…/s/K7m2Qa
 *
 * under each meeting of a section where the reader has a child, leading to
 * the families' page already filtered on that meeting
 * (`/presences/absences?evenement={id}`).
 *
 * - **Personal feed only.** It goes through calendar's
 *   `Api\EventDescriptionEnricherInterface`, which the personal feed alone
 *   reads: a calendar's own feed and the unit feed have no identified
 *   reader, and never carry it.
 * - **Only for a reader with a child in the meeting's section**, by the
 *   same rule as the families' page — `FamilyAbsenceService::children()`,
 *   reused rather than re-derived — and **only while the meeting is not
 *   over** (`MeetingWindow`). Both are recomputed at every generation of
 *   the feed: a child who changes section, or a meeting that ends, loses
 *   its line at the client's next refresh, with nothing to revoke.
 * - **A parent who also staffs the section gets both lines.** The sheet's
 *   « Prendre les présences » comes from `PresenceSheetLinkService`, which
 *   the feed writes before any enricher's line.
 * - **One code per meeting, kept** (kind `family` in
 *   `presences_event_links`), whatever the number of parents: the code
 *   names a meeting, not a reader. It protects nothing — the page checks
 *   the session and the rights — and an ICS file lands in clear at Google
 *   or iCloud, so the line carries no name.
 */
final class FamilyAbsenceAgendaEnricher implements EventDescriptionEnricherInterface
{
    public const LABEL = 'Prévenir d\'une absence : ';

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock the application clock unless a test fixes it
     */
    public function __construct(
        private FamilyAbsenceService $families,
        private SectionEventLookupInterface $sectionEvents,
        private EventLinkCodes $codes,
        private string $baseUrl,
        ?\Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn(): \DateTimeImmutable => AppClock::now();
    }

    public static function pagePath(int $eventId): string
    {
        return '/presences/absences?evenement=' . $eventId;
    }

    public function enricherId(): string
    {
        return 'presences_family';
    }

    public function describeEvents(array $eventIds, VirtualEventViewer $viewer): array
    {
        $base = rtrim(trim($this->baseUrl), '/');
        if (!$viewer->isIdentified() || $eventIds === [] || $base === '') {
            return [];
        }

        $sections = [];
        foreach ($this->families->children((string) $viewer->email, $viewer->scoutYearId) as $child) {
            $sections[$child->sectionId] = true;
        }
        if ($sections === []) {
            return [];
        }

        $now = ($this->clock)();
        $targets = [];
        foreach ($this->sectionEvents->findSectionEvents($eventIds) as $eventId => $event) {
            if (isset($sections[$event->sectionId]) && !MeetingWindow::of($event)->isOver($now)) {
                $targets[$eventId] = self::pagePath($eventId);
            }
        }
        if ($targets === []) {
            return [];
        }

        $lines = [];
        foreach ($this->codes->codesFor($targets, PresenceEventLinkRepository::KIND_FAMILY) as $eventId => $code) {
            $lines[$eventId] = [self::LABEL . $base . '/s/' . $code];
        }

        return $lines;
    }
}
