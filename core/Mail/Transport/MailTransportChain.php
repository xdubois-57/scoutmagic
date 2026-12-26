<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Journal\JournalService;
use Core\Mail\MailErrorRedaction;
use Core\Mail\MailPurpose;
use Core\Mail\MailSendingSuspendedException;
use Core\Mail\MailTransportInterface;
use Core\Mail\SuspendedMailTransport;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * The transport that removes the site's single point of failure
 * (ARCHITECTURE.md §8.106).
 *
 * One relay used to be the whole of the site's outbound mail. When it
 * stopped answering — or when a mailing to four hundred parents spent
 * its free daily quota in one pass — the sign-in links stopped with it,
 * and nobody could log in any more, **including the super-admin who
 * would have come to repair it**. Three ordered chains, one per lane,
 * are what makes that recoverable.
 *
 * What it does, and in this order:
 *
 * 1. The lane comes from `MailPurpose` and from nothing else.
 * 2. The lane's enabled entries are walked in their stored order.
 * 3. An entry whose provider has spent its daily quota is stepped over —
 *    a quota is not a failure, it is the reason the next entry exists.
 * 4. The message is pointed at the provider and handed to the real
 *    delivery transport. On success the counter moves and the call
 *    returns; on failure the next entry is tried.
 * 5. If every delivery attempt fails, the exception carries the last relay's
 *    reason and all earlier reasons, redacted. A later retry must not
 *    mistake the last refusal for proof that no earlier relay accepted it.
 *
 * **It sits in front of the delivery transport, never instead of it.**
 * `PhpMailerTransport` in production, `Modules\TestTools`'s
 * `CaptureTransport` on an installation whose sandbox is armed — so a
 * captured message is still routed, counted and stepped over exactly as
 * a real one, and the sandbox keeps showing what the site would have
 * sent.
 *
 * **Three states, not two, and the middle one is the easy mistake.**
 *
 * - The chain **cannot be read** — a setup wizard mid-flight, a migration
 *   that has not run, tables that do not exist yet. Reading throws, and
 *   the right answer is to deliver through whatever `MailService` had
 *   already configured rather than to refuse.
 * - The lane **has no row at all**, which is not the same thing and is
 *   handled the same way, deliberately: the only way to reach it is a
 *   database that migrated before `TransportSeeder` could lay the chains
 *   down. Refusing there would mean a site that cannot send mail during
 *   its own installation, so this case delegates too.
 * - The lane **has rows and none of them is usable** — every entry
 *   disabled, or every provider spent or unconfigured. That is a real
 *   configuration error, it is the one an administrator can act on, and
 *   it says so instead of quietly sending through a relay the chain was
 *   built to stop using.
 *
 * `candidates()` returns null for the first two and the empty array for
 * the third, which is why it is nullable rather than merely possibly
 * empty.
 */
final class MailTransportChain implements MailTransportInterface
{
    /** Why {@see availability()} left an entry out: disabled in this lane. */
    public const EXCLUDED_DISABLED = 'disabled';
    /** … its relay has no SMTP server written down. */
    public const EXCLUDED_UNCONFIGURED = 'unconfigured';
    /** … its relay has spent what this lane may use of today's quota. */
    public const EXCLUDED_QUOTA = 'quota';
    /** … the breaker is holding its relay out (D15). */
    public const EXCLUDED_CIRCUIT = 'circuit';

    public function __construct(
        private MailProviderDirectory $directory,
        private LaneChainRepository $chains,
        private SendCounterRepository $counters,
        private TransportConfigurator $configurator,
        private MailTransportInterface $delivery,
        private ?JournalService $journal = null,
        private ?ProviderHealthRepository $health = null,
        private ?MailReserve $reserve = null,
        /**
         * Which relay a recipient prefers, on any lane (roadmap IT-07,
         * issue #1831). Null everywhere the preference has no meaning —
         * the tests of the chain itself above all, which are about order
         * and failure, not about who is receiving.
         */
        private ?DomainPreferences $preferences = null
    ) {
    }

