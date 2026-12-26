<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Notice;

use Core\Maintenance\Remote\RemoteBackupDestination;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Module\SubProcessorProvider;
use Core\Module\SubProcessorView;
use Core\Security\Firewall\SecondOpinion\ReputationService;
use Core\Security\Firewall\SecondOpinion\SecondOpinionFactory;
use Core\Storage\Location\Config\LocationConfig;
use Core\Storage\Location\LocationProcessor;

/**
 * The sub-processors core itself engages, next to those the modules
 * declare (chantier RGPD, IT-05): the server that hosts the site, each
 * mail relay the unit configured, the remote copy of its backups, and the
 * reputation service of the application firewall.
 *
 * **The host is named generically.** Nothing in the site records who
 * hosts it; the notice says « l'hébergeur du site » and presumes it in
 * the European Economic Area — a point the maintainer confirms (see the
 * IT-05 entry of docs/chantiers/CHANTIER-rgpd.md).
 *
 * **A relay is named by its host, never by its name.** The name is free
 * text an administrator typed, and may well be a person's; the host is
 * the provider. A relay whose host is not one of the providers known to
 * keep mail in the European Economic Area is named as a possible
 * transfer: the notice may say too much there, never too little.
 */
final class CoreSubProcessors implements SubProcessorProvider
{
    /**
     * Host suffixes of mail relays known to process mail inside the
     * European Economic Area.
     */
    private const EEA_RELAY_DOMAINS = [
        'ovh.net',
        'ovh.com',
        'ovh.be',
        'brevo.com',
        'sendinblue.com',
        'mailjet.com',
        'scw.cloud',
    ];

    /** @var \Closure(): list<string> */
    private \Closure $relayHosts;

    /** @var \Closure(): ?LocationConfig */
    private \Closure $backupLocation;

    /** @var \Closure(): ?ReputationService */
    private \Closure $reputation;

    /**
     * Read when the notice is rendered, never at construction: the
     * composition root builds this on every request, and only `/rgpd` and
     * its configuration page ask.
     *
     * @param callable(): list<string> $relayHosts the host of each relay
     *        the unit configured
     * @param callable(): ?LocationConfig $backupLocation where the remote
     *        copy of the backups goes, or null when none does
     * @param (callable(): ?ReputationService)|null $reputation the service
     *        the firewall asks, or null when it asks none
     */
    public function __construct(callable $relayHosts, callable $backupLocation, ?callable $reputation = null)
    {
        $this->reputation = \Closure::fromCallable($reputation ?? static fn(): ?ReputationService => null);
        $this->relayHosts = \Closure::fromCallable($relayHosts);
        $this->backupLocation = \Closure::fromCallable($backupLocation);
    }

    /**
     * The site's own services: the relays from the mail provider directory
     * (none when the caller has no directory, as a bare scheduler may not),
     * and the destination the remote backup is assigned to.
     */
    public static function fromServices(
        ?MailProviderDirectory $mailProviders,
        ?RemoteBackupDestination $remoteBackup,
        SecondOpinionFactory $firewall
    ): self {
        return new self(
            static fn(): array => $mailProviders === null ? [] : array_values(array_map(
                static fn(MailProvider $relay): string => $relay->host,
                $mailProviders->relays()
            )),
            static fn(): ?LocationConfig => $remoteBackup?->location()?->config,
            $firewall->chosenReputationService(...)
        );
    }

    public function getSubProcessors(): array
    {
        $views = [new SubProcessorView(
            SubProcessorView::CATEGORY_HOSTING,
            'L\'hébergeur du site',
            'Hébergement du site, de sa base de données et de ses fichiers',
            null,
            false
        )];

        foreach ($this->hosts() as $host) {
            $views[] = new SubProcessorView(
                SubProcessorView::CATEGORY_MAIL_RELAY,
                'Relais d\'envoi ' . $host,
                'Envoi des e-mails du site',
                null,
                !self::isEeaRelay($host)
            );
        }

        $location = ($this->backupLocation)();
        $name = $location === null ? null : LocationProcessor::nameOf($location);
        if ($location !== null && $name !== null) {
            $views[] = new SubProcessorView(
                SubProcessorView::CATEGORY_BACKUP,
                $name,
                'Copie des sauvegardes du site, gardée hors du serveur',
                null,
                LocationProcessor::transfersOutsideEea($location)
            );
        }

        $reputation = ($this->reputation)();
        if ($reputation !== null) {
            $views[] = new SubProcessorView(
                SubProcessorView::CATEGORY_IP_REPUTATION,
                $reputation->processorName(),
                'Réputation de l\'adresse IP d\'une connexion qui s\'est déjà comportée comme un robot',
                'Seule l\'adresse IP est transmise.',
                $reputation->transfersOutsideEea()
            );
        }

        return $views;
    }

    /**
     * @return list<string> each configured relay's host, once, lower-cased
     */
    private function hosts(): array
    {
        $hosts = array_map(
            static fn(string $host): string => strtolower(trim($host)),
            ($this->relayHosts)()
        );

        return array_values(array_unique(array_filter($hosts, static fn(string $host): bool => $host !== '')));
    }

    private static function isEeaRelay(string $host): bool
    {
        foreach (self::EEA_RELAY_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }
}
