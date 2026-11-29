<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Mail;

use Core\Config\AppClock;
use Core\Config\ScoutYearService;
use Modules\Finance\Repository\SenderStaffRepository;
use Modules\InboundMail\Api\InboundMessage;

/**
 * Whether the unit vouches for who sent a receipt — the one condition under
 * which finance may later match it to a bank movement, and re-file it onto
 * that movement's account, without a treasurer confirming (#1526).
 *
 * **Both, or nothing.** The sender is verified — the real `From:`, which
 * the receiving server vouched for (`InboundMessage::senderUnverified()`,
 * #1121) — AND that address is a member of the staff in the scout year of
 * the day the site RECEIVED the message (`SenderStaffRepository` says who
 * counts). Everything else — a stranger, a forged or unchecked `From:`, a
 * former animateur, a message back-dated into a year when the address
 * still animated — is filed as before and only ever *proposed* for a
 * movement.
 *
 * **Never the address a forwarded body names.** « De : chef@unite.be » in
 * the text is written by the sender outright; it may still place a
 * document on an account (`ForwardedSenderExtractor`), never vouch for it.
 * The ordinary case stays automatic for the reason the sender rule gave:
 * an animateur forwarding a supplier's invoice IS the verified `From:`.
 *
 * **The reception date, not the `Date:` header.** `sentAt` is whatever the
 * sender wrote; `receivedAt` is when this site stored the message. A
 * message read straight off the server has no stored date yet and is
 * judged on today, which is its reception.
 *
 * Asked once, when the receipt is filed, and written with it
 * (`finance_attachments.match_requires_confirmation`): the matching runs
 * later, in a scheduled task that no longer has the message.
 */
class SenderTrust
{
    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now
     */
    public function __construct(
        private SenderStaffRepository $staff,
        private ScoutYearService $scoutYears,
        ?\Closure $now = null
    ) {
        $this->now = $now ?? static fn(): \DateTimeImmutable => AppClock::now();
    }

    public function vouchesFor(InboundMessage $message): bool
    {
        // A message the box itself sent is never a receipt somebody sent
        // the unit, whatever `senderUnverified()` answers for it.
        if ($message->isSent() || $message->senderUnverified()) {
            return false;
        }

        $year = $this->scoutYears->findByLabel(
            ScoutYearService::labelForDate($message->receivedAt ?? ($this->now)())
        );
        if ($year === null) {
            return false;
        }

        return $this->staff->isStaffOrTreasurer($message->fromEmail, (int) $year['id']);
    }
}