    /**
     * Which relay accepted each message, until its sender asks — see
     * {@see takeAcceptingRelay()}.
     *
     * @var \WeakMap<PHPMailer, int>|null
     */
    private static ?\WeakMap $acceptedBy = null;

    /**
     * The relay that accepted this message, once, or null when the chain
     * did not carry it (no chain laid down, or a failure).
     *
     * **Beside the message rather than returned**, for the reason
     * `PhpMailerTransport::takeRefusedCopies()` gives: `deliver()` is the
     * boundary every transport implements, and only `MailService` asks. It
     * is how a seed copy learns which relay carried it (issue #1831, C4),
     * through `SendTracking`.
     */
    public static function takeAcceptingRelay(PHPMailer $mail): ?int
    {
        if (self::$acceptedBy === null || !isset(self::$acceptedBy[$mail])) {
            return null;
        }

        $providerId = self::$acceptedBy[$mail];
        unset(self::$acceptedBy[$mail]);

        return $providerId;
    }

    public function deliver(PHPMailer $mail, MailPurpose $purpose): void
    {
        // A message handed in twice must not report the first call's relay.
        if (self::$acceptedBy !== null) {
            unset(self::$acceptedBy[$mail]);
        }

        // Suspension first, before the lane is even read (issue #1469). A
        // lane with nothing usable ends in a LaneExhaustedException, which
        // `MailService` answers by queueing the message for a retry — and
        // that retry may run after a superadmin reopened real sending, so
        // a message refused while the capture was lost would reach its
        // real recipient after all. A refusal of the site's own is final.
        if ($this->delivery instanceof SuspendedMailTransport && $this->delivery->refuses($purpose)) {
            throw MailSendingSuspendedException::captureLost();
        }

        $lane = MailLane::fromPurpose($purpose);
        $candidates = $this->candidates($lane);

        if ($candidates === null) {
            // No chain to read at all — see the class docblock. The
            // message goes out the way it would have before any of this
            // existed.
            $this->delivery->deliver($mail, $purpose);
            if ($lane === MailLane::Authentication) {
                $this->journalAccountAccessDirect();
            }

            return;
        }

        if ($candidates === []) {
            $this->journalLaneExhausted($lane, 'aucun fournisseur disponible');

            throw new LaneExhaustedException($lane, 'aucun fournisseur disponible');
        }

        [$candidates, $decision] = $this->preferred($candidates, $lane, $mail);
        $plannedFirst = $candidates[0];

        $lastReason = '';
        $attemptFailures = [];
        foreach ($candidates as $provider) {
            $this->configurator->apply($mail, $provider);
            // A transport may throw without setting PHPMailer's ErrorInfo.
            // It must not inherit a previous relay's temporary refusal.
            $mail->ErrorInfo = '';

            try {
                $this->delivery->deliver($mail, $purpose);
            } catch (MailSendingSuspendedException $e) {
                // Nobody refused this message: the site itself declined to
                // send it (a mail capture armed and no longer acting,
                // issue #1469). Not a relay's failure, so it neither steps
                // to the next relay nor counts against this one's breaker.
                throw $e;
            } catch (\Throwable $e) {
                $lastReason = MailFailure::boundedReason($mail->ErrorInfo ?: $e->getMessage());
                $attemptFailures[] = $lastReason;
                $this->journalAttemptFailure($provider, $lane, $lastReason);
                $this->recordFailure($provider, $lane, $lastReason);
                continue;
            }

            $this->recordSuccess($provider);

            self::$acceptedBy ??= new \WeakMap();
            self::$acceptedBy[$mail] = $provider->id;

            if ($lane === MailLane::Authentication) {
                $this->journalAccountAccessRoute($provider, $plannedFirst, $decision);
            }

            // After the transport returned, never before: a counter moved
            // on an attempt would step the lane past a provider that is
            // working perfectly the moment anything else goes wrong.
            //
            // And its failure is not the message's. The recipient has the
            // e-mail; letting a counter write propagate would have
            // `MailService` report a send that did happen as failed, and
            // the caller — `mass_mail` above all — retry it, so a
            // bookkeeping error would put a second copy in somebody's
            // inbox. The count is worth less than that.
            try {
                $this->counters->increment($provider->id, $lane);
            } catch (\Throwable $e) {
                $this->journalCounterFailure($provider, $lane, $e);
            }

            return;
        }

        $this->journalLaneExhausted($lane, $lastReason);

        throw new LaneExhaustedException($lane, $lastReason, $attemptFailures);
    }

