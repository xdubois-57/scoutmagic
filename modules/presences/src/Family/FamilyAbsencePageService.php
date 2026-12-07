<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Member\SectionService;
use Core\Module\SectionResponsableProvider;
use Core\Security\UserAccountRepository;
use Core\Service\TextNormalizerService;
use Core\View\DateFilterExtension;
use Modules\Calendar\Api\SectionEventLookupInterface;
use Modules\Presences\Repository\FamilyNote;
use Modules\Presences\Service\PresenceSheetService;

/**
 * The family page of the presences module, « Absences » (#1713, D1, D5,
 * D8–D12): which meetings it shows, the sentences around each switch, and
 * its search.
 *
 * Every right is FamilyAbsenceService's: this class only ever starts from
 * the children it returns for the account, and asks it for the words
 * already said. What it adds is the reading — which two meetings per
 * child by default, what a filter narrows to, and what the family may
 * still do, said in full sentences so the page and the answer to a save
 * cannot word them differently.
 *
 * Instances memoise the sections and their contacts for one request;
 * build one per request, as the composition root does.
 */
class FamilyAbsencePageService
{
    public const PAGE_URL = '/presences/absences';

    /** D9: the default view shows the next two meetings of each child. */
    private const DEFAULT_MEETINGS_PER_CHILD = 2;

    /** The search lists this many meetings at most; children and sections are few. */
    private const SEARCH_MEETING_LIMIT = 5;

    /** @var array<int, array<string, mixed>> section rows, keyed by id */
    private array $sectionRows = [];

    /** @var array<int, string> « e-mail · téléphone », keyed by section id */
    private array $contacts = [];

    public function __construct(
        private FamilyAbsenceService $absences,
        private SectionEventLookupInterface $sectionEvents,
        private SectionService $sections,
        private UserAccountRepository $accounts,
        private ?SectionResponsableProvider $responsables = null
    ) {
    }

    /**
     * The page for this account, narrowed to $filter if given. Null when
     * the filter names a meeting, a child or a section this account does
     * not reach — the caller answers 404, the same as for an id that does
     * not exist.
     */
    public function build(
        string $email,
        int $scoutYearId,
        ?FamilyAbsenceFilter $filter,
        \DateTimeImmutable $now
    ): ?FamilyAbsencePage {
        $children = $this->absences->children($email, $scoutYearId);
        if ($children === []) {
            return $filter === null ? new FamilyAbsencePage(false, []) : null;
        }

        if ($filter === null) {
            $meetings = $this->nextMeetings($children, $now);
            $label = null;
        } else {
            $selection = $this->filtered($children, $filter, $now);
            if ($selection === null) {
                return null;
            }
            [$meetings, $label] = $selection;
        }

        return new FamilyAbsencePage(true, $this->cards($email, $scoutYearId, $meetings, $now), $label);
    }

    /**
     * The row of one (meeting, child) after a write, accepted or refused:
     * what the page puts itself back to (D11). Null for « not found ».
     */
    public function rowAfter(FamilyChangeResult $result, int $scoutYearId, \DateTimeImmutable $now): ?FamilyAbsenceRow
    {
        $meeting = $result->meeting;
        if ($meeting === null) {
            return null;
        }
        $names = $this->authorNames([$result->note]);

        return $this->row($meeting, $result->note, $names, $scoutYearId, $now);
    }

