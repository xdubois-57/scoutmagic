<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location;

use Core\Storage\Location\Config\GoogleDriveLocationConfig;
use Core\Storage\Location\Config\LocationConfig;
use Core\Storage\Location\Config\ObjectStorageLocationConfig;
use Core\Storage\Location\Config\WebDavLocationConfig;

/**
 * A storage location read as a sub-processor: who holds the files, and
 * whether they may leave the European Economic Area.
 *
 * Shared by every consumer that has to declare where it puts files — the
 * gallery for its photographs, core for the remote copy of its backups —
 * so the privacy notice names one destination the same way wherever it
 * appears.
 */
final class LocationProcessor
{
    /**
     * How one destination is named in the privacy notice, or null when it
     * is not a sub-processor at all.
     *
     * The name has to say WHERE the files are, because that is the
     * question the notice answers: a provider's usual regions for the ones
     * that have them, and the configured host for a share, which can be
     * anywhere at all.
     */
    public static function nameOf(LocationConfig $config): ?string
    {
        if ($config instanceof ObjectStorageLocationConfig) {
            return match ($config->provider) {
                'hetzner' => 'Hetzner Object Storage (Allemagne/Finlande, UE)',
                'cloudflare_r2' => 'Cloudflare R2 (réseau mondial, région selon configuration du bucket : '
                    . ($config->region !== '' ? $config->region : 'non précisée')
                    . ')',
                'scaleway' => 'Scaleway Object Storage (France/Pays-Bas, UE)',
                'ovhcloud' => 'OVHcloud Object Storage (France/Allemagne/Pologne, UE)',
                default => 'Fournisseur S3-compatible personnalisé (localisation selon configuration)',
            };
        }

        if ($config instanceof WebDavLocationConfig) {
            $host = parse_url($config->baseUrl, PHP_URL_HOST);

            // The host and not the whole address: what follows it names
            // the account on the share, which is very often somebody, and
            // the notice is read by anybody who asks for it.
            return is_string($host) && $host !== ''
                ? 'Partage WebDAV hébergé par ' . $host . ' (localisation selon cet hébergeur)'
                : 'Partage WebDAV externe (localisation selon cet hébergeur)';
        }

        if ($config instanceof GoogleDriveLocationConfig) {
            return 'Google Drive — Google Ireland Limited (transferts hors UE possibles)';
        }

        // A local folder is the unit's own server: no third party, so
        // nothing to declare.
        return null;
    }

    /**
     * Whether the files may leave the European Economic Area with this
     * destination. Only the providers whose regions are all inside it
     * answer no; a share, a custom provider, Cloudflare's network and
     * Google Drive may be anywhere, and the notice says so.
     */
    public static function transfersOutsideEea(LocationConfig $config): bool
    {
        return !($config instanceof ObjectStorageLocationConfig
            && in_array($config->provider, ['hetzner', 'scaleway', 'ovhcloud'], true));
    }
}
