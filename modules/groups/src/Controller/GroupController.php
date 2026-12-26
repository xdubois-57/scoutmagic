<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Controller;

use Core\Config\SettingService;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Core\Service\IntegerInput;
use Modules\Gallery\Api\DelegatedMedia;
use Modules\Groups\Repository\DiscussionGroup;
use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\PostRepository;
use Modules\Groups\Service\GroupAccessService;
use Modules\Groups\Service\GroupArchiveRule;
use Modules\Groups\Service\GroupListItem;
use Modules\Groups\Service\GroupFeedService;
use Modules\Groups\Service\GroupListService;
use Modules\Groups\Service\GroupReadStateService;
use Modules\Groups\Service\GroupRecipientResolver;
use Modules\Groups\Service\GroupService;
use Modules\Groups\Service\GroupSessionContext;
use Modules\Groups\Service\GroupMembershipService;
use Modules\Groups\Service\GroupSessionContextFactory;
use Modules\Groups\Service\ReopenOutcome;
use Modules\Groups\Service\PostMediaService;
use Modules\Groups\Service\PostService;
use Modules\Groups\Service\MemberIdentityService;
use Modules\Groups\Service\ReportService;
use Modules\Groups\Service\ModeratorBindingService;
use Modules\Groups\Service\SectionGroupSyncService;
use Modules\Groups\Support\GroupLabel;
use Modules\Groups\Support\PollVoterOptions;
use Modules\Groups\Support\RejectedDraft;
use Modules\Groups\Support\SearchTerm;
use Twig\Environment;

/**
 * The group list, the archives tab, one group's page, and group creation.
 *
 * Every route that names a group answers 404 — never 403 — when the caller
 * is not a member: a 403 would confirm that the group exists, and these
 * groups are invisible to non-members by design (there is no directory, no
 * public group, no self-join and no join request).
 */
class GroupController extends AbstractController
{
    /**
     * How long a not-yet-posted draft stays cached in the composer's own
     * browser (never the server — module spec: "local storage cache").
     * Floored at 1 so a stray 0/negative setting cannot make groups.js
     * discard a draft before the member even finishes typing it.
     */
    private const SETTING_DRAFT_TTL_MINUTES = 'groups_draft_ttl_minutes';
    private const DEFAULT_DRAFT_TTL_MINUTES = 60;

    /**
     * Matches discussion_groups.description's own VARCHAR(300): the cut
     * here is what keeps a pasted paragraph from being silently truncated
     * by the database instead. One line about what the group is for, not
     * a second place to hold a conversation.
     */
    public const MAX_DESCRIPTION_LENGTH = 300;

    /**
     * How many members and how many photos the group page's desktop side
     * column shows (views/partials/side_column.html.twig, drawn only from
     * 992px up — components.css).
     *
     * Both are teasers with a link to the real page underneath, so the
     * numbers are chosen for the column's height rather than for
     * completeness: eight names is about as far as a reader scans before
     * the list stops being a glance, and six photos is two rows of three
     * at any width that column ever has.
     */
    private const SIDE_MEMBERS_SHOWN = 8;
    private const SIDE_PHOTOS_SHOWN = 6;

    public function __construct(
        protected Environment $twig,
        private GroupRepository $groupRepository,
        private GroupListService $listService,
        private GroupAccessService $accessService,
        private GroupService $groupService,
        private GroupSessionContextFactory $contextFactory,
        private SectionService $sectionService,
        private GroupFeedService $feedService,
        private PostMediaService $postMediaService,
        private PostRepository $postRepository,
        // Whether a group is archived and whether it may be reopened —
        // the one rule every page of this module asks (issue #1350).
        private GroupArchiveRule $archiveRule,
        private ?SectionGroupSyncService $sectionGroupSyncService = null,
        private ?ModeratorBindingService $moderatorBindingService = null,
        private ?GroupMembershipService $membershipService = null,
        private ?SettingService $settingService = null,
        private ?GroupReadStateService $readStateService = null,
        private ?MemberIdentityService $identityService = null,
        private ?ReportService $reportService = null,
        // Trailing and optional like every other collaborator here. Used
        // for one thing only: naming the message a pin would replace
        // (Service\PostService::pinnedLabel()), which a page renders
        // without perfectly well — the confirmation then simply says
        // that a message will be unpinned without quoting it.
        private ?PostService $postService = null,
        // The group page's side column names who is in the group; this is
        // the module's one group-first reading of that question
        // (ARCHITECTURE.md §8.40, "two membership sources"), so the column
        // cannot come to disagree with the members page about it. Optional
        // and trailing like every other collaborator here: without it the
        // column simply has no members block.
        private ?GroupRecipientResolver $recipientResolver = null
    ) {
    }