    /**
     * The search of D10, server-side because the names are encrypted:
     * the upcoming meetings of the children's sections, the children, and
     * their sections — nothing else, whatever is typed. An empty query
     * already answers, as on the staff's register.
     *
     * @return array{
     *     meetings: list<array{url: string, label: string, detail: string}>,
     *     children: list<array{url: string, label: string, detail: string}>,
     *     sections: list<array{url: string, label: string, detail: string}>
     * }
     */
    public function search(string $email, int $scoutYearId, string $query, \DateTimeImmutable $now): array
    {
        $results = ['meetings' => [], 'children' => [], 'sections' => []];
        $children = $this->absences->children($email, $scoutYearId);
        if ($children === []) {
            return $results;
        }
        $needle = TextNormalizerService::fold($query);
        $matches = static fn(string $haystack): bool
            => $needle === '' || str_contains(TextNormalizerService::fold($haystack), $needle);

        $seenEvents = [];
        foreach ($this->absences->upcomingMeetings($children, $now) as $meeting) {
            $event = $meeting->event;
            if (isset($seenEvents[$event->id]) || count($results['meetings']) >= self::SEARCH_MEETING_LIMIT) {
                continue;
            }
            $seenEvents[$event->id] = true;
            $date = DateFilterExtension::dateFr($meeting->window->start);
            $longDate = DateFilterExtension::frenchDate($meeting->window->start);
            if ($matches($event->title . ' ' . $date . ' ' . $longDate)) {
                $results['meetings'][] = $this->result(
                    FamilyAbsenceFilter::MEETING,
                    $event->id,
                    $date . ' — ' . $event->title,
                    $this->branchLabel($event->sectionId)
                );
            }
        }

        $seenChildren = [];
        $seenSections = [];
        foreach ($children as $child) {
            if (!isset($seenChildren[$child->memberId]) && $matches($child->displayName())) {
                $seenChildren[$child->memberId] = true;
                $results['children'][] = $this->result(
                    FamilyAbsenceFilter::CHILD,
                    $child->memberId,
                    $child->displayName(),
                    $this->branchLabel($child->sectionId)
                );
            }
            $section = $this->sectionLabel($child->sectionId);
            if (
                !isset($seenSections[$child->sectionId])
                && $matches($section . ' ' . $this->branchLabel($child->sectionId))
            ) {
                $seenSections[$child->sectionId] = true;
                $results['sections'][] = $this->result(FamilyAbsenceFilter::SECTION, $child->sectionId, $section, '');
            }
        }

        return $results;
    }

    /**
     * @return array{url: string, label: string, detail: string}
     */
    private function result(string $kind, int $id, string $label, string $detail): array
    {
        return ['url' => FamilyAbsenceFilter::url($kind, $id), 'label' => $label, 'detail' => $detail];
    }

    /**
     * D9: the next two meetings of each child — of each (child, section),
     * for the rare child who is an animé of two sections.
     *
     * @param list<FamilyChild> $children
     * @return list<FamilyMeeting>
     */
    private function nextMeetings(array $children, \DateTimeImmutable $now): array
    {
        $taken = [];
        $meetings = [];
        foreach ($this->absences->upcomingMeetings($children, $now) as $meeting) {
            $key = $meeting->child->memberId . ':' . $meeting->child->sectionId;
            $taken[$key] = ($taken[$key] ?? 0) + 1;
            if ($taken[$key] <= self::DEFAULT_MEETINGS_PER_CHILD) {
                $meetings[] = $meeting;
            }
        }

        return $meetings;
    }

    /**
     * The meetings a filter narrows to, and the label of its chip — or
     * null when the filter names nothing among this account's children.
     *
     * A meeting filter is the one that shows a meeting that is over: it
     * is where an old link from the agenda lands, and the page then shows
     * what was said, read-only (D5), rather than a refusal.
     *
     * @param list<FamilyChild> $children
     * @return array{0: list<FamilyMeeting>, 1: string}|null
     */
    private function filtered(array $children, FamilyAbsenceFilter $filter, \DateTimeImmutable $now): ?array
    {
        if ($filter->kind === FamilyAbsenceFilter::MEETING) {
            $event = $filter->id > 0 ? $this->sectionEvents->findSectionEvent($filter->id) : null;
            if ($event === null) {
                return null;
            }
            $window = MeetingWindow::of($event);
            $meetings = [];
            foreach ($children as $child) {
                if ($child->sectionId === $event->sectionId) {
                    $meetings[] = new FamilyMeeting($child, $event, $window);
                }
            }

            return $meetings === []
                ? null
                : [$meetings, DateFilterExtension::dateFr($window->start) . ' — ' . $event->title];
        }

        $concerned = array_values(array_filter(
            $children,
            static fn(FamilyChild $child): bool => $filter->kind === FamilyAbsenceFilter::CHILD
                ? $child->memberId === $filter->id
                : $filter->kind === FamilyAbsenceFilter::SECTION && $child->sectionId === $filter->id
        ));
        if ($concerned === []) {
            return null;
        }
        $label = $filter->kind === FamilyAbsenceFilter::CHILD
            ? $concerned[0]->displayName()
            : $this->sectionLabel($concerned[0]->sectionId);

        return [$this->absences->upcomingMeetings($concerned, $now), $label];
    }

