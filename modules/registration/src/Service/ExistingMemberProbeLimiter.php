<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Config\AppClock;
use Core\Database\AdvisoryLock;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\RateLimitAddress;
use Modules\Registration\Repository\ExistingMemberRefusalRepository;

/**
 * At most LIMIT « enfant déjà membre » refusals per signed-in account AND
 * per address per rolling hour on the public form (issue #1518, #1575
 * review) — after which the form answers every submission from that
 * account or address with NEUTRAL_MESSAGE, member or not, until the hour
 * has passed.
 *
 * **Why.** ExistingMemberGuard's refusal tells whoever typed a surname, a
 * first name and a birth date whether that child is an active member — and
 * walking the birth dates of a few years finds a child's. HumanCheck bounds
 * an anonymous visitor (five submissions every ten minutes per address),
 * but a signed-in session skips HumanCheck entirely and was bounded by
 * nothing (SECURITY.md §16).
 *
 * **Why every submission, and not only the refused ones.** A capped source
 * that still had its non-member requests filed, and only its member ones
 * refused with a vaguer sentence, would read membership off the difference
 * exactly as before: the oracle is the CONTRAST between two answers, not
 * the wording of one. So once capped, the answer does not depend on the
 * child at all — the guard is not even asked — and every request from that
 * account or address is refused with the same sentence. Only refusals are
 * counted: a family that files its real request is never brought nearer
 * the cap.
 *
 * **Both axes, anonymous included.** The address is counted signed in or
 * not (on `Core\Security\RateLimitAddress::key()`, the IPv4 address or the
 * IPv6 /64, blind-indexed — never stored in clear); the account, when there
 * is one. Counting anonymous refusals costs one row and closes the oracle
 * the same way HumanCheck only slows; one account cycling addresses, or
 * several accounts on one address, each meet a cap.
 *
 * **Atomic per source.** Count, ask the guard, record: three statements,
 * and a burst of parallel submissions could each count LIMIT - 1 and each
 * get a true answer. A named advisory lock per address and per account
 * (Core\Database\AdvisoryLock, timeout 0) puts the three under one holder,
 * as SupportReportRateLimitRepository::reserve() does; a request that
 * cannot have a lock is by construction one of a burst from that source,
 * and gets NEUTRAL_MESSAGE — which says nothing about the child either.
 * The lock is held for two counts, one scan of the members and one insert,
 * never across the filing of the request and its e-mails.
 *
 * Reaching the cap writes ONE journal line, at the refusal that reaches
 * it: the account id (the line's own user) and which axes filled —
 * never the name or the birth date tried, never the address (the journal
 * keeps its own per-line address, as for every line). Nothing else is
 * written: a refusal leaves its counter row and nothing more, a capped
 * refusal not even that.
 */
class ExistingMemberProbeLimiter
{
    /** « Enfant déjà membre » refusals one account, or one address, may receive per WINDOW. */
    public const LIMIT = 5;

    /** Rolling: a source is capped while LIMIT of its refusals are less than an hour old. */
    public const WINDOW = '-1 hour';

    /**
     * What a capped source reads, member or not. Says nothing about the
     * child: not « déjà membre », not « pas membre », not « demande
     * refusée pour cet enfant ».
     */
    public const NEUTRAL_MESSAGE = 'Trop de tentatives : réessayez plus tard ou contactez le Staff d\'Unité.';

    /** Blind-index context of the address key — this table's own, as HumanCheck has `human_check_ip`. */
    private const ADDRESS_CONTEXT = 'registration_refusal_ip';

    public function __construct(
        private \PDO $pdo,
        private ExistingMemberGuard $guard,
        private ExistingMemberRefusalRepository $refusals,
        private EncryptionService $encryption,
        private JournalService $journal
    ) {
    }

    /** The advisory-lock name of one address (its blind index); AdvisoryLock hashes it. */
    public static function addressLockName(string $ipHash): string
    {
        return 'registration_existing_member_probe:ip:' . $ipHash;
    }

