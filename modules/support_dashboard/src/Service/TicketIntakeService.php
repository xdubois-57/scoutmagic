<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Service;

use Core\Journal\JournalService;
use Core\Scheduler\SchedulerService;
use Core\Notification\NotificationService;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportTicketRepository;
use Modules\SupportDashboard\TicketCategory;
use Modules\SupportDashboard\Task\SnapshotTicketDnsHandler;

/**
 * Accepts, authenticates and stores one incoming support ticket
 * (roadmap IT-23, ARCHITECTURE.md §8.49ter).
 *
 * Built on the statistics intake's shape rather than beside it: same
 * order of operations — transport, size, credentials, parse — so that
 * nothing expensive runs before something cheap has had a chance to
 * refuse, and same identity, because an installation already has one.
 *
 * **The identity is the statistics identity, and that is deliberate.**
 * `Core\Statistics` already gives every installation an opaque id and a
 * secret sent as `Authorization: Bearer`, established trust-on-first-use.
 * A second identity for tickets would be a second thing to lose, a second
 * thing to rotate and a second thing to get wrong. An installation that
 * refused telemetry has no row yet — IT-24 provisions one on its first
 * ticket, without turning the daily report on.
 *
 * **Everything but a bad signature answers 200.** A client receiving a
 * non-2xx retries, and there is nothing to retry about a category that
 * does not exist, a body too large or an hourly quota already spent —
 * whereas a ticket accepted and then retried would be filed twice. The
 * refusal travels in the body, where an instance can show it.
 *
 * **The archive does not come through here.** A ticket body is a couple
 * of kilobytes; the diagnostic archive is megabytes and arrives on its own
 * call (IT-26), after an explicit tick from an administrator.
 */
class TicketIntakeService
{
    /** A ticket is a description and an address; 32 KB is generous. */
    /**
     * Sixty-four kilobytes. It was half that until a ticket started
     * carrying its own usage report: a 5 000-character description of
     * accented French can reach ~15 KB once JSON-escaped, and the report
     * adds a few more. Refusing a legitimate ticket because it brought
     * the very context that makes it answerable would be the wrong
     * failure, and this is still two orders of magnitude below the
     * archive's own ceiling.
     */
    public const MAX_BODY_BYTES = 65536;

    /** Enough for a bad afternoon, few enough that nobody scripts it. */
    public const RATE_LIMIT_MAX_TICKETS = 5;
    public const RATE_LIMIT_WINDOW_MINUTES = 60;

    /** Long enough to describe a problem, short enough to stay a ticket. */
    public const MAX_DESCRIPTION_LENGTH = 5000;

    /**
     * Declared in this module's `module.json` "notifications" section —
     * `role_min: superadmin`, so its recipients ARE every superadmin of
     * this receiver.
     */
    public const NOTIFICATION_TICKET_RECEIVED = 'support_dashboard.ticket_received';

    /**
     * Every `archive_consent` value a sending version may declare
     * (ARCHITECTURE.md §8.49sexies). One today; a sentence that changes
     * what it covers adds one here and in the sender, and the extract
     * route requires the newest.
     */
    public const KNOWN_CONSENT_SCOPES = [TriageExtractService::REQUIRED_CONSENT_SCOPE];

    public function __construct(
        private SupportInstallationRepository $installations,
        private SupportTicketRepository $tickets,
        private JournalService $journal,
        /**
         * The per-address limit, the journal cap and the quota on new
         * registrations (issue #1113) — required, because each one is what
         * stands between an anonymous script and this receiver's disk,
         * journal and superadmins' phones.
         */
        private SupportIntakeGuard $guard,
        /**
         * Null when nothing wired one — a ticket is then stored and
         * journaled exactly as before, silently. The queue is not a
         * mailbox anybody watches, so this is how a ticket stops waiting
         * for somebody to think of opening the page.
         */
        private ?NotificationService $notifications = null,
        /**
         * Queues the zone read that annotates the ticket. Null leaves the
         * ticket exactly as it was, with no snapshot and no mention of one
         * — the §7.5 shape of a degradation.
         */
        private ?SchedulerService $scheduler = null
    ) {
    }

