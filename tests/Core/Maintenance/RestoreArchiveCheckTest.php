<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\BackupException;
use Core\Maintenance\Portable\PortableKeys;
use Core\Maintenance\Portable\PortableManifest;
use Core\Maintenance\RestoreArchiveCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\PortableHints;
use Tests\Support\ZipTampering;

/**
 * The read-only check a restore form runs before anything is queued
 * (issue #753). Each refusal names its case — not a backup, no password,
 * wrong password — because each calls for something different.
 */
final class RestoreArchiveCheckTest extends TestCase
{
    private const PASSWORD = 'mot-de-passe-de-l-archive';
    private const PASSPHRASE = 'quatre mots parfaitement ordinaires';

    /** @var string[] */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
    }

    public function testAnEncryptedBackupOpensWithItsPassword(): void
    {
        $this->expectNotToPerformAssertions();

        RestoreArchiveCheck::assertUploadOpens($this->ordinaryArchive(self::PASSWORD), self::PASSWORD);
    }

    public function testAnEncryptedBackupWithTheWrongPasswordIsSaidToBeTheWrongPassword(): void
    {
        $this->assertRefused(
            RestoreArchiveCheck::WRONG_PASSWORD,
            fn() => RestoreArchiveCheck::assertUploadOpens($this->ordinaryArchive(self::PASSWORD), 'autre chose')
        );
    }

    public function testAnEncryptedBackupWithoutAPasswordAsksForOne(): void
    {
        $this->assertRefused(
            'Cette sauvegarde est protégée par un mot de passe : saisissez-le.',
            fn() => RestoreArchiveCheck::assertUploadOpens($this->ordinaryArchive(self::PASSWORD), null)
        );
    }

    public function testABackupInClearOpensWhateverWasTyped(): void
    {
        $this->expectNotToPerformAssertions();

        RestoreArchiveCheck::assertUploadOpens($this->ordinaryArchive(null), 'tapé pour rien');
    }

    /** Not « mot de passe incorrect ? »: no password could have helped. */
    public function testAZipWithoutADatabaseIsNotABackupRatherThanAWrongPassword(): void
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('photo.jpg', 'des octets');
        $zip->close();

        $this->assertRefused(
            'Ce fichier n\'est pas une sauvegarde du site : il ne contient pas de base de données (database.sql).',
            fn() => RestoreArchiveCheck::assertUploadOpens($path, self::PASSWORD)
        );
    }

    public function testAFileThatIsNotAZipIsUnreadable(): void
    {
        $path = $this->tempPath();
        file_put_contents($path, 'PK pas vraiment une archive');

        $this->assertRefused(
            'Ce fichier n\'est pas une archive de sauvegarde lisible.',
            fn() => RestoreArchiveCheck::assertUploadOpens($path, self::PASSWORD)
        );
    }

    public function testAPortableArchiveOpensWithItsPassphrase(): void
    {
        $this->expectNotToPerformAssertions();

        RestoreArchiveCheck::assertUploadOpens($this->portableArchive(), self::PASSPHRASE);
    }

    public function testAPortableArchiveWithTheWrongPassphraseIsRefused(): void
    {
        $this->assertRefused(
            'La phrase de passe ne correspond pas à cette archive, ou l\'archive est endommagée.',
            fn() => RestoreArchiveCheck::assertUploadOpens($this->portableArchive(), 'une autre phrase')
        );
    }

    /**
     * PR #1642 review: a portable archive of an older format is still a
     * portable archive. Routed as one, it is refused saying why — never
     * taken for an ordinary backup and answered with a wrong password.
     */
    public function testAPortableArchiveOfFormatThreeIsRefusedSayingWhy(): void
    {
        $this->assertRefused(
            PortableManifest::REFUSED_WITHOUT_SEALED_MANIFEST,
            fn() => RestoreArchiveCheck::assertUploadOpens(
                $this->portableArchive(PortableManifest::FORMAT_VERSION_WITHOUT_SEALED_MANIFEST),
                self::PASSPHRASE
            )
        );
    }

    public function testAPortableArchiveWithoutAPassphraseAsksForIt(): void
    {
        $this->assertRefused(
            'Une sauvegarde portable ne se restaure qu\'avec sa phrase de passe.',
            fn() => RestoreArchiveCheck::assertUploadOpens($this->portableArchive(), null)
        );
    }

    /**
     * A full backup of this server from before IT-03: the smallest of its
     * encrypted members proves the password, the gallery is never read.
     */
    public function testAServerArchiveWhosePasswordWasNeverKeptIsCheckedAgainstWhatWasTyped(): void
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach (['storage/gallery/grande.jpg' => str_repeat('x', 200000), 'storage/config/petit.txt' => 'x'] as $name => $bytes) {
            $zip->addFromString($name, $bytes);
            $zip->setEncryptionName($name, \ZipArchive::EM_AES_256, self::PASSWORD);
        }
        $zip->close();

        RestoreArchiveCheck::assertServerArchiveOpens($path, self::PASSWORD);
        $this->assertRefused(
            RestoreArchiveCheck::WRONG_PASSWORD,
            fn() => RestoreArchiveCheck::assertServerArchiveOpens($path, 'autre chose')
        );
        $this->assertRefused(
            'Cette sauvegarde est protégée par un mot de passe : saisissez-le.',
            fn() => RestoreArchiveCheck::assertServerArchiveOpens($path, null)
        );
    }

    /**
     * ZIP AES proves a password on two bytes: `essai-37360` passes them for
     * the member of this archive (encrypted with PASSWORD, its salt frozen
     * here), and only its authentication code tells it apart (issue #1924).
     */
    public function testAWrongPasswordThatPassesTheTwoByteProofIsStillRefused(): void
    {
        $path = $this->tempPath();
        file_put_contents($path, (string) base64_decode(
            'UEsDBDMAAQBjAAKhll0AAAAAHQAAAAEAAAAYAAsAc3RvcmFnZS9jb25maWcvcGV0aXQudHh0AZkH'
            . 'AAIAQUUDAAC7Rj0ZI6ceeYYk77qRufTTz1Z0FMQX9VMQnhu9RlBLAQI/AzMAAQBjAAKhll0AAAAA'
            . 'HQAAAAEAAAAYAAsAAAAAAAAAAAC2gQAAAABzdG9yYWdlL2NvbmZpZy9wZXRpdC50eHQBmQcAAgBB'
            . 'RQMAAFBLBQYAAAAAAQABAFEAAABeAAAAAAA='
        ));
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $zip->setPassword('essai-37360');
        $stream = $zip->getStream('storage/config/petit.txt');
        $this->assertIsResource($stream, 'the fixture no longer passes the two-byte proof');
        fclose($stream);
        $zip->close();

        RestoreArchiveCheck::assertServerArchiveOpens($path, self::PASSWORD);
        $this->assertRefused(
            RestoreArchiveCheck::WRONG_PASSWORD,
            fn() => RestoreArchiveCheck::assertServerArchiveOpens($path, 'essai-37360')
        );
    }

    /**
     * The older ZipCrypto proves a password on ONE byte and seals nothing:
     * only the checksum of the decompressed bytes tells a wrong one apart.
     */
    public function testAWrongZipCryptoPasswordThatPassesTheOneByteProofIsStillRefused(): void
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('database.sql', str_repeat("INSERT INTO t VALUES (1);\n", 2000));
        $this->assertTrue($zip->setEncryptionName('database.sql', \ZipArchive::EM_TRAD_PKWARE, self::PASSWORD));
        $zip->close();

        // The header is random at each sealing: about one try in 256 passes it.
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $wrong = null;
        for ($i = 0; $i < 20000 && $wrong === null; $i++) {
            $zip->setPassword('essai-' . $i);
            $stream = @$zip->getStream('database.sql');
            if ($stream !== false) {
                fclose($stream);
                $wrong = 'essai-' . $i;
            }
        }
        $zip->close();
        $this->assertNotNull($wrong);

        RestoreArchiveCheck::assertUploadOpens($path, self::PASSWORD);
        $this->assertRefused(
            RestoreArchiveCheck::WRONG_PASSWORD,
            fn() => RestoreArchiveCheck::assertUploadOpens($path, $wrong)
        );
    }

    /** The code that does not match the bytes is found at the end of the member, not before. */
    public function testAnEncryptedDatabaseAlteredAfterItsSealingIsRefused(): void
    {
        $path = $this->ordinaryArchive(self::PASSWORD);
        ZipTampering::flipLastByteOfFirstMember($path);

        $this->assertRefused(
            RestoreArchiveCheck::WRONG_PASSWORD,
            fn() => RestoreArchiveCheck::assertUploadOpens($path, self::PASSWORD)
        );
    }

    public function testAClearDatabaseWhoseChecksumIsWrongIsRefused(): void
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('database.sql', 'SELECT 1;');
        $zip->setCompressionName('database.sql', \ZipArchive::CM_STORE);
        $zip->close();
        ZipTampering::flipLastByteOfFirstMember($path);

        $this->assertRefused(
            'Cette archive de sauvegarde est endommagée.',
            fn() => RestoreArchiveCheck::assertUploadOpens($path, null)
        );
    }

    /** One that cannot be read is the handler's to explain. */
    public function testAServerArchiveThatIsMissingIsLeftToTheHandler(): void
    {
        $this->expectNotToPerformAssertions();

        RestoreArchiveCheck::assertServerArchiveOpens(sys_get_temp_dir() . '/absente_' . bin2hex(random_bytes(4)) . '.zip', null);
    }

    private function assertRefused(string $message, callable $check): void
    {
        try {
            $check();
            $this->fail('The archive was accepted.');
        } catch (BackupException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function ordinaryArchive(?string $password): string
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('database.sql', str_repeat("INSERT INTO t VALUES (1);\n", 20000));
        if ($password !== null) {
            $zip->setEncryptionName('database.sql', \ZipArchive::EM_AES_256, $password);
        }
        $zip->close();

        return $path;
    }

    /** What PortableArchive::open() reads: the header in clear and the encrypted manifest. */
    private function portableArchive(int $formatVersion = PortableManifest::FORMAT_VERSION): string
    {
        $path = $this->tempPath();
        $derivation = PortableKeys::newDerivation();
        $keys = PortableKeys::derive(self::PASSPHRASE, $derivation);
        $password = $keys->archivePassword();

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString(PortableManifest::MEMBER, \Core\Maintenance\Portable\SecretEnvelope::seal(
            (string) json_encode([
                'format' => PortableManifest::FORMAT,
                'format_version' => PortableManifest::FORMAT_VERSION,
                'scoutmagic_version' => '2.4.1',
            ]),
            $keys->envelopeKey()
        ));
        $zip->setEncryptionName(PortableManifest::MEMBER, \ZipArchive::EM_AES_256, $password);
        $comment = PortableKeys::comment($derivation, PortableHints::sample('2.4.1'));
        if ($formatVersion !== PortableManifest::FORMAT_VERSION) {
            // An older release's header: the same document, its own version.
            $header = (array) json_decode($comment, true);
            $header['format_version'] = $formatVersion;
            $comment = (string) json_encode($header);
        }
        $zip->addFromString('database.sql', '-- un dump');
        $zip->setArchiveComment($comment);
        $zip->close();

        return $path;
    }

    private function tempPath(): string
    {
        $path = sys_get_temp_dir() . '/restore_check_' . bin2hex(random_bytes(8)) . '.zip';
        $this->paths[] = $path;

        return $path;
    }
}
