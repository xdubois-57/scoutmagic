<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Security\AccountActionLog;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Modules\Calendar\Api\EventAudienceLookupInterface;
use Modules\Calendar\Api\SectionEvent;
use Modules\Calendar\Api\SectionEventLookupInterface;
use Modules\Presences\Repository\FamilyNote;
use Modules\Presences\Repository\FamilyNoteRepository;

/**
 * The family side of the presences module (issue #1713): which children an
 * account may speak for, which meetings, and the two writes — the excuse
 * and the word — with the deadlines of D5 applied here, on the server.
 *
 * **The boundary is one rule, recomputed on every call.** A child is
 * reachable when the account's address is one of the child's addresses NOW
 * (`MemberService::memberIdsReachedBy()`: the Desk address on the latest
 * record, or a secondary address still valid) AND the child is an animé of
 * a section at the effective scout year — the composition the staff's own
 * sheet offers. A meeting is reachable when it sits on that section's
 * calendar. Nothing is remembered between calls: a child who changes
 * section, or an address that stops being linked, changes the answer on
 * the next call with nothing to revoke.
 *
 * `getLinkedMembers()` only supplies the profiles, filtered by that rule:
 * it is memoised per instance and carries the session's temporary member
 * (ARCHITECTURE.md §8.42), and a family's word must come from the family —
 * an override shows the page as the member sees it, it does not excuse
 * the child in their name.
 *
 * Every refusal for want of a right is the same `not_found`, whatever its
 * cause, so a caller cannot map out which ids exist.
 *
 * **Journal (D16)**: one `info` line per excuse, withdrawal, word saved or
 * deleted, and per refusal for a deadline — the first
 * REFUSALS_JOURNALED_PER_HOUR of them an hour for one account, issue
 * #2042 — with ids, action and reason, never a name nor the text, so
 * « j'avais pourtant excusé ma fille » has an answer.
 *
 * **Late changes (D14)**: a change saved less than
 * `family_late_change_notify_hours` before the start is told to the
 * section's staff through FamilyChangeNotifier — optional, so a caller
 * built without it writes exactly as before. The family's change is saved
 * first and stays saved: a notification that fails is journaled (ids and
 * the exception's class, never a name nor the word) and the family still
 * gets its answer.
 */
class FamilyAbsenceService
{
    private const MODULE = 'presences';

    /**
     * How far ahead the family-side lists look for meetings. A scout year
     * and a little: the page shows upcoming meetings, and none is planned
     * further out than the year after.
     */
    private const HORIZON_DAYS = 400;

    /**
     * How many times an hour one account may change what it said of one
     * child at one meeting (issue #1934): each late change tells the whole
     * staff, and each one writes to the journal. The word has the wider
     * bound because it saves itself at every pause in the typing.
     *
     * The CHANGE is refused, never the notification alone: an excuse put
     * back without telling the staff would leave them expecting a child who
     * is not coming.
     */
    public const EXCUSE_CHANGES_PER_HOUR = 10;
    public const WORD_CHANGES_PER_HOUR = 30;

    /**
     * Lines written per hour and per account, all children and meetings together, for a change
     * refused because a deadline passed (issue #2042). The refusal itself is
     * always given; the first ones are what answers « I did try ».
     */
    public const REFUSALS_JOURNALED_PER_HOUR = 20;

    public function __construct(
        private MemberService $memberService,
        private SectionService $sectionService,
        private SectionEventLookupInterface $sectionEvents,
        /**
         * Who an event concerns (issue #1933). The section lookup above
         * answers a structural question and leaves authorization to its
         * consumer: without this, a meeting on a section calendar reserved
         * to the animateurs was listed, searched and accepted an excuse
         * on this page, while the calendar, the personal feed and the
         * carpools hid it from the same parent.
         */
        private EventAudienceLookupInterface $audience,
        private FamilyNoteRepository $notes,
        private FamilyAbsenceRules $rules,
        private JournalService $journal,
        private ?FamilyChangeNotifier $lateChanges = null,
        /** Counts an account's changes to one meeting; null leaves them unbounded. */
        private ?AccountActionLog $actions = null
    ) {
    }

