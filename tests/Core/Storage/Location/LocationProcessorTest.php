<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Storage\Location;

use Core\Storage\Location\Config\GoogleDriveLocationConfig;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\Config\ObjectStorageLocationConfig;
use Core\Storage\Location\Config\WebDavLocationConfig;
use Core\Storage\Location\LocationProcessor;
use PHPUnit\Framework\TestCase;

/**
 * One destination named the same way for the gallery and for the backups,
 * and placed inside or outside the European Economic Area by the privacy
 * notice's single rule: only a provider whose regions are all inside it
 * stays there.
 */
final class LocationProcessorTest extends TestCase
{
    public function testALocalFolderIsNoSubProcessor(): void
    {
        $this->assertNull(LocationProcessor::nameOf(new LocalLocationConfig('backups')));
    }

    public function testAShareIsNamedByItsHostOnlyNeverByTheAccountPath(): void
    {
        $name = LocationProcessor::nameOf(new WebDavLocationConfig('https://cloud.example.org/remote.php/dav/files/jeanne', 'u'));

        $this->assertSame('Partage WebDAV hébergé par cloud.example.org (localisation selon cet hébergeur)', $name);
    }

    public function testOnlyTheEuropeanObjectStorageProvidersStayInTheEea(): void
    {
        foreach (['hetzner', 'scaleway', 'ovhcloud'] as $provider) {
            $this->assertFalse(LocationProcessor::transfersOutsideEea(self::bucket($provider)), $provider);
        }
        foreach (['cloudflare_r2', 'minio-maison'] as $provider) {
            $this->assertTrue(LocationProcessor::transfersOutsideEea(self::bucket($provider)), $provider);
        }
        $this->assertTrue(LocationProcessor::transfersOutsideEea(new WebDavLocationConfig('https://dav.example', 'u')));
        $this->assertTrue(LocationProcessor::transfersOutsideEea(
            new GoogleDriveLocationConfig('client-1', 'dossier-1', '2026-01-01T00:00:00+00:00')
        ));
    }

    private static function bucket(string $provider): ObjectStorageLocationConfig
    {
        return new ObjectStorageLocationConfig('https://s3.example.test', 'weur', 'b', 'ak', $provider);
    }
}
