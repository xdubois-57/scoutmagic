<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Member\MemberAccountResolver;
use Core\Member\SectionService;
use Core\Member\SectionStaffAuthorizationService;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Presences\Service\PresenceSheetService;

/**
 * Tells the staff of a section that a family changed something late
 * (issue #1713, D14): « Louveteaux — Jeux de Noël (sam. 12/12) »,
 * « Léa Dupont : excuse retirée par Marie Dupont à 09:40. », leading to
 * the attendance sheet of that meeting.
 *
 * Whether a change is late is not decided here: FamilyAbsenceService asks
 * FamilyAbsenceRules::isLateChange() and calls this only when it is. This
 * class only knows who to tell and what to say.
 *
 * **Who: the animateurs of the child's section at the scout year the
 * family acted in**, with an account on the site. The section's staff
 * roster (`SectionService::getSectionStaff()`) gives the candidates, and
 * each one is confirmed through `SectionStaffAuthorizationService` — the
 * rule that opens the sheet — so a notification never leads someone to a
 * sheet they cannot open. Never another section's chief, never the
 * parent on account of being the parent: a parent who is also an
 * animateur of the section gets the in-app line like any animateur, and
 * no push for their own change (NotificationService::dispatch() skips
 * the actor's outbound copies).
 *
 * **What: never the family's word.** It concerns a minor (D15): a push
 * lands on a lock screen and an e-mail in a mailbox. The body says
 * « nouveau mot de la famille » and the sheet shows the word to whoever
 * may read it. Nothing in this class even receives the text.
 */
class FamilyChangeNotifier
{
    public const TYPE_ID = 'presences.family_change';

    public const EXCUSE = 'excuse';
    public const WITHDRAW_EXCUSE = 'withdraw_excuse';
    public const NEW_COMMENT = 'new_comment';
    public const CHANGED_COMMENT = 'changed_comment';
    public const DELETED_COMMENT = 'deleted_comment';

    private const ACTIONS = [
        self::EXCUSE => 'absence signalée par',
        self::WITHDRAW_EXCUSE => 'excuse retirée par',
        self::NEW_COMMENT => 'nouveau mot de la famille, écrit par',
        self::CHANGED_COMMENT => 'mot de la famille modifié par',
        self::DELETED_COMMENT => 'mot de la famille supprimé par',
    ];

