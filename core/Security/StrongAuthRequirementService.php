<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Config\SettingService;
use Core\Database\TransactionScope;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerService;

/**
 * The unit staff's side of the connexion renforcée (issue #2261, decisions
 * D7 and D9): which roles it is required of, ticked on Membres › Sécurité de
 * la connexion, and what ticking or unticking one does — counted before it
 * is saved.
 *
 * **Nothing is written per account.** The requirement is read from the role
 * each account holds now (StrongAuthPolicy), so saving the roles is one
 * setting, and unticking a role gives the link back to everyone it was
 * required of, at once and together, on their next request. Those who had
 * chosen it themselves keep it: their choice is the account's own column.
 *
 * **Each account the unticking gives the link back to is told** by the
 * security e-mail (D9). There can be hundreds — unticking « Membres et
 * parents » — and each is an SMTP send, so they go out from a scheduled
 * task (NotifyStrongAuthLiftedHandler), never inside the request.
 *
 * The counter walks every active account and asks its role, like the
 * notification audiences do (NotificationService::eligibleRecipientIds()):
 * a unit's accounts are counted in hundreds, and the page is a staff
 * setting opened rarely.
 */
class StrongAuthRequirementService
{
    /** The scheduled task that tells the accounts the requirement was lifted from. */
    public const TASK_NOTIFY_LIFTED = 'strong_auth_requirement_lifted';

    /** @var \Closure(int): Role */
    private \Closure $roleOf;

    /**
     * @param \Closure(int): Role $roleOf the role an account holds now
     */
    public function __construct(
        private StrongAuthRepository $repository,
        private StrongAuthPolicy $policy,
        private SettingService $settings,
        \Closure $roleOf,
        private ?JournalService $journal = null,
        private ?SchedulerService $scheduler = null,
        /** The setting and the notices' task commit together; null only in degraded wiring. */
        private ?\PDO $pdo = null
    ) {
        $this->roleOf = $roleOf;
    }

    /** @return list<string> the role values required now, in the screen's order */
    public function requiredRoleValues(): array
    {
        $required = array_map(static fn(Role $role): string => $role->value, $this->policy->requiredRoles());

        return array_values(array_filter(
            array_keys(StrongAuthPolicy::REQUIRABLE_ROLES),
            static fn(string $value): bool => in_array($value, $required, true)
        ));
    }

    /**
     * The counter, role by role. Each account holds exactly one role, so the
     * screen adds up the rows of the roles ticked — which it does in the
     * browser, as boxes are ticked, before anything is saved.
     *
     * - `accounts`: the active accounts holding the role;
     * - `enforced`: those with both a password and an app, who would sign
     *   in by password + code at once, without being guided;
     * - `without_password`: those the assistant would ask a password of;
     * - `lifted`: those who would get the link back if the role were
     *   unticked — every one but those who chose it themselves.
     *
     * @return array<string, array{accounts: int, enforced: int, without_password: int, lifted: int}>
     */
    public function tally(): array
    {
        $tally = [];
        foreach (array_keys(StrongAuthPolicy::REQUIRABLE_ROLES) as $value) {
            $tally[$value] = ['accounts' => 0, 'enforced' => 0, 'without_password' => 0, 'lifted' => 0];
        }
        foreach ($this->census() as $entry) {
            $value = $entry['role'];
            $facts = $entry['facts'];
            $tally[$value]['accounts']++;
            if ($facts['has_password'] && $facts['has_app']) {
                $tally[$value]['enforced']++;
            }
            if (!$facts['has_password']) {
                $tally[$value]['without_password']++;
            }
            if (!$facts['chosen']) {
                $tally[$value]['lifted']++;
            }
        }

        return $tally;
    }

    /**
     * Save the roles ticked. An unknown value is dropped, never stored.
     * Journaled at `security` when something changed, with the actor as the
     * line's author and, in its context, role values and a count — never an
     * address. The accounts given the link back are told afterwards, by the
     * scheduled task.
     *
     * @param list<string> $roleValues
     * @return int|null the number of accounts given the link back; null when
     *         nothing changed
     */
    public function save(array $roleValues, int $actorAccountId): ?int
    {
        $new = array_values(array_filter(
            array_keys(StrongAuthPolicy::REQUIRABLE_ROLES),
            static fn(string $value): bool => in_array($value, $roleValues, true)
        ));
        $old = $this->requiredRoleValues();
        if ($new === $old) {
            return null;
        }

        $removed = array_values(array_diff($old, $new));
        $lifted = $removed === [] ? [] : $this->liftedFrom($removed);

        // The setting and the task that tells the accounts commit together:
        // a task that could not be queued leaves the setting as it was, so
        // saving again retries both, and nobody is promised an e-mail that
        // is not coming.
        $write = function () use ($new, $lifted, $actorAccountId): void {
            $this->settings->setInternal(StrongAuthPolicy::SETTING_REQUIRED_ROLES, implode(',', $new));
            if ($lifted !== []) {
                $this->scheduler?->schedule(
                    'core',
                    self::TASK_NOTIFY_LIFTED,
                    new \DateTimeImmutable(),
                    ['accounts' => $lifted],
                    null,
                    $actorAccountId
                );
            }
        };
        $this->pdo !== null ? TransactionScope::run($this->pdo, $write) : $write();
        $this->journalBestEffort($new, $old, $removed, count($lifted), $actorAccountId);

        return count($lifted);
    }

    /**
     * The accounts holding one of $removed that had not chosen it, each with
     * the role it was required by — which the task checks again before it
     * sends anything (NotifyStrongAuthLiftedHandler).
     *
     * @param list<string> $removed
     * @return list<array{id: int, role: string}>
     */
    private function liftedFrom(array $removed): array
    {
        $lifted = [];
        foreach ($this->census() as $id => $entry) {
            if (in_array($entry['role'], $removed, true) && !$entry['facts']['chosen']) {
                $lifted[] = ['id' => $id, 'role' => $entry['role']];
            }
        }

        return $lifted;
    }

    /**
     * Every active account whose role can be required, with its facts.
     *
     * @return array<int, array{role: string, facts: array{chosen: bool, has_password: bool, has_app: bool}}>
     */
    private function census(): array
    {
        $census = [];
        foreach ($this->repository->factsOfActiveAccounts() as $id => $facts) {
            $role = ($this->roleOf)($id)->value;
            if (array_key_exists($role, StrongAuthPolicy::REQUIRABLE_ROLES)) {
                $census[$id] = ['role' => $role, 'facts' => $facts];
            }
        }

        return $census;
    }

    /**
     * @param list<string> $new
     * @param list<string> $old
     * @param list<string> $removed
     */
    private function journalBestEffort(array $new, array $old, array $removed, int $lifted, int $actorId): void
    {
        try {
            $this->journal?->log(
                'core',
                'strong_auth_requirement_changed',
                'security',
                'Rôles pour lesquels la connexion renforcée est exigée modifiés',
                [
                    'roles' => $new,
                    'added' => array_values(array_diff($new, $old)),
                    'removed' => $removed,
                    'accounts_given_link_back' => $lifted,
                ],
                $actorId
            );
        } catch (\Throwable) {
            // The setting is saved; a journal hiccup must not turn it into an error page.
        }
    }
}
