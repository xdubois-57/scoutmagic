<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Service;

use Core\Config\AppClock;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Repository\CallBudgetRepository;

/**
 * The installation's daily AI call budget (#1835, SECURITY.md §18): one cap,
 * shared by every module, usage, tier and process, counted in calls — not in
 * euros or tokens.
 *
 * **One service, one place that counts.** Every request that asks a model
 * to infer goes through Provider\HttpTransport::postJson(), and that is where
 * {@see self::reserve()} is called — before the request leaves, once per
 * attempt, whoever the caller is (the façade, the capability probes, the
 * model-ranking query of a refresh). A caller added tomorrow that reaches a
 * provider is therefore counted without knowing this class exists, and the
 * façade does not count a second time. Catalogue reads (GET) never reach it.
 *
 * **What counts.** Every attempt the budget authorised: a call that timed
 * out, failed or is retried is spent — it cost the provider something and
 * a refund would let a failing loop run for ever. What a local refusal
 * (no provider, unsafe address, unencodable request, this budget) does not
 * do is count.
 *
 * **Fail closed.** A counter that cannot be read or reserved means no
 * request: the site carries on without the AI rather than spend an uncounted
 * call.
 *
 * The day is the calendar day of {@see AppClock}, so « midnight » is the
 * unit's own and the reset is logical — a new day is a new row, with no task
 * to run and no cron to depend on.
 */
final class DailyCallBudget
{
    public const SETTING_CAP = 'llm_daily_call_cap';
    public const MODULE = 'llm_connector';
    /** Used when the stored cap is missing or unusable — never « unlimited ». */
    public const DEFAULT_CAP = 1000;

    public const CATEGORY_SELECTION = 'selection';
    public const CATEGORY_PROBE = 'probe';
    public const CATEGORY_OTHER = 'other';
    /** The fixed vocabulary the statistics are split by — never free text. */
    public const CATEGORIES = [
        'cheap',
        'capable',
        'ocr',
        self::CATEGORY_SELECTION,
        self::CATEGORY_PROBE,
        self::CATEGORY_OTHER,
    ];

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock null is {@see AppClock::now()};
     *        injectable so a test can cross midnight
     */
    public function __construct(
        private CallBudgetRepository $repository,
        private SettingService $settings,
        private ?JournalService $journal = null,
        private ?\Closure $clock = null
    ) {
    }

    /**
     * Takes one call, or refuses it with a typed exception. Always called
     * before the network, so a refusal means no traffic.
     *
     * @throws LlmException DAILY_BUDGET_REACHED, or BUDGET_UNAVAILABLE when
     *         the counter cannot be used safely
     */
    public function reserve(string $category = self::CATEGORY_OTHER): void
    {
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = self::CATEGORY_OTHER;
        }

        $now = $this->now();
        $day = $now->format('Y-m-d');

        try {
            $outcome = $this->repository->reserve($day, $this->cap());
        } catch (\Throwable) {
            throw LlmException::budgetUnavailable();
        }

        if ($outcome === CallBudgetRepository::REFUSED) {
            $this->noticeCapReached($day, $now);

            throw LlmException::dailyBudgetReached($now->modify('tomorrow'));
        }

        // Bookkeeping around an allowed call must never turn it into an error.
        try {
            $this->repository->countCategory($day, $category);
            if ($outcome === CallBudgetRepository::FIRST_OF_THE_DAY) {
                $this->repository->purgeBefore(
                    $now->modify('-' . CallBudgetRepository::RETENTION_DAYS . ' days')->format('Y-m-d')
                );
            }
        } catch (\Throwable) {
        }
    }

    /**
     * The cap in force. A stored value that is not a strictly positive
     * integer (a hand-edited row, an old format) is the default — there is
     * no « unlimited » to fall into.
     */
    public function cap(): int
    {
        $stored = trim((string) $this->settings->get(self::SETTING_CAP, self::MODULE, (string) self::DEFAULT_CAP));
        if ($stored === '' || !ctype_digit($stored) || strlen($stored) > 9 || (int) $stored < 1) {
            return self::DEFAULT_CAP;
        }

        return (int) $stored;
    }

    /**
     * Today's figures, for the configuration page and the attention point.
     * Never throws: an unreadable counter is reported as such.
     *
     * @return array{
     *     available: bool, used: int, cap: int, remaining: int, exhausted: bool,
     *     resets_at: \DateTimeImmutable, categories: array<string, int>
     * }
     */
    public function snapshot(): array
    {
        $now = $this->now();
        $cap = $this->cap();
        $resetsAt = $now->modify('tomorrow');
        try {
            $day = $now->format('Y-m-d');
            $used = $this->repository->used($day);
            $categories = $this->repository->categoriesFor($day);
            $available = true;
        } catch (\Throwable) {
            $used = 0;
            $categories = [];
            $available = false;
        }

        return [
            'available' => $available,
            'used' => $used,
            'cap' => $cap,
            'remaining' => max(0, $cap - $used),
            'exhausted' => $available && $used >= $cap,
            'resets_at' => $resetsAt,
            'categories' => $categories,
        ];
    }

    /**
     * Stores a new cap. Strictly positive integer only — « 0 », a blank, a
     * decimal or a word are refused, and there is no value meaning
     * « unlimited ». Changing it never touches what was consumed: the day's
     * counter is not reset, and a lowered cap simply refuses new calls
     * without interrupting those already authorised.
     *
     * @return string|null the refusal message, null once saved
     */
    public function saveCap(string $raw): ?string
    {
        $value = trim($raw);
        if ($value === '' || !ctype_digit($value) || strlen($value) > 9 || (int) $value < 1) {
            return 'Le plafond doit être un nombre entier strictement positif (par exemple 1000).';
        }

        try {
            // Internal write: the setting is not editable through the generic
            // settings route, so that this class (and the audited route over
            // it) is the only way to change the cap.
            $this->settings->setInternal(self::SETTING_CAP, (string) (int) $value, self::MODULE);
        } catch (\Throwable) {
            return 'Le plafond n\'a pas pu être enregistré.';
        }

        return null;
    }

    public function isExhausted(): bool
    {
        return $this->snapshot()['exhausted'];
    }

    /**
     * One journal entry per day, however many calls are refused: the first
     * refusal claims it with a single UPDATE, the others find it taken. The
     * entry carries two integers — no prompt, no account, no address.
     */
    private function noticeCapReached(string $day, \DateTimeImmutable $now): void
    {
        try {
            if (!$this->repository->claimCapNotice($day, $now->format('Y-m-d H:i:s'))) {
                return;
            }
            $this->journal?->log(
                self::MODULE,
                'llm_daily_budget_reached',
                'warning',
                'Plafond journalier d\'appels IA atteint',
                ['cap' => $this->cap(), 'day' => $day],
                null
            );
        } catch (\Throwable) {
        }
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : AppClock::now();
    }
}