    /**
     * The same candidates, with this recipient's preferred relay first, and
     * the decision that put it there (roadmap IT-07, issue #1831).
     *
     * **On every lane** since #1831 (decision D1): the authentication lane
     * may carry a preference like the two others. The decision comes back
     * with the list so an account-access message can journal which rule and
     * which relay it took — the diagnosis D13 asked for, given instead of a
     * prohibition.
     *
     * **A preference is never allowed to cost a message.** It reorders a
     * list the lane has already vetted, so the worst a wrong or stale
     * preference can do is try a working relay in a different order; and
     * anything that goes wrong reading it — `mail_routing_rules` unreadable,
     * a row that no longer decrypts — leaves the order untouched rather than
     * stopping a message that has nothing to do with it. `candidates()` has
     * already read `mail_lane_entries` and `mail_send_counters` by then, so
     * a connection that is gone altogether was absorbed one layer earlier;
     * what reaches here is this one table failing while those still answer,
     * which a publipostage of four hundred can meet halfway through (#449).
     *
     * **One `To`, or no preference.** A mailing is sent one message per
     * member, so a message with several `To:` is not one this reading has
     * an opinion about — picking the first would route the rest by somebody
     * else's domain. The `Cc` travel in the same message, untouched.
     *
     * The recipient is read from the message rather than passed in because
     * `MailTransportInterface` is the boundary every transport implements,
     * and widening it for a preference would oblige every implementation to
     * carry a parameter only this one reads.
     *
     * @param non-empty-array<int, MailProvider> $candidates
     * @return array{0: non-empty-array<int, MailProvider>, 1: ?RoutingDecision}
     */
    private function preferred(array $candidates, MailLane $lane, PHPMailer $mail): array
    {
        if ($this->preferences === null) {
            return [$candidates, null];
        }

        try {
            $recipients = $mail->getToAddresses();
            if (count($recipients) !== 1) {
                return [$candidates, null];
            }

            [$reordered, $decision] = $this->preferences->route(
                $candidates,
                $lane,
                (string) ($recipients[0][0] ?? '')
            );

            return $reordered === [] ? [$candidates, $decision] : [$reordered, $decision];
        } catch (\Throwable) {
            return [$candidates, null];
        }
    }

    /**
     * Which relay carried an account-access message — a sign-in link, a
     * password reset, an address confirmation — and by which rule
     * (decision D1 of #1831).
     *
     * One line per message on the authentication lane, and that is the
     * price of letting this lane follow a preference at all: on the day
     * somebody cannot sign in, « which road did my link take » has to have
     * an answer. **Never the address nor the domain** (SECURITY.md §11):
     * the relay, the rule by its kind and id, and whether a fallback was
     * needed.
     */
    private function journalAccountAccessRoute(
        MailProvider $provider,
        MailProvider $plannedFirst,
        ?RoutingDecision $decision
    ): void {
        try {
            $this->journal?->log(
                'core',
                'mail_account_access_routed',
                'info',
                'Message d\'accès au compte envoyé par « ' . $provider->name . ' »',
                [
                    'relay' => $provider->name,
                    'rule' => $decision?->describe() ?? 'ordre habituel',
                    'rule_id' => $decision?->rule?->id,
                    // The relay the rule put first at send time: the rule
                    // may be edited tomorrow, and its id alone would then
                    // no longer say which relay refused.
                    'planned' => $plannedFirst->name,
                    'fallback' => $provider->id !== $plannedFirst->id,
                ]
            );
        } catch (\Throwable) {
            // Same posture as every other journal call on this path: the
            // message is sent, and a journal insert must not say otherwise.
        }
    }