    /**
     * @param list<FamilyMeeting> $meetings
     * @return list<FamilyAbsenceCard>
     */
    private function cards(string $email, int $scoutYearId, array $meetings, \DateTimeImmutable $now): array
    {
        $notes = $this->absences->notesFor($email, $scoutYearId, $meetings);
        $names = $this->authorNames(array_merge([], ...array_map('array_values', array_values($notes))));

        $byEvent = [];
        foreach ($meetings as $meeting) {
            $note = $notes[$meeting->event->id][$meeting->child->memberId] ?? null;
            $byEvent[$meeting->event->id]['meeting'] ??= $meeting;
            $byEvent[$meeting->event->id]['rows'][] = $this->row($meeting, $note, $names, $scoutYearId, $now);
        }

        $cards = [];
        foreach ($byEvent as $group) {
            $meeting = $group['meeting'];
            $cards[] = new FamilyAbsenceCard(
                $meeting->event->id,
                $meeting->event->title,
                $this->branchLabel($meeting->event->sectionId),
                $this->sectionLabel($meeting->event->sectionId),
                $this->when($meeting),
                $meeting->window->isOver($now),
                $group['rows']
            );
        }

        return $cards;
    }

    /**
     * One row, every sentence of D5 and D8 written out.
     *
     * @param array<int, string> $names account id => name
     */
    private function row(
        FamilyMeeting $meeting,
        ?FamilyNote $note,
        array $names,
        int $scoutYearId,
        \DateTimeImmutable $now
    ): FamilyAbsenceRow {
        $rules = $this->absences->rules();
        $window = $meeting->window;
        $excused = $note !== null && $note->excused;
        [$hint, $warning] = $this->guidance($meeting, $excused, $scoutYearId, $now);
        $comment = $note?->comment;

        return new FamilyAbsenceRow(
            $meeting->event->id,
            $meeting->child->memberId,
            $meeting->child->displayName(),
            $excused,
            $excused ? !$rules->mayWithdrawExcuse($window, $now) : !$rules->mayExcuse($window, $now),
            $excused ? $this->stamp('Excusé', $note->excusedBy, $note->excusedAt, $names) : null,
            $hint,
            $warning,
            $comment ?? '',
            !$rules->mayWriteComment($window, $now),
            $comment !== null ? $this->stamp('Écrit', $note->commentBy, $note->commentAt, $names) : null
        );
    }

    /**
     * The sentence under the switch (D5): a hint, or — once excusing is
     * closed and nothing was excused — the warning that says whom to call
     * instead. Neither once the meeting is over: the card says
     * « Terminée » and everything is read-only.
     *
     * @return array{0: ?string, 1: ?string} hint, warning
     */
    private function guidance(FamilyMeeting $meeting, bool $excused, int $scoutYearId, \DateTimeImmutable $now): array
    {
        $rules = $this->absences->rules();
        $window = $meeting->window;
        if ($window->isOver($now)) {
            return [null, null];
        }
        if ($window->hasStarted($now)) {
            return ['La réunion a commencé : l\'excuse ne peut plus changer. Vous pouvez encore écrire un mot '
                . $this->until($window) . '.', null];
        }
        $deadline = DateFilterExtension::datetimeFr($rules->excuseDeadline($window));
        if ($rules->mayExcuse($window, $now)) {
            return [$rules->limitEnabled
                ? 'Vous pouvez excuser jusqu\'au ' . $deadline . '.'
                : 'Vous pouvez excuser jusqu\'au début de la réunion.', null];
        }
        if ($excused) {
            return ['Le délai pour excuser est passé ; vous pouvez encore retirer l\'excuse jusqu\'au début '
                . 'de la réunion.', null];
        }
        $contact = $this->staffContact($meeting->event->sectionId, $scoutYearId);

        return [null, 'Trop tard pour excuser en ligne (délai : ' . $deadline . '). '
            . ($contact !== '' ? 'Prévenez le staff : ' . $contact . '.' : 'Prévenez le staff de la section.')];
    }

