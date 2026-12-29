<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Import\MemberYearRepository;
use Core\Member\Repository\MemberProfileRepository;
use Core\Security\Role;
use Core\Service\DateInput;

class MemberService
{
    /**
     * $temporaryMemberProvider is deliberately optional and trailing: only
     * public/index.php's composition root has a session to resolve an
     * override against, while scheduled tasks, module factories and the
     * whole test suite construct this service with three arguments and get
     * the plain email-only behavior. Same backward-compatibility shape as
     * Core\Http\FrontController's optional OfflineWhitelist.
     *
     * $memberEmailRepo is optional for the same reason and follows
     * Core\Security\RoleResolver's own optional dependency on it exactly:
     * given one, every "which members is this address linked to" question
     * below also resolves a member reachable only through a currently-
     * 'valid' secondary address (Core\Member\MemberEmailService), which is
     * what makes logging in with such an address land on that member's
     * page rather than on an empty one.
     */
    public function __construct(
        private MemberYearRepository $memberYearRepo,
        private MemberProfileRepository $profiles,
        private ?TemporaryMemberProviderInterface $temporaryMemberProvider = null,
        private ?MemberEmailRepository $memberEmailRepo = null
    ) {
    }

    /**
     * getLinkedMembers() results for the lifetime of this instance. The
     * composition root resolves the same visitor's linked members several
     * times per request (session boot, nav rendering, controllers), each
     * resolution costing blind-index lookups plus a full profile
     * hydration per member. Linked members change only through imports
     * and the temporary-member override, and every override change
     * redirects before anything re-reads — so a per-request memo is safe.
     *
     * @var array<string, MemberProfile[]>
     */
    private array $linkedMembersCache = [];

    /**
     * Get all members linked to an email for a given scout year.
     * Returns decrypted MemberProfile objects.
     *
     * @return MemberProfile[]
     */
    public function getLinkedMembers(string $email, int $scoutYearId): array
    {
        $cacheKey = strtolower(trim($email)) . "\0" . $scoutYearId;
        if (array_key_exists($cacheKey, $this->linkedMembersCache)) {
            return $this->linkedMembersCache[$cacheKey];
        }

        return $this->linkedMembersCache[$cacheKey] = $this->loadLinkedMembers($email, $scoutYearId);
    }

    /**
     * @return MemberProfile[]
     */
    private function loadLinkedMembers(string $email, int $scoutYearId): array
    {
        $normalizedEmail = strtolower(trim($email));
        $blindIndex = $this->profiles->emailBlindIndex($normalizedEmail);
        $memberYearRows = [
            ...$this->memberYearRepo->findAllByEmail($blindIndex, $scoutYearId),
            ...$this->memberYearRowsViaSecondaryEmail($blindIndex, $scoutYearId),
        ];

        $profiles = [];
        $seenMemberYearIds = [];
        foreach ($memberYearRows as $row) {
            if (in_array((int) $row['id'], $seenMemberYearIds, true)) {
                // The same member can match both paths (their Desk address
                // re-added as one of their own secondary addresses).
                continue;
            }

            $seenMemberYearIds[] = (int) $row['id'];
            $profiles[] = $this->hydrateMemberProfile($row);
        }

        $temporaryRow = $this->resolveTemporaryMemberRow($email, $scoutYearId);
        if ($temporaryRow !== null && !in_array((int) $temporaryRow['id'], $seenMemberYearIds, true)) {
            $profiles[] = $this->hydrateMemberProfile($temporaryRow);
        }

        return $profiles;
    }

    /**
     * The active member_year rows for $scoutYearId of every member this
     * address reaches as a currently-'valid' secondary address — empty
     * without a MemberEmailRepository, and empty for a 'pending' or
     * 'inactive' row, which grants nothing anywhere (same rule as
     * Core\Security\RoleResolver).
     *
     * @return array<int, array<string, mixed>>
     */
    private function memberYearRowsViaSecondaryEmail(string $blindIndex, int $scoutYearId): array
    {
        if ($this->memberEmailRepo === null) {
            return [];
        }

        return $this->memberYearRepo->findAllByMemberIds(
            $this->memberEmailRepo->findMemberIdsByValidBlindIndex($blindIndex),
            $scoutYearId
        );
    }

