<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Service;

use Core\Member\SectionMembershipRepository;
use Modules\Groups\Repository\DiscussionGroup;
use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\GroupSectionRepository;
use Modules\Groups\Repository\Post;
use Modules\Groups\Repository\Reply;

/**
 * Who may read, post in, and moderate a group.
 *
 * Membership has one mechanism and two sources, unioned:
 *
 * - derived — every member with a LIVE membership period in one of the
 *   group's sections for the group's scout year
 *   (SectionMembershipRepository::hasLivePeriod()). Never materialised as
 *   rows: resolved per request against Core\Member\SectionMembershipRepository,
 *   so a Desk import that moves a member between sections takes effect on
 *   the next request with nothing to re-sync.
 * - explicit — a discussion_group_members row, which also carries the
 *   moderator flag.
 *
 * Live, not « any period that year »: the maintainer's rule is that a
 * family whose child changed section loses the former section's group as
 * soon as the period there is closed — a closed period is history, not
 * membership. A period the year's end closed is still live: that is the
 * rollover, not a departure, and it is what keeps a past year's group
 * readable by the people who were in the section when that year ended.
 * Membership history only, never section visibility: a section that is
 * hidden or made inactive must not silently cut off the members who
 * legitimately belong to its group.
 *
 * Everything is decided from an already-resolved GroupSessionContext —
 * never $_SESSION, never a cached membership: the effective scout year is
 * re-resolved by the Controller on every request.
 */
class GroupAccessService
{
    /**
     * The one sentence for "nothing here can sign this write" —
     * authorMemberIdFor() below returning null, checked again by every
     * action that needs an author member.
     *
     * Reaching it means the composer was rendered on a state
     * canParticipate() refuses, which it no longer is: it is the
     * belt-and-braces server-side twin of that refusal, not the way a
     * member is meant to learn about it.
     */
    public const NO_AUTHOR_MEMBER_MESSAGE = 'Aucun membre de ce groupe n\'est associé à votre compte.';

    /**
     * The one sentence for every archived group, whatever archived it
     * (issue #1350) — canParticipate()'s refusal.
     */
    public const ARCHIVED_MESSAGE = 'Ce groupe est archivé : vous pouvez encore le consulter, mais plus y participer.';

    public function __construct(
        private GroupMemberRepository $memberRepository,
        private GroupSectionRepository $sectionRepository,
        private SectionMembershipRepository $membershipRepository,
        private GroupArchiveRule $archiveRule
    ) {
    }

    public function canRead(DiscussionGroup $group, GroupSessionContext $context): bool
    {
        if ($context->isSiteAdmin()) {
            return true;
        }

        if ($this->explicitRowFor($group, $context) !== null) {
            return true;
        }

        return $this->isDerivedMember($group, $context);
    }

    /**
     * May this session START a conversation here — canParticipate() plus
     * the group's own posting policy.
     *
     * The policy is about posts and nothing else: a group set to
     * "moderators only" still lets every member comment, react and answer
     * a poll (canParticipate(), which is what those actions check). A
     * group nobody may answer is not a restricted group, it is a
     * noticeboard, and "archivé" already means that.
     *
     * Staff d'U needs no grant to publish in such a group: a site admin
     * is an implicit moderator of every group (GroupSessionContext::
     * isSiteAdmin(), which canModerate() reads first).
     */
    public function canPost(DiscussionGroup $group, GroupSessionContext $context): PostPermission
    {
        $participation = $this->canParticipate($group, $context);
        if (!$participation->allowed) {
            return $participation;
        }

        // A post is recorded against a member (discussion_group_posts.
        // author_member_id, NOT NULL), so a session with no member to
        // record against cannot start a conversation here however wide
        // its role is — and the composer must say that instead of being
        // offered and then refusing the message.
        //
        // HERE and not in canParticipate(), and the difference is not a
        // detail: canParticipate() is also what gates answering a poll,
        // and an ACCOUNT-scoped ballot needs no member at all — Service\
        // PollService::voterFor() records it under `a:{userAccountId}`
        // with a null member_id. Refusing on the shared permission took
        // that vote away from a session the schema was perfectly happy
        // to record. The rule is therefore attached to the operation
        // whose column actually requires a member, never to the
        // permission every write shares.
        //
        // For a member of the group this is unreachable: canRead() passes
        // on exactly the membership authorMemberIdFor() resolves. What it
        // really answers is the site admin who reaches a group through
        // the implicit-moderator bypass with no member of their own
        // anywhere — the one case where the two ever disagree.
        if ($this->authorMemberIdFor($group, $context) === null) {
            return PostPermission::deny(
                PostPermission::REASON_NO_MEMBER_IDENTITY,
                'Aucun membre n\'est associé à votre compte : vos messages ne peuvent être signés par personne. '
                    . 'Demandez à un responsable de rattacher votre compte à un membre.'
            );
        }

        if ($group->postingPolicy === DiscussionGroup::POSTING_MODERATORS && !$this->canModerate($group, $context)) {
            return PostPermission::deny(
                PostPermission::REASON_MODERATORS_ONLY,
                'Dans ce groupe, seuls les modérateurs publient des messages. Vous pouvez commenter, réagir et '
                    . 'répondre aux sondages.'
            );
        }

        return PostPermission::allow();
    }