    /**
     * « Excusé par Marie Dupont le 07/12/2026 à 21:12. » (D8) — without
     * « par » when the account is gone, rather than naming nobody.
     *
     * @param array<int, string> $names
     */
    private function stamp(string $verb, ?int $accountId, ?string $at, array $names): string
    {
        $name = $accountId !== null ? ($names[$accountId] ?? '') : '';
        $when = $at !== null ? DateFilterExtension::datetimeFr($at) : '';

        return $verb
            . ($name !== '' ? ' par ' . $name : '')
            . ($when !== '' ? ' le ' . $when : '')
            . '.';
    }

    /**
     * The authors' names, in one query for the whole page: the account's
     * own first and last name, as the site names an account elsewhere.
     *
     * @param array<int, FamilyNote|null> $notes
     * @return array<int, string>
     */
    private function authorNames(array $notes): array
    {
        $ids = [];
        foreach ($notes as $note) {
            foreach ([$note?->excusedBy, $note?->commentBy] as $id) {
                if ($id !== null) {
                    $ids[$id] = $id;
                }
            }
        }

        $names = [];
        foreach ($this->accounts->findNamesByIds(array_values($ids)) as $id => $name) {
            $names[$id] = trim(($name['first_name'] ?? '') . ' ' . ($name['last_name'] ?? ''));
        }

        return $names;
    }

    /** « jusqu'à 17:30 », or the full date when the meeting ends another day. */
    private function until(MeetingWindow $window): string
    {
        return $window->end->format('Y-m-d') === $window->start->format('Y-m-d')
            ? 'jusqu\'à ' . $window->end->format('H:i')
            : 'jusqu\'au ' . DateFilterExtension::datetimeFr($window->end);
    }

    /** « 12 décembre 2026 · 14:00–17:30 », or « du … au … » for several days. */
    private function when(FamilyMeeting $meeting): string
    {
        $event = $meeting->event;
        $start = $meeting->window->start;
        $end = $meeting->window->end;
        if ($start->format('Y-m-d') !== $end->format('Y-m-d')) {
            return 'du ' . DateFilterExtension::frenchDate($start) . ' au ' . DateFilterExtension::frenchDate($end);
        }
        if ($event->startTime === null) {
            return DateFilterExtension::frenchDate($start);
        }

        return DateFilterExtension::frenchDate($start) . ' · ' . $start->format('H:i')
            . ($event->endTime !== null ? '–' . $end->format('H:i') : '');
    }

    /**
     * D5: « Prévenez le staff : {e-mail et téléphone de la section} ». The
     * e-mail is the section's own (Configuration › Correspondances Desk);
     * a section has no telephone of its own, so the number is its
     * responsable's — the person the site already names as answering for
     * the section — when the trombinoscope module designates one.
     */
    private function staffContact(int $sectionId, int $scoutYearId): string
    {
        if (!isset($this->contacts[$sectionId])) {
            $email = trim((string) ($this->sectionRow($sectionId)['email'] ?? ''));
            $responsable = $this->responsables?->getResponsable($sectionId, $scoutYearId);
            $phone = trim((string) ($responsable->mobile ?? ''));
            if ($phone === '') {
                $phone = trim((string) ($responsable->phone ?? ''));
            }
            $this->contacts[$sectionId] = implode(' · ', array_filter([$email, $phone], static fn(string $part)
                => $part !== ''));
        }

        return $this->contacts[$sectionId];
    }

    private function sectionLabel(int $sectionId): string
    {
        $row = $this->sectionRow($sectionId);

        return PresenceSheetService::sectionLabel($row === [] ? null : $row);
    }

    /** « Louveteaux » — the badge on a card, the detail of a search result. */
    private function branchLabel(int $sectionId): string
    {
        $branch = trim((string) ($this->sectionRow($sectionId)['branch_name'] ?? ''));

        return $branch !== '' ? $branch : $this->sectionLabel($sectionId);
    }

    /**
     * @return array<string, mixed>
     */
    private function sectionRow(int $sectionId): array
    {
        if (!array_key_exists($sectionId, $this->sectionRows)) {
            $this->sectionRows[$sectionId] = $this->sections->findByIds([$sectionId])[$sectionId] ?? [];
        }

        return $this->sectionRows[$sectionId];
    }
}