    /**
     * GET /groups
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $context = $this->context();

        // Self-healing, the same pattern as Core\Badge\BadgeService::
        // syncSectionReferentBadges(): the group list is where a missing
        // section group would be noticed, so this is where it gets
        // created, without waiting for tonight's task and without a core
        // hook into the Desk import (Service\SectionGroupSyncService
        // explains why there is none). Idempotent, so on every run after
        // the first it is one SELECT per section and no write at all.
        $this->sectionGroupSyncService?->sync($context->effectiveScoutYearId);

        // Same self-healing spot, same shape: a moderator row granted
        // before the flag named a login binds itself to the one account
        // behind that member, if there is exactly one
        // (Service\ModeratorBindingService). Two queries and no write
        // once every row is bound.
        $this->moderatorBindingService?->run();

        return $this->render('@groups/list.html.twig', [
            'items' => $this->decorate($this->listService->findCurrent($context), $context),
            'archived_count' => count($this->listService->findArchived($context)),
            'can_create' => $context->role->hasAccess(Role::CHIEF),
            // Only the chef d'unité may create a section's group (#2100).
            'sections' => $context->role->hasAccess(Role::ADMIN)
                ? $this->sectionService->getAllWithBranches()
                : [],
            'is_archive_tab' => false,
        ]);
    }

    /**
     * GET /groups/archives — the caller's archived groups, whatever
     * archived them (Service\GroupArchiveRule).
     *
     * @param array<string, string> $params
     */
    public function archives(Request $request, array $params): Response
    {
        $context = $this->context();

        return $this->render('@groups/list.html.twig', [
            'items' => $this->decorate($this->listService->findArchived($context), $context),
            'archived_count' => 0,
            'can_create' => false,
            'sections' => [],
            'is_archive_tab' => true,
        ]);
    }

