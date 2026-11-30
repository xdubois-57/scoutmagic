<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance\Portable;

use Core\Maintenance\BackupException;
use Core\Maintenance\BackupService;
use Core\Maintenance\Portable\PortableArchive;
use Core\Maintenance\Portable\PortableKeys;
use Core\Maintenance\Portable\PortableManifest;
use PHPUnit\Framework\TestCase;
use Tests\Support\PortableHints;

/**
 * The refusals that need no database, kept where no database can silence
 * them.
 *
 * **This class exists because of what its sibling cannot promise.**
 * `PortableArchiveTest` builds its archives through `BackupService`, which
 * needs a real server for the dump inside them, so every one of its cases
 * skips when none answers — including the ones about nothing but the
 * archive's own header. On a machine without MySQL the refusals this
 * feature exists for were green and untested, which is worse than absent:
 * a skipped test reads as a passing one at a glance.
 *
 * So the cases here are the ones whose subject is the FORMAT — the version
 * rule, the format version, a damaged member — and the archives are built
 * with `ZipArchive` and `PortableKeys` directly. That is a hand-built
 * fixture, which the sibling class deliberately refuses; the difference is
 * what each is for. Its subject is what the writer produces, so a
 * second-hand fixture would prove nothing about the writer. This one's
 * subject is what the READER refuses, and a reader that refuses a hostile
 * or malformed file must not need a well-formed one to be refusing it.
 */
final class PortableArchiveRefusalTest extends TestCase
{
    private const PASSPHRASE = 'quatre mots parfaitement ordinaires';
    private const ARCHIVE_VERSION = '2.4.1';

