<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\HumanCheck\HumanCheckService;
use Twig\Environment;

/** Builds the firewall from what public/index.php holds that early in a request. */
final class FirewallFactory
{
    /**
     * @param \Closure(): Environment $twig
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public static function create(
        \PDO $pdo,
        SettingService $settings,
        EncryptionService $encryption,
        JournalService $journal,
        \Closure $twig,
        SecondOpinion $secondOpinion,
        ?\Closure $clock = null
    ): Firewall {
        $firewallSettings = new FirewallSettings($settings);
        $sources = new FirewallSourceRepository($pdo);

        return new Firewall(
            $firewallSettings,
            new FirewallExemptions($firewallSettings),
            $sources,
            new SourceLedger($sources, new FirewallCounterRepository($pdo), $journal, $secondOpinion),
            new CheckPage(
                $twig,
                new ProofOfWork($encryption, new UsedPuzzleRepository($pdo)),
                new HumanCheckService(
                    $encryption,
                    new HumanCheckRateLimitRepository($pdo),
                    $settings,
                    $journal
                ),
                (int) $settings->get('human_check_min_delay_seconds', null, 3)
            ),
            $encryption,
            $journal,
            new FailureNotice($settings),
            $clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable()
        );
    }
}