    /**
     * GET /groups/{id}
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $context = $this->context();
        $group = $this->readableGroup($params, $context);
        if ($group === null) {
            return new Response('Not Found', 404);
        }

        $canModerate = $this->accessService->canModerate($group, $context);
        $page = $this->feedService->page($group, $context, $canModerate);

        // Opening the group is what clears its unread badge — recorded
        // after the feed is built, so a failure here can never cost the
        // render, and never before, so a page that 404s marks nothing.
        $this->readStateService?->markRead($group, $context);

        $sideMembers = $this->sideMembers($group, $context);

        return $this->render('@groups/show.html.twig', [
            'group' => $group,
            // The name the page shows: the group's own, plus the scout
            // year when it is tied to the one in effect (Support\GroupLabel).
            'group_label' => $this->label($group, $context),
            'badges' => $this->badges($group, $context),
            'can_moderate' => $canModerate,
            // A past-year group stays a read-only archive for good, so the
            // button is not offered — and the header says why rather than
            // leaving a moderator wondering where it went. Measured
            // against the public year, never the session's preview.
            'can_reopen' => $canModerate && $this->archiveRule->canReopen($group),
            'post_permission' => $this->accessService->canPost($group, $context),
            // What the CARDS need, which is a weaker question than the
            // composer's: commenting, reacting and answering a poll stay
            // open to every member of a group where only moderators
            // publish (Service\GroupAccessService::canParticipate()).
            'participate_permission' => $this->accessService->canParticipate($group, $context),
            // Who this account may answer a member-scoped poll for —
            // every member it reaches and not only this group's own
            // (Service\GroupAccessService::memberIdsAllowedToVoteAs()),
            // empty when there is nothing to choose between (see
            // partials/poll.html.twig).
            'vote_members' => $this->voteMemberOptions($group, $context),
            'vote_sole_voter' => PollVoterOptions::soleVoterId($this->accessService, $group, $context),
            // The moderator's own entry to what has been reported, with
            // its count. Resolved only for a moderator: nobody else is
            // shown the entry, and nobody else may open the page behind
            // it (Controller\ReportController::index()).
            'reported_count' => $canModerate
                ? count($this->reportService?->reportedInGroup($group->id)['post_ids'] ?? [])
                : 0,
            // The message the pin confirmation names as the one about to
            // lose its pin — a group keeps exactly one. Read from the
            // page just built rather than queried again, and empty for
            // anyone who is not a moderator (they are never offered the
            // control at all).
            'pinned_post_label' => $canModerate ? ($this->postService?->pinnedLabel($group->id) ?? '') : '',
            'pinned' => $page->pinned,
            'posts' => $page->posts,
            'next_cursor' => $page->nextCursor,
            // Only shown when the account is linked to several members of
            // this group — with one, there is nothing to choose.
            'max_body_length' => PostService::MAX_BODY_LENGTH,
            'max_media_per_post' => PostMediaService::MAX_MEDIA_PER_POST,
            'video_upload_allowed' => $this->postMediaService->videoUploadAllowed(),
            'draft_ttl_minutes' => $this->draftTtlMinutes(),
            // How many option boxes the poll section offers. Four is
            // enough for the questions a group actually asks and short
            // enough to stay a form rather than a wall; the two beyond
            // the minimum are labelled optional, and blank ones are
            // dropped server-side (Service\PollService::normalise()).
            // A message the AI moderation just refused, handed back to
            // its author so the composer is not emptied. Read-and-clear:
            // it survives exactly this one render, and lives nowhere but
            // this member's own session (Support\RejectedDraft).
            'rejected_draft' => RejectedDraft::take(),
            // Replaces the route's static "Groupe" label with this
            // group's own name, and adds a real "Discussions" link back to
            // the module's list page ahead of it — partials/
            // breadcrumb_bar.html.twig's own docblock explains why a
            // direct link is safe here and not for an ordinary parent.
            // The desktop side column (views/partials/side_column.html.twig,
            // drawn only from 992px up). Both halves are resolved here
            // rather than in the template: a view asks for nothing on its
            // own (ARCHITECTURE.md §2), and both answers already have a
            // single owner in this module — who is in the group, and which
            // media the group's gallery holds.
            'side_members' => $sideMembers['members'],
            'side_members_total' => $sideMembers['total'],
            'side_photos' => $this->sidePhotos($group, $canModerate),
            'breadcrumb_current' => $this->label($group, $context),
        ]);
    }

    /**
     * Who is in this group, named and sorted, for the desktop side
     * column's members block — plus how many there are in total, since
     * the column shows the first SIDE_MEMBERS_SHOWN and says how many it
     * left out.
     *
     * Both sources go through the services that already own them:
     * Service\GroupRecipientResolver::memberIdsFor() answers "who is in
     * this group" (explicit invitations plus the group's sections,
     * deduplicated, resolved against the group's own year for an
     * archive), and Service\MemberIdentityService::forMembers() names
     * them the one way this module names anybody — batched for the whole
     * list, never a lookup per row.
     *
     * A membership nothing can name — no account, and no member_year for
     * the group's year either — is left out of BOTH the list and the
     * count: the members page can render it as "Membre #12" because it is
     * a page about memberships, but a column of faces has nothing to put
     * there, and counting rows it cannot show would make "+3 autres"
     * point at names that do not exist.
     *
     * Each row carries the identity ITSELF rather than a flattened
     * string, so the column can draw it through partials/
     * identity.html.twig like every other surface with room for markup —
     * and so the avatar gets the ACCOUNT's name to take its initials
     * from. Handing `person_avatar()` the joined label instead made
     * "Alice Lambert (Akéla)" render as the initials "A(", first word
     * plus last word being exactly what Core\View\PersonAvatar takes.
     *
     * @return array{
     *     members: list<array{member_id: int, identity: array{account_name: string, member_names: string[]}}>,
     *     total: int
     * }
     */
    private function sideMembers(DiscussionGroup $group, GroupSessionContext $context): array
    {
        if ($this->recipientResolver === null || $this->identityService === null) {
            return ['members' => [], 'total' => 0];
        }

        // The same year rule as everywhere else in this module: a group
        // tied to a year names the people who were in it THAT year.
        $scoutYearId = $group->scoutYearId ?? $context->effectiveScoutYearId;
        $memberIds = $this->recipientResolver->memberIdsFor($group, $context->effectiveScoutYearId);
        $identities = $this->identityService->forMembers($memberIds, $scoutYearId);

        $rows = [];
        foreach ($memberIds as $memberId) {
            $identity = $identities[$memberId] ?? ['account_name' => '', 'member_names' => []];
            if ($identity['account_name'] === '') {
                continue;
            }
            $rows[] = ['member_id' => $memberId, 'identity' => $identity];
        }

        // Alphabetical, so the eight shown are a stable set rather than
        // whichever eight the two membership queries happened to return
        // first. Sorted on the rendered label, which is what the reader
        // actually sees; case-insensitive byte order is good enough to be
        // predictable, and this is a glance, not an index.
        usort(
            $rows,
            static fn(array $a, array $b): int => strcasecmp(
                MemberIdentityService::label($a['identity']),
                MemberIdentityService::label($b['identity'])
            )
        );

        return [
            'members' => array_slice($rows, 0, self::SIDE_MEMBERS_SHOWN),
            'total' => count($rows),
        ];
    }

