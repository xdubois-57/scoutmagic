<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\StoredCredentialDestination;
use Core\Storage\Location\Config\GoogleDriveLocationConfig;
use Core\Storage\Location\Config\ObjectStorageLocationConfig;
use Core\Storage\Location\Config\WebDavLocationConfig;
use Core\Storage\Location\StorageLocationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1542: where a stored password may go when its field is left blank.
 */
final class StoredCredentialDestinationTest extends TestCase
{
    public function testAHostIsTheSameWhateverItsCaseOrSurroundingSpaces(): void
    {
        $this->assertTrue(StoredCredentialDestination::sameHost('imap.exemple.be', ' IMAP.Exemple.be '));
        $this->assertFalse(StoredCredentialDestination::sameHost('imap.exemple.be', 'imap.exemple.be.evil.test'));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function origins(): iterable
    {
        yield 'another folder of the same server' => ['https://dav.be/a', 'https://DAV.be/b/c', true];
        yield 'the default port spelt out' => ['https://dav.be/a', 'https://dav.be:443/a', true];
        yield 'another host' => ['https://dav.be/a', 'https://dav.evil.test/a', false];
        yield 'another port' => ['https://dav.be/a', 'https://dav.be:8443/a', false];
        yield 'another scheme' => ['https://dav.be/a', 'http://dav.be/a', false];
        yield 'credentials smuggled in the authority' => ['https://dav.be/a', 'https://dav.be@evil.test/a', false];
        yield 'no host at all' => ['', '', false];
    }

    #[DataProvider('origins')]
    public function testAnOriginIsSchemeHostAndPort(string $stored, string $submitted, bool $same): void
    {
        $this->assertSame($same, StoredCredentialDestination::sameOrigin($stored, $submitted));
    }

    public function testAnObjectStorageSecretBelongsToItsEndpointAndItsKey(): void
    {
        $stored = new ObjectStorageLocationConfig('https://s3.be', 'eu', 'photos', 'AK');

        $this->assertTrue(StorageLocationService::sameCredentialDestination(
            $stored,
            new ObjectStorageLocationConfig('https://s3.be', 'us', 'autre-bucket', 'AK')
        ));
        $this->assertFalse(StorageLocationService::sameCredentialDestination(
            $stored,
            new ObjectStorageLocationConfig('https://s3.evil.test', 'eu', 'photos', 'AK')
        ));
        $this->assertFalse(StorageLocationService::sameCredentialDestination(
            $stored,
            new ObjectStorageLocationConfig('https://s3.be', 'eu', 'photos', 'AUTRE')
        ));
    }

    public function testAWebDavPasswordBelongsToItsServerAndItsUser(): void
    {
        $stored = new WebDavLocationConfig('https://dav.be/files/unite', 'unite');

        $this->assertTrue(StorageLocationService::sameCredentialDestination(
            $stored,
            new WebDavLocationConfig('https://dav.be/files/unite/autre', 'unite')
        ));
        $this->assertFalse(StorageLocationService::sameCredentialDestination(
            $stored,
            new WebDavLocationConfig('https://dav.be/files/unite', 'autre')
        ));
    }

    public function testADriveSecretBelongsToItsClientAndADisconnectionSendsNothing(): void
    {
        $stored = new GoogleDriveLocationConfig('client-1');

        $this->assertTrue(StorageLocationService::sameCredentialDestination(
            $stored,
            new GoogleDriveLocationConfig('client-1')
        ));
        $this->assertTrue(StorageLocationService::sameCredentialDestination($stored, new GoogleDriveLocationConfig()));
        $this->assertFalse(StorageLocationService::sameCredentialDestination(
            $stored,
            new GoogleDriveLocationConfig('client-2')
        ));
    }
}