    /** @var string[] */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * **The version rule, and its deliberate asymmetry.**
     *
     * Onto the same version, or a newer one, a restore is ordinary: the
     * dump is older than the code and `MigrationRunner` brings it forward,
     * exactly as after an update. Onto an OLDER installation there is no
     * such mechanism, and the damage would not announce itself — it would
     * surface one page at a time.
     */
    public function testItRefusesToRestoreOntoAnOlderScoutMagic(): void
    {
        $archive = $this->open();

        try {
            $archive->assertRestorableOnto('2.4.0');
            $this->fail('An archive from a newer ScoutMagic was accepted onto an older one.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('plus récente', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    public function testTheSameOrANewerInstallationAcceptsIt(): void
    {
        $archive = $this->open();

        $archive->assertRestorableOnto(self::ARCHIVE_VERSION);
        $archive->assertRestorableOnto('2.5.0');
        $archive->assertRestorableOnto('10.0.0');

        // Reached at all, so none of the three threw.
        $this->assertSame(self::ARCHIVE_VERSION, $archive->version());
        $archive->close();
    }

    /**
     * A development build is not ordered against a release, in either
     * direction — see `assertRestorableOnto()` for why abstaining beats
     * inventing an order out of `version_compare()`'s ranking of "dev".
     */
    public function testADevelopmentBuildIsNotOrderedAgainstAnything(): void
    {
        $archive = $this->open();

        $archive->assertRestorableOnto('dev-a1b2c3d');
        $archive->assertRestorableOnto('0.0.0');

        // Reached at all, so neither threw.
        $this->assertSame(self::ARCHIVE_VERSION, $archive->version());
        $archive->close();
    }

    public function testAWrongPassphraseIsRefusedAsAWrongPassphrase(): void
    {
        $path = $this->buildArchive();

        try {
            PortableArchive::open($path, 'une phrase tout à fait différente');
            $this->fail('A wrong passphrase opened the archive.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('phrase de passe', $e->getMessage());
        }
    }

    public function testAZipWithoutOurHeaderIsRefusedBeforeThePassphraseMatters(): void
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE) === true);
        $zip->addFromString('readme.txt', 'just a zip');
        $zip->close();

        try {
            PortableArchive::open($path, self::PASSPHRASE);
            $this->fail('A foreign zip was accepted as a portable archive.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('en-tête', $e->getMessage());
            $this->assertStringNotContainsString('phrase de passe', $e->getMessage());
        }
    }

    /**
     * A format version this code does not know is refused rather than
     * guessed at — the reason the number is in the manifest from the very
     * first archive ever written.
     */
    public function testAFormatVersionFromTheFutureIsRefused(): void
    {
        $path = $this->buildArchive(['format_version' => PortableManifest::FORMAT_VERSION + 1]);

        try {
            PortableArchive::open($path, self::PASSPHRASE);
            $this->fail('An archive in an unknown format version was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('format', $e->getMessage());
        }
    }

    /**
     * #719: the clear comment chooses the release a bootstrap installs,
     * and anyone holding the file can edit it. The encrypted manifest is
     * what counts, so a comment announcing another version is refused.
     */
    public function testACommentAnnouncingAnotherVersionThanTheManifestIsRefused(): void
    {
        $path = $this->buildArchive(['commentVersion' => '9.9.9']);

        try {
            PortableArchive::open($path, self::PASSPHRASE);
            $this->fail('An archive whose comment contradicts its manifest was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('9.9.9', $e->getMessage());
            $this->assertStringContainsString('modifiée', $e->getMessage());
        }
    }

    /**
     * A member whose bytes do not match the digest the manifest declares.
     *
     * This is the corruption that is otherwise silent: a master key off by
     * one byte restores without complaint and leaves an installation that
     * starts, serves pages, and cannot read a single encrypted column.
     */
    public function testAMemberThatDoesNotMatchItsDigestIsRefused(): void
    {
        $archive = $this->open(['corruptMasterKey' => true]);

        try {
            $archive->verifyDeclaredMembers();
            $this->fail('A member that does not match its declared digest was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('endommagée', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * A file that is not a zip at all — the very first thing this reader
     * touches, and the answer an operator gets when they pick the wrong
     * file in the wizard.
     */
    public function testAFileThatIsNotAZipIsRefusedAsUnreadable(): void
    {
        $path = $this->tempPath();
        file_put_contents($path, 'ceci n\'est pas une archive');

        try {
            PortableArchive::open($path, self::PASSPHRASE);
            $this->fail('A file that is not a zip was opened as an archive.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('lisible', $e->getMessage());
        }
    }

    /**
     * `looksPortable()` is a ROUTING decision, so it answers rather than
     * throws — including about a path that is not there at all.
     */
    public function testLooksPortableAnswersAboutFilesRatherThanThrowing(): void
    {
        $this->assertFalse(PortableArchive::looksPortable($this->tempPath() . '_absent'));
        $this->assertTrue(PortableArchive::looksPortable($this->buildArchive()));
    }

    /**
     * A header of a format this reader refuses is still OUR header (PR
     * #1642 review): routed to the portable path, it is refused there by
     * name rather than taken for an ordinary backup.
     */
    public function testLooksPortableRecognisesAnOlderFormatsHeader(): void
    {
        $path = $this->tempPath();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $this->assertTrue($zip->addFromString('database.sql', '-- un dump'));
        $this->assertTrue($zip->setArchiveComment((string) json_encode([
            'format' => PortableManifest::FORMAT,
            'format_version' => PortableManifest::FORMAT_VERSION_WITHOUT_SEALED_MANIFEST,
        ])));
        $this->assertTrue($zip->close());

        $this->assertTrue(PortableArchive::looksPortable($path));
        $this->assertFalse(\Core\Maintenance\Portable\PortableKeys::isPortableComment('{"format":"autre"}'));
        $this->assertFalse(\Core\Maintenance\Portable\PortableKeys::isPortableComment('pas du JSON'));
    }

    /**
     * A manifest that declares no members at all.
     *
     * The digest check has nothing to check, and "nothing to check"
     * must not read as "everything checked out" — that is the whole
     * distance between a verification and a formality.
     */
    public function testAManifestDeclaringNoMembersIsRefused(): void
    {
        $archive = $this->open(['members' => []]);

        try {
            $archive->verifyDeclaredMembers();
            $this->fail('An archive declaring none of its files was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('ne déclare aucun', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * A member the manifest announces and the archive does not hold —
     * declared ALONGSIDE the real ones, so what is under test is the
     * missing file and not the refusal about undeclared keys.
     */
    public function testADeclaredMemberMissingFromTheArchiveIsRefused(): void
    {
        $archive = $this->open(['extraMembers' => ['secrets/absent.enc' => ['sha256' => str_repeat('0', 64)]]]);

        try {
            $archive->verifyDeclaredMembers();
            $this->fail('An archive missing a file it announces was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('absent', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * An archive with no database in it is refused where the dump is read,
     * not where the files are.
     */
    public function testAnArchiveWithoutADatabaseIsRefused(): void
    {
        $archive = $this->open(['dropDatabase' => true]);

        try {
            $archive->databaseDumpSize();
            $this->fail('An archive with no database was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('base de données', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * And an archive with no sealed keys is refused for what it is: an
     * ordinary full backup, which cannot be carried elsewhere.
     */
    public function testAnArchiveWithoutTheSealedKeysIsRefused(): void
    {
        $archive = $this->open(['dropSecrets' => true]);

        try {
            $archive->unsealSecrets();
            $this->fail('An archive carrying no keys was accepted as a portable one.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('clés de chiffrement', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * A symlink under `storage/` is refused rather than extracted: a later
     * write would follow the link out of the install root.
     */
    public function testASymbolicLinkUnderStorageIsRefused(): void
    {
        $archive = $this->open(['symlink' => true]);

        try {
            $archive->restorableEntries();
            $this->fail('An archive containing a symbolic link was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('lien symbolique', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /** And a path that leaves `storage/` on its way back in. */
    public function testAPathThatClimbsOutOfTheSiteIsRefused(): void
    {
        $archive = $this->open(['traversal' => true]);

        try {
            $archive->restorableEntries();
            $this->fail('An archive naming a path outside the install root was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('chemin non autorisé', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * **The dump is never held in memory, at either step.**
     *
     * `database.sql` is a declared manifest member like the sealed
     * secrets, so `verifyDeclaredMembers()` hashes it on every restore —
     * and it used to do so with `getFromName()`, which expands the whole
     * member into a PHP string. On the shared hosting this feature exists
     * for that is not a hostile case but the ordinary one: a site whose
     * dump is larger than `memory_limit` would die at the verification
     * step, before the ceiling that is supposed to bound it was ever
     * consulted.
     *
     * The peak memory is what matters, so that is what is measured: a
     * dump comfortably larger than the allowance below, verified and read,
     * with the digest still right at the end of it.
     */
    public function testALargeDumpIsHashedAndReadWithoutBeingHeldInMemory(): void
    {
        $dump = str_repeat("INSERT INTO membres VALUES ('x');\n", 200_000);
        $this->assertGreaterThan(6_000_000, strlen($dump));

        $archive = $this->open(['database' => $dump]);

        // The PEAK, not the level: a string that is allocated and freed
        // again leaves the level exactly where it was, which is precisely
        // the failure this is about — the machine still had to hold it.
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $archive->verifyDeclaredMembers();

        $stream = $archive->databaseDumpStream();
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        $peak = memory_get_peak_usage() - $before;

        $this->assertSame(hash('sha256', $dump), hash_final($context));
        $this->assertSame(strlen($dump), $archive->databaseDumpSize());
        $this->assertLessThan(
            strlen($dump) / 2,
            $peak,
            'the dump was materialised: peak memory grows with the size of the site being restored'
        );

        $archive->close();
    }

    /**
     * **Being under `storage/` is not the same as being data.**
     *
     * `storage/temp/twig_cache/` holds compiled templates that the next
     * page render `include`s, so an entry landing there is code that runs
     * on the site that restored it — and this feature's threat model is
     * explicitly an archive handed over by a stranger together with its
     * passphrase. `storage/keys` and `storage/config` are the live
     * encryption material, written deliberately from the sealed members
     * and never extracted as ordinary files.
     *
     * The writer produces none of these, which is why the list is its own
     * (`BackupService::NON_ARCHIVED_STORAGE_SUBDIRS`) rather than a second
     * one written here to keep in step.
     */
    public function testAnEntryInATreeTheWriterNeverProducesIsRefused(): void
    {
        foreach (BackupService::NON_ARCHIVED_STORAGE_SUBDIRS as $subdir) {
            $archive = $this->open(['extraEntry' => 'storage/' . $subdir . '/intrus.php']);

            try {
                $archive->restorableEntries();
                $this->fail('An archive placing a file in storage/' . $subdir . ' was accepted.');
            } catch (BackupException $e) {
                $this->assertStringContainsString('emplacement interdit', $e->getMessage());
            } finally {
                $archive->close();
            }
        }
    }

    /** And the ordinary data trees still go through. */
    public function testTheOrdinaryDataTreesAreStillRestored(): void
    {
        $archive = $this->open(['extraEntry' => 'storage/uploads/comptes.pdf']);

        $entries = $archive->restorableEntries();

        $this->assertContains('storage/uploads/comptes.pdf', $entries);
        $archive->close();
    }

    /**
     * The manifest is the first member this class reads, so its size is
     * checked before the read like every other — otherwise the refusals
     * below would be unreachable on the archive that most needs them.
     */
    public function testAManifestFarLargerThanAManifestIsRefused(): void
    {
        $path = $this->buildArchive(['manifestPadding' => str_repeat('a', 2 * 1024 * 1024)]);

        try {
            PortableArchive::open($path, self::PASSPHRASE);
            $this->fail('An archive whose manifest is megabytes long was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('manifeste', $e->getMessage());
        }
    }

    /**
     * **A different case is the same directory**, on the filesystems the
     * refusal above is protecting.
     *
     * `storage/Temp/twig_cache/intrus.php` passes the `storage/`
     * allow-list, and on Windows or a default macOS volume it lands in
     * `storage/temp/` — where the next page render `include`s it. A guard
     * whose subject is where a file will END UP has to reason about the
     * filesystem's idea of sameness, not PHP's.
     */
    public function testACaseVariantOfAForbiddenTreeIsRefusedToo(): void
    {
        $archive = $this->open(['extraEntry' => 'storage/Temp/twig_cache/intrus.php']);

        try {
            $archive->restorableEntries();
            $this->fail('An archive naming storage/Temp was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('emplacement interdit', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * **A name is judged as the filesystem reads it** (issue #1103).
     *
     * The forbidden-tree refusal above compares text prefixes, and
     * `storage/./temp/…` or `storage//keys/…` share none with the trees
     * they name — while `ZipArchive::extractTo()` collapses both and writes
     * exactly there. Each of these was accepted for extraction before.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonCanonicalNames')]
    public function testANameThatIsNotCanonicalIsRefused(string $name): void
    {
        $archive = $this->open(['extraEntry' => $name]);

        try {
            $archive->restorableEntries();
            $this->fail('An archive naming ' . $name . ' was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('chemin non autorisé', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function nonCanonicalNames(): iterable
    {
        yield 'dot segment into the compiled templates' => ['storage/./temp/twig_cache/intrus.php'];
        yield 'empty segment into the keys' => ['storage//keys/master.key'];
        yield 'dot segment into the keys' => ['storage/./keys/master.key'];
        yield 'dot then climb back into the keys' => ['storage/uploads/./../keys/master.key'];
        yield 'case variant behind a dot segment' => ['storage/./Temp/twig_cache/intrus.php'];
        yield 'empty segment inside a data tree' => ['storage/uploads//doc.pdf'];
    }

    /**
     * **Nothing a web server or PHP would run is written, and the archive
     * still restores** (issue #1103). Under `storage/` the unit's data has
     * opaque names, so a PHP file or an `.htaccess` there is never data —
     * but the site archives a deny-all `.htaccess` it placed itself, so
     * these are left out rather than refusing an archive it produced.
     */
    public function testAFileAWebServerWouldRunIsLeftOutOfTheRestore(): void
    {
        foreach ([
            'storage/uploads/.htaccess',
            'storage/uploads/.user.ini',
            'storage/uploads/photo.php.jpg',
            'storage/uploads/script.PHTML',
            'storage/uploads/outil.phar',
            'storage/restore/incoming/.htaccess',
        ] as $name) {
            $archive = $this->open(['extraEntry' => $name]);

            $entries = $archive->restorableEntries();

            $this->assertNotContains($name, $entries, $name . ' would have been extracted.');
            $this->assertContains('storage/uploads/doc.pdf', $entries, 'the data beside it must still restore');
            $archive->close();
        }
    }

    /**
     * **An archive whose only site file was left out still restores**
     * (CodeRabbit on #1175). A site whose `storage/` held nothing but the
     * deny-all `.htaccess` it wrote itself produces exactly this archive: its
     * plan is empty because of the filter, not because it carries nothing,
     * so the database and the keys restore and nothing is extracted — while
     * an archive with no site file at all is still not one of ours.
     */
    public function testAnArchiveWhoseOnlySiteFileWasLeftOutRestoresWithoutExtracting(): void
    {
        $base = $this->tempPath() . '_site';
        mkdir($base . '/storage/temp/twig_cache/v', 0755, true);
        file_put_contents($base . '/storage/temp/twig_cache/v/compiled.php', '<?php // compiled');
        $archive = $this->open(['noData' => true, 'extraEntry' => 'storage/restore/incoming/.htaccess']);

        try {
            $this->assertSame([], $archive->restorableEntries());
            $this->assertTrue($archive->hasStorageMembers());

            (new \Core\Maintenance\Portable\PortableRestore($base, $base . '/storage'))->extractFiles($archive);

            $this->assertFileDoesNotExist($base . '/storage/restore/incoming/.htaccess');
            $this->assertDirectoryDoesNotExist($base . '/storage/temp/twig_cache');
        } finally {
            $archive->close();
            \Core\View\CompiledTemplateCache::clear($base);
            @rmdir($base . '/storage/temp');
            @rmdir($base . '/storage');
            @rmdir($base);
        }
    }

    public function testAnArchiveWithNoSiteFileAtAllIsStillRefused(): void
    {
        $base = $this->tempPath() . '_site';
        $archive = $this->open(['noData' => true]);

        try {
            $this->assertFalse($archive->hasStorageMembers());
            (new \Core\Maintenance\Portable\PortableRestore($base, $base . '/storage'))->extractFiles($archive);
            $this->fail('An archive carrying no site file was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('aucun fichier à restaurer', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /** A data file whose name merely contains the letters is still data. */
    public function testADataFileWhoseNameMerelyContainsPhpIsRestored(): void
    {
        $archive = $this->open(['extraEntry' => 'storage/uploads/graphique-php.pdf.enc']);

        $this->assertContains('storage/uploads/graphique-php.pdf.enc', $archive->restorableEntries());
        $archive->close();
    }

    /**
     * **An archive that simply does not mention its keys.**
     *
     * Checking the digests of whatever a manifest lists says nothing about
     * what it leaves out. Without this, such an archive passed every
     * pre-write refusal and was caught by `unsealSecrets()` — which runs
     * after the database and the file tree have been replaced, so the
     * refusal arrived at a cost the refusals exist to avoid.
     */
    public function testAnArchiveThatDoesNotDeclareItsSealedKeysIsRefusedBeforeAnyWrite(): void
    {
        $archive = $this->open(['members' => ['database.sql' => ['sha256' => str_repeat('0', 64)]]]);

        try {
            $archive->verifyDeclaredMembers();
            $this->fail('An archive declaring none of its keys was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('ne déclare pas les clés', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /**
     * **A key that could not be a key is refused before the first write.**
     *
     * The sealed secrets are the only members read whole rather than
     * streamed, because they are unsealed and not copied — so the generic
     * four-gigabyte ceiling is the wrong instrument for them: it admits a
     * member no host could hold. And `unsealSecrets()` runs LAST in a
     * restore, after the database and the file tree have been replaced,
     * where a `memory_limit` fatal is not a `Throwable` and the safety
     * rollback would never run. So the refusal belongs where the other
     * pre-write refusals are, and it is asserted there.
     */
    public function testASealedKeyOfAnImpossibleSizeIsRefusedBeforeAnyWrite(): void
    {
        $archive = $this->open(['fatSecret' => str_repeat('K', 2 * 1024 * 1024)]);

        try {
            $archive->verifyDeclaredMembers();
            $this->fail('An archive announcing a two-megabyte master key was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('taille impossible', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /** @param array<string, mixed> $options */
    // ── Every storage file is authenticated (#1103, part 2) ──────────────

    /**
     * Somebody who can write to the remote destination but has no
     * passphrase appends an entry in clear. Its CRC is perfectly good; what
     * it lacks is a line in the manifest only the passphrase opens.
     */
    public function testAStorageEntryTheManifestDoesNotNameIsRefusedBeforeAnyWrite(): void
    {
        $archive = $this->open(['undeclaredEntry' => 'storage/uploads/ajout.pdf']);

        try {
            $archive->restorableEntries();
            $this->fail('An entry the manifest does not name was accepted');
        } catch (BackupException $e) {
            $this->assertStringContainsString("qu'elle n'annonce pas", $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /** An undeclared file a web server would run is refused, not merely left out: it is tampering. */
    public function testAnUndeclaredHtaccessIsRefusedRatherThanLeftOut(): void
    {
        $archive = $this->open(['undeclaredEntry' => 'storage/uploads/.htaccess']);

        $this->expectException(BackupException::class);
        try {
            $archive->restorableEntries();
        } finally {
            $archive->close();
        }
    }

    /** A declared file whose bytes were swapped fails its digest, before anything is written. */
    public function testADeclaredStorageEntryWhoseContentChangedIsRefused(): void
    {
        $archive = $this->open([
            'extraMembers' => ['storage/uploads/doc.pdf' => ['sha256' => hash('sha256', 'autre chose'), 'bytes' => 10]],
        ]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('endommagée');
        try {
            $archive->verifyDeclaredMembers();
        } finally {
            $archive->close();
        }
    }

    // ── Everything is encrypted, not merely named (#1245) ───────────────

    /**
     * **The manifest stored in clear.** A zip reads a member kept this way
     * whatever password it is given, so the first read — which was the only
     * thing standing for « the passphrase is right » — passed for anybody.
     * Refused at the door, before any other member is touched, and before
     * the manifest is believed.
     */
    public function testAManifestStoredInClearIsRefusedBeforeAnythingElseIsRead(): void
    {
        $path = $this->buildArchive(['clearManifest' => true]);

        try {
            PortableArchive::open($path, self::PASSPHRASE);
            $this->fail('An archive whose manifest is in clear was opened.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('pas chiffrée', $e->getMessage());
        }
    }

    /** Even with a WRONG passphrase: the clear manifest is the thing refused, not the phrase. */
    public function testAManifestInClearIsRefusedWhateverPassphraseIsGiven(): void
    {
        $path = $this->buildArchive(['clearManifest' => true]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('pas chiffrée');

        PortableArchive::open($path, 'une phrase tout à fait différente');
    }

    /** The scenario of the ticket: every member rewritten in clear, with digests that agree. */
    public function testAnArchiveRewrittenEntirelyInClearIsRefusedAtOpen(): void
    {
        $path = $this->buildArchive([
            'clearManifest' => true,
            'clearMembers' => [
                'database.sql',
                'storage/uploads/doc.pdf',
                ...array_values(PortableManifest::SECRET_MEMBERS),
            ],
        ]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('pas chiffrée');

        PortableArchive::open($path, self::PASSPHRASE);
    }

    /**
     * **One case per kind of member**, each declared with a digest that
     * matches what is stored — so the digest is not what refuses it, the
     * missing encryption is, and before the member is read.
     *
     * @dataProvider clearMembers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('clearMembers')]
    public function testADeclaredMemberStoredInClearIsRefusedBeforeAnyWrite(string $member): void
    {
        $archive = $this->open(['clearMembers' => [$member]]);

        try {
            $archive->verifyDeclaredMembers();
            $this->fail("A declared member stored in clear was accepted: {$member}");
        } catch (BackupException $e) {
            $this->assertStringContainsString('pas chiffré', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function clearMembers(): iterable
    {
        yield 'the database dump' => ['database.sql'];
        yield 'the sealed master key' => [PortableManifest::SECRET_MEMBERS['keys/master.key']];
        yield 'the sealed settings' => [PortableManifest::SECRET_MEMBERS['config/secrets.enc']];
        yield 'a storage file' => ['storage/uploads/doc.pdf'];
    }

    /** An archive the writer produced is encrypted throughout, and still opens and verifies. */
    public function testAnArchiveEncryptedThroughoutStillVerifies(): void
    {
        $archive = $this->open(['emptyFile' => true]);

        $archive->verifyDeclaredMembers();
        $this->assertContains('storage/uploads/vide.txt', $archive->restorableEntries());

        $archive->close();
    }

    /**
     * A member with no bytes has nothing to encrypt, and libzip builds differ
     * on whether they say so. It is accepted in clear — its digest, checked
     * against the encrypted manifest, is the whole of what it can carry.
     */
    public function testAnEmptyDeclaredFileInClearIsNotWhatIsRefused(): void
    {
        $archive = $this->open(['emptyFile' => true, 'clearMembers' => ['storage/uploads/vide.txt']]);

        $archive->verifyDeclaredMembers();
        $this->addToAssertionCount(1);

        $archive->close();
    }

    /**
     * Format 2 named none of its storage files: refused with a sentence of
     * its own (the maintainer's choice on #1103), rather than « mettez le
     * site à jour », which would not help.
     */
    public function testAnArchiveOfTheFormatWithoutFileDigestsIsRefusedSayingWhy(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage(PortableManifest::REFUSED_WITHOUT_FILE_DIGESTS);

        $this->open(['format_version' => PortableManifest::FORMAT_VERSION_WITHOUT_FILE_DIGESTS]);
    }

    // ── Names and lengths the filesystem reads differently (#1521) ──────

    /**
     * **The twin with backslashes.** Normalised for the checks, it named a
     * declared member and passed; extracted under its raw name, it landed
     * at the root of the installation. Refused at the door, in clear or
     * encrypted, before the passphrase is even stretched.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAnEntryNamedWithBackslashesIsRefusedAtTheDoor(bool $encrypted): void
    {
        $path = $this->buildArchive(['undeclaredEntry' => null]);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $this->assertTrue($zip->addFromString('storage\\uploads\\doc.pdf', 'contenu actif'));
        if ($encrypted) {
            $this->assertTrue($zip->setEncryptionName('storage\\uploads\\doc.pdf', \ZipArchive::EM_AES_256, 'x'));
        }
        $this->assertTrue($zip->close());

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('nom invalide');

        PortableArchive::open($path, 'une phrase quelconque');
    }

    /** Two entries of the same name: the checks would find one, the writing the other. */
    public function testTwoEntriesOfTheSameNameAreRefused(): void
    {
        $path = $this->buildArchive();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $this->assertTrue($zip->addFromString('storage/uploads/doX.pdf', 'contenu substitué'));
        $this->assertTrue($zip->close());
        // Renamed in the raw bytes — no zip library writes two entries of
        // one name on purpose.
        $this->assertTrue((bool) file_put_contents(
            $path,
            str_replace('storage/uploads/doX.pdf', 'storage/uploads/doc.pdf', (string) file_get_contents($path))
        ));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('deux fois le même fichier');

        PortableArchive::open($path, self::PASSPHRASE);
    }

    /**
     * **Declared empty, not empty.** An entry whose header says 0 bytes was
     * exempt from encryption and hashed as the empty file, while the
     * extraction wrote what it really held. Refused before any write.
     */
    public function testAMemberDeclaredEmptyButCarryingBytesIsRefused(): void
    {
        $path = $this->buildArchive([
            'emptyFile' => true,
            'clearMembers' => ['storage/uploads/vide.txt'],
            'emptyFileContent' => str_repeat('<svg onload="x()"/>', 50),
        ]);
        $this->declareSize($path, 'storage/uploads/vide.txt', 0);

        $this->assertRefusedBeforeAnyWrite($path);
    }

    /** Longer than declared, encrypted or not: the digest covered the declared bytes only. */
    public function testAMemberLongerThanItsHeaderSaysIsRefused(): void
    {
        $path = $this->buildArchive(['storageContent' => 'des octets', 'storageDeclared' => 'des o']);
        $this->declareSize($path, 'storage/uploads/doc.pdf', 5);

        $this->assertRefusedBeforeAnyWrite($path);
    }

    /** What the writer produces, an empty file included, still opens and verifies. */
    public function testAnArchiveWithAnEmptyFileStillVerifiesAndListsItsEntriesByIndex(): void
    {
        $archive = $this->open(['emptyFile' => true]);

        $archive->verifyDeclaredMembers();
        $entries = $archive->restorableEntries();
        $this->assertContains('storage/uploads/vide.txt', $entries);
        foreach ($entries as $index => $name) {
            $this->assertSame($name, $archive->handle()->getNameIndex($index));
        }

        $archive->close();
    }

    // ── The sealed manifest (format 4, #1521) ───────────────────────────

    /** One bit changed in the sealed manifest: the envelope refuses it. */
    public function testASealedManifestAlteredByOneBitIsRefused(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('ne s\'ouvre pas avec cette phrase de passe');

        $this->open([
            'alterSealedManifest' => static function (string $bytes): string {
                $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 0x01);

                return $bytes;
            },
        ]);
    }

    /**
     * A format-3 archive carries the bare JSON, which no envelope opens:
     * refused with its own sentence (the maintainer's choice on #1521),
     * whether the header or the manifest says so first.
     */
    public function testAnArchiveOfTheFormatWithoutASealedManifestIsRefusedSayingWhy(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage(PortableManifest::REFUSED_WITHOUT_SEALED_MANIFEST);

        $this->open([
            'bareManifest' => true,
            'format_version' => PortableManifest::FORMAT_VERSION_WITHOUT_SEALED_MANIFEST,
        ]);
    }

    /** The header of a format-3 archive is refused by the same sentence. */
    public function testAFormatThreeHeaderIsRefusedSayingWhy(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage(PortableManifest::REFUSED_WITHOUT_SEALED_MANIFEST);

        PortableKeys::parseComment((string) json_encode([
            'format' => PortableManifest::FORMAT,
            'format_version' => PortableManifest::FORMAT_VERSION_WITHOUT_SEALED_MANIFEST,
        ]));
    }

    /**
     * Rewrites the uncompressed size an entry's local and central headers
     * declare, the way somebody holding the archive but not its passphrase
     * can.
     */
    private function declareSize(string $path, string $name, int $size): void
    {
        $bytes = (string) file_get_contents($path);
        $packed = pack('V', $size);
        $records = ["PK\x03\x04" => [30, 26, 22], "PK\x01\x02" => [46, 28, 24]];
        foreach ($records as $signature => [$nameAt, $lengthAt, $sizeAt]) {
            $offset = 0;
            while (($offset = strpos($bytes, $signature, $offset)) !== false) {
                $length = unpack('v', substr($bytes, $offset + $lengthAt, 2))[1];
                if (substr($bytes, $offset + $nameAt, $length) === $name) {
                    $bytes = substr_replace($bytes, $packed, $offset + $sizeAt, 4);
                }
                $offset += 4;
            }
        }
        $this->assertNotFalse(file_put_contents($path, $bytes));
    }

    private function assertRefusedBeforeAnyWrite(string $path): void
    {
        try {
            $archive = PortableArchive::open($path, self::PASSPHRASE);
        } catch (BackupException) {
            $this->addToAssertionCount(1);

            return;
        }

        try {
            $archive->verifyDeclaredMembers();
            $this->fail('A member whose content does not end where its header says was accepted.');
        } catch (BackupException $e) {
            $this->assertMatchesRegularExpression('/taille|endommagée|illisible/', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    private function open(array $options = []): PortableArchive
    {
        return PortableArchive::open($this->buildArchive($options), self::PASSPHRASE);
    }

    /**
     * A minimal but genuine portable archive.
     *
     * The header and the envelopes come from `PortableKeys` and
     * `SecretEnvelope` themselves — a hand-written comment or a
     * hand-rolled envelope would be a second opinion about the format,
     * able to agree with nothing.
     *
     * @param array<string, mixed> $options
     */
    private function buildArchive(array $options = []): string
    {
        $path = $this->tempPath();
        $derivation = PortableKeys::newDerivation();
        $keys = PortableKeys::derive(self::PASSPHRASE, $derivation);
        $password = $keys->archivePassword();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);

        $members = [];
        foreach (PortableManifest::SECRET_MEMBERS as $liveRelativePath => $member) {
            $plaintext = 'secret pour ' . $liveRelativePath;
            $sealed = \Core\Maintenance\Portable\SecretEnvelope::seal($plaintext, $keys->envelopeKey());
            $stored = ($options['corruptMasterKey'] ?? false) === true && $liveRelativePath === 'keys/master.key'
                ? 'des octets substitués'
                : $sealed;
            if (is_string($options['fatSecret'] ?? null) && $liveRelativePath === 'keys/master.key') {
                $stored = $options['fatSecret'];
                $sealed = $stored;
            }

            if (($options['dropSecrets'] ?? false) !== true) {
                $this->addMember($zip, $member, $stored, $password, $options);
            }
            // The digest of what the archive CLAIMS to hold, so a corrupted
            // member disagrees with its own manifest.
            $members[$member] = ['sha256' => hash('sha256', $sealed), 'bytes' => strlen($sealed)];
        }

        $dump = (string) ($options['database'] ?? '-- un dump');
        if (($options['dropDatabase'] ?? false) !== true) {
            $this->addMember($zip, 'database.sql', $dump, $password, $options);
            // Declared like every other member, which is the point: the
            // digest walk visits the dump too.
            $members['database.sql'] = ['sha256' => hash('sha256', $dump), 'bytes' => strlen($dump)];
        }
        // Every storage file is declared with its digest, as the writer
        // declares it since format 3 (issue #1103).
        if (($options['noData'] ?? false) !== true) {
            $content = (string) ($options['storageContent'] ?? 'des octets');
            $claimed = (string) ($options['storageDeclared'] ?? $content);
            $this->addMember($zip, 'storage/uploads/doc.pdf', $content, $password, $options);
            $members['storage/uploads/doc.pdf'] = ['sha256' => hash('sha256', $claimed), 'bytes' => strlen($claimed)];
        }
        // A declared file with nothing in it: libzip may or may not encrypt
        // what has no bytes, and the reader must accept either.
        if (($options['emptyFile'] ?? null) !== null) {
            $emptyContent = (string) ($options['emptyFileContent'] ?? '');
            $this->addMember($zip, 'storage/uploads/vide.txt', $emptyContent, $password, $options);
            $members['storage/uploads/vide.txt'] = ['sha256' => hash('sha256', ''), 'bytes' => 0];
        }

        if (is_string($options['extraEntry'] ?? null)) {
            $this->addEncrypted($zip, $options['extraEntry'], 'des octets', $password);
            $members[$options['extraEntry']] = ['sha256' => hash('sha256', 'des octets'), 'bytes' => 10];
        }
        // An entry the manifest does not name, the way somebody without the
        // passphrase appends one: in clear, with a good CRC.
        if (is_string($options['undeclaredEntry'] ?? null)) {
            $this->assertTrue($zip->addFromString($options['undeclaredEntry'], 'des octets ajoutés'));
        }
        if (($options['traversal'] ?? false) === true) {
            $this->assertTrue($zip->addFromString('storage/../../evil.txt', 'des octets choisis ailleurs'));
        }
        if (($options['symlink'] ?? false) === true) {
            // The attribute is what makes it a link, not the name — the
            // reader has to look at what the entry IS.
            $this->assertTrue($zip->addFromString('storage/uploads/lien', '/etc/passwd'));
            $this->assertTrue($zip->setExternalAttributesName(
                'storage/uploads/lien',
                \ZipArchive::OPSYS_UNIX,
                (0xA000 | 0777) << 16
            ));
        }

        $manifest = [
            'format' => PortableManifest::FORMAT,
            'format_version' => $options['format_version'] ?? PortableManifest::FORMAT_VERSION,
            'scoutmagic_version' => self::ARCHIVE_VERSION,
            'created_at' => '2026-01-01T00:00:00+00:00',
            'installation_id' => 'aaaabbbbccccddddeeeeffff00001111',
            'includes_gallery' => false,
            'includes_secrets' => array_values(PortableManifest::SECRET_MEMBERS),
            'members' => $options['members'] ?? array_replace($members, (array) ($options['extraMembers'] ?? [])),
        ];
        if (is_string($options['manifestPadding'] ?? null)) {
            $manifest['padding'] = $options['manifestPadding'];
        }
        // The manifest in clear, as somebody without the passphrase writes it
        // (#1245): a zip reads a member stored this way whatever password it
        // is given.
        //
        // Otherwise sealed under the envelope key, as the writer seals it
        // since format 4 (#1521) — or, with `bareManifest`, the bare JSON
        // encrypted by the zip alone, as format 3 carried it.
        if (($options['clearManifest'] ?? false) === true) {
            $this->assertTrue($zip->addFromString(PortableManifest::MEMBER, (string) json_encode($manifest)));
        } else {
            $json = (string) json_encode($manifest);
            $bytes = ($options['bareManifest'] ?? false) === true
                ? $json
                : \Core\Maintenance\Portable\SecretEnvelope::seal($json, $keys->envelopeKey());
            if (is_callable($options['alterSealedManifest'] ?? null)) {
                $bytes = $options['alterSealedManifest']($bytes);
            }
            $this->addEncrypted($zip, PortableManifest::MEMBER, $bytes, $password);
        }

        $this->assertTrue($zip->setArchiveComment(PortableKeys::comment(
            $derivation,
            PortableHints::sample($options['commentVersion'] ?? self::ARCHIVE_VERSION)
        )));
        $zip->close();

        return $path;
    }

    /**
     * A member of the archive: encrypted like the writer's, unless the case
     * names it among `clearMembers` — stored in clear, which is what an
     * archive rewritten by somebody without the passphrase looks like.
     *
     * @param array<string, mixed> $options
     */
    private function addMember(
        \ZipArchive $zip,
        string $name,
        string $contents,
        string $password,
        array $options
    ): void {
        if (in_array($name, (array) ($options['clearMembers'] ?? []), true)) {
            $this->assertTrue($zip->addFromString($name, $contents));

            return;
        }

        $this->addEncrypted($zip, $name, $contents, $password);
    }

    private function addEncrypted(\ZipArchive $zip, string $name, string $contents, string $password): void
    {
        $this->assertTrue($zip->addFromString($name, $contents));
        $this->assertTrue($zip->setEncryptionName($name, \ZipArchive::EM_AES_256, $password));
    }

    private function tempPath(): string
    {
        $path = sys_get_temp_dir() . '/portable_refusal_' . bin2hex(random_bytes(8)) . '.zip';
        $this->paths[] = $path;

        return $path;
    }
}