    public function rules(): FamilyAbsenceRules
    {
        return $this->rules;
    }

    /**
     * The children this account may speak for, in the order of their
     * names — one entry per (child, section) when a child is an animé of
     * two sections. Empty for an account linked to no animé, including an
     * animateur linked only to their own profile (D2).
     *
     * @return list<FamilyChild>
     */
    public function children(string $email, int $scoutYearId): array
    {
        if (trim($email) === '') {
            return [];
        }

        $reached = array_flip($this->memberService->memberIdsReachedBy($email));
        $linked = [];
        foreach ($this->memberService->getLinkedMembers($email, $scoutYearId) as $profile) {
            if (isset($reached[$profile->memberId])) {
                $linked[$profile->memberId] = $profile;
            }
        }
        if ($linked === []) {
            return [];
        }

        // One query for the linked members, not one per section: the menu
        // asks this on every page an account linked to somebody opens.
        $children = [];
        $sectionsOf = $this->sectionService->getAnimeSectionIdsOfMembers(array_keys($linked), $scoutYearId);
        foreach ($sectionsOf as $memberId => $sectionIds) {
            foreach ($sectionIds as $sectionId) {
                $children[] = new FamilyChild($memberId, $sectionId, $linked[$memberId]);
            }
        }

        usort(
            $children,
            static fn(FamilyChild $a, FamilyChild $b): int
                => [strcasecmp($a->displayName(), $b->displayName()), $a->sectionId]
                    <=> [0, $b->sectionId]
        );

        return $children;
    }

    /**
     * One meeting of one child, if and only if this account may speak for
     * that child and the meeting is on the child's section calendar. A
     * meeting that is over still resolves — the page shows it read-only —
     * and the writes below refuse it.
     */
    public function resolve(string $email, int $scoutYearId, int $eventId, int $memberId): ?FamilyMeeting
    {
        $event = $this->meetingConcerning($email, $scoutYearId, $eventId);
        if ($event === null) {
            return null;
        }
        foreach ($this->children($email, $scoutYearId) as $child) {
            if ($child->memberId === $memberId && $child->sectionId === $event->sectionId) {
                return new FamilyMeeting($child, $event, MeetingWindow::of($event));
            }
        }

        return null;
    }

    /**
     * The section meeting $eventId, if it concerns this account — the
     * question the calendar page, the personal feed and the carpools ask
     * (Calendar\Api\EventAudienceLookupInterface, issue #1933): a meeting
     * on a calendar the account may not see does not exist here either.
     */
    public function meetingConcerning(string $email, int $scoutYearId, int $eventId): ?SectionEvent
    {
        $event = $this->sectionEvents->findSectionEvent($eventId);
        if ($event === null || $this->audience->eventsConcerning([$event->id], $email, $scoutYearId) === []) {
            return null;
        }

        return $event;
    }