    /**
     * Whether $blindIndex is a currently-'valid' secondary address of the
     * persistent member $memberId.
     */
    /**
     * Whether $blindIndex is one of member $memberId's addresses NOW — the
     * one rule behind « this account is this member » (issue #1101):
     *
     * - the Desk address on the member's LATEST record, read even when that
     *   record carries none: Desk removing or replacing the address takes
     *   it away at once, rather than falling back to an older record's;
     * - or a secondary address the member added and confirmed, while it is
     *   still `valid`: removing it on the member page takes it away too.
     *
     * An address that passes reaches every record of the member, past
     * years included; one that does not reaches none — it is never the
     * address printed on the record being opened that decides. The
     * maintainer's rule: an address added in Desk or on the page gains
     * access to everything about the member; removed, it loses all of it.
     */
    private function isCurrentAddressOf(int $memberId, string $blindIndex): bool
    {
        $latest = $this->memberYearRepo->findMostRecentForMember($memberId);
        if ($latest !== null && $latest['email_blind_index'] === $blindIndex) {
            return true;
        }

        return $this->isValidSecondaryEmailOf($memberId, $blindIndex);
    }

    /**
     * Member $memberId's addresses NOW, in plain text — the same two
     * sources isCurrentAddressOf() reads: the Desk address on the
     * member's latest record, then every secondary address still `valid`.
     * Lower-cased and without duplicates. Never a temporary member
     * addition: an override is a session's, not an address.
     *
     * Who is told when a secondary address is added to the member's record
     * or confirmed there (issue #1531): everybody who can already sign in
     * as the member, and nobody else.
     *
     * @return list<string>
     */
    public function currentAddressesOf(int $memberId): array
    {
        $addresses = [];
        $latest = $this->memberYearRepo->findMostRecentForMember($memberId);
        if ($latest !== null) {
            $addresses = array_values($this->profiles->emailsFrom([$latest]));
        }
        foreach ($this->memberEmailRepo?->findValidByMember($memberId) ?? [] as $secondary) {
            $addresses[] = $secondary->email;
        }

        $normalized = [];
        foreach ($addresses as $address) {
            $address = strtolower(trim($address));
            if ($address !== '' && !in_array($address, $normalized, true)) {
                $normalized[] = $address;
            }
        }

        return $normalized;
    }

    /**
     * The persistent ids of the members $email is a current address of
     * (isCurrentAddressOf()). Never a temporary member addition: this is
     * what the ADDRESS reaches, whoever is signed in with it (issue #1531
     * — « Déconnecter partout » and the password reset list the secondary
     * addresses of these members).
     *
     * The candidates are every member with a record carrying the address,
     * in any year and active or not, and every member it is a confirmed
     * secondary address of; isCurrentAddressOf() is the only filter. The
     * same rule as canAccess(), by construction: an address that can
     * manage a member's addresses is an address that lists them, even on a
     * member whose latest record is years old.
     *
     * @return list<int>
     */
    public function memberIdsReachedBy(string $email): array
    {
        $blindIndex = $this->profiles->emailBlindIndex($email);
        $candidates = [
            ...($this->memberEmailRepo?->findMemberIdsByValidBlindIndex($blindIndex) ?? []),
            ...$this->memberYearRepo->findMemberIdsByEmailBlindIndex($blindIndex),
        ];

        $memberIds = [];
        foreach (array_unique(array_map('intval', $candidates)) as $memberId) {
            if ($this->isCurrentAddressOf($memberId, $blindIndex)) {
                $memberIds[] = $memberId;
            }
        }

        return $memberIds;
    }

    private function isValidSecondaryEmailOf(int $memberId, string $blindIndex): bool
    {
        if ($this->memberEmailRepo === null) {
            return false;
        }

        return in_array($memberId, $this->memberEmailRepo->findMemberIdsByValidBlindIndex($blindIndex), true);
    }

    /**
     * The member's Desk address as it is NOW: the one on their latest
     * record, by the scout year's start date — the same record
     * isCurrentAddressOf() reads, and like it read even when it carries
     * none (null then), so Desk removing an address is never undone by an
     * older record's (issue #1539, extending #1101 from who may open a
     * record to which address the member page acts on).
     *
     * The address printed on an older record is what Desk gave that year;
     * it is not the member's any more once Desk replaced it, and the
     * bounce block, the unsubscribe and the group-mail consent it carries
     * belong to whoever holds that mailbox.
     */
    public function currentDeskEmailOf(int $memberId): ?string
    {
        $latest = $this->memberYearRepo->findMostRecentForMember($memberId);
        if ($latest === null) {
            return null;
        }

        $email = $this->hydrateMemberProfile($latest)->email;

        return $email !== null && trim($email) !== '' ? $email : null;
    }