    /**
     * canRead() plus: the group is not archived, and the account has a
     * usable identity to sign a post with. Each refusal carries its own
     * French message so the composer can explain itself.
     *
     * « Archived » is Service\GroupArchiveRule's, and it is ONE refusal
     * whatever the cause — archived by hand, for inactivity, or because
     * its scout year is over (dated yet or not). Measured against the
     * public year, never against the year this session is on: previewing
     * another year neither reopens an old group nor locks a current one.
     *
     * This is what every write that ANSWERS something already said checks
     * — a comment, a reaction, a vote, an edit of one's own message. What
     * starts a new conversation goes through canPost() above, which adds
     * the group's posting policy on top.
     */
    public function canParticipate(DiscussionGroup $group, GroupSessionContext $context): PostPermission
    {
        if (!$this->canRead($group, $context)) {
            return PostPermission::deny(
                PostPermission::REASON_NOT_MEMBER,
                'Vous ne faites pas partie de ce groupe.'
            );
        }

        if ($this->archiveRule->isArchived($group)) {
            return PostPermission::deny(
                PostPermission::REASON_ARCHIVED,
                self::ARCHIVED_MESSAGE
            );
        }

        if (!$context->hasCompleteProfile) {
            return PostPermission::deny(
                PostPermission::REASON_INCOMPLETE_PROFILE,
                'Renseignez votre prénom et votre nom pour pouvoir publier : ils accompagnent chacun de vos messages.',
                '/account',
                'Mon compte'
            );
        }

        return PostPermission::allow();
    }

    /**
     * A moderator is a LOGIN that was granted the flag in this group, or a
     * site admin. The flag lives on discussion_group_members and nowhere
     * else — there is no second table and no role string — but it names
     * the user_accounts row it was granted to, and only that account
     * moderates through it.
     *
     * That last part is the whole rule: two addresses can reach the same
     * member (a parent's own, plus a secondary one they confirmed), and
     * granting the flag to one of them must not hand it to the other. So
     * the row is looked up by member — membership is a fact about a
     * member — and then the grant is checked against the account
     * currently identified. A row whose grant names nobody (NULL, granted
     * before this rule) moderates nothing.
     */
    public function canModerate(DiscussionGroup $group, GroupSessionContext $context): bool
    {
        if ($context->isSiteAdmin()) {
            return true;
        }

        if ($context->userAccountId === null) {
            return false;
        }

        foreach ($context->linkedMemberIds as $memberId) {
            $row = $this->memberRepository->find($group->id, $memberId);
            if ($row !== null && $row->isModerator && $row->moderatorUserAccountId === $context->userAccountId) {
                return true;
            }
        }

        return false;
    }

    /**
     * May this session reach this post at all — read it, vote on it,
     * answer it, react to it, report it, edit or delete it, see its
     * reactors or its images (issue #1119)?
     *
     * THE one rule every post-scoped path asks, so that none of them can
     * forget it again: the post belongs to the group that was authorised
     * (a post id from elsewhere is nobody's here), and content moderation
     * has hidden is reachable by a moderator only — the feed's SQL already
     * leaves it out for everyone else, so any other path that answered it
     * would be the way around the hiding. A refusal is the module's usual
     * 404: nothing confirms the post still exists.
     *
     * Hidden means hidden for its author too: they no longer see it in the
     * feed either, so refusing them its actions takes nothing they had.
     */
    public function canReachPost(DiscussionGroup $group, Post $post, GroupSessionContext $context): bool
    {
        return $post->groupId === $group->id
            && $this->canReachModeratedContent($group, $post->isHidden(), $context);
    }

