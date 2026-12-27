<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\BackupPresence;
use Core\Maintenance\Restore\UploadedBackup;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;

/**
 * What an uploaded archive is, read from its dump (issue #2139). The
 * round trip through a real database is
 * `Tests\Core\Maintenance\Task\RestoreBackupRoundTripTest`; this is the
 * reading itself, every form the site's dumps write a value in.
 */
final class UploadedBackupTest extends TestCase
{
    private string $directory = '';

    private EncryptionService $here;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/uploaded_backup_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->here = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    public function testADumpOfTheConfigurationAloneIsAConfiguration(): void
    {
        $backup = $this->dump(
            $this->header() . $this->accountsTable()
            . "INSERT INTO `settings` VALUES (1,NULL,'site_name','Unité');\n"
            . "INSERT INTO `module_registry` VALUES ('news',1);\n",
            false
        );

        $this->assertTrue($backup->isConfiguration());
        $this->assertNull($backup->refusal($this->here));
    }

    /** The structure of every table is in it: only rows count. */
    public function testRowsOfAnyOtherTableMakeItSomethingElse(): void
    {
        $backup = $this->dump(
            "INSERT INTO `settings` VALUES (1,NULL,'site_name','Unité');\n"
            . "INSERT INTO `members` VALUES (1,'DESK');\n",
            false
        );

        $this->assertFalse($backup->isConfiguration());
    }

    public function testADumpWithoutAnySettingIsNoConfiguration(): void
    {
        $this->assertFalse($this->dump("SELECT 1;\n", false)->isConfiguration());
    }

    public function testADumpWithNothingBesideItIsAnExport(): void
    {
        $backup = $this->dump($this->accountsTable() . $this->accountRow($this->here), false);

        $this->assertSame(['export_only', BackupPresence::EXPORT_REFUSAL], $backup->refusal($this->here));
    }

    public function testAFullArchiveWhoseAddressReadsHereIsRestored(): void
    {
        $backup = $this->dump($this->header() . $this->accountsTable() . $this->accountRow($this->here), true);

        $this->assertNull($backup->refusal($this->here));
    }

    public function testAFullArchiveOfAnotherInstallationIsRefused(): void
    {
        $elsewhere = new EncryptionService(str_repeat('c', 32), str_repeat('d', 32));
        $backup = $this->dump($this->accountsTable() . $this->accountRow($elsewhere), true);

        $this->assertSame(['foreign', UploadedBackup::FOREIGN_REFUSAL], $backup->refusal($this->here));
        $this->assertStringContainsString('sauvegarde portable', UploadedBackup::FOREIGN_REFUSAL);
    }

    public function testAFullArchiveWithoutAnyAccountIsRefused(): void
    {
        $backup = $this->dump($this->accountsTable() . "INSERT INTO `members` VALUES (1,'DESK');\n", true);

        $this->assertSame(['no_account', UploadedBackup::NO_ACCOUNT_REFUSAL], $backup->refusal($this->here));
    }

    /**
     * The address is found by its column, whatever comes before it: quoted
     * strings holding a comma, a closing parenthesis, an escaped quote.
     */
    public function testTheAddressIsReadAtItsColumnPastQuotedValues(): void
    {
        $create = "CREATE TABLE `user_accounts` (\n  `id` int NOT NULL,\n  `note` varchar(50) DEFAULT NULL,\n"
            . "  `other` varchar(50) DEFAULT NULL,\n  `email_encrypted` blob NOT NULL,\n  PRIMARY KEY (`id`),\n"
            . "  KEY `idx_note` (`note`)\n) ENGINE=InnoDB;\n";
        $address = bin2hex($this->here->encrypt('admin@example.com', 'user_accounts.email'));
        $backup = $this->dump(
            $create . "INSERT INTO `user_accounts` VALUES (1,'a,b) \\'c''d',NULL,0x" . $address . "),(2,'x',NULL,0x00);\n",
            true
        );

        $this->assertNull($backup->refusal($this->here));
    }