    /**
     * The member_years id of the member's latest record — the « fiche
     * actuelle » an older record sends its reader to for anything about
     * the member's current addresses. Null for a member with no record.
     */
    public function currentMemberYearIdOf(int $memberId): ?int
    {
        $latest = $this->memberYearRepo->findMostRecentForMember($memberId);

        return $latest !== null ? (int) $latest['id'] : null;
    }

    /**
     * Whether two Desk addresses name the same mailbox, the way login
     * matches them (trimmed, case-insensitive); two absent addresses are
     * the same absence.
     */
    public static function isSameDeskAddress(?string $a, ?string $b): bool
    {
        return strtolower(trim($a ?? '')) === strtolower(trim($b ?? ''));
    }

    /**
     * The member_years row of the session's temporary member (§8.42), when
     * there is one AND it belongs to $scoutYearId — null otherwise.
     *
     * The year check is what makes the override behave correctly across a
     * scout-year preview instead of needing to be purged on every year
     * switch: a member_years row belongs to exactly one year, so previewing
     * another year simply stops resolving it, and switching back restores
     * it. Callers that ask about a past year therefore never see a member
     * temporarily added against the current one.
     *
     * @return array<string, mixed>|null
     */
    private function resolveTemporaryMemberRow(string $email, int $scoutYearId): ?array
    {
        $memberYearId = $this->temporaryMemberProvider?->resolveMemberYearId($email);
        if ($memberYearId === null) {
            return null;
        }

        $row = $this->memberYearRepo->findById($memberYearId);
        if ($row === null || (int) $row['scout_year_id'] !== $scoutYearId) {
            return null;
        }

        // findAllByEmail() only ever returns is_active = 1 rows, and an
        // injected member has to be indistinguishable from a genuinely
        // linked one — nothing downstream expects an inactive member_year
        // in this list. This also closes the case where a member is
        // deactivated by a Desk import while an override still names them.
        if ((int) ($row['is_active'] ?? 0) !== 1) {
            return null;
        }

        return $row;
    }

    /**
     * From a list of linked members, return the one with the highest permission level.
     * Returns null if the list is empty.
     *
     * @param MemberProfile[] $members
     */
    public static function getHighestRoleMember(array $members): ?MemberProfile
    {
        $best = null;
        $bestLevel = -1;
        foreach ($members as $member) {
            $mainFn = $member->getMainFunction();
            if ($mainFn !== null) {
                $level = Role::fromString($mainFn->functionRole)->level();
                if ($level > $bestLevel) {
                    $bestLevel = $level;
                    $best = $member;
                }
            } elseif ($best === null) {
                $best = $member;
            }
        }
        return $best ?? ($members[0] ?? null);
    }

    /**
     * Every `members.id` active for a scout year.
     *
     * Ids only, deliberately: a caller building a "pick a member" list pairs
     * this with findDisplayNamesByMemberIds() below and never receives the
     * full decrypted profiles — loading every member's addresses, functions
     * and badges to render a checklist of names would decrypt the whole
     * member table for nothing.
     *
     * @return int[]
     */
    public function findActiveMemberIdsForYear(int $scoutYearId): array
    {
        return $this->memberYearRepo->findActiveMemberIdsForYear($scoutYearId);
    }

    /**
     * Get a single member's full profile for a given scout year.
     * Includes: identity, addresses, functions, section info.
     * All personal data decrypted.
     *
     * @throws MemberNotFoundException
     */
    public function getMemberProfile(int $memberYearId): MemberProfile
    {
        $row = $this->memberYearRepo->findById($memberYearId);
        if ($row === null) {
            throw new MemberNotFoundException("Member year {$memberYearId} not found");
        }

        return $this->hydrateMemberProfile($row);
    }