    /**
     * The newest photos of the group, for the side column's teaser.
     *
     * Service\PostMediaService::groupGalleryMedia() is the same source
     * the « Galerie du groupe » page uses, and that matters for one
     * reason: it is where the media of a report-hidden post are filtered
     * out. A second, cheaper listing here would put the photo that got a
     * message hidden back on the group's own page.
     *
     * Only finished PHOTOS — `mediaType !== 'video'`, the same test
     * partials/media_thumb.html.twig makes rather than a literal 'photo'
     * this module would be asserting about gallery's own enum. A video
     * has no still to put in a 3-cell strip and no play affordance here
     * to say it is one, and a media still processing has no rendition at
     * all — and
     * the cells here deliberately carry no `data-media-id`, so
     * groups.js's polling (whose `querySelector` takes the first match on
     * the page) can never resolve one of these instead of the feed cell
     * it meant to fill.
     *
     * @return list<DelegatedMedia>
     */
    private function sidePhotos(DiscussionGroup $group, bool $canModerate): array
    {
        $photos = array_values(array_filter(
            $this->postMediaService->groupGalleryMedia($group, $canModerate),
            static fn(DelegatedMedia $media): bool
                => $media->processingStatus === 'done' && $media->mediaType !== 'video'
        ));

        return array_slice($photos, 0, self::SIDE_PHOTOS_SHOWN);
    }

    /**
     * GET /groups/{id}/search?q=… — the group's own messages matching a
     * term, rendered as the same cards the feed uses.
     *
     * Scoped to one group and to what this reader may see, in that order:
     * readableGroup() applies the module's usual 404-not-403 rule first,
     * and every query underneath is given that authorised group's id and
     * this reader's moderator flag — a search box is exactly the kind of
     * feature through which an auto-hidden message would otherwise leak
     * back to the member it was hidden from.
     *
     * Nothing here is journaled: what somebody searched for in a group is
     * as personal as what they wrote in it (SECURITY.md §11).
     *
     * @param array<string, string> $params
     */
    public function search(Request $request, array $params): Response
    {
        $context = $this->context();
        $group = $this->readableGroup($params, $context);
        if ($group === null) {
            return new Response('Not Found', 404);
        }

        $query = SearchTerm::normalise((string) $request->getQuery('q', ''));

        // An empty box means "show me everything again", which is the
        // group's own page — not this one with nothing on it. Clearing
        // the field and submitting used to land here with no term, and a
        // results page with no results reads exactly like a group that
        // lost its messages.
        if ($query === '') {
            return $this->redirect('/groups/' . $group->id);
        }

        $usable = SearchTerm::isUsable($query);
        $canModerate = $this->accessService->canModerate($group, $context);

        return $this->render('@groups/search.html.twig', [
            'group' => $group,
            'group_label' => $this->label($group, $context),
            'badges' => $this->badges($group, $context),
            'query' => $query,
            // Same as show(): a result card carries the same kebab menu,
            // so it needs the same answer to "what would épingler
            // replace?" (Service\PostService::pinnedLabel()).
            'pinned_post_label' => $canModerate ? ($this->postService?->pinnedLabel($group->id) ?? '') : '',
            // `participate_permission` is deliberately NOT passed, the
            // same way `post_permission` never was: a search result is a
            // place to find what was said, not a second place to answer
            // it (search.html.twig's own comment). The cards then default
            // to offering neither a comment box nor a vote.
            // Two states left: a term too short to run, and a term that
            // ran. "Nothing typed yet" no longer reaches this page at all
            // — an empty box redirects to the group above, which is what
            // "back to everything" actually means.
            'has_searched' => true,
            'too_short' => !$usable,
            'min_length' => SearchTerm::MIN_LENGTH,
            'result_limit' => GroupFeedService::RESULT_LIMIT,
            'results' => $usable
                ? $this->feedService->search($group, $context, $canModerate, SearchTerm::pattern($query))
                : [],
            // Same trail as gallery(): "Discussions", then this group's own
            // page, both real links.
            'breadcrumb_trail' => [
                ['label' => 'Discussions', 'url' => '/groups'],
                ['label' => $group->name, 'url' => '/groups/' . $group->id],
            ],
        ]);
    }