    /**
     * @param string $rawBody the request body, exactly as received
     * @param string $authorizationHeader the raw `Authorization` header
     * @param string $clientIp the source address — journaled on a
     *        rejection, never stored on a ticket
     */
    public function receive(
        string $rawBody,
        string $authorizationHeader,
        string $clientIp,
        bool $isSecureTransport
    ): TicketIntakeResult {
        if (!$isSecureTransport) {
            return $this->refuse(TicketIntakeResult::REJECT_INSECURE_TRANSPORT, $clientIp);
        }

        // On the raw string, before any parse: a 1 MB body must cost a
        // strlen(), not a JSON decode.
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->refuse(TicketIntakeResult::REJECT_PAYLOAD_TOO_LARGE, $clientIp);
        }

        // The source address before anything that costs (issue #1113): a
        // script that invents a new installation id on every call starts
        // each time with a fresh per-installation quota, so the limit that
        // holds it has to be one it cannot reset — and it has to come
        // before the password_hash() and the row a new id would cost.
        if (!$this->guard->admitRequest($clientIp)) {
            return $this->refuse(TicketIntakeResult::REJECT_RATE_LIMITED, $clientIp);
        }

        // Credentials before the parse, so an unsigned caller gets its 403
        // whatever it sent: presenting no bearer at all is the same answer
        // as presenting the wrong one, and neither deserves a JSON decode.
        $secret = StatisticsIntakeService::extractBearerToken($authorizationHeader);
        if ($secret === null) {
            return $this->rejectUnauthenticated($clientIp);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return $this->refuse(TicketIntakeResult::REJECT_MALFORMED, $clientIp);
        }

        $installationId = $payload['installation_id'] ?? null;
        if (!is_string($installationId) || $installationId === '') {
            return $this->rejectUnauthenticated($clientIp);
        }

        // The installation id has to look like one before it is used to
        // create a row: the statistics intake's own rule, applied here so a
        // first ticket cannot register a row under arbitrary text.
        if (preg_match('/^[0-9a-zA-Z_-]{8,64}$/', $installationId) !== 1) {
            return $this->rejectUnauthenticated($clientIp);
        }

        $installation = $this->installations->findByInstallationId($installationId);

        if ($installation === null) {
            // **Trust on first use, the same rule the statistics intake
            // applies** (roadmap IT-24): a unit that refused telemetry has
            // no row here, and requiring one would mean buying support with
            // data. The secret it presents is hashed and kept, and every
            // later call must match it — an attacker can register a fake
            // installation, which is noise a superadmin deletes, but can
            // never take over a real one.
            //
            // That « noise » is bounded twice (issue #1113): per source
            // address above, and here by a quota every address shares, so a
            // flood spread over many addresses still mints no more than a
            // handful of rows. Past it, an id nobody knows is refused before
            // its secret is hashed; a known installation never comes here.
            //
            // The row is marked as having no telemetry: without that it
            // would read on the dashboard as an installation silent for
            // months, which is the one thing it is not. And as not
            // established: holding the secret it chose a moment ago proves
            // nothing, so the mail probes stay closed to it until a report
            // arrives on the statistics route or a superadmin validates it.
            $installationRowId = $this->guard->registerWithinQuota(
                fn (): int => $this->installations->register(
                    $installationId,
                    password_hash($secret, PASSWORD_DEFAULT),
                    '',
                    [],
                    false,
                    false
                )
            );
            if ($installationRowId === null) {
                return $this->refuse(TicketIntakeResult::REJECT_RATE_LIMITED, $clientIp);
            }

            $this->journal->log(
                'support_dashboard',
                'support_installation_provisioned',
                'info',
                'Installation enregistrée à l\'occasion de son premier ticket',
                ['installation_id' => $installationId]
            );
        } else {
            // A known installation and a wrong secret cost the same
            // password_verify() as an unknown one did before this branch
            // existed: answering faster for either would publish which ids
            // exist.
            if (!password_verify($secret, (string) $installation['secret_hash'])) {
                return $this->rejectUnauthenticated($clientIp);
            }

            $installationRowId = (int) $installation['id'];
        }