    private const WEEKDAYS = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];

    public function __construct(
        private NotificationService $notifications,
        private SectionService $sections,
        private SectionStaffAuthorizationService $staffAuthorization,
        private UserAccountRepository $accounts,
        private EncryptionService $encryption,
        private MemberAccountResolver $memberAccounts
    ) {
    }

    /**
     * Send the notification for one change. Throws what the notification
     * service throws: the caller has already saved the family's change and
     * decides what a failure here means (FamilyAbsenceService journals it
     * and keeps the change).
     *
     * @param self::EXCUSE|self::WITHDRAW_EXCUSE|self::NEW_COMMENT|self::CHANGED_COMMENT|self::DELETED_COMMENT $action
     * @return bool whether anybody was told: false when the section has no
     *         animateur with an active account
     */
    public function notify(
        FamilyMeeting $meeting,
        int $scoutYearId,
        string $action,
        ?int $authorAccountId,
        \DateTimeImmutable $at
    ): bool {
        $recipients = $this->recipients($meeting->child->sectionId, $scoutYearId);
        if ($recipients === []) {
            return false;
        }

        // A notification's member is the person it is ABOUT (the child),
        // never its recipient: that is what the child's personal-data
        // export and erasure select on.
        $aboutTheChild = array_map(
            static fn(array $recipient): array => [
                'userAccountId' => $recipient['userAccountId'],
                'memberId' => $meeting->child->memberId,
            ],
            $recipients
        );

        $this->notifications->dispatch(
            self::TYPE_ID,
            $aboutTheChild,
            $this->payload($meeting, $action, $authorAccountId, $at),
            $authorAccountId
        );

        return true;
    }

    /**
     * The accounts of the section's animateurs at that year. An animateur
     * is a MEMBER, so every account of theirs is told (#2015): the one of
     * the address on their record of that year, and each one
     * Core\Member\MemberAccountResolver finds for them (current Desk
     * address, confirmed secondary addresses) — each still asked, by its
     * own address, whether it staffs the section that year, the check its
     * own presence screens make. That check accepts any address leading
     * back to the animateur's record, so the Desk address of a young
     * animateur, often a parent's, is told: it is one of the member's
     * accounts, and an account leading to no animateur is told nothing. An
     * animateur with no account, or a deactivated one, is no recipient: there is
     * nobody to deliver to, and NotificationService::dispatch() would drop
     * a deactivated account silently — the page would then tell the family
     * the staff was notified when nobody was.
     *
     * @return list<array{userAccountId: int, memberId: ?int}>
     */
    public function recipients(int $sectionId, int $scoutYearId): array
    {
        $byIndex = [];
        $memberIds = [];
        foreach ($this->sections->getSectionStaff($sectionId, $scoutYearId) as $profile) {
            $memberIds[] = $profile->memberId;
            $email = trim((string) $profile->email);
            if ($email !== '') {
                // Purpose 'email': the one user_accounts.email_blind_index
                // is stored under (issue #1683).
                $byIndex[$this->encryption->blindIndex(mb_strtolower($email), 'email')] = $profile->memberId;
            }
        }

        /** @var array<int, int> $candidates account id => the animateur it is reached through */
        $candidates = [];
        foreach ($byIndex !== [] ? $this->accounts->findIdsByBlindIndexes(array_keys($byIndex)) : [] as $index => $id) {
            $candidates[$id] ??= $byIndex[$index];
        }
        foreach ($this->memberAccounts->accountIdsForMembers($memberIds) as $memberId => $accountIds) {
            foreach ($accountIds as $accountId) {
                $candidates[$accountId] ??= $memberId;
            }
        }

        $recipients = [];
        foreach ($candidates as $accountId => $memberId) {
            $account = $this->accounts->findById($accountId);
            if (
                $account === null
                || !$account->isActive
                || !in_array(
                    $sectionId,
                    $this->staffAuthorization->ownStaffedSectionIds($account->email, $scoutYearId),
                    true
                )
            ) {
                continue;
            }
            $recipients[] = ['userAccountId' => $accountId, 'memberId' => $memberId];
        }

        return $recipients;
    }

    /**
     * @return array{title: string, body: string, url: string}
     */
    public function payload(
        FamilyMeeting $meeting,
        string $action,
        ?int $authorAccountId,
        \DateTimeImmutable $at
    ): array {
        $event = $meeting->event;
        $start = $meeting->window->start;

        return [
            'title' => PresenceSheetService::sectionLabel($this->sections->getSection($meeting->child->sectionId))
                . ' — ' . $event->title
                . ' (' . self::WEEKDAYS[(int) $start->format('w')] . ' ' . $start->format('d/m') . ')',
            'body' => $meeting->child->displayName() . ' : ' . (self::ACTIONS[$action] ?? 'changement par')
                . ' ' . $this->authorName($authorAccountId)
                . ' à ' . $at->setTimezone($start->getTimezone())->format('H:i') . '.',
            'url' => '/chefs/presences/feuille/' . $event->id,
        ];
    }

    /**
     * « Prénom Nom » of the account, as its own profile spells it (D8);
     * « la famille » when the account has no name — never its address.
     */
    private function authorName(?int $accountId): string
    {
        if ($accountId === null) {
            return 'la famille';
        }
        $names = $this->accounts->findNamesByIds([$accountId])[$accountId] ?? null;
        $name = trim(($names['first_name'] ?? '') . ' ' . ($names['last_name'] ?? ''));

        return $name !== '' ? $name : 'la famille';
    }
}