    /**
     * Every meeting of each child that is not over yet and concerns this
     * account (issue #1933), soonest first, one FamilyMeeting per (meeting,
     * child). One calendar read per section, however many children share
     * it, and one audience question for the lot.
     *
     * @param list<FamilyChild> $children
     * @return list<FamilyMeeting>
     */
    public function upcomingMeetings(string $email, int $scoutYearId, array $children, \DateTimeImmutable $now): array
    {
        $bySection = [];
        foreach ($children as $child) {
            $bySection[$child->sectionId][] = $child;
        }

        $meetings = [];
        $until = $now->modify('+' . self::HORIZON_DAYS . ' days');
        foreach ($bySection as $sectionId => $sectionChildren) {
            $events = $this->sectionEvents->findSectionEventsInWindow($sectionId, $now->setTime(0, 0), $until);
            foreach ($events as $event) {
                $window = MeetingWindow::of($event);
                if ($window->isOver($now)) {
                    continue;
                }
                foreach ($sectionChildren as $child) {
                    $meetings[] = new FamilyMeeting($child, $event, $window);
                }
            }
        }

        if ($meetings !== []) {
            $concerning = array_flip($this->audience->eventsConcerning(
                array_values(array_unique(array_map(static fn(FamilyMeeting $m): int => $m->event->id, $meetings))),
                $email,
                $scoutYearId
            ));
            $meetings = array_values(array_filter(
                $meetings,
                static fn(FamilyMeeting $m): bool => isset($concerning[$m->event->id])
            ));
        }

        usort(
            $meetings,
            static fn(FamilyMeeting $a, FamilyMeeting $b): int
                => [$a->window->start, $a->event->id, $a->child->displayName()]
                    <=> [$b->window->start, $b->event->id, $b->child->displayName()]
        );

        return $meetings;
    }

    /**
     * What the family said about these meetings, keyed `[eventId][memberId]`
     * — for the (meeting, child) pairs given and nothing else: another
     * family's child at the same meeting is never in the answer, nor even
     * read: the query is scoped to each child, so no other family's word is
     * fetched or decrypted.
     *
     * Access is checked again here, not taken from the FamilyMeeting values:
     * a pair whose child this account no longer reaches today, in this
     * section and year, is dropped before anything is read.
     *
     * @param list<FamilyMeeting> $meetings
     * @return array<int, array<int, FamilyNote>>
     */
    public function notesFor(string $email, int $scoutYearId, array $meetings): array
    {
        $reachable = [];
        foreach ($this->children($email, $scoutYearId) as $child) {
            $reachable[$child->memberId . ':' . $child->sectionId] = true;
        }

        $eventsByChild = [];
        foreach ($meetings as $meeting) {
            $child = $meeting->child;
            if (
                $meeting->event->sectionId === $child->sectionId
                && isset($reachable[$child->memberId . ':' . $child->sectionId])
            ) {
                $eventsByChild[$child->memberId][$meeting->event->id] = true;
            }
        }

        $notes = [];
        foreach ($eventsByChild as $memberId => $eventIds) {
            $found = $this->notes->findByMemberAndEvents($memberId, array_keys($eventIds));
            foreach ($found as $eventId => $note) {
                $notes[$eventId][$memberId] = $note;
            }
        }

        return $notes;
    }

    /**
     * Excuse the child, or withdraw the excuse (D5): excusing closes at the
     * deadline, withdrawing at the start.
     */
    public function setExcused(
        string $email,
        int $scoutYearId,
        ?int $accountId,
        int $eventId,
        int $memberId,
        bool $excused,
        \DateTimeImmutable $now
    ): FamilyChangeResult {
        $meeting = $this->resolve($email, $scoutYearId, $eventId, $memberId);
        if ($meeting === null) {
            return new FamilyChangeResult(FamilyChangeResult::NOT_FOUND);
        }

        $before = $this->noteOf($meeting);
        $action = $excused ? 'excuse' : 'withdraw_excuse';
        if (($before->excused ?? false) === $excused) {
            return new FamilyChangeResult(FamilyChangeResult::ACCEPTED, $meeting, $before, false);
        }

        $refusal = $this->excuseRefusal($meeting->window, $excused, $now);
        if ($refusal !== null) {
            $this->journalRefusal($meeting, $accountId, $action, $refusal);

            return new FamilyChangeResult($refusal, $meeting, $before);
        }
        if (!$this->mayChangeAgain($meeting, $accountId, 'excuse', self::EXCUSE_CHANGES_PER_HOUR)) {
            return new FamilyChangeResult(FamilyChangeResult::TOO_MANY_CHANGES, $meeting, $before);
        }

        $this->notes->saveExcused($eventId, $memberId, $excused, $accountId);
        $this->journalChange(
            $meeting,
            $accountId,
            $action,
            $excused ? 'Absence excusée par la famille' : 'Excuse retirée par la famille'
        );
        $notified = $this->tellStaffIfLate(
            $meeting,
            $scoutYearId,
            $accountId,
            $excused ? FamilyChangeNotifier::EXCUSE : FamilyChangeNotifier::WITHDRAW_EXCUSE,
            $now
        );

        return new FamilyChangeResult(
            FamilyChangeResult::ACCEPTED,
            $meeting,
            $this->noteOf($meeting),
            true,
            $notified
        );
    }