        if ($this->isRateLimited($installationRowId)) {
            return $this->refuse(TicketIntakeResult::REJECT_RATE_LIMITED, $clientIp, $installationId);
        }

        $category = TicketCategory::tryFromValue(
            is_string($payload['category'] ?? null) ? (string) $payload['category'] : null
        );
        if ($category === null) {
            return $this->refuse(TicketIntakeResult::REJECT_UNKNOWN_CATEGORY, $clientIp, $installationId);
        }

        $description = self::trimmedString($payload['description'] ?? null, self::MAX_DESCRIPTION_LENGTH);
        $contactEmail = self::trimmedString($payload['contact_email'] ?? null, 255);
        if ($description === null || $contactEmail === null || !self::looksLikeEmail($contactEmail)) {
            return $this->refuse(TicketIntakeResult::REJECT_MALFORMED, $clientIp, $installationId);
        }

        // The usage report the instance sent along with its ticket.
        //
        // **One transmission, two purposes, and that is the point.** A
        // report that travelled separately could not be tied to the
        // ticket it explains — which is exactly what went wrong before:
        // a report arrived, a ticket arrived, and nothing said they were
        // the same event. Arriving inside the ticket, it is frozen onto
        // the ticket AND fed through the ordinary denormalisation so the
        // installation row is up to date, with no second call and no
        // window in which the two disagree.
        $statistics = is_array($payload['statistics'] ?? null) ? $payload['statistics'] : null;
        // Bounded to what its column holds (issue #1486): a report can
        // fill the whole body, and the body may weigh more than the column.
        $snapshot = $statistics !== null ? SupportTicketRepository::encodeStatisticsSnapshot($statistics) : null;

        $reference = $this->tickets->create(
            $installationRowId,
            $category,
            $description,
            $contactEmail,
            self::trimmedString($payload['site_version'] ?? null, 50),
            self::trimmedString($payload['php_version'] ?? null, 20),
            $snapshot['json'] ?? null,
            self::consentScopeIn($payload)
        );

        // A report cut to fit is said so — the sections that went are named
        // in the snapshot itself, and here how much it weighed. Sizes and
        // the reference only: the report describes somebody else's
        // installation and stays encrypted.
        if ($snapshot !== null && $snapshot['original_bytes'] !== null) {
            $this->journal->log(
                'support_dashboard',
                'ticket_statistics_truncated',
                'info',
                'Rapport d\'utilisation d\'un ticket de support tronqué pour tenir dans sa colonne',
                ['ticket_reference' => $reference, 'original_bytes' => $snapshot['original_bytes']]
            );
        }

        if ($statistics !== null) {
            // Same path an ordinary report takes, so the range checks and
            // the URL-scheme rule of §8.49 apply to it too — a payload
            // arriving through this route is no more trusted than one
            // arriving through the statistics route.
            //
            // **It does not lift the « sans télémétrie » mark** (issue
            // #1480): a ticket always carries a report, even from a unit
            // that switched its telemetry off, so its arrival says nothing
            // about consent. Only a report on the statistics route does.
            $this->installations->recordReport(
                $installationRowId,
                (string) json_encode($statistics),
                StatisticsIntakeService::denormalize($statistics),
                clearsNoTelemetryMark: false
            );
        }

        // The category and the installation, and nothing a person wrote:
        // the description and the address are exactly what this entry must
        // not carry (SECURITY.md §11).
        $this->journal->log(
            'support_dashboard',
            'support_ticket_received',
            'info',
            'Ticket de support reçu',
            [
                'installation_id' => $installationId,
                'category' => $category->value,
                'ticket_reference' => $reference,
            ]
        );