    /**
     * canReachPost() one level down: the reply hangs off that post, and
     * neither the reply NOR its post is hidden — a reply under a hidden
     * post goes with it (the feed's SQL drops both the same way).
     */
    public function canReachReply(DiscussionGroup $group, Post $post, Reply $reply, GroupSessionContext $context): bool
    {
        return $reply->postId === $post->id
            && $post->groupId === $group->id
            && $this->canReachModeratedContent($group, $post->isHidden() || $reply->isHidden(), $context);
    }

    /**
     * The rule beneath both, for a caller that only knows whether the
     * content is hidden — a gallery media of a hidden post or reply
     * (Gallery\GroupDelegatedAlbumAccessChecker).
     */
    public function canReachModeratedContent(DiscussionGroup $group, bool $isHidden, GroupSessionContext $context): bool
    {
        return !$isHidden || $this->canModerate($group, $context);
    }

    /**
     * Which of the caller's own linked members actually belong to this
     * group — what the post composer offers when an account is linked to
     * several members (a parent with three children must never be able to
     * post as the one who is not a member of this group).
     *
     * @return int[] members.id values, in the caller's own order
     */
    public function memberIdsAllowedToPostAs(DiscussionGroup $group, GroupSessionContext $context): array
    {
        $allowed = [];
        foreach ($context->linkedMemberIds as $memberId) {
            if ($this->memberRepository->find($group->id, $memberId) !== null
                || $this->hasPeriodInAnySection($group, $context, $memberId)
            ) {
                $allowed[] = $memberId;
            }
        }

        return $allowed;
    }

    /**
     * The single member a write from this session is recorded against —
     * the one value every NOT NULL `*_member_id` column in this module
     * needs, resolved in one place instead of `…PostAs($group,
     * $context)[0] ?? 0` repeated in five controllers.
     *
     * Normally that is the first of this account's own members that
     * belongs to the group, exactly as before.
     *
     * A **site admin** falls back to the first member the account is
     * linked to at all, in group or not. Staff d'U is an implicit
     * moderator of every group (canPost()'s own docblock says so), yet
     * the composer it was shown refused every message with "Aucun membre
     * de ce groupe n'est associé à votre compte." the moment their own
     * children were in another section — the bypass let them in and the
     * author resolution shut the door behind them.
     *
     * Nothing is mis-signed by the fallback: a post is signed by the
     * ACCOUNT that wrote it (Service\PostAuthorResolver — "the account is
     * the human"), and author_member_id is bookkeeping the reader never
     * sees, carrying read state, "vu par" and the rate limit. It is the
     * admin's own member either way, never somebody else's, and only a
     * role that already reads and moderates the group reaches it.
     *
     * Null when the account has no member at all — canParticipate()
     * refuses on exactly that, so the composer is never offered.
     */
    public function authorMemberIdFor(DiscussionGroup $group, GroupSessionContext $context): ?int
    {
        $allowed = $this->memberIdsAllowedToPostAs($group, $context);
        if ($allowed !== []) {
            return $allowed[0];
        }

        if ($context->isSiteAdmin()) {
            return $context->linkedMemberIds[0] ?? null;
        }

        return null;
    }

    /**
     * The members whose reaction this account's picker shows as its own in
     * this group (issue #1896): exactly the one member a reaction is
     * written for, authorMemberIdFor(), never the union of every linked
     * member. The picker sends the state it wants, and the server weighs
     * that against the acting member's row alone; a button lit by a
     * sibling's reaction would ask for "off" on a member holding nothing
     * and come back unchanged on every click. An account that cannot
     * react here keeps the union: nothing it sees can be clicked.
     *
     * @return int[]
     */
    public function reactingMemberIdsFor(DiscussionGroup $group, GroupSessionContext $context): array
    {
        $memberId = $this->authorMemberIdFor($group, $context);

        return $memberId !== null ? [$memberId] : $context->linkedMemberIds;
    }

