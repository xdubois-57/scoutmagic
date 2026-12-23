<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Config\AppClock;
use Core\Import\ImportJournalRepository;
use Core\ScoutYear\AuthorizationYears;
use Core\ScoutYear\AuthorizationYearService;
use Core\Service\DateInput;

/**
 * Takes back the password, the passkeys and the device credentials of an
 * account whose address no member has carried for a while (issue #2043).
 *
 * Losing the address already refuses every sign-in, but the credentials
 * stayed: an address handed on — a function's mailbox, from one leader to
 * the next — opened again to its former holder, with the new one's role.
 *
 * The maintainer's rule (23 December 2026):
 *
 * - « carried » is the login gate's own question
 *   (RoleResolver::addressReachesAMember()), over the public year and any
 *   year being prepared: an address that could sign in keeps everything;
 * - nothing is judged, nor marked, until the public scout year has received
 *   its first Desk import: between the change of year and that import the
 *   whole unit has no member at all;
 * - the address must have stayed without a member for GRACE_DAYS, and that
 *   import must be as old, so a late or corrected import takes nothing
 *   from anybody;
 * - a super-admin is never concerned.
 *
 * Whoever comes back later signs in with the e-mail link and sets a new
 * password; nobody has to intervene.
 */
final class DetachedCredentialsService
{
    public const GRACE_DAYS = 30;

    public function __construct(
        private \PDO $pdo,
        private UserAccountRepository $accounts,
        private RoleResolver $roleResolver,
        private AuthorizationYearService $years,
        private ImportJournalRepository $imports,
        private AccountAccessRevoker $revoker,
        private ?\DateTimeImmutable $now = null
    ) {
    }

    /**
     * One daily pass. An account that fails does not keep the next ones
     * from being handled; the first failure is then rethrown, for the
     * scheduler to record.
     *
     * @return int how many accounts lost their credentials
     */
    public function run(): int
    {
        $years = $this->years->resolve();
        $firstImport = $years->publicYearId === null
            ? null
            : $this->imports->findFirstImportedAt($years->publicYearId);
        if ($firstImport === null) {
            return 0;
        }

        $now = $this->now ?? AppClock::now();
        $limit = $now->modify('-' . self::GRACE_DAYS . ' days');
        $this->accounts->clearUnreferencedSinceOfSuperAdmins();
        $retired = 0;
        $failure = null;
        foreach ($this->accounts->findHoldingCredentials() as $account) {
            try {
                $retired += $this->handle($account, $years, $now, $limit, $firstImport <= $limit) ? 1 : 0;
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $retired;
    }

    /**
     * @param array{id: int, email_blind_index: string, unreferenced_since: string|null} $account
     * @return bool whether the credentials went
     */
    private function handle(
        array $account,
        AuthorizationYears $years,
        \DateTimeImmutable $now,
        \DateTimeImmutable $limit,
        bool $importIsOldEnough
    ): bool {
        if ($this->roleResolver->addressReachesAMember($account['email_blind_index'], $years)) {
            if ($account['unreferenced_since'] !== null) {
                $this->accounts->setUnreferencedSince($account['id'], null);
            }

            return false;
        }

        $since = DateInput::fromStorage($account['unreferenced_since'], AppClock::zone());
        if ($since === null) {
            $this->accounts->setUnreferencedSince($account['id'], $now);

            return false;
        }
        if ($since > $limit || !$importIsOldEnough) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $this->revoker->revoke(
                $account['id'],
                [],
                [],
                AccountAccessRevoker::REASON_NO_MEMBER,
                null,
                $this->accounts->clearPassword($account['id'])
            );
            $this->accounts->setUnreferencedSince($account['id'], null);
            $this->pdo->commit();
        } catch (\Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

        return true;
    }
}