        // Last, and never before the ticket is stored, journaled and
        // answered: whoever runs this receiver has to be told, but a
        // receiver whose push keys are misconfigured must not start
        // refusing tickets over it.
        $this->announce($reference, $category);

        // The zone read is QUEUED here, not done here (issue #198). It
        // talks to a resolver — somebody else's machine, on somebody
        // else's network — through `dns_get_record()`, which takes no
        // timeout and cannot be interrupted once it is in flight. Inline,
        // one unreachable authoritative server held this worker on every
        // ticket that installation sent.
        $this->queueDnsSnapshot($reference, $installationId);

        return TicketIntakeResult::accepted($reference);
    }

    /**
     * Ask for the installation's own zone to be read and kept on the
     * ticket, on the next scheduler pass.
     *
     * **Why the zone is read at all, and why so soon.** « Le site ne
     * répond plus », « les e-mails n'arrivent pas », « le certificat est
     * invalide » — the answer to each is often a DNS record, and often one
     * the reporter has corrected by the time a maintainer looks three days
     * later. A zone read at reading time answers a question nobody asked.
     * The cron runs every minute, so « at intake » survives the move out
     * of the request with a minute of slack against those three days.
     *
     * **It can never cost the ticket.** The row is already committed and
     * answered for; a queue that refuses is a ticket without a snapshot,
     * which is what every ticket written before this existed is. What is
     * NOT swallowed is the silence — the journal says a snapshot was not
     * even asked for, because a snapshot that is simply absent reads as
     * « ce domaine n'a rien », and that is a diagnosis rather than a gap.
     */
    private function queueDnsSnapshot(string $reference, string $installationId): void
    {
        if ($this->scheduler === null) {
            return;
        }

        try {
            $this->scheduler->scheduleAfter(
                'support_dashboard',
                SnapshotTicketDnsHandler::TASK_KEY,
                SnapshotTicketDnsHandler::DELAY_SECONDS,
                ['reference' => $reference],
                // The reference this occurrence is filed under, so a
                // queued row can be found and read back. It is NOT a
                // duplicate guard: `scheduleAfter()` delegates to the
                // unguarded `schedule()`, and only `rearm()` collapses.
                // One row per ticket comes from this method running once
                // per ticket, and a second read is refused by the
                // handler's own `dns_read_at` check rather than by the
                // queue.
                $reference
            );
        } catch (\Throwable $e) {
            $this->journal->log(
                'support_dashboard',
                'support_ticket_dns_skipped',
                'info',
                'Le relevé DNS de ce ticket n\'a pas pu être mis en file',
                [
                    'installation_id' => $installationId,
                    'ticket_reference' => $reference,
                    'exception' => $e::class,
                ]
            );
        }
    }

    /**
     * Tell every superadmin of this receiver that a ticket landed.
     *
     * The queue is not a mailbox anybody watches. Without this, a ticket
     * sent on a Friday evening waited for somebody to think of opening
     * `/support-dashboard/tickets` — which is exactly the delay a support
     * channel exists to remove.
     *
     * **Nothing a person wrote travels in it.** A notification becomes a
     * push payload on a phone and, for whoever switched that channel on,
     * an e-mail: the description and the contact address are precisely
     * what it may never carry (SECURITY.md §11). The reference and the
     * category are this site's own vocabulary and are enough to decide
     * whether to open the page now.
     *
     * A failure is journaled rather than swallowed. Bookkeeping that
     * fails in silence is how the archive line came to lie for weeks
     * (ARCHITECTURE.md §8.4); an unsent notification must not cost the
     * ticket, but it must leave a trace.
     */
    private function announce(string $reference, TicketCategory $category): void
    {
        if ($this->notifications === null) {
            return;
        }

        try {
            $recipients = $this->notifications->recipientsForType(self::NOTIFICATION_TICKET_RECEIVED);
            if ($recipients === []) {
                return;
            }

            $ticket = $this->tickets->findByReference($reference);

            $this->notifications->dispatch(
                self::NOTIFICATION_TICKET_RECEIVED,
                $recipients,
                [
                    'title' => 'Nouveau ticket de support',
                    'body' => $category->label() . ' — ' . $reference,
                    'url' => $ticket !== null
                        ? '/support-dashboard/tickets/' . $ticket['id']
                        : '/support-dashboard/tickets',
                ]
            );
        } catch (\Throwable $e) {
            $this->journal->log(
                'support_dashboard',
                'support_ticket_notification_failed',
                'warning',
                "Ticket de support reçu, mais la notification n'a pas pu être envoyée",
                [
                    'ticket_reference' => $reference,
                    'reason' => $e->getMessage(),
                ]
            );
        }
    }

    private function isRateLimited(int $installationRowId): bool
    {
        $since = (new \DateTimeImmutable('-' . self::RATE_LIMIT_WINDOW_MINUTES . ' minutes'))
            ->format('Y-m-d H:i:s');

        return $this->tickets->countSince($installationRowId, $since) >= self::RATE_LIMIT_MAX_TICKETS;
    }

    /**
     * A refusal the caller is told about in a 200 body, and that the
     * receiver writes down — up to {@see SupportIntakeGuard::REFUSAL_JOURNAL_LIMIT}
     * entries an hour per source address; past that the refusal stands
     * and only its entry is dropped.
     *
     * `warning` rather than `security`: a category nobody knows or a quota
     * spent is a client being wrong, not somebody trying to get in.
     */
    private function refuse(string $reason, string $clientIp, ?string $installationId = null): TicketIntakeResult
    {
        if (!$this->guard->mayJournalRefusal($clientIp)) {
            return TicketIntakeResult::refused($reason);
        }

        $context = ['reason' => $reason, 'source_ip' => $clientIp];
        if ($installationId !== null) {
            $context['installation_id'] = $installationId;
        }

        $this->journal->log(
            'support_dashboard',
            'support_ticket_refused',
            'warning',
            'Ticket de support refusé',
            $context
        );

        return TicketIntakeResult::refused($reason);
    }

    /**
     * The one rejection that is a 403, and the one that is `security`:
     * somebody presented credentials this receiver does not accept.
     *
     * The entry says the source address and nothing else — naming the
     * installation id somebody TRIED would file a failed attempt under a
     * unit that may have had nothing to do with it. Capped per source
     * address like every refusal of this route.
     */
    private function rejectUnauthenticated(string $clientIp): TicketIntakeResult
    {
        if (!$this->guard->mayJournalRefusal($clientIp)) {
            return TicketIntakeResult::unauthenticated();
        }

        $this->journal->log(
            'support_dashboard',
            'support_ticket_unauthenticated',
            'security',
            'Ticket de support refusé : authentification invalide',
            ['source_ip' => $clientIp]
        );

        return TicketIntakeResult::unauthenticated();
    }

    /**
     * The consent scope the sender's archive box declared, or null. A
     * CLOSED list, like the categories: a scope this receiver has never
     * heard of is stored as nothing rather than as whatever was sent,
     * because the extract route compares it for equality against the
     * scope it requires and must never be talked into a match by a body.
     *
     * @param array<string, mixed> $payload
     */
    private static function consentScopeIn(array $payload): ?string
    {
        $scope = $payload['archive_consent'] ?? null;

        return is_string($scope) && in_array($scope, self::KNOWN_CONSENT_SCOPES, true) ? $scope : null;
    }

    private static function trimmedString(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? mb_substr($value, 0, $maxLength) : null;
    }

    /**
     * Deliberately shallow: this is an address to answer on, not a login.
     * Nothing is sent to it by this endpoint, and refusing a valid address
     * that happens to look unusual would lose a ticket for nothing.
     */
    private static function looksLikeEmail(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }
}