    /** The advisory-lock name of one signed-in account. */
    public static function accountLockName(int $userAccountId): string
    {
        return 'registration_existing_member_probe:account:' . $userAccountId;
    }

    /** The blind index this limiter counts $remoteAddress under. */
    public function addressHash(string $remoteAddress): string
    {
        return $this->encryption->blindIndex(RateLimitAddress::key($remoteAddress), self::ADDRESS_CONTEXT);
    }

    /**
     * Null when the submission may go on to RegistrationService::submit();
     * otherwise the sentence the form refuses it with —
     * ExistingMemberGuard::MESSAGE for a counted refusal, NEUTRAL_MESSAGE
     * for a capped (or concurrent) source, whoever the child is.
     *
     * @param int|null $userAccountId the signed-in account, null for an
     *        anonymous visitor
     */
    public function check(
        ?int $userAccountId,
        string $remoteAddress,
        int $requestScoutYearId,
        string $childLastName,
        string $childFirstName,
        string $birthDate
    ): ?string {
        $ipHash = $this->addressHash($remoteAddress);
        $held = [];

        try {
            foreach ($this->lockNames($userAccountId, $ipHash) as $lock) {
                if (!AdvisoryLock::acquire($this->pdo, $lock)) {
                    return self::NEUTRAL_MESSAGE;
                }
                $held[] = $lock;
            }

            $now = AppClock::now();
            $since = $now->modify(self::WINDOW)->format('Y-m-d H:i:s');
            $byAddress = $this->refusals->countForAddressSince($ipHash, $since);
            $byAccount = $userAccountId !== null
                ? $this->refusals->countForAccountSince($userAccountId, $since)
                : 0;

            // Before the guard is asked: a capped source's answer must not
            // depend on the child, not even by how long it takes.
            if ($byAddress >= self::LIMIT || $byAccount >= self::LIMIT) {
                return self::NEUTRAL_MESSAGE;
            }

            if (!$this->guard->isAlreadyMember($requestScoutYearId, $childLastName, $childFirstName, $birthDate)) {
                return null;
            }

            $this->refusals->record($userAccountId, $ipHash, $now->format('Y-m-d H:i:s'));
            $this->journalIfCapReached($userAccountId, $byAddress + 1, $userAccountId !== null ? $byAccount + 1 : 0);

            return ExistingMemberGuard::MESSAGE;
        } finally {
            foreach (array_reverse($held) as $lock) {
                AdvisoryLock::release($this->pdo, $lock);
            }
        }
    }

    /**
     * The address first, then the account: one order for every caller, so
     * two requests can never each hold the lock the other wants (timeout 0
     * means they would not wait anyway — one order keeps both from losing).
     *
     * @return list<string>
     */
    private function lockNames(?int $userAccountId, string $ipHash): array
    {
        $names = [self::addressLockName($ipHash)];
        if ($userAccountId !== null) {
            $names[] = self::accountLockName($userAccountId);
        }

        return $names;
    }

    /**
     * One line when THIS refusal is the one that fills an axis — never on
     * the ones after it, which the cap answers without counting.
     */
    private function journalIfCapReached(?int $userAccountId, int $byAddress, int $byAccount): void
    {
        $addressCapped = $byAddress === self::LIMIT;
        $accountCapped = $byAccount === self::LIMIT;
        if (!$addressCapped && !$accountCapped) {
            return;
        }

        $this->journal->log(
            'registration',
            'registration_existing_member_refusals_capped',
            'warning',
            'Formulaire d\'inscription : ' . self::LIMIT . ' refus « enfant déjà membre » en une heure, '
                . 'les demandes de cette source sont refusées sans motif pendant une heure',
            [
                'account_capped' => $accountCapped,
                'address_capped' => $addressCapped,
                'limit' => self::LIMIT,
            ],
            $userAccountId
        );
    }
}
