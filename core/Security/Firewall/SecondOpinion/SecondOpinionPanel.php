<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Security\Firewall\FailureNotice;
use Core\Security\Firewall\Task\DownloadBlocklistHandler;
use Core\Service\DateInput;

/**
 * The « Second avis » card in words (#2108): whether each half is set up,
 * how it does, and what is wrong with it. Never a credential, never what a
 * service answered.
 */
final class SecondOpinionPanel
{
    public function __construct(
        private SecondOpinionAdministration $administration,
        private SchedulerRepository $scheduler,
        private JournalService $journal,
        private FailureNotice $failures
    ) {
    }

    /**
     * Null when it cannot be read: the page then says so, and shows the rest.
     *
     * @return ?array{is_set_up: bool, list: array<string, mixed>, reputation: array<string, mixed>}
     */
    public function state(\DateTimeImmutable $now): ?array
    {
        try {
            $list = $this->listState($this->administration->blocklistStatus(), $now);
            $reputation = $this->reputationState($this->administration->reputationStatus($now));
        } catch (\Throwable $e) {
            $this->failures->reportOpinion($this->journal, 'site', $e::class);

            return null;
        }

        return [
            'is_set_up' => $list['is_configured'] || $reputation['has_key'],
            'list' => $list,
            'reputation' => $reputation,
        ];
    }

    /** @return array<string, mixed>&array{is_configured: bool} */
    private function listState(BlocklistStatus $status, \DateTimeImmutable $now): array
    {
        $next = $this->nextUpdate();

        return [
            'is_configured' => $status->isConfigured,
            'updated_at' => $status->updatedAt,
            'entries' => $status->entries,
            'is_too_old' => $status->updatedAt !== null
                && $status->updatedAt < $now->modify('-' . Blocklist::MAX_AGE_DAYS . ' days'),
            'max_age_days' => Blocklist::MAX_AGE_DAYS,
            'next_update' => $next,
            'is_update_due' => $next !== null && $next <= $now,
            'last_attempt_at' => $status->lastAttemptAt,
            'last_attempt' => $status->lastOutcome === null ? null : self::attempt($status->lastOutcome),
            'is_last_attempt_ordinary' => $status->lastOutcome === DownloadOutcome::AlreadyToday,
        ];
    }

    private function nextUpdate(): ?\DateTimeImmutable
    {
        $row = $this->scheduler->findLiveByModuleAndKey(
            'core',
            DownloadBlocklistHandler::TASK_KEY,
            DownloadBlocklistHandler::REFERENCE
        );

        return $row === null ? null : DateInput::fromStorage($row['run_at']);
    }

    /** Null when the last attempt brought the list in place: there is nothing to add. */
    private static function attempt(DownloadOutcome $outcome): ?string
    {
        return match ($outcome) {
            DownloadOutcome::Updated => null,
            // It is not established that CrowdSec checks the password before it says so.
            DownloadOutcome::AlreadyToday => "CrowdSec a répondu que la liste a déjà été téléchargée depuis moins de "
                . '24 heures.',
            DownloadOutcome::Refused => "CrowdSec a refusé l'accès. Retirez-le, puis enregistrez de nouveaux "
                . 'identifiants.',
            DownloadOutcome::EmptyList => "l'intégration n'a donné aucune adresse. Abonnez-la à une liste sur la "
                . 'console CrowdSec.',
            DownloadOutcome::Unavailable => "CrowdSec n'a pas répondu, ou sa réponse n'a pas pu être lue. Le site "
                . 'réessaiera de lui-même.',
        };
    }

    /** @return array<string, mixed>&array{has_key: bool} */
    private function reputationState(ReputationStatus $status): array
    {
        $service = $status->service;
        $choices = [];
        foreach ($this->administration->reputationServices() as $choice) {
            $choices[] = [
                'value' => $choice->id(),
                'label' => $choice->label() . ' — ' . $choice->country() . ', '
                    . number_format($choice->dailyQuota(), 0, ',', ' ') . ' consultations par jour gratuites',
            ];
        }
        $choices[] = ['value' => OpinionSettings::NONE, 'label' => 'Aucun'];

        return [
            'choices' => $choices,
            'service' => $service?->id() ?? OpinionSettings::NONE,
            'label' => $service?->label(),
            'has_key' => $status->hasKey,
            'lookups' => $status->lookupsToday,
            'quota' => $service?->dailyQuota() ?? 0,
            'test_costs' => $service?->testCostsALookup() ?? false,
            'threshold' => $status->threshold,
            'threshold_min' => OpinionSettings::LOWEST_THRESHOLD,
            'threshold_max' => OpinionSettings::HIGHEST_THRESHOLD,
            'problem' => $service === null ? null : self::problem($status, $service),
        ];
    }

    private static function problem(ReputationStatus $status, ReputationService $service): ?string
    {
        $name = $service->label();

        return match (true) {
            !$status->hasKey => null,
            $status->problem === ReputationProblem::KeyRefused => $name . ' a refusé la clé. Testez-la, ou '
                . 'retirez-la pour en enregistrer une autre.',
            $status->problem === ReputationProblem::RateLimited => $name . " n'accepte plus de consultation pour "
                . "l'instant. Le site réessaiera de lui-même.",
            $status->problem === ReputationProblem::Unavailable => $name . " n'a pas répondu à la dernière "
                . 'consultation. Le site réessaiera de lui-même.',
            $status->lookupsToday >= $service->dailyQuota() => 'Les consultations du jour sont épuisées. Elles '
                . 'reprennent à minuit, heure universelle.',
            default => null,
        };
    }
}
