<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\GettingStarted;

use Core\Config\AppClock;

/**
 * The two pieces of stored state behind the « Bien démarrer dans votre
 * unité » card (ARCHITECTURE.md §8.131, #1812): `user_accounts.
 * getting_started_hidden_at` (« Ne plus afficher ») and the
 * `getting_started_settled_steps` rows (« C'est fait » / « Pas utile »).
 *
 * Both belong to the ACCOUNT and never to a device, as the maintainer
 * decided: a parent who hid the card on their phone does not find it again
 * on the family computer, and two accounts sharing one browser never
 * inherit each other's choices. No cookie, no `localStorage`, no device
 * identity.
 *
 * No journaling: these are display preferences, read nowhere but on the
 * account they belong to — the same footing as help_topics_seen (§8.95).
 */
class GettingStartedRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function isHidden(int $accountId): bool
    {
        $stmt = $this->pdo->prepare('SELECT getting_started_hidden_at FROM user_accounts WHERE id = ?');
        $stmt->execute([$accountId]);
        $value = $stmt->fetchColumn();

        // An empty string reads as « never hidden », like a NULL: the card
        // shows rather than disappearing on a value nobody wrote.
        return is_string($value) && $value !== '';
    }

    public function hide(int $accountId): void
    {
        $stmt = $this->pdo->prepare('UPDATE user_accounts SET getting_started_hidden_at = ? WHERE id = ?');
        $stmt->execute([AppClock::now()->format('Y-m-d H:i:s'), $accountId]);
    }

    /**
     * Whether « Revoir les astuces » has anything of this card to give
     * back (#1829): the card hidden, or a step settled by hand.
     */
    public function hasAnythingToReset(int $accountId): bool
    {
        return $this->isHidden($accountId) || $this->settledSteps($accountId) !== [];
    }

    /**
     * « Revoir les astuces » (#1829): the card shows again and the steps
     * settled by hand are offered again — the account's own two pieces of
     * state, nothing else. What the site reads every time (a key, a push
     * subscription, the welcome dialog's refusals, an address, a calendar
     * subscription) is not touched, so a step stays out for as long as
     * that reading keeps it out.
     *
     * Both writes or neither, so a failure halfway never leaves a card
     * shown with its old marks, and repeating it changes nothing.
     */
    public function reset(int $accountId): void
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare('UPDATE user_accounts SET getting_started_hidden_at = NULL WHERE id = ?')
                ->execute([$accountId]);
            $this->pdo->prepare('DELETE FROM getting_started_settled_steps WHERE user_account_id = ?')
                ->execute([$accountId]);
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * The steps this account has settled. A code left in the table by a
     * step that no longer exists is skipped rather than failing the page.
     *
     * @return list<GettingStartedStep>
     */
    public function settledSteps(int $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT step FROM getting_started_settled_steps WHERE user_account_id = ?');
        $stmt->execute([$accountId]);

        $steps = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $code) {
            $step = GettingStartedStep::tryFrom((string) $code);
            if ($step !== null) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /**
     * Settling a step twice is not an error — a second tab, a double
     * click — and keeps the first date.
     */
    public function settle(int $accountId, GettingStartedStep $step): void
    {
        $sql = 'INSERT INTO getting_started_settled_steps (user_account_id, step, settled_at) VALUES (?, ?, ?)'
            . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? ' ON CONFLICT(user_account_id, step) DO NOTHING'
                : ' ON DUPLICATE KEY UPDATE settled_at = settled_at');

        $this->pdo->prepare($sql)->execute([
            $accountId,
            $step->value,
            AppClock::now()->format('Y-m-d H:i:s'),
        ]);
    }
}