    /**
     * GET /groups/{id}/posts/{postId} — where a notification's deep link
     * lands.
     *
     * A real server route rather than a `#post-123` fragment, for one
     * reason: a fragment is resolved by the browser and never reaches the
     * server, so a link forwarded to somebody outside the group would
     * render them the group page and only then fail to scroll. Here
     * membership is re-checked before anything is rendered, and a
     * non-member gets the module's usual 404 — never a 403, which would
     * confirm the group exists (prompt 3's rule, unchanged).
     *
     * The post itself is only used to check it belongs to the authorised
     * group; the landing page is the group's own feed, anchored on the
     * post. Rendering one post alone would be a second, parallel rendering
     * path for exactly the thing show() already renders.
     *
     * @param array<string, string> $params
     */
    public function post(Request $request, array $params): Response
    {
        $context = $this->context();
        $group = $this->readableGroup($params, $context);
        if ($group === null) {
            return new Response('Not Found', 404);
        }

        $post = $this->postRepository->findById((int) ($params['postId'] ?? 0));
        // A post id from another group is a 404, not someone else's post —
        // the group in the URL is what was authorised. And a hidden post is
        // not reachable through its own deep link either, for anyone but a
        // moderator: the notification that linked here predates the hiding,
        // and following it must not become the way around it.
        if ($post === null || !$this->accessService->canReachPost($group, $post, $context)) {
            return new Response('Not Found', 404);
        }

        return $this->redirect('/groups/' . $group->id . '#post-' . $post->id);
    }

    /**
     * GET /groups/{id}/gallery — "Galerie du groupe": every media of the
     * group's posts, newest first. Same 404-not-403 membership rule as
     * every other group page — readableGroup() resolves the album id
     * from the authorised $group itself, never from anything in the
     * request, so this can never be pointed at another group's media.
     *
     * @param array<string, string> $params
     */
    public function gallery(Request $request, array $params): Response
    {
        $context = $this->context();
        $group = $this->readableGroup($params, $context);
        if ($group === null) {
            return new Response('Not Found', 404);
        }

        return $this->render('@groups/gallery.html.twig', [
            'group' => $group,
            'group_label' => $this->label($group, $context),
            // The media of auto-hidden posts and replies are filtered out
            // here too: hiding a message that no longer shows its photos
            // in the feed but still shows them one click away in the
            // gallery would hide nothing at all.
            'media' => $this->postMediaService->groupGalleryMedia(
                $group,
                $this->accessService->canModerate($group, $context)
            ),
            // Same trail as show(), one level deeper: "Discussions" then this
            // group's own page, both real links — see show()'s own
            // comment for why that is safe here.
            'breadcrumb_trail' => [
                ['label' => 'Discussions', 'url' => '/groups'],
                ['label' => $group->name, 'url' => '/groups/' . $group->id],
            ],
        ]);
    }