    /**
     * member_id => member_year id for one scout year, in one query — the
     * id-resolution half of findProfileByMemberAndYear() below for callers
     * that hold a whole list of persistent ids (the mass-mail tracking
     * page) and hydrate the profiles in a batch of their own. Same
     * semantics as the single variant: not filtered on is_active.
     *
     * @param int[] $memberIds
     * @return array<int, int>
     */
    public function findMemberYearIdsByMembersAndYear(array $memberIds, int $scoutYearId): array
    {
        return $this->memberYearRepo->findIdsByMembersAndYear($memberIds, $scoutYearId);
    }

    /**
     * Resolve a member's profile from their persistent identity
     * (members.id) rather than a member_year id — for callers that only
     * hold onto the persistent id across scout years (e.g. a module
     * storing a long-lived "which member" reference, like the SOS
     * module's duty roster). Null (not an exception) when the member has
     * no row for that year — a perfectly normal state, not an error.
     */
    public function findProfileByMemberAndYear(int $memberId, int $scoutYearId): ?MemberProfile
    {
        $row = $this->memberYearRepo->findByMemberAndYear($memberId, $scoutYearId);
        if ($row === null) {
            return null;
        }

        try {
            return $this->getMemberProfile($row['id']);
        } catch (MemberNotFoundException $e) {
            // @catch-unreachable findByMemberAndYear() has just read this row; getMemberProfile() rereads it
            // joined to members, which fk_my_member (no cascade) guarantees, so only a delete of the row
            // between the two reads of this call lands here.
            return null;
        }
    }

    /**
     * Whether $email's highest-role linked member (for $scoutYearId) is a
     * chef d'unité specifically — narrower than Role::ADMIN, which any
     * function an admin has separately confirmed with that role also
     * carries, not only the STAFFDU-membership one this checks. Shared by
     * any module that needs to gate something to actual unit chiefs (e.g.
     * Modules\Retro\Service\BoardService's own moderation/visibility
     * checks, Modules\Banner\Controller\BannerConfigController).
     */
    /**
     * The Staff d'U's authority (issue #743): a real chef d'unité, or a
     * superadmin — who is above that level and may well have no member
     * behind the account at all (a technical site administrator). The
     * hierarchy is cumulative, and this is where it says so for a rule
     * stricter than a role.
     *
     * An `admin` still has to be a real chef d'unité: that role can come
     * from any Desk function an administrator mapped to it, which is not
     * what « Staff d'U » means. Every caller keeps its own role floor;
     * this only answers the « chef d'unité ? » half. Resource-scoped
     * authorities (a rental's manager, a section's staff) are a different
     * question and do not use this.
     *
     * Final so that a test double of this service still applies the rule
     * itself, on top of whatever isUnitChief() it was given.
     */
    final public function hasUnitChiefAuthority(Role $role, ?string $email, int $scoutYearId): bool
    {
        if ($role->hasAccess(Role::SUPERADMIN)) {
            return true;
        }

        return $email !== null && $this->isUnitChief($email, $scoutYearId);
    }

    public function isUnitChief(string $email, int $scoutYearId): bool
    {
        $linkedMembers = $this->getLinkedMembers($email, $scoutYearId);
        if ($linkedMembers === []) {
            return false;
        }

        $best = self::getHighestRoleMember($linkedMembers);
        return $best?->getMainFunction()?->sectionCode === UnitStaffSectionService::DESK_CODE;
    }

    /**
     * Whether the signed-in account may open the family page
     * (/members/{id}) of this member-year: the family itself — the member's
     * current address, a confirmed secondary address, the temporary member —
     * or the unit leader (admin and above), who has the administration page
     * besides (issue #1266).
     *
     * Deliberately narrower than canAccess(), which stays open to every
     * chief for the surfaces that need it: the page carries the member's
     * open payments (IBAN, structured communication, QR) of every financial
     * account, which AccountVisibility hides from a chief for the accounts
     * of other sections and the ones reserved to the unit leader. A chief
     * who is also a parent passes through the family rule, like any parent.
     */
    public function canOpenFamilyPage(string $userEmail, int $memberYearId, string $userRole): bool
    {
        if (Role::fromString($userRole)->hasAccess(Role::ADMIN)) {
            return true;
        }

        return $this->canAccess($userEmail, $memberYearId, 'identified');
    }

