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
 * Does the web server hand out a file it must refuse (issue #2104)?
 *
 * Reads {@see WebServerRulesProbe}: triggered when a witness was served,
 * re-armed when every one was refused, and left as it is when the probe
 * could not run — that case is {@see WebServerSelfCheckCheck}'s, and « I
 * could not tell » never clears an alert somebody still needs to see.
 *
 * The reading names the witnesses served, never their content, and says
 * nothing the attention page's readers could use beyond what a visitor
 * already can: the file is downloadable by anybody until it is fixed.
 */
final class WebServerRulesCheck implements OperationalCheck
{
    public const KEY = 'web_server_rules';

    public const HELP_PATH = '/aide/regles-serveur-web';

    public const HELP_LABEL = 'Comprendre cette alerte';

    public const TITLE = 'Le serveur web sert des fichiers qu\'il devrait refuser.';

    public const ATTENTION_WHY = 'Le contrôle quotidien a demandé au site des fichiers témoins qui doivent être '
        . 'refusés, et le serveur web en a servi. Vérifiez que l\'hébergeur applique les fichiers .htaccess.';

    public function __construct(private readonly WebServerRulesProbe $probe)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Règles du serveur web';
    }

    public function read(): AlertReading
    {
        $reading = $this->probe->read();
        if ($reading['status'] === WebServerRulesProbe::IMPOSSIBLE) {
            return AlertReading::inconclusive();
        }
        if ($reading['status'] === WebServerRulesProbe::OK) {
            return new AlertReading(false, true, '', self::TITLE, '');
        }

        $served = array_map(
            static fn (string $id): string => WebServerRulesProbe::WITNESS_LABELS[$id] ?? $id,
            $reading['exposed']
        );

        return new AlertReading(
            overTrigger: true,
            underRearm: false,
            value: 'servi : ' . implode(', ', $served),
            title: self::TITLE,
            why: 'Le contrôle quotidien a demandé au site, à son adresse publique, des fichiers témoins que le '
                . 'serveur web doit refuser. Il a servi : ' . implode(', ', $served) . '. N\'importe qui peut '
                . 'donc télécharger les fichiers de même nature, et peut-être les clés, les sauvegardes et le '
                . 'journal d\'erreurs. Le plus souvent, l\'hébergeur n\'applique plus les fichiers .htaccess '
                . '(réglage AllowOverride) : demandez-lui de les réactiver.',
            actionUrl: self::HELP_PATH,
            actionLabel: self::HELP_LABEL
        );
    }
}