    /**
     * GET /groups/{id}/media-status?ids=1,2,3 — polled by groups.js while
     * a just-posted photo or video still shows a spinner, so the real
     * thumbnail appears the moment the background resize (gallery's own
     * Task\ProcessPhotoHandler/ProcessVideoHandler) finishes, without a
     * page reload. Same 404-not-403 membership rule as every other group
     * route; an id from another group's album, or one that no longer
     * exists, is simply absent from the response — never a distinguishable
     * error a caller could use to probe another group's media ids.
     *
     * A JSON array, not an object keyed by media id: PHP silently
     * re-encodes an int-keyed array as a JSON array instead of an object
     * whenever the keys happen to be sequential from 0 (json_encode has no
     * way to tell "empty array" from "object with no numeric-looking
     * keys" apart either), which would make the shape depend on which
     * ids the caller happened to ask about. An array of {id, status,
     * html} objects has no such ambiguity.
     *
     * @param array<string, string> $params
     */
    public function mediaStatus(Request $request, array $params): Response
    {
        $context = $this->context();
        $group = $this->readableGroup($params, $context);
        if ($group === null) {
            return new Response('Not Found', 404);
        }

        // A query string of ids, all or nothing: IntegerInput::idList
        // refuses the whole list if one element is not an id, rather than
        // quietly serving whichever subset happened to parse.
        $raw = trim((string) $request->getQuery('ids', ''));
        $ids = $raw === '' ? [] : IntegerInput::idList(explode(',', $raw));
        if ($ids === null) {
            return new Response('Bad Request', 400);
        }

        $result = [];
        foreach ($this->postMediaService->mediaByIds($group, $ids) as $media) {
            // Data, never markup. This used to return the rendered
            // `media_thumb.html.twig` partial, which the client dropped
            // into `innerHTML` — and that is a DOM-XSS sink whatever is
            // flowing through it today. The partial happens to contain no
            // user data at all (an integer id and an enum), so nothing was
            // exploitable; the sink was, and it would have become a real
            // one the first time somebody added a caption to that
            // template. groups.js builds the cell from these three fields
            // with createElement instead.
            $result[] = [
                'id' => $media->id,
                'status' => $media->processingStatus,
                'media_type' => $media->mediaType,
            ];
        }

        return $this->json($result);
    }

    /**
     * POST /groups — chief only (RBAC gates the route); an invitation
     * group, or a section group when a chef d'unité chooses a section.
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/groups')) !== null) {
            return $guard;
        }

        $context = $this->context();
        $sectionId = (int) $request->getBody('section_id', 0);
        // A section group is the chef d'unité's to create by hand (issue
        // #2100): the route's floor is `chief`, which says nothing about
        // WHICH section an animateur animates, and the creator becomes the
        // group's moderator. Animateurs wait for the automatic creation.
        if ($sectionId !== 0 && !$context->role->hasAccess(Role::ADMIN)) {
            return $this->forbidden('Seul le Staff d\'Unité peut créer un groupe de section.', $request);
        }

        $creatorMemberId = $context->linkedMemberIds[0] ?? null;
        if ($creatorMemberId === null) {
            return $this->forbidden('Aucun membre n\'est associé à votre compte pour cette année scoute.', $request);
        }

        $name = trim((string) $request->getBody('name', ''));
        if ($name === '') {
            return $this->redirect('/groups');
        }
        $name = mb_substr($name, 0, 150);

        // The quota covers invitation groups only, and is checked here
        // rather than in the service because refusing needs a French
        // sentence naming the limit. A section group is created by the
        // scheduled task, or by a chef d'unité filling a gap it leaves (a
        // hidden section), so it is not clutter one person chose to make.
        if ($sectionId === 0 && $this->membershipService !== null
            && !$this->membershipService->canCreateAnotherGroup($creatorMemberId)
        ) {
            FlashMessage::set(
                'error',
                sprintf(
                    'Vous avez déjà %d groupes actifs, soit le maximum autorisé. Archivez-en un avant d\'en créer un '
                        . 'nouveau.',
                    $this->membershipService->creationQuota()
                )
            );

            return $this->redirect('/groups');
        }

        if ($sectionId > 0) {
            $groupId = $this->groupService->createSectionGroup(
                $name,
                $sectionId,
                $context->effectiveScoutYearId,
                $creatorMemberId,
                $context->userAccountId
            );
            if ($groupId === null) {
                // A section has one group per year (issue #1685): the chef
                // d'unité, who reads every group, is sent to the one that
                // exists. Absent too, it is being created by another request
                // at this very moment.
                $existing = $this->groupRepository->findSectionGroup($sectionId, $context->effectiveScoutYearId);
                if ($existing === null) {
                    FlashMessage::set('error', 'Ce groupe est en cours de création. Réessayez dans un instant.');

                    return $this->redirect('/groups');
                }
                FlashMessage::set('warning', 'Cette section a déjà son groupe pour cette année : le voici.');

                return $this->redirect('/groups/' . $existing->id);
            }
        } else {
            // "Sur invitation" — tied to the effective year only when the
            // chief asks for it (schema.sql documents the nullable column).
            $scoutYearId = $request->getBody('tie_to_year') !== null ? $context->effectiveScoutYearId : null;
            $groupId = $this->groupService->createInvitationGroup(
                $name,
                $scoutYearId,
                $creatorMemberId,
                $context->userAccountId
            );
        }

        return $this->redirect('/groups/' . $groupId);
    }

    /**
     * POST /groups/{id}/edit — moderator only. Renames the group, sets
     * its optional one-liner description, and, for an invitation group,
     * links or unlinks it to the current scout year
     * — same "tie_to_year" checkbox and semantics as create() above. A
     * section group's own scout-year link is never editable (its year
     * comes from its section, schema.sql); the checkbox is not offered
     * for one, and Service\GroupService::edit() ignores it either way.
     *
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        return $this->moderatorAction($request, $params, function (
            DiscussionGroup $group,
            GroupSessionContext $context
        ) use ($request): Response {
            $name = trim((string) $request->getBody('name', ''));
            if ($name === '') {
                FlashMessage::set('error', 'Le nom du groupe ne peut pas être vide.');

                return $this->redirect('/groups/' . $group->id);
            }
            $name = mb_substr($name, 0, 150);

            // An emptied field clears the description rather than leaving
            // the old one in place — the form always carries the current
            // value, so a blank box is a deliberate erasure.
            $description = trim((string) $request->getBody('description', ''));
            $description = $description === '' ? null : mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH);

            $scoutYearId = $request->getBody('tie_to_year') !== null ? $context->effectiveScoutYearId : null;
            // A group of a past scout year keeps that year: moving it to
            // the current one, or to none, would reopen by the back door
            // an archive Service\GroupArchiveRule says is final.
            if ($this->archiveRule->isOfPastYear($group)) {
                $scoutYearId = $group->scoutYearId;
            }

            // Who may publish here. A radio pair, so the submitted value
            // is always one of the two — and anything else is normalised
            // to the open default rather than refused
            // (Repository\GroupRepository::setPostingPolicy()).
            $postingPolicy = (string) $request->getBody('posting_policy', DiscussionGroup::POSTING_MEMBERS);

            $this->groupService->edit($group, $name, $scoutYearId, $description, $postingPolicy);

            FlashMessage::set('success', 'Les informations du groupe ont été mises à jour.');

            return $this->redirect('/groups/' . $group->id);
        });
    }

    /**
     * POST /groups/{id}/archive — moderator only: archives the group by
     * hand (issue #1350).
     *
     * The manual counterpart of Task\CloseInactiveGroupsHandler: a
     * project that is over does not need to wait months for the
     * inactivity window to notice. Archiving is read-only, never hiding —
     * the group stays fully visible to its members.
     *
     * @param array<string, string> $params
     */
    public function archive(Request $request, array $params): Response
    {
        return $this->moderatorAction($request, $params, function (
            DiscussionGroup $group,
            GroupSessionContext $context
        ): Response {
            $this->membershipService?->archive($group, $context->userAccountId);
            FlashMessage::set(
                'success',
                'Le groupe est archivé : il reste consultable, mais plus personne ne peut y participer.'
            );

            return $this->redirect('/groups/' . $group->id);
        });
    }