    /**
     * Check if a user account (by email) has access to a specific member_year.
     *
     * Access granted if:
     * - the user's role is chief or admin (can see all members), OR
     * - the user's email is one of the MEMBER's addresses now
     *   (isCurrentAddressOf(): the Desk address of their latest record, or a
     *   confirmed secondary address) — which opens every year's record of
     *   that member, and never the address printed on the record opened
     *   (issue #1101: a parent Desk replaced this year kept the member's
     *   current health form through last year's record id), OR
     * - the session's temporary member is that very record.
     *
     * This is the fine-grained access check beyond the route's role_min.
     */
    public function canAccess(string $userEmail, int $memberYearId, string $userRole): bool
    {
        // Chiefs and admins can access any member
        $role = Role::fromString($userRole);
        if ($role->hasAccess(Role::CHIEF)) {
            return true;
        }

        $row = $this->memberYearRepo->findById($memberYearId);
        if ($row === null) {
            return false;
        }

        // Whichever year's record the address names, the question is about
        // the MEMBER, and asked of the member's addresses as they are now
        // (issue #1101) — never of the address on the record being opened.
        if ($this->isCurrentAddressOf((int) $row['member_id'], $this->profiles->emailBlindIndex($userEmail))) {
            return true;
        }

        // A temporary member (ARCHITECTURE.md §8.42) passes this check too.
        // It matters most where canAccess() is called with 'identified'
        // rather than the caller's real role — Core\Http\Controller\
        // MemberController::show()'s $isSelf probe, which is what decides
        // whether the member page renders its owner-only affordances
        // (private documents, own-photo replacement) rather than the staff
        // view an admin would otherwise get.
        return $this->temporaryMemberProvider?->resolveMemberYearId($userEmail) === $memberYearId;
    }

    /**
     * The scout_year_id a member_year row belongs to — MemberProfile only
     * carries the year's label, not its numeric id, so callers that need
     * the id (e.g. the member page, for section-staff/badge/document
     * lookups scoped to this exact year) resolve it here rather than
     * re-parsing the label.
     */
    public function getScoutYearIdForMemberYear(int $memberYearId): ?int
    {
        $row = $this->memberYearRepo->findById($memberYearId);
        return $row !== null ? (int) $row['scout_year_id'] : null;
    }

    /**
     * Whether $userEmail is, really, one of the addresses of the member this
     * record belongs to — their Desk address or a confirmed secondary one,
     * as they are now (issue #1101).
     *
     * Unlike canAccess(), no chief or admin outranks it and no temporary
     * member (ARCHITECTURE.md §8.42) passes it: an admin acting as the
     * member is not the member. It is the question for what the family
     * alone may open — the health sheet above all (issue #1932).
     */
    public function isOwnAddressOfMemberYear(string $userEmail, int $memberYearId): bool
    {
        $row = $this->memberYearRepo->findById($memberYearId);
        if ($row === null) {
            return false;
        }

        return $this->isCurrentAddressOf((int) $row['member_id'], $this->profiles->emailBlindIndex($userEmail));
    }

    /**
     * Whether $email is linked (one of the member's current addresses, the
     * same rule as canAccess(); $scoutYearId only scopes the temporary
     * override) to the persistent member $memberId —
     * used where the authorization boundary must be "this is really you",
     * not "you outrank this member" (e.g. the member page photo upload,
     * which deliberately has no chief/admin bypass outside configuration
     * mode — see Core\Http\Controller\UploadController::store()).
     */
    public function isLinkedToMember(string $email, int $memberId, int $scoutYearId): bool
    {
        // The same rule as canAccess(), and for the same reason: the year
        // the request names decides nothing about who the member's
        // addresses are (issue #1101). It only scopes the temporary
        // override below, which is tied to one year's record.
        if ($this->isCurrentAddressOf($memberId, $this->profiles->emailBlindIndex($email))) {
            return true;
        }

        // A temporary member (§8.42) counts as linked here too. This is the
        // deliberate widening of the "this is really you" boundary that
        // feature carries: the member page's own photo upload, which has no
        // chief/admin bypass of its own, becomes reachable while the
        // override is active.
        $temporaryRow = $this->resolveTemporaryMemberRow($email, $scoutYearId);

        return $temporaryRow !== null && (int) $temporaryRow['member_id'] === $memberId;
    }