    /** With a column list, the list says where the address is. */
    public function testAColumnListOutranksTheTable(): void
    {
        $address = bin2hex($this->here->encrypt('admin@example.com', 'user_accounts.email'));
        $backup = $this->dump(
            $this->accountsTable()
            . "INSERT INTO `user_accounts` (`email_encrypted`, `id`) VALUES (0x" . $address . ",1);\n",
            true
        );

        $this->assertNull($backup->refusal($this->here));
    }

    /** An address written as a string literal is unescaped before it is decrypted. */
    public function testAnAddressWrittenAsAStringIsUnescaped(): void
    {
        $raw = $this->here->encrypt('admin@example.com', 'user_accounts.email');
        $literal = strtr($raw, ['\\' => '\\\\', "'" => "\\'", "\0" => '\\0', "\n" => '\\n', "\r" => '\\r']);
        $backup = $this->dump(
            $this->accountsTable() . "INSERT INTO `user_accounts` VALUES (1,'" . $literal . "');\n",
            true
        );

        $this->assertNull($backup->refusal($this->here));
    }

    /** A row the parser cannot read to its end proves nothing: refused, never guessed. */
    public function testARowThatDoesNotEndIsRefused(): void
    {
        $backup = $this->dump($this->accountsTable() . "INSERT INTO `user_accounts` VALUES (1,0x00;\n", true);

        $this->assertSame('foreign', $backup->refusal($this->here)[0] ?? null);
    }

    public function testANullAddressIsRefused(): void
    {
        $backup = $this->dump($this->accountsTable() . "INSERT INTO `user_accounts` VALUES (1,NULL);\n", true);

        $this->assertSame('foreign', $backup->refusal($this->here)[0] ?? null);
    }

    /** What the archive holds beside the dump is read from its entries. */
    public function testTheSitesFilesBesideTheDumpMakeItAFullArchive(): void
    {
        $dump = $this->directory . '/database.sql';
        file_put_contents($dump, $this->accountsTable() . $this->accountRow($this->here));

        $withFiles = $this->zip(['database.sql' => 'x', 'public/' => null, 'public/index.php' => '<?php']);
        $alone = $this->zip(['database.sql' => 'x', 'public/' => null]);

        $this->assertNull(UploadedBackup::inspect($withFiles, $dump)->refusal($this->here));
        $this->assertSame('export_only', UploadedBackup::inspect($alone, $dump)->refusal($this->here)[0] ?? null);
    }

    private function dump(string $sql, bool $holdsFiles): UploadedBackup
    {
        $path = $this->directory . '/dump_' . bin2hex(random_bytes(4)) . '.sql';
        file_put_contents($path, $sql);

        return UploadedBackup::fromDump($path, $holdsFiles);
    }

    /**
     * @param array<string, string|null> $entries a null content is a directory
     */
    private function zip(array $entries): string
    {
        $path = $this->directory . '/archive_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($entries as $name => $contents) {
            $contents === null ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }

    /** The comment block the site's dumps start with, before the first statement. */
    private function header(): string
    {
        return "-- mysqldump-php https://github.com/ifsnop/mysqldump-php\n--\n\n"
            . "/*!40101 SET NAMES utf8 */;\n";
    }

    private function accountsTable(): string
    {
        return "--\n-- Table structure for table `user_accounts`\n--\n\n"
            . "DROP TABLE IF EXISTS `user_accounts`;\n"
            . "CREATE TABLE `user_accounts` (\n  `id` int NOT NULL,\n  `email_encrypted` blob NOT NULL,\n"
            . "  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n";
    }

    private function accountRow(EncryptionService $encryption): string
    {
        return 'INSERT INTO `user_accounts` VALUES (1,0x'
            . bin2hex($encryption->encrypt('admin@example.com', 'user_accounts.email')) . ");\n";
    }
}
