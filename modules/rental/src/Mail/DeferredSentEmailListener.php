<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Core\Mail\Transport\DeferredMailAbandonment;
use Core\Module\DeferredMailOutcomeListener;
use Core\Scheduler\TaskContext;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Service\ManagerRecipientResolver;

/**
 * What became of an e-mail to a renter that the site's outgoing queue kept
 * (issue #2188), told back to its row of the booking's mail log.
 *
 * Every e-mail to a renter is sent with the origin
 * `rental.sent_email:<id>:<attempt>` — its row in `rental_booking_sent_emails`
 * (`RentalBookingMailService::deliver()`, which writes the row first for
 * that reason) and which attempt at it: a digest of that attempt's
 * Message-ID. « Renvoyer » reuses the row, so the attempt is what keeps an
 * older copy still in the queue from settling, or doubling, a newer one. When no provider
 * takes it, the row reads « En attente » rather than « Envoyé »; the drain
 * then hands the outcome back here, and only here
 * (`Core\Scheduler\TaskCapabilities::registerPerModule()`):
 *
 * - **before the replay**, a row that no longer exists — its booking was
 *   deleted meanwhile, which takes the log with it — that went out, or
 *   whose current attempt is another is withdrawn: nothing is sent. A row
 *   still `sending` (its outcome could not be written) or `failed` (the
 *   superadmin's « Relancer ») is first claimed back to `pending` by a
 *   conditional write, which « Renvoyer » then refuses;
 * - **sent**, the row becomes `sent`, dated when it really left;
 * - **abandoned**, the row becomes `failed` with why — « Renvoyer » is
 *   offered from then on, and a suspended address says so — and the
 *   managers of the asset are told, once per abandoned attempt.
 *
 * **The notification names the booking, never the renter's address or the
 * e-mail's content** (a push reaches a lock screen); the page it links to
 * shows the rest behind the booking's own permission check.
 */
final class DeferredSentEmailListener implements DeferredMailOutcomeListener
{
    public const TYPE = 'rental.email_not_sent';

    private const ORIGIN_PREFIX = 'rental.sent_email:';

    /**
     * @param (\Closure(int): list<array{userAccountId: int, memberId: ?int}>)|null $recipients
     *        who runs an asset, by its id — for tests; otherwise
     *        `ManagerRecipientResolver`, built from the context the way
     *        `public/scheduler-bootstrap.php` builds it for the relève
     */
    public function __construct(private readonly ?\Closure $recipients = null)
    {
    }

    /**
     * What an attempt at an e-mail to a renter is called in the core's
     * queue — its row and a digest of its Message-ID, never its address.
     */
    public static function originFor(int $sentEmailId, string $messageId): string
    {
        return self::ORIGIN_PREFIX . $sentEmailId . ':' . self::attemptKey($messageId);
    }

    /**
     * The row and the attempt an origin names, or null for an origin this
     * module did not write.
     *
     * @return array{0: int, 1: string}|null
     */
    public static function attemptOf(string $origin): ?array
    {
        $pattern = '/^' . preg_quote(self::ORIGIN_PREFIX, '/') . '([1-9]\d{0,9}):([0-9a-f]{16})\z/';
        if (preg_match($pattern, $origin, $match) !== 1) {
            return null;
        }

        return [(int) $match[1], $match[2]];
    }

    private static function attemptKey(string $messageId): string
    {
        return substr(hash('sha256', $messageId), 0, 16);
    }

    /**
     * The row's current Message-ID when the origin names its current
     * attempt, null otherwise — the row or its booking is gone, or a newer
     * attempt owns it.
     *
     * @return array{0: int, 1: string, 2: string}|null id, status, Message-ID
     */
    private function currentAttempt(string $origin, TaskContext $context): ?array
    {
        $attempt = self::attemptOf($origin);
        if ($attempt === null) {
            return null;
        }

        $row = $this->log($context)->attemptIfBookingExists($attempt[0]);
        if ($row === null || !hash_equals(self::attemptKey($row['message_id']), $attempt[1])) {
            return null;
        }

        return [$attempt[0], $row['status'], $row['message_id']];
    }