    /**
     * The same line when no lane chain could be read and the message left
     * through the direct transport: every account-access send leaves its
     * road in the journal, this one included. No rule was consulted.
     */
    private function journalAccountAccessDirect(): void
    {
        try {
            $this->journal?->log(
                'core',
                'mail_account_access_routed',
                'info',
                'Message d\'accès au compte envoyé par la configuration directe',
                [
                    'relay' => 'configuration directe',
                    'rule' => 'aucune chaîne lisible',
                    'rule_id' => null,
                    'planned' => null,
                    'fallback' => false,
                ]
            );
        } catch (\Throwable) {
            // The message is sent; see journalAccountAccessRoute().
        }
    }

    /**
     * A whole lane has run out, which is a different event from one relay
     * refusing.
     *
     * **`security` on the authentication lane, `info` on the other two**,
     * and the gap between those two words is the gap between an
     * inconvenience and an incident. A mailing that cannot go out today
     * goes out tomorrow; a sign-in link that cannot go out means nobody
     * can enter the site, the person who would repair it included, and
     * that belongs in the journal a security review reads rather than in
     * the stream of ordinary operational noise.
     */
    private function journalLaneExhausted(MailLane $lane, string $reason): void
    {
        try {
            $this->journal?->log(
                'core',
                'mail_lane_exhausted',
                $lane === MailLane::Authentication ? 'security' : 'info',
                sprintf('Voie « %s » épuisée : aucun fournisseur n\'a pu prendre le message', $lane->label()),
                [
                    'lane' => $lane->value,
                    // Already redacted of addresses where it comes from a
                    // transport (MailErrorRedaction, applied at the catch
                    // above); redacted again here because the empty-chain
                    // branch builds its own string and a future edit to
                    // either one should not have to remember this.
                    'reason' => MailErrorRedaction::withoutAddresses($reason),
                ]
            );
        } catch (\Throwable) {
            // Same posture as every other journal call on this path.
        }
    }

    /**
     * The providers this lane may be tried on, in order.
     *
     * **Null and the empty array mean different things**: null is « there
     * is no chain here to consult » — unreadable, or not laid down yet —
     * and the caller falls back to the configuration `MailService`
     * already applied. The empty array is « this lane is configured and
     * none of it can carry a message », which is an error. See the class
     * docblock for all three states.
     *
     * @return array<int, MailProvider>|null
     */
    private function candidates(MailLane $lane): ?array
    {
        return $this->screen($lane)['candidates'] ?? null;
    }

    /**
     * What this lane could carry a message through right now, and why each
     * entry it leaves out is left out — the same screening the send path
     * applies, read without sending anything (« Tester une adresse »,
     * issue #1831).
     *
     * Null in exactly the case `deliver()` reads as « no chain to
     * consult ». `excluded` is keyed by provider id, with one of the
     * `EXCLUDED_*` reasons; a relay that is not in the lane at all, or no
     * longer exists, is in neither list.
     *
     * @return array{candidates: list<MailProvider>, excluded: array<int, string>}|null
     */
    public function availability(MailLane $lane): ?array
    {
        return $this->screen($lane);
    }

    /** @return array{candidates: list<MailProvider>, excluded: array<int, string>}|null */
    private function screen(MailLane $lane): ?array
    {
        try {
            $entries = $this->chains->forLane($lane);
            $providers = $this->directory->all();
            $usedToday = $this->counters->totalsForDay();
        } catch (\Throwable) {
            return null;
        }

        if ($entries === []) {
            return null;
        }

        $candidates = [];
        $excluded = [];
        foreach ($entries as $entry) {
            $provider = $providers[$entry->providerId] ?? null;
            if ($provider === null) {
                continue;
            }

            if (!$entry->enabled) {
                $excluded[$provider->id] = self::EXCLUDED_DISABLED;
                continue;
            }

            if (!$provider->isUsable()) {
                $excluded[$provider->id] = self::EXCLUDED_UNCONFIGURED;
                continue;
            }

            if ($this->hasSpentItsQuota($provider, $usedToday, $lane)) {
                $excluded[$provider->id] = self::EXCLUDED_QUOTA;
                continue;
            }

            $candidates[] = $provider;
        }

        $closed = $this->withoutOpenCircuits($candidates);
        $kept = array_map(static fn(MailProvider $provider): int => $provider->id, $closed);
        foreach ($candidates as $provider) {
            if (!in_array($provider->id, $kept, true)) {
                $excluded[$provider->id] = self::EXCLUDED_CIRCUIT;
            }
        }

        return ['candidates' => array_values($closed), 'excluded' => $excluded];
    }

