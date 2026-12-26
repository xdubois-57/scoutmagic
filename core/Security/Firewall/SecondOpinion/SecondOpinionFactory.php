<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Config\SettingService;
use Core\Http\BoundedHttpClient;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Security\EncryptionService;
use Core\Security\Firewall\FailureNotice;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallSourceRepository;

/** Builds the second opinion for the guard, the scheduler and the Pare-feu page alike. */
final class SecondOpinionFactory
{
    private Blocklist $blocklist;
    private OpinionSettings $opinionSettings;
    private CredentialRepository $credentials;
    private ReputationServices $services;

    public function __construct(
        private \PDO $pdo,
        private SettingService $settings,
        private JournalService $journal,
        EncryptionService $encryption,
        string $storagePath,
        private BoundedHttpClient $http = new BoundedHttpClient()
    ) {
        $this->blocklist = new Blocklist($storagePath . '/core/firewall');
        $this->opinionSettings = new OpinionSettings($settings);
        $this->credentials = new CredentialRepository($pdo, $encryption);
        $this->services = new ReputationServices($http, $this->opinionSettings, $this->credentials);
    }

    public function blocklist(): Blocklist
    {
        return $this->blocklist;
    }

    public function secondOpinion(): SecondOpinion
    {
        return new SecondOpinion(
            $this->blocklist,
            $this->services,
            $this->opinionSettings,
            $this->credentials,
            new FirewallSourceRepository($this->pdo),
            new FirewallCounterRepository($this->pdo),
            $this->journal,
            new FailureNotice($this->settings)
        );
    }

    /** The service visitors' addresses are really sent to, for the privacy notice. */
    public function chosenReputationService(): ?ReputationService
    {
        return $this->services->chosen();
    }

    /** What the Pare-feu page shows of it. */
    public function panel(): SecondOpinionPanel
    {
        return new SecondOpinionPanel(
            $this->administration(),
            new SchedulerRepository($this->pdo),
            $this->journal,
            new FailureNotice($this->settings)
        );
    }

    public function administration(): SecondOpinionAdministration
    {
        return new SecondOpinionAdministration(
            $this->blocklist,
            new BlocklistDownload($this->http, $this->blocklist, $this->opinionSettings),
            $this->services,
            $this->opinionSettings,
            $this->credentials,
            $this->secondOpinion(),
            new FirewallCounterRepository($this->pdo),
            $this->journal
        );
    }
}