    /**
     * Save the family's word for the staff (D5: until the end of the
     * meeting). A blank word deletes it.
     */
    public function saveComment(
        string $email,
        int $scoutYearId,
        ?int $accountId,
        int $eventId,
        int $memberId,
        ?string $comment,
        \DateTimeImmutable $now
    ): FamilyChangeResult {
        $meeting = $this->resolve($email, $scoutYearId, $eventId, $memberId);
        if ($meeting === null) {
            return new FamilyChangeResult(FamilyChangeResult::NOT_FOUND);
        }

        $before = $this->noteOf($meeting);
        $comment = FamilyNoteRepository::normalize($comment);
        $action = $comment !== null ? 'save_comment' : 'delete_comment';
        if ($before?->comment === $comment) {
            return new FamilyChangeResult(FamilyChangeResult::ACCEPTED, $meeting, $before, false);
        }

        if (!$this->rules->mayWriteComment($meeting->window, $now)) {
            $this->journalRefusal($meeting, $accountId, $action, FamilyChangeResult::OVER);

            return new FamilyChangeResult(FamilyChangeResult::OVER, $meeting, $before);
        }
        if (!$this->mayChangeAgain($meeting, $accountId, 'word', self::WORD_CHANGES_PER_HOUR)) {
            return new FamilyChangeResult(FamilyChangeResult::TOO_MANY_CHANGES, $meeting, $before);
        }

        $this->notes->saveComment($eventId, $memberId, $comment, $accountId);
        $this->journalChange(
            $meeting,
            $accountId,
            $action,
            $comment !== null ? 'Mot de la famille enregistré' : 'Mot de la famille supprimé'
        );
        $change = match (true) {
            $comment === null => FamilyChangeNotifier::DELETED_COMMENT,
            $before?->comment === null => FamilyChangeNotifier::NEW_COMMENT,
            default => FamilyChangeNotifier::CHANGED_COMMENT,
        };
        $notified = $this->tellStaffIfLate($meeting, $scoutYearId, $accountId, $change, $now);

        return new FamilyChangeResult(
            FamilyChangeResult::ACCEPTED,
            $meeting,
            $this->noteOf($meeting),
            true,
            $notified
        );
    }

    /**
     * Whether this deadline refusal still gets a journal line, counted apart
     * from the changes: trying late never spends the change budget.
     */
    private function mayJournalRefusal(?int $accountId): bool
    {
        if ($this->actions === null || $accountId === null) {
            return true;
        }

        // One counter per account, the meeting and the child left out of
        // the key: every past meeting still resolves, so a counter each
        // would multiply the bound by the meetings of the year.
        return $this->actions->claim('presences.refused', $accountId, self::REFUSALS_JOURNALED_PER_HOUR, 60);
    }

    /**
     * Whether the account is within its hourly bound for this child and
     * meeting, counting this change when it is. A refusal is neither
     * counted nor journaled: the line per attempt is part of the flood.
     */
    private function mayChangeAgain(FamilyMeeting $meeting, ?int $accountId, string $what, int $perHour): bool
    {
        if ($this->actions === null || $accountId === null) {
            return true;
        }
        $scope = 'presences.' . $what . ':' . $meeting->event->id . ':' . $meeting->child->memberId;

        return $this->actions->claim($scope, $accountId, $perHour, 60);
    }