    /**
     * Drop the providers the breaker is stepping over — unless that would
     * leave the lane with nothing.
     *
     * **This is the imperative rule of D15**, and it is worth being blunt
     * about why. A breaker still armed after the outage was repaired,
     * applied without this exception, locks every member out of the site
     * — including the super-admin who would have come to fix it. That is
     * the exact failure the whole chain was built to end, so the breaker
     * is not allowed to cause it.
     *
     * The one kept is the local send when the lane still has it, wherever
     * the administrator put it, and otherwise the last entry: « everything
     * is shut » falls back to the server's own `mail()` rather than to the
     * relay that has been refusing all morning. It used to be the last
     * entry alone, which said the same while the local send could not
     * leave the bottom; since it can (issue #2117, maintainer's decision
     * of 26 December 2026), the last entry of a lane that starts with it
     * is exactly that relay. The chain is never reordered to get there.
     *
     * @param array<int, MailProvider> $candidates
     * @return array<int, MailProvider>
     */
    private function withoutOpenCircuits(array $candidates): array
    {
        if ($this->health === null || $candidates === []) {
            return $candidates;
        }

        try {
            $health = $this->health->all();
        } catch (\Throwable) {
            // The breaker is an optimisation over trying and failing; if
            // its table cannot be read, trying and failing is still
            // correct. It must never be the reason a message stops.
            return $candidates;
        }

        $closed = [];
        foreach ($candidates as $provider) {
            if (!($health[$provider->id] ?? null)?->isOpen()) {
                $closed[] = $provider;
            }
        }

        if ($closed !== []) {
            return $closed;
        }
        foreach ($candidates as $provider) {
            if ($provider->isLocal()) {
                return [$provider];
            }
        }

        return [$candidates[count($candidates) - 1]];
    }

    /**
     * Whether this provider has nothing left for THIS lane today.
     *
     * The lane is an argument because the ceiling is not the same for all
     * three. On the mailing lane the reserve comes off the quota first
     * (D8): a publipostage may spend what is left once the day's sign-in
     * links and transactional mail have been set aside. The other two
     * lanes are what the reserve protects, so they see the whole quota —
     * reserving part of a quota against its own beneficiary would be a
     * tax paid to nobody.
     *
     * @param array<int, int> $usedToday
     */
    private function hasSpentItsQuota(MailProvider $provider, array $usedToday, MailLane $lane): bool
    {
        // One reading of the ceiling for the chain and the cadence alike
        // (MailReserve::laneCeiling()), including what happens when the
        // reserve cannot be computed: the whole quota, never a stop.
        $ceiling = MailReserve::laneCeiling($this->reserve, $provider, $lane);

        return $ceiling !== null && ($usedToday[$provider->id] ?? 0) >= $ceiling;
    }

    /**
     * Tell the breaker a provider refused — but only when the refusal was
     * its own doing (D15, {@see MailFailure}).
     *
     * A `550 5.1.1` walks straight past this. The relay answered,
     * correctly, about one address; counting that as a strike would shut a
     * provider out because somebody mistyped an e-mail, and the mailing
     * lane — where dead addresses collect — would shut one out nearly
     * every run. A `550 5.4.5` does not: that is the relay's own sending
     * quota, spent until tomorrow, and it counts (issue #1488).
     */
    private function recordFailure(MailProvider $provider, MailLane $lane, string $reason): void
    {
        if ($this->health === null || MailFailure::classify($reason) === MailFailure::Recipient) {
            return;
        }

        try {
            // Read before writing, so « the circuit opened » can be told
            // from « it was already open and this is the one attempt the
            // never-empty-a-lane rule allowed » (D15). Without it every
            // failure on a shut-out provider writes another « écarté
            // jusqu'à » line, and a relay down for an afternoon fills the
            // journal with the same event a hundred times — which is how
            // an operational journal stops being read. One indexed read
            // on a path that has just spent seconds failing to connect.
            $openingsBefore = $this->health->forProvider($provider->id)->openCount;
            $health = $this->health->recordFailure($provider->id, $reason);
        } catch (\Throwable) {
            return;
        }

        if ($health->openCount > $openingsBefore) {
            $this->journalCircuit(
                $provider,
                $lane,
                'mail_provider_circuit_opened',
                sprintf('Fournisseur d’envoi écarté jusqu’à %s', $health->openedUntil ?? '?'),
                ['until' => $health->openedUntil, 'reason' => $reason]
            );
        }
    }

