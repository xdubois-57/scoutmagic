<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Help\Discovery;

use Core\Config\AppClock;
use Core\Config\SettingService;
use Core\Help\HelpService;
use Core\Help\HelpTopic;
use Core\Security\Role;

/**
 * Which help topics to offer as « Le saviez-vous ? » tips, to whom, and
 * in what order (ARCHITECTURE.md §8.95).
 *
 * **There is no change-of-role detection anywhere in here.** The whole
 * trigger is: does at least one topic exist, at this account's current
 * role, in an enabled module, that this account has never been shown? A
 * promotion makes new topics eligible mechanically, so does a module
 * somebody switched on, and so does a brand-new account — with no stored
 * previous role to reconcile against the staff year, the administrator's
 * preview or a scout-year transition, all three of which move a role
 * without announcing it.
 *
 * **The role filter is HelpService::listForRole() and nothing else.** It
 * is the single role gate of the whole site (§8.64): it already hands out
 * cumulative topics — a chief sees the `identified` ones too, deliberately,
 * since an animateur is usually also a parent — and a disabled module's
 * topics were never registered in the first place, so they cannot appear
 * here whatever this class does.
 *
 * **A topic may narrow its tips further, never widen them**: an
 * `audience:` line (#1813) keeps it to the accounts a module says belong
 * to it — the managers of a rented asset among every `identified` account.
 * That is asked of HelpAudienceRegistry after the role filter, and only
 * for the tips: the topic stays readable by its whole role.
 */
class DiscoveryService
{
    public const SETTING_ENABLED = 'help_discovery_enabled';
    public const SETTING_INTERVAL_HOURS = 'help_discovery_interval_hours';
    public const SETTING_SNOOZE_DAYS = 'help_discovery_snooze_days';
    public const SETTING_BATCH_SIZE = 'help_discovery_batch_size';

    public const DEFAULT_INTERVAL_HOURS = 24;
    public const DEFAULT_SNOOZE_DAYS = 7;
    public const DEFAULT_BATCH_SIZE = 5;

    /**
     * Pages the dialog never opens on, as path prefixes — the whole path,
     * or the whole path plus a `/` and more.
     *
     * Each for its own reason. `/aide` IS the corpus, and a modal
     * covering the help index to advertise a help topic is a joke.
     * `/api/` answers JSON to a script, which has no modal to draw and no
     * reader to interrupt. `/login` is somebody who is not in yet, and the
     * offline page is somebody with no network — where the close call
     * would fail and nothing would be recorded.
     *
     * `/cookies` is the one that is not about the help at all, and this
     * repository has already made the same call once: the consent banner
     * is excluded from that route because it "was covering the very page
     * its own 'Personnaliser' action leads to — the category toggles and
     * the 'Enregistrer mes choix' button were unreachable"
     * (base.html.twig). A modal backdrop does exactly that, to exactly
     * those controls, and the reader's way out consumes their batch. A
     * page where consent is given or withdrawn carries nothing on top of
     * it; that is the rule, and it is narrower than "a page about
     * privacy" — the RGPD page reads, it does not decide.
     *
     * @var string[]
     */
    // `/connexion/cle-numerique` is a step of the sign-in (issue #2261, D15).
    private const NEVER_ON = ['/aide', '/api', '/connexion/cle-numerique', '/cookies', '/login', '/offline'];

    public function __construct(
        private readonly HelpService $helpService,
        private readonly SeenTopicRepository $seenTopics,
        private readonly SettingService $settings,
        // Who, within a role, a topic with an `audience:` line is offered
        // to (#1813). Optional and trailing so the callers that predate it
        // keep working; without it, such a topic is offered to nobody —
        // the reading that cannot push a feature at somebody who lacks it.
        private readonly ?HelpAudienceRegistry $audiences = null,
    ) {
    }

    /**
     * The batch to show right now — an empty list meaning "say nothing",
     * which is what the caller renders as "no dialog at all" rather than
     * as an empty one.
     *
     * In order: the unit's own switch, then the account's own delay, then
     * the eligible remainder, truncated.
     *
     * @return HelpTopic[]
     */
    public function nextTopics(Role $role, int $accountId): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        $snoozedUntil = $this->seenTopics->snoozedUntil($accountId);
        if ($snoozedUntil !== null && $snoozedUntil > AppClock::now()) {
            return [];
        }

