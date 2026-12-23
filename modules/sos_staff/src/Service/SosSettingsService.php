<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Service;

use Core\Config\SettingService;
use Core\Service\DateInput;
use Core\Import\MemberYearRepository;
use Core\Member\MemberProfile;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Module\SectionResponsableProvider;
use Modules\SosStaff\Repository\ExcludedSectionRepository;
use Modules\SosStaff\Repository\SosSettingsRepository;

/**
 * The module's "global settings" (module spec §1.4, §2.3, §2.4, §2.5):
 * excluded sections, the fallback redirect number, the transition hour,
 * and the email-notifications toggle. The scalar settings (hour, toggle)
 * go through the generic core SettingService (declared in module.json, so
 * they're also visible/editable from the generic Paramètres page) — the
 * default number doesn't fit that system (it's a live member lookup, never
 * a free-typed number), so it has its own table.
 */
class SosSettingsService
{
    private const TRANSITION_HOUR_KEY = 'transition_hour';
    public const DEFAULT_TRANSITION_HOUR = '10:00';
    private const EMAIL_NOTIFICATIONS_KEY = 'email_notifications_enabled';
    private const REDIRECT_LAST_FAILURE_KEY = 'redirect_last_failure_at';
    private const UNREACHABLE_MEMBER_KEY = 'redirect_unreachable_member_id';
    private const NO_DESTINATION_KEY = 'redirect_no_destination_since';
    private const UNCOVERED_DUTIES_KEY = 'oncall_uncovered_duties';
    private const LAST_LINE_CHECK_KEY = 'redirect_last_check_at';

    /**
     * age_branches.sort_order values for Baladins/Louveteaux/Éclaireurs/
     * Pionniers (Core\Import\AgeBranchRepository::canonicalSortOrder) — the
     * branches included in the duty-planning grid by default. Everything
     * else (Staff d'U, Route, Iama, unknown branches) is excluded by
     * default, since it doesn't carry the same "sections activity ->
     * likely SOS calls" risk profile.
     */
    private const DEFAULT_INCLUDED_BRANCH_SORT_ORDERS = [10, 20, 30, 40];

    /**
     * $sectionResponsableProvider is the core hook (ARCHITECTURE.md §7.4)
     * the trombinoscope module implements — null when no module provides
     * one, in which case the auto-resolved default number falls back to
     * the first Staff d'U roster member. Consuming the hook instead of the
     * trombinoscope module's own repository is what keeps this module free
     * of any `Modules\Trombinoscope\…` class: the composition root hands
     * it the same provider instance the core Sections page already uses.
     */
    public function __construct(
        private ExcludedSectionRepository $excludedSectionRepository,
        private SosSettingsRepository $settingsRepository,
        private SectionService $sectionService,
        private MemberYearRepository $memberYearRepository,
        private UnitStaffSectionService $unitStaffSectionService,
        private SettingService $coreSettingService,
        private ?SectionResponsableProvider $sectionResponsableProvider = null
    ) {
    }

    /**
     * STAFFDU is always excluded, whether or not it's stored — so there is
     * no state that could accidentally let it be un-excluded (module spec
     * §1.4).
     *
     * @return int[]
     */
    public function getExcludedSectionIds(): array
    {
        $staffduId = $this->unitStaffSectionService->ensureSection();
        $this->ensureDefaultInclusionsSeeded();
        $stored = $this->excludedSectionRepository->findAll();
        return array_values(array_unique([...$stored, $staffduId]));
    }

    /**
     * @param int[] $sectionIds
     */
    public function updateExcludedSections(array $sectionIds): void
    {
        $staffduId = $this->unitStaffSectionService->ensureSection();
        $filtered = array_values(array_filter($sectionIds, fn(int $id) => $id !== $staffduId));
        $this->excludedSectionRepository->replaceAll($filtered);
        $this->settingsRepository->markSectionDefaultsSeeded();
    }

    /**
     * Runs exactly once (module spec follow-up: "included sections"
     * picker defaults to Baladins/Louveteaux/Éclaireurs/Pionniers, other
     * branches excluded by default). Guarded by a persisted flag rather
     * than "table is empty" so that an admin explicitly re-including
     * everything (leaving the exclusion table empty on purpose) is never
     * silently overwritten on the next page load.
     */
    private function ensureDefaultInclusionsSeeded(): void
    {
        if ($this->settingsRepository->areSectionDefaultsSeeded()) {
            return;
        }

        $defaultExcluded = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            if (!in_array($section['branch_sort_order'], self::DEFAULT_INCLUDED_BRANCH_SORT_ORDERS, true)) {
                $defaultExcluded[] = $section['id'];
            }
        }