    /**
     * POST /groups/{id}/reopen — moderator only.
     *
     * Without this, automatic archiving would be one-way: a project group
     * dormant between two camps would archive itself and nobody could
     * wake it up. Reopening resets last_activity_at, or the inactivity
     * task would archive it again on its very next run. A past-year group
     * is refused whatever year the session previews
     * (Service\GroupMembershipService::reopen()).
     *
     * @param array<string, string> $params
     */
    public function reopen(Request $request, array $params): Response
    {
        return $this->moderatorAction($request, $params, function (
            DiscussionGroup $group,
            GroupSessionContext $context
        ): Response {
            if ($this->membershipService === null) {
                return new Response('Not Found', 404);
            }

            $outcome = $this->membershipService->reopen($group, $context->userAccountId);
            FlashMessage::set($outcome === ReopenOutcome::REOPENED ? 'success' : 'error', $outcome->message());

            return $this->redirect('/groups/' . $group->id);
        });
    }

    /**
     * The shared shape of both group-state actions: CSRF, membership
     * (404 — never 403, which would confirm the group exists), then the
     * moderator check (403, because a member of the group already knows
     * it exists).
     *
     * @param array<string, string> $params
     * @param callable(DiscussionGroup, GroupSessionContext): Response $action
     */
    private function moderatorAction(Request $request, array $params, callable $action): Response
    {
        if (($guard = $this->guardCsrf($request, '/groups/' . (int) ($params['id'] ?? 0))) !== null) {
            return $guard;
        }

        $context = $this->context();
        $group = $this->readableGroup($params, $context);
        if ($group === null) {
            return new Response('Not Found', 404);
        }

        if (!$this->accessService->canModerate($group, $context)) {
            return $this->forbidden('Seul un modérateur du groupe peut effectuer cette action.', $request);
        }

        return $action($group, $context);
    }

