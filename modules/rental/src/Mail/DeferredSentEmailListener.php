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
 * Every e-mail to a renter is sent with the origin `rental.sent_email:<id>`,
 * its row in `rental_booking_sent_emails` (`RentalBookingMailService::
 * deliver()`, which writes the row first for that reason). When no provider
 * takes it, the row reads « En attente » rather than « Envoyé »; the drain
 * then hands the outcome back here, and only here
 * (`Core\Scheduler\TaskCapabilities::registerPerModule()`):
 *
 * - **before the replay**, a row that no longer exists — its booking was
 *   deleted meanwhile, which takes the log with it — or that is no longer
 *   waiting is withdrawn: nothing is sent;
 * - **sent**, the row becomes `sent`, dated when it really left;
 * - **abandoned**, the row becomes `failed` with why — « Renvoyer » is
 *   offered from then on, and a suspended address says so — and the
 *   managers of the asset are told, once per e-mail.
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

    /** What an e-mail to a renter is called in the core's queue — its row, never its address. */
    public static function originFor(int $sentEmailId): string
    {
        return self::ORIGIN_PREFIX . $sentEmailId;
    }

    /** The row an origin names, or null for an origin this module did not write. */
    public static function sentEmailIdOf(string $origin): ?int
    {
        if (preg_match('/^' . preg_quote(self::ORIGIN_PREFIX, '/') . '([1-9]\d{0,9})\z/', $origin, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    public function deferredMailWithdrawn(string $origin, TaskContext $context): ?DeferredMailAbandonment
    {
        $id = self::sentEmailIdOf($origin);
        // An origin under this module's name that names no row of ours is
        // not sent blind.
        if ($id === null) {
            return DeferredMailAbandonment::Withdrawn;
        }

        $status = $this->log($context)->statusIfBookingExists($id);

        // `failed` is still ours to send: the superadmin's « Relancer » on
        // the outgoing mail revives an abandoned message, and the row it
        // abandoned reads `failed`. Sent, or resent from the booking since
        // (`sending`), it goes no further: a second copy would be a double.
        return in_array($status, [SentEmail::STATUS_PENDING, SentEmail::STATUS_FAILED], true)
            ? null
            : DeferredMailAbandonment::Withdrawn;
    }

    public function deferredMailSent(string $origin, TaskContext $context): void
    {
        $id = self::sentEmailIdOf($origin);
        if ($id !== null) {
            $this->log($context)->settlePendingAsSent($id, new \DateTimeImmutable());
        }
    }

    public function deferredMailAbandoned(
        string $origin,
        DeferredMailAbandonment $reason,
        TaskContext $context
    ): void {
        $id = self::sentEmailIdOf($origin);
        if ($id === null) {
            return;
        }

        $log = $this->log($context);
        // The conditional write is the « once »: a second report of the
        // same abandonment settles nothing and tells nobody.
        if (!$log->settlePendingAsFailed($id, $reason->value)) {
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