    /**
     * Display names (totem ?? first name, §4's convention) for a batch of
     * persistent member ids, in one query.
     *
     * The cheap counterpart to findProfileByMemberAndYear() for a page
     * that shows many members and needs nothing but their names — a group
     * feed signing every post with its author. hydrateMemberProfile()
     * would issue several queries per member for addresses, functions and
     * badges that such a page never reads. A member id with no active
     * member_year for the year is simply absent from the result.
     *
     * @param int[] $memberIds
     * @return array<int, string> members.id => display name
     */
    public function findDisplayNamesByMemberIds(array $memberIds, int $scoutYearId): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        return $this->profiles->displayNamesFrom(
            $this->memberYearRepo->findAllByMemberIds($memberIds, $scoutYearId)
        );
    }

    /**
     * Email addresses for a batch of persistent member ids, in one query.
     *
     * The same trade as findDisplayNamesByMemberIds() above, for the other
     * thing a page full of members usually wants: who to write to. A
     * caller building a recipient list one findProfileByMemberAndYear()
     * at a time issues several queries PER RECIPIENT for addresses,
     * functions and badges it never reads — on a page that then sends one
     * email each anyway.
     *
     * A member with no active member_year for the year, or none with an
     * address, is simply absent from the result.
     *
     * @param int[] $memberIds
     * @return array<int, string> members.id => email
     */
    public function findEmailsByMemberIds(array $memberIds, int $scoutYearId): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        return $this->profiles->emailsFrom(
            $this->memberYearRepo->findAllByMemberIds($memberIds, $scoutYearId)
        );
    }

    /**
     * « Comment s'appellent ces gens ? » — display names for a list of
     * persistent member ids, in one pass.
     *
     * The **current** name, meaning the one on the member's newest annual
     * row, so somebody who has left the unit is still named rather than
     * shown as a dash. Callers hold ids that outlive a scout year — a
     * finance receivable names its debtor by `members.id` precisely
     * because it survives the year that saw it born.
     *
     * A member with no readable name is absent from the result rather than
     * present with an empty string: "we do not know" and "their name is
     * blank" are different answers, and only the caller knows what to
     * print for the first.
     *
     * @param int[] $memberIds
     * @return array<int, string> member id => display name
     */
    public function findNamesForMembers(array $memberIds): array
    {
        return $this->profiles->fullNamesFrom(
            $this->memberYearRepo->findMostRecentNamesForMembers($memberIds)
        );
    }

    /**
     * The active roster of one scout year, as picker entries.
     *
     * The batched counterpart to getLinkedMembers()/findProfileByMemberAndYear()
     * for a screen that has to *search* the whole unit rather than display a
     * handful of people: two queries and one decryption pass for everybody,
     * against three queries per member for the profile-shaped alternative.
     *
     * **$minimumAge is applied here, and the birth date never leaves.**
     * MemberDirectoryEntry carries no date of birth at all, so a caller that
     * needs "sixteen and over" gets exactly that and is never handed the
     * dates it filtered on. A member whose birth date is not encoded in Desk
     * is **kept**: an incomplete Desk record must not silently make an adult
     * volunteer unselectable, and the alternative — dropping them — fails in
     * the direction nobody can debug from the screen.
     *
     * @param ?\DateTimeImmutable $today Injectable only so the age boundary is testable on a fixed date.
     * @return MemberDirectoryEntry[] Ordered by display name.
     */
    public function findDirectoryForYear(
        int $scoutYearId,
        ?int $minimumAge = null,
        ?\DateTimeImmutable $today = null
    ): array {
        $today ??= new \DateTimeImmutable('today');
        $entries = [];

        $roster = $this->profiles->rosterEntriesFrom(
            $this->memberYearRepo->findActiveRosterForYear($scoutYearId)
        );

        foreach ($roster as $row) {
            if ($minimumAge !== null && !self::isAtLeast($row['birth_date'], $minimumAge, $today)) {
                continue;
            }

            $totem = $row['totem'];
            $displayName = $totem !== null && $totem !== '' ? $totem : $row['first_name'];
            if ($displayName === '') {
                continue;
            }

            $entries[] = new MemberDirectoryEntry(
                memberId: $row['member_id'],
                displayName: $displayName,
                firstName: $row['first_name'],
                lastName: $row['last_name'],
                totem: $totem !== '' ? $totem : null,
                sectionName: $row['section_name'],
                functionLabel: $row['function_label']
            );
        }

        usort(
            $entries,
            static fn(MemberDirectoryEntry $a, MemberDirectoryEntry $b) => strcasecmp($a->label(), $b->label())
        );

        return $entries;
    }

    /**
     * Who these members are, **whether or not they are still in the unit**:
     * for a screen holding ids that outlive a departure, such as a sum
     * somebody still owes. The pickers' findDirectoryForYear() offers active
     * members only, and is not the place to name a departed one.
     *
     * Each entry comes from the member's record of $scoutYearId, or from
     * their latest one when they have none that year. `hasLeft` is true when
     * no record of that year or a later one is active.
     *
     * A member with no readable name is absent from the result.
     *
     * @param int[] $memberIds
     * @return array<int, MemberDirectoryEntry> by members.id
     */
    public function findDirectoryEntriesForMembers(array $memberIds, int $scoutYearId): array
    {
        $chosen = [];
        $stillThere = [];
        foreach ($this->memberYearRepo->findRecordsForMembers($memberIds, $scoutYearId) as $row) {
            $memberId = (int) $row['member_id'];
            if ((int) $row['is_active'] === 1 && (int) $row['from_reference_year'] === 1) {
                $stillThere[$memberId] = true;
            }
            // Oldest first: the latest wins, unless the wanted year's record is already held.
            if (!isset($chosen[$memberId]) || (int) $chosen[$memberId]['scout_year_id'] !== $scoutYearId) {
                $chosen[$memberId] = $row;
            }
        }

        $entries = [];
        $rows = $this->memberYearRepo->withMainFunctions(array_values($chosen));
        foreach ($this->profiles->rosterEntriesFrom($rows) as $row) {
            $totem = $row['totem'] !== '' ? $row['totem'] : null;
            if ($row['first_name'] === '' && $row['last_name'] === '' && $totem === null) {
                continue;
            }

            $entries[$row['member_id']] = new MemberDirectoryEntry(
                memberId: $row['member_id'],
                displayName: $totem ?? $row['first_name'],
                firstName: $row['first_name'],
                lastName: $row['last_name'],
                totem: $totem,
                sectionName: $row['section_name'],
                functionLabel: $row['function_label'],
                hasLeft: !isset($stillThere[$row['member_id']])
            );
        }

        return $entries;
    }

    /**
     * The last Desk address known for each of these members: the one on their
     * LATEST record, departed or not, and none when that record carries none —
     * the address a group mailing resolves for a member (mass_mail's
     * MemberResolutionRepository::resolveMergeMembers()).
     *
     * @param int[] $memberIds
     * @return array<int, string> members.id => email
     */
    public function findLatestEmailsByMemberIds(array $memberIds): array
    {
        $latest = [];
        // No reference year: only the order of the records is read.
        foreach ($this->memberYearRepo->findRecordsForMembers($memberIds, 0) as $row) {
            $latest[(int) $row['member_id']] = $row;
        }

        return $this->profiles->emailsFrom(array_values($latest));
    }

    /**
     * Whether a birth date makes somebody at least $minimumAge years old
     * today — on the **real** date, never on the branch-derived effective
     * age of Core\Member\MemberYearService, whose scout-year offset is a
     * chief's correction to a member's course and would answer "sixteen"
     * for someone who is fifteen.
     *
     * An unparseable or absent date answers true: see findDirectoryForYear().
     */
    private static function isAtLeast(?string $birthDate, int $minimumAge, \DateTimeImmutable $today): bool
    {
        if ($birthDate === null || trim($birthDate) === '') {
            return true;
        }

        $born = DateInput::fromStorage($birthDate);
        if ($born === null) {
            return true;
        }

        return $born->diff($today)->y >= $minimumAge;
    }

    /**
     * Convert a database row (with joined data) into a MemberProfile.
     *
     * @param array<string, mixed> $row
     */
    private function hydrateMemberProfile(array $row): MemberProfile
    {
        return $this->profiles->hydrateFromRow($row);
    }

    /**
     * Update a member's scout year offset (-1, 0, or +1). Plain operational
     * flag, not personal data — no encryption involved.
     */
    public function updateScoutYearOffset(int $memberYearId, int $offset): void
    {
        $this->memberYearRepo->updateScoutYearOffset($memberYearId, $offset);
    }
}