    public function deferredMailWithdrawn(string $origin, TaskContext $context): ?DeferredMailAbandonment
    {
        // Another rental feature's origin is not this listener's to judge:
        // the interface lets it go (`DeferredMailOutcomeListener`), as
        // `mass_mail` does. Under our own prefix, though, an origin naming
        // no row, a row that is gone, or an older attempt than the row's is
        // never sent blind, never a double.
        if (!str_starts_with($origin, self::ORIGIN_PREFIX)) {
            return null;
        }
        $current = $this->currentAttempt($origin, $context);
        if ($current === null) {
            return DeferredMailAbandonment::Withdrawn;
        }

        [$id, $status, $messageId] = $current;
        if ($status === SentEmail::STATUS_PENDING) {
            return null;
        }

        // `sending` — this attempt's outcome could not be written — and
        // `failed` — the superadmin relaunched it — are still this
        // attempt's to send, once claimed back: « Renvoyer » refuses a
        // pending row, so a click in between cannot send a second copy.
        return $this->log($context)->claimForQueue($id, $messageId)
            ? null
            : DeferredMailAbandonment::Withdrawn;
    }

    public function deferredMailSent(string $origin, TaskContext $context): void
    {
        $current = $this->currentAttempt($origin, $context);
        if ($current !== null) {
            $this->log($context)->settlePendingAsSent($current[0], $current[2], new \DateTimeImmutable());
        }
    }

    public function deferredMailAbandoned(
        string $origin,
        DeferredMailAbandonment $reason,
        TaskContext $context
    ): void {
        $current = $this->currentAttempt($origin, $context);
        if ($current === null) {
            return;
        }

        [$id, , $messageId] = $current;
        $log = $this->log($context);
        // The conditional write is the « once »: a second report of the
        // same abandonment settles nothing and tells nobody.
        if (!$log->settlePendingAsFailed($id, $messageId, $reason->value)) {
            return;
        }

        $sent = $log->findById($id);
        if ($sent === null) {
            return;
        }

        $this->tellManagers($sent->bookingId, $context);
    }

    /**
     * « E-mail au locataire non parti » to the asset's reachable managers —
     * the Staff d'U when it has none. Never throws: the row already says
     * « Échec d'envoi », which is what the drain needs to know; a
     * notification that could not go is journaled instead.
     */
    private function tellManagers(int $bookingId, TaskContext $context): void
    {
        try {
            $notifications = $context->notifications;
            if ($notifications === null) {
                return;
            }

            $pdo = $context->connection->getPdo();
            $booking = (new RentalBookingRepository($pdo, $context->encryption))->findById($bookingId);
            $asset = $booking === null
                ? null
                : (new RentalAssetRepository($pdo, $context->encryption))->findById($booking->assetId);
            if ($booking === null || $asset === null) {
                return;
            }

            $recipients = $this->recipients !== null
                ? ($this->recipients)($asset->id)
                : self::resolverFor($context)->recipientsFor($asset->id, 'email_not_sent');
            if ($recipients === []) {
                return;
            }

            $notifications->dispatch(self::TYPE, $recipients, [
                'title' => 'E-mail au locataire non parti — ' . $asset->name,
                'body' => 'Un e-mail de la réservation ' . $booking->reference
                    . ' n\'a jamais pu partir. Vous pouvez le renvoyer depuis ses messages.',
                'url' => '/mes-locations/' . rawurlencode($asset->slug) . '/reservations/' . $booking->id
                    . '/messages',
            ]);
        } catch (\Throwable $e) {
            try {
                $context->journal->log(
                    'rental',
                    'rental_email_not_sent_unannounced',
                    'error',
                    '« E-mail au locataire non parti » n\'a pas pu être notifié ('
                        . (new \ReflectionClass($e))->getShortName() . ').',
                    ['booking_id' => $bookingId]
                );
            } catch (\Throwable) {
                // The row says it either way.
            }
        }
    }

    private function log(TaskContext $context): RentalSentEmailRepository
    {
        return new RentalSentEmailRepository($context->connection->getPdo(), $context->encryption);
    }

    private static function resolverFor(TaskContext $context): ManagerRecipientResolver
    {
        $pdo = $context->connection->getPdo();

        return new ManagerRecipientResolver(
            new \Modules\Rental\Repository\RentalAssetManagerRepository($pdo),
            new \Core\Member\MemberAccountResolver(
                new \Core\Import\MemberYearRepository($pdo),
                new \Core\Member\MemberEmailRepository($pdo, $context->encryption),
                $context->userAccounts
            ),
            $context->journal,
            ManagerRecipientResolver::unitStaffOfTheCurrentYear(
                new \Core\Member\Repository\SectionRepository($context->connection),
                new \Core\Import\MemberYearRepository($pdo),
                new \Core\Config\ScoutYearService($pdo)
            )
        );
    }
}