    /**
     * A provider answered, so whatever the breaker held against it is out
     * of date. Only the closing of an OPEN circuit is worth a line — the
     * ordinary success of a healthy relay is not news.
     */
    private function recordSuccess(MailProvider $provider): void
    {
        if ($this->health === null) {
            return;
        }

        try {
            $closed = $this->health->recordSuccess($provider->id);
        } catch (\Throwable) {
            return;
        }

        if ($closed) {
            $this->journalCircuit(
                $provider,
                null,
                'mail_provider_circuit_closed',
                'Fournisseur d’envoi de nouveau disponible',
                []
            );
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function journalCircuit(
        MailProvider $provider,
        ?MailLane $lane,
        string $event,
        string $title,
        array $extra
    ): void {
        try {
            $context = array_merge(
                ['provider_id' => $provider->id, 'provider' => $provider->name],
                $lane === null ? [] : ['lane' => $lane->value],
                $extra
            );
            $this->journal?->log('core', $event, 'info', $title, $context);
        } catch (\Throwable) {
            // Same posture as every other journal call on this path: the
            // message is what matters, not the note about it.
        }
    }

    /**
     * One relay refused; the chain carries on.
     *
     * `warning` rather than `error`: the message has not been lost yet —
     * the next entry is about to be tried, and the whole point of a chain
     * is that one relay refusing is an ordinary event. `MailService`
     * writes the `error` entry if every one of them refuses.
     *
     * Never fails the send, for the reason `MailService::journalFailure()`
     * gives: this runs on a path where something is already going wrong,
     * and a journal insert that throws must not replace a transport
     * failure the caller knows how to read with one it does not.
     */
    private function journalAttemptFailure(MailProvider $provider, MailLane $lane, string $reason): void
    {
        try {
            $this->journal?->log(
                'core',
                'mail_provider_attempt_failed',
                'warning',
                'Un fournisseur d’envoi a refusé un message',
                [
                    'provider_id' => $provider->id,
                    'provider' => $provider->name,
                    'lane' => $lane->value,
                    'reason' => $reason,
                ]
            );
        } catch (\Throwable) {
            // Swallowed on purpose — see the docblock.
        }
    }

    /**
     * A counter that could not be written, on a message that DID leave.
     *
     * Worth a line precisely because nothing else will show it: the
     * recipient has the e-mail, the caller was told the send succeeded,
     * and the only trace of the miscount is the quota being reached later
     * than the provider thinks. That is the sort of drift somebody
     * eventually has to explain, and this is where they will look.
     *
     * The reason is redacted like every other message this class writes:
     * a PDO exception quotes the statement, and a statement carries a
     * lane and a provider id but must not be trusted to carry nothing
     * else (SECURITY.md §11).
     */
    private function journalCounterFailure(MailProvider $provider, MailLane $lane, \Throwable $error): void
    {
        try {
            $this->journal?->log(
                'core',
                'mail_send_counter_failed',
                'warning',
                'Un envoi réussi n’a pas pu être compté',
                [
                    'provider_id' => $provider->id,
                    'provider' => $provider->name,
                    'lane' => $lane->value,
                    'reason' => MailErrorRedaction::withoutAddresses($error->getMessage()),
                ]
            );
        } catch (\Throwable) {
            // Same posture as above: the message left, and nothing that
            // happens here may change that.
        }
    }
}