    /**
     * Which members this account may answer a member-scoped poll for.
     *
     * The rule is the group's own reach, not the account's: a voter is
     * offered every member of theirs who would normally be counted in
     * THIS conversation.
     *
     * - **A section group** is one section's conversation, so its poll is
     *   that section's question. "Qui vient au week-end ?" asked in
     *   Louveteaux is not asking about an éclaireur, and a parent
     *   answering for one would put a head in a count that cannot use it.
     *   Only the members this group actually holds are offered.
     * - **Any other group** — an invitation group for a camp staff, a
     *   project, the whole unit — draws no section boundary of its own,
     *   so neither does its poll: every member this account reaches is
     *   offered, including the ones the group does not hold. That is what
     *   a parent of four needs when the unit asks a question of the
     *   families; offering two of them silently produces a count that is
     *   short, and a wrong count is worse than an answer somebody has to
     *   correct.
     *
     * Wider than memberIdsAllowedToPostAs() in the second case, and
     * deliberately so: posting is signing — a message signed as a member
     * of another section would be signed by somebody who is not here —
     * while answering a poll is counting heads. What it never widens is
     * the gate: nothing here is read before canParticipate() has said
     * this account may write in this group, every answer is still
     * recorded against a member this account really reaches, and one
     * member still answers once.
     *
     * The group's own members come first, so the picker's default — what
     * a no-JavaScript submit sends, and what Service\PollService falls
     * back to when the form names nobody — stays somebody this group is
     * actually about.
     *
     * @return int[] members.id values, group members first
     */
    public function memberIdsAllowedToVoteAs(DiscussionGroup $group, GroupSessionContext $context): array
    {
        $sides = $this->memberIdsAllowedToVoteAsBySide($group, $context);

        return array_merge($sides['in_group'], $sides['elsewhere']);
    }

    /**
     * The same members, kept on the two sides the picker has to be able
     * to name: the ones this group is built from, and the ones this
     * account reaches from outside it.
     *
     * Offering the second kind without saying so would answer one
     * question by asking another — a parent scanning four totems cannot
     * tell which of them the group is even about. The split is resolved
     * HERE rather than by asking both questions from the Controller, so
     * the picker's two halves and the set a vote is checked against are
     * one membership resolution and can never disagree.
     *
     * A section group has no second side at all (the rule above), which
     * is also what stops its picker drawing a heading over a list with
     * nothing to distinguish in it.
     *
     * @return array{in_group: int[], elsewhere: int[]} members.id values,
     *         each side in the caller's own order
     */
    public function memberIdsAllowedToVoteAsBySide(DiscussionGroup $group, GroupSessionContext $context): array
    {
        $inGroup = $this->memberIdsAllowedToPostAs($group, $context);
        if ($group->isSectionGroup()) {
            return ['in_group' => $inGroup, 'elsewhere' => []];
        }

        return [
            'in_group' => $inGroup,
            'elsewhere' => array_values(array_diff($context->linkedMemberIds, $inGroup)),
        ];
    }

    private function explicitRowFor(
        DiscussionGroup $group,
        GroupSessionContext $context
    ): ?\Modules\Groups\Repository\GroupMember
    {
        foreach ($context->linkedMemberIds as $memberId) {
            $row = $this->memberRepository->find($group->id, $memberId);
            if ($row !== null) {
                return $row;
            }
        }

        return null;
    }

    private function isDerivedMember(DiscussionGroup $group, GroupSessionContext $context): bool
    {
        foreach ($context->linkedMemberIds as $memberId) {
            if ($this->hasPeriodInAnySection($group, $context, $memberId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A year-less invitation group has no year of its own to resolve
     * derived membership against, so its invited sections resolve against
     * whatever the effective year currently is — "the members of section X
     * now". A group with a year always resolves against that year, which
     * is what keeps an archived group readable by exactly the people who
     * were in the section when it ended — and not by those who had left
     * it before (hasLivePeriod(), see the class docblock).
     */
    private function hasPeriodInAnySection(DiscussionGroup $group, GroupSessionContext $context, int $memberId): bool
    {
        $scoutYearId = $group->scoutYearId ?? $context->effectiveScoutYearId;

        foreach ($this->sectionRepository->findSectionIds($group->id) as $sectionId) {
            if ($this->membershipRepository->hasLivePeriod($memberId, $sectionId, $scoutYearId)) {
                return true;
            }
        }

        return false;
    }
}