    /**
     * The one place this module turns "not a member" into a response, so
     * the 404-not-403 rule is applied identically everywhere.
     *
     * @param array<string, string> $params
     */
    private function readableGroup(array $params, GroupSessionContext $context): ?DiscussionGroup
    {
        $group = $this->groupRepository->findById((int) ($params['id'] ?? 0));
        if ($group === null || !$this->accessService->canRead($group, $context)) {
            return null;
        }

        return $group;
    }

    /**
     * The configured cap, floored at 1 — same posture as
     * Service\GroupMembershipService::creationQuota() for the same
     * reason: a 0 or negative setting must not silently disable the
     * feature it was meant to tune.
     */
    private function draftTtlMinutes(): int
    {
        $raw = $this->settingService?->get(self::SETTING_DRAFT_TTL_MINUTES, 'groups', self::DEFAULT_DRAFT_TTL_MINUTES);
        $configured = is_numeric($raw) ? (int) $raw : self::DEFAULT_DRAFT_TTL_MINUTES;

        return max(1, $configured);
    }

    /**
     * What the member-scoped poll's picker offers on the group page.
     * Support\PollVoterOptions holds the rules, and the fragments
     * Controller\PostController re-renders go through the same call —
     * the page and its fragments cannot come to offer a different set.
     *
     * @return array<int, array{id: int, name: string, in_group: bool}>
     */
    private function voteMemberOptions(DiscussionGroup $group, GroupSessionContext $context): array
    {
        return PollVoterOptions::forGroup($this->accessService, $this->identityService, $group, $context);
    }

    private function context(): GroupSessionContext
    {
        return $this->contextFactory->build(
            AuthSession::getEmail(),
            AuthSession::getRole(),
            AuthSession::getUserAccountId()
        );
    }

    /**
     * @param GroupListItem[] $items
     * @return array<int, array<string, mixed>>
     */
    private function decorate(array $items, GroupSessionContext $context): array
    {
        return array_map(
            fn(GroupListItem $item) => [
                'group' => $item->group,
                // "Louveteaux (2025-2026)" for a group tied to a year — its
                // own, whichever the session is in (issue #1685) — the bare
                // name otherwise. One implementation, Support\GroupLabel.
                'label' => GroupLabel::withYear($item->group, $this->archiveRule->yearLabelOf($item->group)),
                'is_moderator' => $item->isModerator,
                'is_archived' => $item->isArchived,
                'section_names' => $this->sectionNames($item->sectionIds),
                'member_count' => $item->memberCount,
                // Never on the archives tab: an archived group is read-only,
                // so "you have not caught up" is not a call to action there. Decided once, in Service\GroupListService,
                // which is also what the home band reads (issue #1349).
                'has_unread' => $item->hasUnread,
            ],
            $items
        );
    }

    /**
     * The group's name as every page of this module writes it — see
     * Support\GroupLabel.
     */
    private function label(DiscussionGroup $group, GroupSessionContext $context): string
    {
        return GroupLabel::withYear($group, $this->archiveRule->yearLabelOf($group));
    }

    /**
     * @return array<string, mixed>
     */
    private function badges(DiscussionGroup $group, GroupSessionContext $context): array
    {
        return [
            'is_moderator' => $this->accessService->canModerate($group, $context),
            'is_archived' => $this->archiveRule->isArchived($group),
            'section_names' => $this->sectionNames($group->sectionId !== null ? [$group->sectionId] : []),
            'is_invitation' => $group->sectionId === null,
        ];
    }

    /**
     * @param int[] $sectionIds
     * @return string[]
     */
    private function sectionNames(array $sectionIds): array
    {
        $names = [];
        foreach ($sectionIds as $sectionId) {
            $section = $this->sectionService->getSection($sectionId);
            if ($section !== null) {
                $label = (string) ($section['name'] ?? '');
                $names[] = $label !== '' ? $label : (string) $section['desk_code'];
            }
        }

        return array_values(array_filter($names, fn(string $n) => $n !== ''));
    }
}