        return array_slice($this->ordered($role, $accountId, $snoozedUntil), 0, $this->batchSize());
    }

    /**
     * Every topic this account could still be shown, in the order they
     * would be shown in — the batch above is its first few.
     *
     * Deliberately NOT gated on the switch or on the snooze delay, unlike
     * nextTopics(): its two other callers are the endpoint revalidating
     * the ids a browser claims to have read (which must recognise exactly
     * what it handed out) and « Ne plus me proposer d'astuces » (which
     * consumes the whole remainder). Both act on a dialog that was
     * already, legitimately, on screen.
     *
     * @return HelpTopic[]
     */
    public function eligibleTopics(Role $role, int $accountId): array
    {
        return $this->ordered($role, $accountId, $this->seenTopics->snoozedUntil($accountId));
    }

    /**
     * eligibleTopics() with the snooze instant already in hand — the one
     * nextTopics() uses, so that reading it to decide whether to speak at
     * all and reading it to seed the order cost one query rather than two
     * on every page load.
     *
     * @return HelpTopic[]
     */
    private function ordered(Role $role, int $accountId, ?\DateTimeImmutable $snoozedUntil): array
    {
        $seenIds = $this->seenTopics->findSeenIds($accountId);
        $seen = array_fill_keys($seenIds, true);

        $eligible = [];
        foreach ($this->helpService->listForRole($role) as $topics) {
            foreach ($topics as $topic) {
                if ($topic->discovery->isOff() || isset($seen[$topic->id])) {
                    continue;
                }
                // Last, and only for a topic still on offer: the role
                // filter and the seen list are free, this may be a query
                // (HelpAudienceRegistry asks each audience once).
                if ($topic->audience !== null && !$this->inAudience($topic->audience, $accountId)) {
                    continue;
                }
                $eligible[] = $topic;
            }
        }

        $seed = $this->seed($accountId, $snoozedUntil, count($seenIds));

        usort($eligible, static function (HelpTopic $a, HelpTopic $b) use ($seed): int {
            return $a->discovery->rank() <=> $b->discovery->rank()
                ?: crc32($seed . $a->id) <=> crc32($seed . $b->id)
                ?: strcmp($a->id, $b->id);
        });

        return $eligible;
    }

    private function inAudience(string $audience, int $accountId): bool
    {
        return $this->audiences !== null && $this->audiences->includes($audience, $accountId);
    }

    /**
     * What the dialog renders on this request, or null when it must not
     * be rendered at all — the single entry point the composition root
     * calls, so the whole decision is here and testable rather than
     * spread across an `{% if %}` in a template and a condition in
     * public/index.php.
     *
     * A card carries exactly what the dialog shows: the topic's FIRST
     * question as the hook (« Comment mettre le prénom de chacun dans un
     * e-mail groupé ? »), then the title, then the summary, then the link
     * to the whole topic. The question comes first because that is what
     * separates a tip from a table of contents.
     *
     * `more` says whether « Voir d'autres astuces » has anything to
     * offer, which is the one thing a card cannot say about itself.
     *
     * @param bool $cookieBannerAnswered whether this visitor has already
     *        accepted or refused cookies — NOT whether they accepted.
     *        While the banner is still up, no tip is offered at all: the
     *        banner sits at z-index 1035 and a Bootstrap modal's backdrop
     *        at 1050, so the dialog would cover the very decision the
     *        site is asking for and swallow every click aimed at it. The
     *        reader's only way out is to dismiss the dialog — which is a
     *        close, so it consumes the batch and snoozes them for a day,
     *        paid by somebody who was only trying to answer the banner.
     *        Every account meets this on its first page after signing in.
     *
     * @param bool $profileComplete whether the account has given its first
     *        and last name (`ProfileCompletionGate::isComplete()`). While it
     *        has not, every non-public request is redirected to the
     *        completion form, so the dialog's own call to
     *        `/api/aide/decouverte` would come back as that HTML page
     *        instead of JSON and every button — « Ne plus me proposer »
     *        included — would answer « Votre choix n'a pas pu être
     *        enregistré ». An optional dialog never stands between the
     *        reader and a step the site makes mandatory; and because
     *        nothing is offered, nothing is marked seen, snoozed or
     *        consumed on the reader's behalf either (#1777).
     *
     * @return array{cards: array<int, array{id: string, title: string, summary: string,
     *     question: ?string, url: string}>, more: bool}|null
     */
    public function dialogForRequest(
        Role $role,
        ?int $accountId,
        string $method,
        string $path,
        bool $cookieBannerAnswered,
        bool $profileComplete
    ): ?array {
        // Cheapest first, and deliberately: this runs on every request of
        // the site, and the tests below answer "no dialog here" without
        // touching the database at all.
        if ($accountId === null || !$cookieBannerAnswered || !$profileComplete) {
            return null;
        }
        if (strtoupper($method) !== 'GET' || !$this->isOfferablePath($path)) {
            return null;
        }
        if (!$this->isEnabled()) {
            return null;
        }

        $snoozedUntil = $this->seenTopics->snoozedUntil($accountId);
        if ($snoozedUntil !== null && $snoozedUntil > AppClock::now()) {
            return null;
        }

        // Ordered once, then sliced — nextTopics() and eligibleTopics()
        // would each re-read the same two rows, and this is the hot path.
        $eligible = $this->ordered($role, $accountId, $snoozedUntil);
        $cards = array_slice($eligible, 0, $this->batchSize());
        if ($cards === []) {
            return null;
        }

        $card = static fn (HelpTopic $t): array => [
            'id' => $t->id,
            'title' => $t->title,
            'summary' => $t->summary,
            'question' => $t->questions[0] ?? null,
            'url' => '/aide/' . $t->id,
        ];

        return [
            'cards' => array_map($card, $cards),
            'more' => count($eligible) > count($cards),
        ];
    }

    /**
     * Whether a tip may interrupt this page at all — see NEVER_ON.
     *
     * Prefix, then boundary: `/aide` and `/aide/publipostage` are the
     * help, `/aidez-nous` would not be.
     */
    private function isOfferablePath(string $path): bool
    {
        foreach (self::NEVER_ON as $excluded) {
            if ($path === $excluded || str_starts_with($path, $excluded . '/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * How many tips one passage serves.
     */
    public function batchSize(): int
    {
        return $this->positiveSetting(self::SETTING_BATCH_SIZE, self::DEFAULT_BATCH_SIZE);
    }

    /**
     * When the dialog may come back after an ordinary close.
     */
    public function nextOrdinaryOpening(): \DateTimeImmutable
    {
        return AppClock::now()->modify(
            '+' . $this->positiveSetting(self::SETTING_INTERVAL_HOURS, self::DEFAULT_INTERVAL_HOURS) . ' hours'
        );
    }

    /**
     * Holds the dialog back for one ordinary interval, without consuming
     * anything — nothing was shown, so nothing is marked seen.
     *
     * Written for the one caller outside this feature:
     * Core\Http\Controller\WelcomeDialogController, because the
     * installed application's welcome dialog (§8.111, #1810) takes the
     * day when it is answered, whichever proposals it carried. A tip on
     * the very page somebody just set up a key or notifications on would
     * be the second modal of one visit, and two dialogs in a row is what
     * makes people close both without reading either.
     *
     * Here rather than in that controller's own reach into
     * SeenTopicRepository: when this feature's delay may be set is this
     * feature's rule, and a second writer of `snoozed_until` outside
     * Core\Help\Discovery is how the two delays would drift apart.
     *
     * **It only ever pushes the delay further away, never nearer**, and
     * that is the whole difference from the `close` of
     * HelpDiscoveryController::record(). A close answers a dialog that
     * WAS on screen, which it could only be once the previous delay had
     * elapsed — so there is nothing to shorten. This is called with no
     * tip shown at all, so a delay may well still be running: somebody
     * who chose « Pas avant une semaine » in their browser, then
     * installed the application and answered its invitation, would
     * otherwise have their seven days silently cut to one. A method
     * called « holds the dialog back » must never bring it forward.
     */
    public function holdBack(int $accountId): void
    {
        $until = $this->nextOrdinaryOpening();
        $current = $this->seenTopics->snoozedUntil($accountId);
        if ($current !== null && $current > $until) {
            return;
        }

        $this->seenTopics->snooze($accountId, $until);
    }

    /**
     * When it may come back after an explicit « Pas avant une semaine ».
     */
    public function nextOpeningAfterSnooze(): \DateTimeImmutable
    {
        return AppClock::now()->modify(
            '+' . $this->positiveSetting(self::SETTING_SNOOZE_DAYS, self::DEFAULT_SNOOZE_DAYS) . ' days'
        );
    }

    public function isEnabled(): bool
    {
        return (string) $this->settings->get(self::SETTING_ENABLED, null, '1') !== '0';
    }

    /**
     * The tie-breaking seed, and the reason it is not a shuffle().
     *
     * The dialog reappears on EVERY page load until it is closed —
     * `help_discovery_snoozed_until` is only ever set by an action — so a
     * fresh draw per request would serve a different batch from one page
     * to the next, re-showing the very cards somebody has just moved past.
     * This seed moves only when the stored state moves, which is to say
     * after each close, each postponement and each refusal: a stable
     * order for a whole browsing session, a different one at the next
     * passage, and two people of the same role who do not open on the
     * same tip.
     *
     * mt_srand() is forbidden here. It is global state of the request: it
     * would make this service untestable and would silently reshape every
     * random draw made later in the same request. The sort key computed
     * from this seed is pure.
     */
    private function seed(int $accountId, ?\DateTimeImmutable $snoozedUntil, int $countSeen): string
    {
        return (string) crc32($accountId . '|' . ($snoozedUntil?->format('c') ?? '') . '|' . $countSeen);
    }

    /**
     * A setting an administrator can empty or set to nonsense still has
     * to leave the feature in a usable state — a batch size of 0 would be
     * a dialog with nothing in it, and a negative interval a dialog that
     * never goes away.
     */
    private function positiveSetting(string $key, int $default): int
    {
        $value = (int) (string) $this->settings->get($key, null, (string) $default);

        return $value > 0 ? $value : $default;
    }
}