        if ($defaultExcluded !== []) {
            $this->excludedSectionRepository->replaceAll($defaultExcluded);
        }
        $this->settingsRepository->markSectionDefaultsSeeded();
    }

    /**
     * The Staff d'U roster with a known mobile (module spec §2.3): the
     * columns of the duty planning, the order duties are resolved in, and
     * the people a live line is matched against.
     *
     * A GSM that is no phone number keeps its holder here (review of #1194):
     * the planning is saved by rewriting the whole month from this list, so
     * dropping them would silently delete their recorded duties the next
     * time anybody saved it. A duty planned on such a GSM is refused when
     * the line has to move (RedirectService::apply(),
     * RedirectReconciler::UNUSABLE_NUMBER) and named on the pages until
     * Desk is corrected. Only the default number needs more:
     * getDefaultNumberOptions().
     *
     * @return array<int, array{member_id: int, label: string, mobile: string}>
     */
    public function getStaffOptions(int $scoutYearId): array
    {
        return array_map(
            static fn(MemberProfile $profile): array => [
                'member_id' => $profile->memberId,
                'label' => $profile->getDisplayNameFull(),
                'mobile' => (string) $profile->mobile,
            ],
            $this->staffWithMobile($scoutYearId)
        );
    }

    /**
     * The members who may hold the default number: the Staff d'U roster
     * whose mobile PhoneNumber can normalise (issue #1125). One Desk holds
     * as « 0470 » or « 0470 12 34 5 » would only ever fail on the very days
     * nobody is on duty; getStaffWithUnusableMobile() names them instead.
     *
     * @return array<int, array{member_id: int, label: string, mobile: string}>
     */
    public function getDefaultNumberOptions(int $scoutYearId): array
    {
        return array_values(array_filter(
            $this->getStaffOptions($scoutYearId),
            static fn(array $option): bool => PhoneNumber::normalize($option['mobile']) !== null
        ));
    }

    /**
     * The Staff d'U members whose Desk GSM is not a phone number this site
     * can send to the operator (issue #1125) — named on the SOS page and as
     * an attention point, before a redirection to them fails.
     *
     * @return array<int, array{member_id: int, label: string}>
     */
    public function getStaffWithUnusableMobile(int $scoutYearId): array
    {
        $unusable = [];
        foreach ($this->staffWithMobile($scoutYearId) as $profile) {
            if (PhoneNumber::normalize($profile->mobile) !== null) {
                continue;
            }
            $unusable[] = ['member_id' => $profile->memberId, 'label' => $profile->getDisplayNameFull()];
        }
        return $unusable;
    }

    /**
     * @return MemberProfile[]
     */
    private function staffWithMobile(int $scoutYearId): array
    {
        $staffduId = $this->unitStaffSectionService->ensureSection();

        return array_values(array_filter(
            $this->sectionService->getSectionStaff($staffduId, $scoutYearId),
            static fn(MemberProfile $profile): bool => $profile->mobile !== null && $profile->mobile !== ''
        ));
    }

    /**
     * The effective fallback number (module spec §2.3) — resolved live
     * against the member's *current* mobile, so a later Desk re-import is
     * picked up automatically rather than going stale. There is always an
     * effective member as long as the Staff d'U roster has at least one
     * member with a known mobile — see resolveDefaultNumberMemberId().
     */
    public function getDefaultNumber(int $scoutYearId): ?string
    {
        $memberId = $this->resolveDefaultNumberMemberId($scoutYearId);
        if ($memberId === null) {
            return null;
        }

        $memberYear = $this->memberYearRepository->findByMemberAndYear($memberId, $scoutYearId);
        if ($memberYear === null) {
            return null;
        }
        return $this->sectionService->hydrateMemberProfile($memberYear['id'])?->mobile;
    }

    /**
     * The member_id backing the default number, for pre-filling the admin
     * page's dropdown — same resolution as getDefaultNumber(), exposed
     * separately so the dropdown can show *which* member without another
     * round trip through mobile-number resolution.
     *
     * Explicit admin choice (sos_settings.default_number_member_id) wins
     * when set and still one of getDefaultNumberOptions() for the year
     * (issue #1125 — a choice is never re-asked of anybody, so it
     * must not outlive the person's place in the Staff d'U); otherwise auto-resolves to the Staff d'U section's
     * designated "responsable" (Core\Module\SectionResponsableProvider —
     * the trombinoscope module, when enabled) or else the first Staff d'U
     * roster member — never persisted, so it naturally follows
     * section-leadership changes over time until an admin explicitly
     * overrides it.
     *
     * The provider hands back THE responsable — a section designates one,
     * and the hook's singular return type is that rule stated as a type.
     * A responsable without a known mobile therefore falls straight
     * through to the roster fallback: there is no "next lead" to try,
     * because there is no second responsable.
     */
    public function resolveDefaultNumberMemberId(int $scoutYearId): ?int
    {
        return $this->resolveDefaultNumber($scoutYearId)['member_id'];
    }

    /** The default number was chosen on the page, and that choice holds. */
    public const RESOLUTION_EXPLICIT = 'explicit';
    /** Nothing chosen: the Staff d'U section's responsable. */
    public const RESOLUTION_RESPONSABLE = 'responsable';
    /** Nothing chosen and no usable responsable: the first of the roster. */
    public const RESOLUTION_FIRST_STAFF = 'first_staff';

    /**
     * resolveDefaultNumberMemberId(), and which of its three steps answered
     * — what the hourly correction journals (issue #1448), so a line moved
     * to somebody unexpected says why. `resolution` is null only when no
     * step found anybody.
     *
     * @return array{member_id: ?int, resolution: ?string}
     */
    public function resolveDefaultNumber(int $scoutYearId): array
    {
        $explicit = $this->settingsRepository->findDefaultNumberMemberId();
        if ($explicit !== null && $this->isStaffOption($explicit, $scoutYearId)) {
            return ['member_id' => $explicit, 'resolution' => self::RESOLUTION_EXPLICIT];
        }

        $responsableId = $this->resolveSectionResponsableMemberId($scoutYearId);
        if ($responsableId !== null) {
            return ['member_id' => $responsableId, 'resolution' => self::RESOLUTION_RESPONSABLE];
        }

        $first = $this->getDefaultNumberOptions($scoutYearId)[0]['member_id'] ?? null;

        return ['member_id' => $first, 'resolution' => $first === null ? null : self::RESOLUTION_FIRST_STAFF];
    }

    /**
     * The member a chef d'unité chose as the default number, when that
     * choice no longer holds (issue #1125): they left the Staff d'U, the
     * unit, or their GSM is no longer usable. resolveDefaultNumberMemberId()
     * then falls back as if nothing had been chosen; this is what says so
     * — the attention point and the journal — until somebody confirms or
     * changes the choice. Null when there is no choice, or it still holds.
     *
     * Asked live, like the rest of the resolution: a Desk import or a new
     * scout year needs no hook of its own to be taken into account.
     */
    public function staleDefaultNumberMemberId(int $scoutYearId): ?int
    {
        $explicit = $this->settingsRepository->findDefaultNumberMemberId();
        if ($explicit === null || $this->isStaffOption($explicit, $scoutYearId)) {
            return null;
        }

        return $explicit;
    }

    /**
     * The member explicitly chosen as the default number, whether or not
     * the choice still holds; null when nobody was — for the journal of a
     * change (issue #2039). Where the calls go is resolveDefaultNumber().
     */
    public function chosenDefaultNumberMemberId(): ?int
    {
        return $this->settingsRepository->findDefaultNumberMemberId();
    }

    private function isStaffOption(int $memberId, int $scoutYearId): bool
    {
        foreach ($this->getDefaultNumberOptions($scoutYearId) as $option) {
            if ($option['member_id'] === $memberId) {
                return true;
            }
        }

        return false;
    }

    private function resolveSectionResponsableMemberId(int $scoutYearId): ?int
    {
        if ($this->sectionResponsableProvider === null) {
            return null;
        }

        $staffduId = $this->unitStaffSectionService->ensureSection();
        $responsable = $this->sectionResponsableProvider->getResponsable($staffduId, $scoutYearId);
        if ($responsable === null || PhoneNumber::normalize($responsable->mobile) === null) {
            return null;
        }

        return $responsable->memberId;
    }

    public function setDefaultNumberFromMember(int $memberId): void
    {
        $this->settingsRepository->saveDefaultNumberMember($memberId);
    }

    /**
     * Full display name (totem with first and last name) for a Staff d'U
     * member, for the live-state banner (§2.2: "quelle personne — totem + nom") and the
     * planned-redirections list (§2.7). Null if the member has no row for
     * that scout year.
     */
    public function labelForMember(int $memberId, int $scoutYearId): ?string
    {
        $memberYear = $this->memberYearRepository->findByMemberAndYear($memberId, $scoutYearId);
        if ($memberYear === null) {
            return null;
        }
        return $this->sectionService->hydrateMemberProfile($memberYear['id'])?->getDisplayNameFull();
    }

    /**
     * The changeover hour, HH:MM — always one (issue #1520). setTransitionHour()
     * validates what this page writes, but the generic Paramètres page wrote
     * any text into the same row, and a value like « 10h » made every
     * transition, the expected destination and so the hourly check throw
     * while building `{date} {hour}:00`. A stored value that is no hour is
     * read as DEFAULT_TRANSITION_HOUR, and invalidStoredTransitionHour()
     * raises the attention point until somebody saves a real one.
     */
    public function getTransitionHour(): string
    {
        return $this->invalidStoredTransitionHour() === null
            ? $this->storedTransitionHour()
            : self::DEFAULT_TRANSITION_HOUR;
    }

    /**
     * The stored changeover hour when it is no HH:MM hour — what
     * getTransitionHour() set aside for the default — else null.
     */
    public function invalidStoredTransitionHour(): ?string
    {
        $stored = $this->storedTransitionHour();

        return self::isTransitionHour($stored) ? null : $stored;
    }

    private function storedTransitionHour(): string
    {
        return (string) $this->coreSettingService->get(
            self::TRANSITION_HOUR_KEY,
            'sos_staff',
            self::DEFAULT_TRANSITION_HOUR
        );
    }

    private static function isTransitionHour(string $hour): bool
    {
        // \z, not $: `$` also matches before a final newline, and « 10:00\n »
        // would pass, then break every `{date} {hour}:00` built from it.
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d\z/', $hour) === 1;
    }

    /**
     * @throws SosException on an invalid HH:MM format
     */
    public function setTransitionHour(string $hour): void
    {
        if (!self::isTransitionHour($hour)) {
            throw new SosException('Heure invalide — format HH:MM attendu (ex : 10:00).');
        }
        $this->coreSettingService->set(self::TRANSITION_HOUR_KEY, $hour, 'sos_staff');
    }

    public function isEmailNotificationsEnabled(): bool
    {
        return $this->coreSettingService->get(self::EMAIL_NOTIFICATIONS_KEY, 'sos_staff', '1') === '1';
    }

    public function setEmailNotificationsEnabled(bool $enabled): void
    {
        $this->coreSettingService->set(self::EMAIL_NOTIFICATIONS_KEY, $enabled ? '1' : '0', 'sos_staff');
    }

    /**
     * When the last redirect change failed, null once one has succeeded
     * since — read by SosAttentionProvider (#718 § C point 9). Until now
     * that outcome lived only in the journal and in one alert e-mail.
     */
    public function lastRedirectFailureAt(): ?\DateTimeImmutable
    {
        return DateInput::fromStorage(
            (string) $this->coreSettingService->get(self::REDIRECT_LAST_FAILURE_KEY, 'sos_staff', '')
        );
    }

    /**
     * The member planned on duty whose Desk GSM is no phone number, while
     * that is still true (issue #1260): the calls go to the default number
     * instead, and this is what keeps the urgent attention point up — and
     * what makes the chefs d'unité's alert go out once per episode, not
     * once per hourly pass. Null when whoever is on duty can be reached.
     * An identifier only, never the GSM (SECURITY.md §11).
     */
    public function unreachablePlannedMemberId(): ?int
    {
        $value = trim((string) $this->coreSettingService->get(self::UNREACHABLE_MEMBER_KEY, 'sos_staff', ''));

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Best-effort, like recordRedirectOutcome(): the bookkeeping must never
     * mask what it records. Null clears it.
     */
    public function recordUnreachablePlannedMember(?int $memberId): void
    {
        try {
            $value = $memberId === null ? '' : (string) $memberId;
            if ((string) $this->coreSettingService->get(self::UNREACHABLE_MEMBER_KEY, 'sos_staff', '') !== $value) {
                $this->coreSettingService->setInternal(self::UNREACHABLE_MEMBER_KEY, $value, 'sos_staff');
            }
        } catch (\Throwable) {
            // See above.
        }
    }

    /**
     * Since when the SOS line has had nowhere to go — neither a duty nor a
     * default number with a usable GSM (issue #2039) — or null while it has
     * somewhere. It only makes the chefs d'unité's alert go out once per
     * episode; the attention point reads the roster itself.
     */
    public function noDestinationSince(): ?\DateTimeImmutable
    {
        return DateInput::fromStorage(
            (string) $this->coreSettingService->get(self::NO_DESTINATION_KEY, 'sos_staff', '')
        );
    }

    /** Best-effort, like recordRedirectOutcome(). Null ends the episode. */
    public function recordNoDestination(?\DateTimeImmutable $since): void
    {
        try {
            $value = $since?->format('Y-m-d H:i:s') ?? '';
            if ((string) $this->coreSettingService->get(self::NO_DESTINATION_KEY, 'sos_staff', '') !== $value) {
                $this->coreSettingService->setInternal(self::NO_DESTINATION_KEY, $value, 'sos_staff');
            }
        } catch (\Throwable) {
            // See recordRedirectOutcome().
        }
    }

    /**
     * The duties of the coming days held by somebody no longer in the
     * Staff d'U with a GSM (issue #1520), as the last check of the line
     * found them: the urgent attention point reads it, and the chefs
     * d'unité are alerted for a duty the first time it appears in it.
     * Ids and dates only (SECURITY.md §11); an unreadable value is empty.
     *
     * @return array<int, array{date: string, member_id: int}>
     */
    public function uncoveredDuties(): array
    {
        $decoded = json_decode(
            (string) $this->coreSettingService->get(self::UNCOVERED_DUTIES_KEY, 'sos_staff', ''),
            true
        );
        if (!is_array($decoded)) {
            return [];
        }

        $duties = [];
        foreach ($decoded as $duty) {
            $date = is_array($duty) && is_string($duty['date'] ?? null)
                ? DateInput::isoStringOrNull($duty['date']) : null;
            $memberId = is_array($duty) && is_int($duty['member_id'] ?? null) ? $duty['member_id'] : 0;
            if ($date !== null && $memberId > 0) {
                $duties[] = ['date' => $date, 'member_id' => $memberId];
            }
        }

        return $duties;
    }

    /**
     * Best-effort, like recordRedirectOutcome(). An empty list clears it.
     *
     * @param array<int, array{date: string, member_id: int}> $duties
     */
    public function recordUncoveredDuties(array $duties): void
    {
        try {
            $value = $duties === [] ? '' : (string) json_encode(array_values($duties));
            if ((string) $this->coreSettingService->get(self::UNCOVERED_DUTIES_KEY, 'sos_staff', '') !== $value) {
                $this->coreSettingService->setInternal(self::UNCOVERED_DUTIES_KEY, $value, 'sos_staff');
            }
        } catch (\Throwable) {
            // See recordRedirectOutcome().
        }
    }

    /**
     * When the scheduler last ran the hourly check of the line (issue
     * #1520) — LineCheckWatch reads it to tell the chefs d'unité that the
     * checks, and with them every change of duty, have stopped. Only the
     * scheduled check writes it: a save on the page also checks the line,
     * and must not pass for a running scheduler.
     */
    public function lastLineCheckAt(): ?\DateTimeImmutable
    {
        return DateInput::fromStorage(
            (string) $this->coreSettingService->get(self::LAST_LINE_CHECK_KEY, 'sos_staff', '')
        );
    }

    /** Best-effort, like recordRedirectOutcome(). */
    public function recordLineCheck(\DateTimeImmutable $at): void
    {
        try {
            $this->coreSettingService->setInternal(self::LAST_LINE_CHECK_KEY, $at->format('Y-m-d H:i:s'), 'sos_staff');
        } catch (\Throwable) {
            // See recordRedirectOutcome().
        }
    }

    /**
     * Best-effort: the bookkeeping must never mask the failure it records,
     * nor turn a redirect that worked into an error.
     */
    public function recordRedirectOutcome(bool $failed, \DateTimeImmutable $at): void
    {
        try {
            if ($failed) {
                $this->coreSettingService->setInternal(
                    self::REDIRECT_LAST_FAILURE_KEY,
                    $at->format('Y-m-d H:i:s'),
                    'sos_staff'
                );
            } elseif ($this->lastRedirectFailureAt() !== null) {
                $this->coreSettingService->setInternal(self::REDIRECT_LAST_FAILURE_KEY, '', 'sos_staff');
            }
        } catch (\Throwable) {
            // See above.
        }
    }
}
