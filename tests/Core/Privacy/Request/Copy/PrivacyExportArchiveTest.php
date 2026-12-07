<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request\Copy;

use Core\Privacy\ModulePersonalData;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataReport;
use Core\Privacy\PersonalFile;
use Core\Privacy\Request\Copy\PrivacyExportArchive;
use Core\Privacy\Request\Copy\PrivacyExportBuildException;
use Core\Privacy\Request\Copy\PrivacyExportReview;
use Core\Privacy\Request\Copy\ReviewedCopy;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;

/**
 * The encrypted ZIP of a copy of somebody's data (chantier RGPD, IT-11):
 * every entry AES-256 or no archive at all, entry names the site's own,
 * what was masked or discarded absent from the bytes, attachments read
 * only from inside the storage root, and names that never reach the file
 * system unless they have the archive's exact shape.
 */
final class PrivacyExportArchiveTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery-staple-42';

    private string $storage;

    private EncryptionService $encryption;

    protected function setUp(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt: the refusal is tested below with a probe.');
        }
        $this->storage = sys_get_temp_dir() . '/privacy-export-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/members', 0777, true);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    protected function tearDown(): void
    {
        if (isset($this->storage)) {
            exec('rm -rf ' . escapeshellarg($this->storage));
        }
    }

    public function testEveryEntryIsAes256AndOpensOnlyWithThePassword(): void
    {
        $name = $this->archive()->write($this->copy(), self::meta(), self::PASSWORD);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}\.zip$/', $name);
        $path = $this->archive()->pathOf($name);
        $this->assertNotNull($path);
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($path))), -4));
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $this->assertIsArray($stat);
            $this->assertSame(\ZipArchive::EM_AES_256, $stat['encryption_method'], $stat['name'] . ' is not encrypted.');
            $names[] = $stat['name'];
        }
        $this->assertSame(['copie-des-donnees.html', 'donnees.json', 'pieces/001.pdf', 'pieces/002.jpg'], $names);
        $this->assertFalse($zip->getFromName('donnees.json'), 'Unreadable without the password.');
        $zip->setPassword(self::PASSWORD);
        $json = json_decode((string) $zip->getFromName('donnees.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Léa Dupont', $json['personne_concernee']);
        $this->assertSame('pieces/001.pdf', $json['modules'][0]['fichiers'][0]['fichier']);
        $this->assertSame('%PDF chiffré', $zip->getFromName('pieces/001.pdf'), 'An encrypted attachment is decrypted into the archive.');
        $this->assertSame('jpeg en clair', $zip->getFromName('pieces/002.jpg'));
        $html = (string) $zip->getFromName('copie-des-donnees.html');
        $this->assertStringContainsString('&lt;script&gt;', $html, 'Every value escaped.');
        $this->assertStringNotContainsString('<script>', $html);
        $zip->close();
    }

    public function testNoPartOfTheArchiveIsReadableInClearOnTheDisk(): void
    {
        $name = $this->archive()->write($this->copy(), self::meta(), self::PASSWORD);

        $bytes = (string) file_get_contents((string) $this->archive()->pathOf($name));
        foreach (['Léa', 'Allergique', 'jpeg en clair', '%PDF'] as $word) {
            $this->assertStringNotContainsString($word, $bytes);
        }
        $this->assertSame([$name], array_values(array_diff((array) scandir($this->archive()->directory()), ['.', '..'])));
    }

    public function testWhatWasMaskedOrDiscardedIsAbsentFromTheArchive(): void
    {
        $report = $this->report();
        $copy = PrivacyExportReview::fromForm(['discard_file' => ['0.1'], 'masks' => 'Paul'], $report)->apply($report);

        $name = $this->archive()->write($copy, self::meta(), self::PASSWORD);

        $zip = new \ZipArchive();
        $zip->open((string) $this->archive()->pathOf($name));
        $zip->setPassword(self::PASSWORD);
        $everything = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $everything .= $zip->getFromIndex($i);
        }
        $this->assertSame(3, $zip->numFiles, 'The discarded photo is not in the archive.');
        $zip->close();
        $this->assertStringNotContainsString('Paul', $everything);
        $this->assertStringNotContainsString('jpeg en clair', $everything);
        $this->assertStringContainsString(PrivacyExportReview::MASK, $everything);
        $this->assertStringContainsString('article 15.4', $everything, 'The document says something was withheld.');
    }

    public function testAHostThatCannotEncryptGetsNoArchiveAtAll(): void
    {
        $archive = new PrivacyExportArchive($this->storage, $this->encryption, static fn (): bool => false);

        $this->assertFalse($archive->encryptionSupported());
        try {
            $archive->write($this->copy(), self::meta(), self::PASSWORD);
            self::fail('An archive was written without encryption.');
        } catch (PrivacyExportBuildException $e) {
            $this->assertSame('encryption_unavailable', $e->failure);
        }
        $this->assertFalse(is_dir($archive->directory()) && count((array) scandir($archive->directory())) > 2);
    }

    public function testAnAttachmentOutsideTheStorageRootOrUnreadableIsSaidSoAndNotRead(): void
    {
        $outside = sys_get_temp_dir() . '/privacy-outside-' . bin2hex(random_bytes(4));
        file_put_contents($outside, 'secret du serveur');
        symlink($outside, $this->storage . '/members/lien.pdf');
        file_put_contents($this->storage . '/members/abime.pdf', 'pas un chiffré');
        $copy = new ReviewedCopy([[
            'module' => 'Cœur du site',
            'blocks' => [],
            'files' => [
                ['label' => '../../etc/passwd', 'file' => new PersonalFile('../../etc/passwd', 'members/lien.pdf', false, 'application/pdf')],
                ['label' => 'Abîmé', 'file' => new PersonalFile('Abîmé', 'members/abime.pdf', true, 'application/pdf')],
                ['label' => 'Disparu', 'file' => new PersonalFile('Disparu', 'members/absent.pdf', false, 'application/pdf')],
            ],
        ]], [], false);

        try {
            $name = $this->archive()->write($copy, self::meta(), self::PASSWORD);
        } finally {
            @unlink($outside);
        }

        $zip = new \ZipArchive();
        $zip->open((string) $this->archive()->pathOf($name));
        $this->assertSame(2, $zip->numFiles, 'The document and the data, no attachment.');
        $zip->setPassword(self::PASSWORD);
        $html = (string) $zip->getFromName('copie-des-donnees.html');
        $zip->close();
        $this->assertSame(3, substr_count($html, 'n\'a pas pu être lu'));
        $this->assertStringNotContainsString('secret du serveur', $html);
    }

    public function testOnlyANameOfTheArchivesExactShapeReachesTheFileSystem(): void
    {
        $archive = $this->archive();
        $name = $archive->write($this->copy(), self::meta(), self::PASSWORD);
        file_put_contents($this->storage . '/members/x.zip', 'x');

        foreach (['../members/x.zip', '..%2Fmembers%2Fx.zip', 'X' . substr($name, 1), $name . '/', '', null, str_replace('.zip', '.sending', $name)] as $forged) {
            $this->assertNull($archive->pathOf($forged), var_export($forged, true) . ' reached the file system.');
        }
        $archive->delete('../members/x.zip');
        $this->assertFileExists($this->storage . '/members/x.zip');
    }

    public function testTakingAnArchiveForSendingMovesItSoItsNameNoLongerAnswers(): void
    {
        $archive = $this->archive();
        $name = $archive->write($this->copy(), self::meta(), self::PASSWORD);

        $sending = $archive->takeForSending($name);

        $this->assertNotNull($sending);
        $this->assertStringEndsWith('.sending', $sending);
        $this->assertFileExists($sending);
        $this->assertNull($archive->pathOf($name));
        $this->assertNull($archive->takeForSending($name), 'A second download finds nothing.');
    }

    public function testTheSweepDeletesOldFilesNoCopyNamesAndKeepsTheOthers(): void
    {
        $archive = $this->archive();
        $live = $archive->write($this->copy(), self::meta(), self::PASSWORD);
        $orphan = $archive->write($this->copy(), self::meta(), self::PASSWORD);
        $young = $archive->write($this->copy(), self::meta(), self::PASSWORD);
        $old = time() - PrivacyExportArchive::SWEEP_AFTER_SECONDS - 10;
        touch($archive->directory() . '/' . $live, $old);
        touch($archive->directory() . '/' . $orphan, $old);
        file_put_contents($archive->directory() . '/abandoned.sending', 'x');
        touch($archive->directory() . '/abandoned.sending', $old);

        $deleted = $archive->sweep([$live], new \DateTimeImmutable());

        $this->assertSame(2, $deleted);
        $this->assertNotNull($archive->pathOf($live));
        $this->assertNotNull($archive->pathOf($young), 'A file being written or streamed is left alone.');
        $this->assertNull($archive->pathOf($orphan));
        $this->assertFileDoesNotExist($archive->directory() . '/abandoned.sending');
    }

    private function archive(): PrivacyExportArchive
    {
        return new PrivacyExportArchive($this->storage, $this->encryption);
    }

    private function report(): PersonalDataReport
    {
        file_put_contents($this->storage . '/members/doc.enc', $this->encryption->encrypt('%PDF chiffré', 'file_storage'));
        file_put_contents($this->storage . '/members/photo.jpg', 'jpeg en clair');

        return new PersonalDataReport([
            new ModulePersonalData('core', 'Cœur du site', new PersonalDataExport([
                new PersonalDataBlock('Notes internes du staff', [['Note' => 'Allergique, vu avec Paul <script>alert(1)</script>']]),
            ], [
                new PersonalFile('Attestation', 'members/doc.enc', true, 'application/pdf'),
                new PersonalFile('Photo « ../../x »', 'members/photo.jpg', false, 'image/jpeg'),
            ])),
        ], []);
    }

    private function copy(): ReviewedCopy
    {
        return PrivacyExportReview::none()->apply($this->report());
    }

    /** @return array{unit: string, subject: string, received_on: \DateTimeImmutable, prepared_at: \DateTimeImmutable} */
    private static function meta(): array
    {
        return [
            'unit' => 'Unité test',
            'subject' => 'Léa Dupont',
            'received_on' => new \DateTimeImmutable('2026-10-01'),
            'prepared_at' => new \DateTimeImmutable('2026-10-05'),
        ];
    }
}
