<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Alert\Check;

use Core\Alert\AlertReading;
use Core\Alert\OperationalCheck;
use Core\Alert\WebServerRulesProbe;

/**
 * Could the daily check of the web server's rules run at all (issue #2104)?
 *
 * Its own alert rather than silence: a site that cannot reach itself at its
 * public address — a wrong `base_url`, a host that blocks a server calling
 * itself — would otherwise look exactly like a site whose rules hold.
 * Triggered when {@see WebServerRulesProbe} says impossible, re-armed as
 * soon as it ran, whatever it found.
 */
final class WebServerSelfCheckCheck implements OperationalCheck
{
    public const KEY = 'web_server_self_check';

    public const TITLE = 'Le contrôle des règles du serveur web n\'a pas pu se faire.';

    public const ATTENTION_WHY = 'Le site n\'a pas pu se demander lui-même ses fichiers témoins à son adresse '
        . 'publique : rien ne dit si le serveur web refuse encore les fichiers privés.';

    public function __construct(private readonly WebServerRulesProbe $probe)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Contrôle du serveur web';
    }

    public function read(): AlertReading
    {
        $reading = $this->probe->read();
        if ($reading['status'] !== WebServerRulesProbe::IMPOSSIBLE) {
            return new AlertReading(false, true, '', self::TITLE, '');
        }

        return new AlertReading(
            overTrigger: true,
            underRearm: false,
            value: $reading['reason'],
            title: self::TITLE,
            why: 'Chaque jour, le site demande à son adresse publique des fichiers témoins que le serveur web '
                . 'doit refuser. Cette fois, ce n\'a pas été possible : ' . $reading['reason'] . '. Rien ne dit '
                . 'donc si les fichiers privés du site sont encore protégés. Vérifiez l\'adresse du site dans '
                . 'la configuration, et que l\'hébergeur laisse le serveur joindre sa propre adresse.',
            actionUrl: WebServerRulesCheck::HELP_PATH,
            actionLabel: WebServerRulesCheck::HELP_LABEL
        );
    }
}