    private function noteOf(FamilyMeeting $meeting): ?FamilyNote
    {
        return $this->notes->find($meeting->event->id, $meeting->child->memberId);
    }

    /**
     * Why an excuse change is refused now, or null when it is allowed. The
     * end is checked first so a meeting that is over says so, rather than
     * « started ».
     */
    private function excuseRefusal(MeetingWindow $window, bool $excused, \DateTimeImmutable $now): ?string
    {
        if ($window->isOver($now)) {
            return FamilyChangeResult::OVER;
        }
        if ($excused) {
            if ($window->hasStarted($now)) {
                return FamilyChangeResult::STARTED;
            }

            return $this->rules->mayExcuse($window, $now) ? null : FamilyChangeResult::TOO_LATE_TO_EXCUSE;
        }

        return $this->rules->mayWithdrawExcuse($window, $now) ? null : FamilyChangeResult::STARTED;
    }

    /**
     * $action is one of FamilyChangeNotifier's action constants. Whether
     * the staff was told: false when the change was not late, when there
     * is no notifier, when the section has nobody to tell, and when
     * sending failed — the page never claims a notification that did not
     * leave.
     */
    private function tellStaffIfLate(
        FamilyMeeting $meeting,
        int $scoutYearId,
        ?int $accountId,
        string $action,
        \DateTimeImmutable $now
    ): bool {
        if ($this->lateChanges === null || !$this->rules->isLateChange($meeting->window, $now)) {
            return false;
        }
        try {
            return $this->lateChanges->notify($meeting, $scoutYearId, $action, $accountId, $now);
        } catch (\Throwable $e) {
            $this->journalFailedNotification($meeting, $accountId, $action, $e);

            return false;
        }
    }

    /**
     * The family's change is saved whatever happens here: a journal that
     * fails in turn falls back to the PHP error log, with the same ids and
     * exception classes only — never a name nor the text of the word.
     */
    private function journalFailedNotification(
        FamilyMeeting $meeting,
        ?int $accountId,
        string $action,
        \Throwable $failure
    ): void {
        try {
            $this->journal->log(
                self::MODULE,
                'presences_family_notify_failed',
                'warning',
                'Changement tardif de la famille : notification au staff non envoyée',
                [...$this->context($meeting, $accountId, $action), 'error' => $failure::class],
                $accountId
            );
        } catch (\Throwable $journalFailure) {
            error_log(sprintf(
                'ScoutMagic presences: could not journal presences_family_notify_failed'
                    . ' for event %d, member %d, action %s (%s; journal: %s)',
                $meeting->event->id,
                $meeting->child->memberId,
                $action,
                $failure::class,
                $journalFailure::class
            ));
        }
    }

    private function journalChange(FamilyMeeting $meeting, ?int $accountId, string $action, string $description): void
    {
        $this->journal->log(
            self::MODULE,
            'presences_family_' . $action,
            'info',
            $description,
            $this->context($meeting, $accountId, $action),
            $accountId
        );
    }

    private function journalRefusal(FamilyMeeting $meeting, ?int $accountId, string $action, string $reason): void
    {
        if (!$this->mayJournalRefusal($accountId)) {
            return;
        }
        $this->journal->log(
            self::MODULE,
            'presences_family_change_refused',
            'info',
            'Changement de la famille refusé : délai',
            [...$this->context($meeting, $accountId, $action), 'reason' => $reason],
            $accountId
        );
    }

    /**
     * Ids only, never a name nor the word (ARCHITECTURE.md §8.6).
     *
     * @return array<string, int|string|null>
     */
    private function context(FamilyMeeting $meeting, ?int $accountId, string $action): array
    {
        return [
            'event_id' => $meeting->event->id,
            'member_id' => $meeting->child->memberId,
            'account_id' => $accountId,
            'action' => $action,
        ];
    }
}
