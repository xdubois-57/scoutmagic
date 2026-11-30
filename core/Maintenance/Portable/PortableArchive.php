<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Portable;

use Core\Maintenance\BackupException;
use Core\Maintenance\BackupService;
use Core\Maintenance\VersionFile;

/**
 * The reading half of {@see \Core\Maintenance\BackupService::createPortableBackup()}:
 * everything a restore needs to know about an archive **before it writes
 * anything**.
 *
 * The order of operations here is the whole design, and it is the reverse
 * of the order a careless restore would use:
 *
 * 1. the archive comment, in clear, says how the key was derived;
 * 2. the passphrase plus those parameters give the archive password and the
 *    envelope key ({@see PortableKeys});
 * 3. the manifest — itself encrypted — says what this archive is, which
 *    version wrote it, and what the two sealed secrets should hash to;
 * 4. only then does anything land on disk.
 *
 * A wrong passphrase, a foreign zip, an archive from a newer ScoutMagic or
 * a secret whose digest does not match are all refused at step 1, 2 or 3 —
 * that is, while the target installation is still untouched. This matters
 * more here than on the ordinary restore path: the installation being
 * written to is typically a brand-new one whose only content is what the
 * operator just configured, and the operator is typically in the middle of
 * a bad day.
 *
 * **This class never writes.** It opens, verifies and hands back bytes; who
 * puts them where is the restore's business, and keeping that out of here
 * is what lets the whole verification sequence be tested without a
 * filesystem to restore onto.
 */
final class PortableArchive
{
    /**
     * The only tree a portable restore puts back on disk.
     *
     * **The archive also carries `core/`, `modules/` and `public/`, and a
     * restore deliberately ignores them.** That looks like throwing away
     * most of the file, so it is worth being exact about why: a portable
     * archive moves a unit's DATA to a new home, and the new home already
     * has ScoutMagic on it — the operator has just installed it. Consider
     * the three cases the version rule allows, and code is never wanted in
     * any of them. Onto the same version, extracting it is a no-op that
     * rewrites thousands of files. Onto a NEWER installation it is a
     * silent downgrade, and one that contradicts the very next step: the
     * schema migration exists to bring an older dump forward, which needs
     * the newer code to bring it forward TO. Onto an older installation
     * nothing is extracted at all, because that archive was refused before
     * this method was ever reached.
     *
     * It also removes a hazard rather than managing one. Extracting
     * `core/` replaces the running process's own code mid-request — the
     * mixture that cost this project six consecutive rollbacks in
     * production, and the reason the ordinary restore defers its migration
     * to a later scheduler pass. A restore that never touches code has
     * nothing to defer.
     *
     * The entries stay IN the archive: it is one zip, and a human who
     * wants the tree it came from can open it.
     */
    private const RESTORED_TREE = 'storage/';

    /** What a manifest may weigh: a short JSON document, generously. */
    private const MAX_MANIFEST_BYTES = 1024 * 1024;

    /**
     * What a sealed secret may weigh.
     *
     * The four-gigabyte ceiling is the wrong instrument for these two.
     * They are a 32-byte key and an encrypted settings blob of a few
     * kilobytes, and they are the only members read whole rather than
     * streamed — because they are unsealed, not copied. A ceiling that
     * admits a member no host could hold in memory is not a ceiling for
     * them: `unsealSecrets()` runs LAST in a restore, after the database
     * and the file tree have been replaced, and a `memory_limit` fatal is
     * not a `Throwable` — so the safety rollback would never run.
     * Generous by two orders of magnitude, and still a bound.
     */
    private const MAX_SEALED_SECRET_BYTES = 1024 * 1024;


    /** @param array<string, mixed> $manifest */
    private function __construct(
        private readonly \ZipArchive $zip,
        private readonly PortableKeys $keys,
        private readonly array $manifest,
        private readonly PortableArchiveHints $hints
    ) {
    }

    /**
     * Opens and authenticates an archive.
     *
     * Every failure below is a refusal rather than a guess, and each one
     * says something different to the operator: this is not one of our
     * archives, this is not the right passphrase, this archive is damaged.
     * A single "impossible de restaurer" would leave them re-typing a
     * passphrase that was never the problem.
     *
     * @throws BackupException
     */
    public static function open(string $path, string $passphrase): self
    {
        if (!is_file($path)) {
            throw new BackupException('Le fichier de sauvegarde portable est introuvable.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new BackupException('Ce fichier n\'est pas une archive lisible.');
        }

        try {
            // **Every entry name, before anything else is believed** (issue
            // #1521). The checks below compare names, and the extraction
            // writes by name; a name the filesystem may read differently
            // from the way it is compared — a backslash, read as a separator
            // on one system and as a character on another — or two entries
            // that read as one, would let a file nobody checked land where
            // a checked one was expected. Refused whole, and it costs the
            // target nothing: the passphrase has not even been stretched.
            self::assertEntryNamesSound($zip);

            // In clear, and necessarily so: the archive password is derived
            // from these parameters, so nothing the password protects could
            // carry them. PortableKeys::parseComment() is also what refuses
            // a zip that is simply not ours, before a passphrase is ever
            // stretched — which is why the "wrong file" and "wrong phrase"
            // answers below can stay distinct.
            $derivation = PortableKeys::parseComment($zip->getArchiveComment());
            $hints = PortableKeys::parseHints($zip->getArchiveComment());

            $keys = PortableKeys::derive($passphrase, $derivation);
            $zip->setPassword($keys->archivePassword());

            // Capped like every other member, and before the read rather
            // than after it — this is the FIRST member this class ever
            // touches, so a manifest that decompresses to gigabytes would
            // exhaust the machine before any of the refusals below could
            // run. A manifest is a short JSON document: the ceiling here
            // is generous by three orders of magnitude and still bounds
            // the read.
            $manifestStat = $zip->statName(PortableManifest::MEMBER);
            if ($manifestStat !== false && (int) $manifestStat['size'] > self::MAX_MANIFEST_BYTES) {
                throw new BackupException('Le manifeste de cette sauvegarde portable est illisible.');
            }

            // **The manifest has to BE encrypted, not merely to read.** A
            // zip hands back a member stored in clear whatever password it
            // is given, so « the first read worked » proved nothing about
            // the passphrase: somebody able to write the archive could
            // rewrite every member, the manifest included, in clear, with
            // digests that agree with each other, and pass every check
            // below (#1245). Everything this class trusts is trusted
            // because the manifest is authenticated by the passphrase; that
            // is only true of one that is encrypted with it. Checked before
            // the member is read, so a refusal costs nothing.
            if ($manifestStat !== false && $manifestStat['encryption_method'] !== \ZipArchive::EM_AES_256) {
                throw new BackupException(
                    'Cette sauvegarde portable n\'est pas chiffrée comme elle devrait l\'être : elle n\'a pas été '
                    . 'écrite par ScoutMagic, ou elle a été modifiée. Rien n\'a été modifié.',
                    0,
                    new \RuntimeException('Portable manifest is not AES-256 encrypted')
                );
            }

            $sealed = $zip->getFromName(PortableManifest::MEMBER);
            if ($sealed === false) {
                // The manifest is encrypted like every other member, so a
                // wrong passphrase fails exactly here — on the first member
                // read, before anything else has been attempted.
                throw new BackupException(
                    'La phrase de passe ne correspond pas à cette archive, ou l\'archive est endommagée.'
                );
            }

            // **Sealed, and opened with the envelope key** (format 4, issue
            // #1521). The zip's AES carries an authentication code that the
            // libzip builds this site runs on do not check when reading, so
            // a manifest that merely decrypts proves less than it seems:
            // a byte changed in the archive can change a byte of the JSON.
            // The envelope's GCM tag is checked, and every other check in
            // this class rests on this document.
            $manifest = self::openManifest($sealed, $keys->envelopeKey());
            if (($manifest['format'] ?? null) !== PortableManifest::FORMAT) {
                throw new BackupException('Le manifeste de cette sauvegarde portable est illisible.');
            }
            // Format 2 is ours, but from before every file was named in the
            // manifest (issue #1103): its storage entries cannot be told
            // from ones a stranger added, so it is refused rather than
            // restored on trust — the maintainer's choice, over restoring
            // the database and keys alone.
            if (($manifest['format_version'] ?? null) === PortableManifest::FORMAT_VERSION_WITHOUT_FILE_DIGESTS) {
                throw new BackupException(PortableManifest::REFUSED_WITHOUT_FILE_DIGESTS);
            }
            if (($manifest['format_version'] ?? null) !== PortableManifest::FORMAT_VERSION) {
                throw new BackupException(
                    'Cette sauvegarde portable a été écrite dans un format que cette version ne sait pas lire. '
                    . 'Mettez le site à jour, puis réessayez.'
                );
            }

            // The clear comment chose the release a bootstrap installed
            // (#719); the encrypted manifest is what counts. A mismatch is
            // a comment edited after the fact, or an archive assembled
            // from two others — refused either way, by name.
            if (($manifest['scoutmagic_version'] ?? null) !== $hints->version) {
                throw new BackupException(
                    'L\'en-tête de cette sauvegarde annonce la version ' . $hints->version
                    . ', mais son contenu a été écrit par une autre version. Elle a été modifiée : '
                    . 'restaurez une copie intacte.'
                );
            }
        } catch (\Throwable $e) {
            $zip->close();
            throw $e;
        }

        return new self($zip, $keys, $manifest, $hints);
    }

    /**
     * The manifest, from the sealed member — or the refusal that says why
     * not. A format-3 archive carries the bare JSON, which no envelope
     * opens: it is named as what it is rather than as a damaged archive.
     *
     * @return array<string, mixed>
     * @throws BackupException
     */
    private static function openManifest(string $sealed, string $envelopeKey): array
    {
        try {
            $json = SecretEnvelope::open($sealed, $envelopeKey);
        } catch (BackupException $e) {
            $bare = json_decode($sealed, true);
            if (is_array($bare) && ($bare['format'] ?? null) === PortableManifest::FORMAT) {
                throw new BackupException(
                    ($bare['format_version'] ?? null) === PortableManifest::FORMAT_VERSION_WITHOUT_FILE_DIGESTS
                        ? PortableManifest::REFUSED_WITHOUT_FILE_DIGESTS
                        : PortableManifest::REFUSED_WITHOUT_SEALED_MANIFEST
                );
            }

            throw new BackupException(
                'Le manifeste de cette sauvegarde portable ne s\'ouvre pas avec cette phrase de passe : elle a été '
                . 'modifiée ou endommagée. Rien n\'a été modifié. Restaurez une copie intacte.',
                0,
                $e
            );
        }

        $manifest = json_decode($json, true);
        if (!is_array($manifest)) {
            throw new BackupException('Le manifeste de cette sauvegarde portable est illisible.');
        }

        return $manifest;
    }

    /**
     * Refuses an archive with an entry whose raw name is not the one the
     * filesystem will read, or two entries that read as one (issue #1521).
     *
     * A backslash, a NUL byte or any control character in a raw name is
     * refused: the writer produces none, and a backslash is the case that
     * mattered — `storage\core\x`, compared as `storage/core/x` and then
     * extracted under its raw name, landed at the root of the installation
     * on Linux and over the checked file on a system where `\` separates.
     * Two entries with the same name are refused too: the checks look a
     * name up and find one of them, the extraction would write the other.
     *
     * @throws BackupException
     */
    private static function assertEntryNamesSound(\ZipArchive $zip): void
    {
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i, \ZipArchive::FL_UNCHANGED);
            if ($name === false) {
                throw new BackupException('Archive de sauvegarde illisible.');
            }
            if (str_contains($name, '\\') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
                throw new BackupException(
                    'Cette sauvegarde portable contient un fichier au nom invalide : elle a été modifiée après sa '
                    . 'création. Rien n\'a été modifié. Restaurez une copie intacte.',
                    0,
                    new \RuntimeException('Portable entry with a non-canonical raw name at index ' . $i)
                );
            }
            if (isset($seen[$name])) {
                throw new BackupException(
                    'Cette sauvegarde portable contient deux fois le même fichier : elle a été modifiée après sa '
                    . 'création. Rien n\'a été modifié. Restaurez une copie intacte.',
                    0,
                    new \RuntimeException('Duplicate portable entry: ' . $name)
                );
            }
            $seen[$name] = true;
        }
    }

    /**
     * Whether a file is a portable archive, answered without a passphrase.
     *
     * The restore page takes one upload field for every kind of archive,
     * so something has to decide which path a file goes down before the
     * operator is asked for anything. The archive comment is the honest
     * place to ask: it is in clear by necessity, it is written by nothing
     * else, and a file that lacks it is simply an ordinary backup — which
     * is why a false answer here is a routing decision and never a
     * security one. Everything that protects the archive is still checked
     * afterwards by {@see open()}.
     */
    public static function looksPortable(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }

        $comment = $zip->getArchiveComment();
        $zip->close();

        // Any version of our header: one this reader refuses (format 2 or
        // 3) is still a portable archive, and has to reach open() to be
        // refused by name (PR #1642 review).
        return PortableKeys::isPortableComment((string) $comment);
    }

    /**
     * Releases the zip handle.
     *
     * Every caller does this in a `finally`: a restore that failed half
     * way is exactly when a descriptor is easiest to leak, and the archive
     * is typically hundreds of megabytes of mapped file.
     */
    public function close(): void
    {
        $this->zip->close();
    }

    /**
     * What the archive says about itself in clear (#719) — its version
     * checked against the manifest by {@see open()}, the rest indications.
     */
    public function hints(): PortableArchiveHints
    {
        return $this->hints;
    }

    /** The ScoutMagic version that wrote the archive. */
    public function version(): string
    {
        return (string) ($this->manifest['scoutmagic_version'] ?? VersionFile::UNKNOWN);
    }

    /**
     * The identifier of the installation that produced the archive, or null
     * when it never had one.
     *
     * The restored installation does NOT keep it (D6) — it is carried so
     * the new identity can name where it came from.
     */
    public function originInstallationId(): ?string
    {
        $value = $this->manifest['installation_id'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Whether the archive carries the photo gallery.
     *
     * Always false for archives this version writes — the gallery is what
     * would make a portable backup too heavy to leave the building, which
     * is the whole point of the format. The manifest records it anyway, so
     * that a reader meeting a future archive that does carry one can say
     * so rather than guess.
     */
    public function includesGallery(): bool
    {
        return (bool) ($this->manifest['includes_gallery'] ?? false);
    }

    /**
     * Refuses an archive written by a ScoutMagic newer than this one.
     *
     * The asymmetry is deliberate and is the requirement's. Restoring onto
     * a NEWER installation is ordinary business: the dump is older than the
     * code, `Core\Database\MigrationRunner` brings the schema forward, and
     * that is the same thing that happens after any update. Restoring onto
     * an OLDER one has no such mechanism — there is no down-migration, and
     * the failure would not be a clean refusal but a database full of
     * columns this code does not know about, discovered one page at a time.
     *
     * **A development build is not ordered against anything**, in either
     * direction: `dev-a1b2c3d` sorts below every release under PHP's
     * comparison rules, which would let a dev archive through onto a
     * release and refuse the reverse — both answers arrived at by accident.
     * Where either side is a dev build, or either version is unknown, the
     * comparison abstains rather than inventing an order. That is a
     * deliberate hole, and it is the right size: a dev build is a checkout
     * someone is working in, not an installation a unit depends on.
     *
     * @throws BackupException
     */
    public function assertRestorableOnto(string $installedVersion): void
    {
        $archiveVersion = $this->version();

        if ($archiveVersion === VersionFile::UNKNOWN || $installedVersion === VersionFile::UNKNOWN) {
            return;
        }
        if (VersionFile::isDevBuild($archiveVersion) || VersionFile::isDevBuild($installedVersion)) {
            return;
        }

        if (version_compare($archiveVersion, $installedVersion, '>')) {
            throw new BackupException(
                'Cette sauvegarde a été faite avec une version plus récente de ScoutMagic (' . $archiveVersion
                . ') que celle installée ici (' . $installedVersion . '). Mettez ce site à jour, puis '
                . 'recommencez la restauration.'
            );
        }
    }

    /**
     * Checks the digest of every member the manifest names, before a byte
     * is extracted.
     *
     * Only the sealed secrets are named — the file trees are described and
     * not enumerated, for the reasons {@see PortableManifest::toArray()}
     * sets out, and the zip's own per-entry CRC is what guards those. These
     * two are worth the separate check because they are the members whose
     * corruption is silent: a damaged master key restores without complaint
     * and produces an installation that starts, serves pages, and cannot
     * read a single encrypted column.
     *
     * @throws BackupException
     */
    public function verifyDeclaredMembers(): void
    {
        $members = $this->manifest['members'] ?? null;
        if (!is_array($members) || $members === []) {
            throw new BackupException('Cette sauvegarde portable ne déclare aucun de ses fichiers.');
        }

        // **Declared, not merely consistent.** Checking the digests of
        // whatever the manifest happens to list says nothing about what it
        // leaves out: a manifest that simply omits the two sealed secrets
        // passes every check here and is only caught by `unsealSecrets()`
        // — which runs after the database and the file tree have been
        // replaced. These are precisely the members this method exists for,
        // so their absence is a refusal like any other, and it belongs
        // among the ones that cost the target nothing.
        foreach (PortableManifest::SECRET_MEMBERS as $member) {
            if (!array_key_exists($member, $members)) {
                throw new BackupException(
                    'Cette sauvegarde portable ne déclare pas les clés de chiffrement du site — elle ne peut pas '
                    . 'servir à repartir ailleurs.',
                    0,
                    new \RuntimeException('Undeclared sealed secret member: ' . $member)
                );
            }

            // Here as well as in `unsealSecrets()`, and here is the one
            // that matters: this method runs before the first write, while
            // `unsealSecrets()` runs last of all — after the database and
            // the file tree are gone. A refusal that arrives there costs
            // the installation.
            $this->assertSealedSecretFits($member);
        }

        foreach ($members as $name => $facts) {
            if (!is_string($name) || !is_array($facts)) {
                throw new BackupException('Le manifeste de cette sauvegarde portable est illisible.');
            }

            $expected = (string) ($facts['sha256'] ?? '');
            if ($expected === '' || !hash_equals($expected, $this->digestOfMember($name))) {
                throw new BackupException(
                    'Cette sauvegarde portable est endommagée : un de ses fichiers ne correspond pas à ce que '
                    . 'l\'archive annonce. Rien n\'a été modifié.',
                    0,
                    new \RuntimeException('Digest mismatch for portable member: ' . $name)
                );
            }
        }
    }

    /**
     * How large the dump inside the archive says it is, refused if it does
     * not fit the ceiling.
     *
     * **Read from the entry's header, before a byte is decompressed** —
     * the only order that helps. A dump is extremely compressible by
     * nature, being repetitive SQL, so this is the member where a small
     * file expanding to gigabytes is not even adversarial, merely a large
     * site.
     *
     * The check sits here rather than in `restorableEntries()` because
     * that walk only sees `storage/`: the dump is a root-level member, so
     * nothing there ever counted it.
     *
     * @throws BackupException
     */
    public function databaseDumpSize(): int
    {
        $size = $this->ceilingCheckedSize('database.sql');
        if ($size === null) {
            throw new BackupException('Cette sauvegarde portable ne contient pas de base de données.');
        }

        return $size;
    }

    /**
     * The dump as a stream, never as a string.
     *
     * **The ceiling is four gigabytes and no host has four gigabytes of
     * `memory_limit`**, so a member that merely FITS the ceiling can still
     * be far past what a PHP string may hold. Handing back a stream is
     * what makes the ceiling a real bound rather than a formality: the
     * caller copies it to disk in fixed-size pieces, and the peak memory
     * of a restore stops depending on the size of the site being restored
     * — which on the shared hosting this feature targets is the difference
     * between working and dying at the last step.
     *
     * @return resource
     * @throws BackupException
     */
    public function databaseDumpStream()
    {
        $this->databaseDumpSize();

        $stream = $this->zip->getStream('database.sql');
        if ($stream === false) {
            throw new BackupException('La base de données de cette sauvegarde portable est illisible.');
        }

        return $stream;
    }

    /**
     * A member's digest, computed without ever holding the member.
     *
     * Same reasoning as {@see databaseDumpStream()}, and the same member
     * is at stake: `database.sql` is declared in the manifest like the
     * sealed secrets are, so hashing the declared members with
     * `getFromName()` would expand the whole dump into a string — on every
     * restore, hostile or not, and *before* the code that checks the
     * ceiling is ever reached.
     *
     * @throws BackupException
     */
    private function digestOfMember(string $name): string
    {
        $declared = $this->ceilingCheckedSize($name);
        if ($declared === null) {
            throw new BackupException(
                'Un fichier annoncé par cette sauvegarde portable est absent de l\'archive.',
                0,
                new \RuntimeException('Missing declared portable member: ' . $name)
            );
        }

        $this->assertMemberEncrypted($name);

        $stream = $this->zip->getStream($name);
        if ($stream === false) {
            throw new BackupException(
                'Un fichier annoncé par cette sauvegarde portable est illisible.',
                0,
                new \RuntimeException('Unreadable declared portable member: ' . $name)
            );
        }

        // Bounded by the declared size for the same reason the dump's copy
        // is: that number is the archive author's, and an entry may
        // inflate far past what it claims.
        $context = hash_init('sha256');
        $read = $declared > 0 ? hash_update_stream($context, $stream, $declared) : 0;

        // **And one byte past it** (issue #1521). The digest covers the
        // declared length only, while an extraction writes whatever the
        // entry decompresses to: an entry declaring 0 bytes hashed as the
        // empty file and then wrote a thousand. A member whose content does
        // not end where its header says is refused, whatever it declares.
        $overrun = fread($stream, 1);
        fclose($stream);
        if ($read !== $declared || (is_string($overrun) && $overrun !== '')) {
            throw new BackupException(
                'Cette sauvegarde portable est endommagée : un de ses fichiers ne fait pas la taille que '
                . 'l\'archive annonce. Rien n\'a été modifié.',
                0,
                new \RuntimeException('Length mismatch for portable member: ' . $name)
            );
        }

        return hash_final($context);
    }

    /**
     * Refuses a declared member that is not stored encrypted (#1245).
     *
     * The writer encrypts every member, and a member stored in clear is one
     * somebody wrote without the passphrase: it reads whatever password is
     * given, so nothing about it was ever checked against the passphrase.
     * Its digest matching the manifest says only that the manifest and the
     * member agree — which an author controlling both makes trivially true.
     *
     * **A member with no bytes is the one exception.** There is nothing to
     * encrypt in it, and libzip builds differ on whether they say so
     * anyway. What it can carry is nothing only because
     * {@see digestOfMember()} reads one byte past the declared size and
     * refuses a member that has one (issue #1521): an entry declaring 0
     * bytes while decompressing to more used to pass here.
     *
     * @throws BackupException
     */
    private function assertMemberEncrypted(string $name): void
    {
        $stat = $this->zip->statName($name);
        if ($stat === false) {
            return;
        }
        if ($stat['encryption_method'] === \ZipArchive::EM_AES_256 || (int) $stat['size'] === 0) {
            return;
        }

        throw new BackupException(
            'Cette sauvegarde portable contient un fichier qui n\'est pas chiffré : elle a été modifiée après sa '
            . 'création. Rien n\'a été modifié. Restaurez une copie intacte.',
            0,
            new \RuntimeException('Portable member is not AES-256 encrypted: ' . $name)
        );
    }

    /**
     * Refuses a sealed secret that is absent, or larger than a sealed
     * secret can be.
     *
     * @throws BackupException
     */
    private function assertSealedSecretFits(string $member): void
    {
        $stat = $this->zip->statName($member);
        if ($stat === false) {
            throw new BackupException(
                'Cette sauvegarde portable ne contient pas les clés de chiffrement du site — elle ne peut pas '
                . 'servir à repartir ailleurs.',
                0,
                new \RuntimeException('Missing sealed secret member: ' . $member)
            );
        }
        if ((int) $stat['size'] > self::MAX_SEALED_SECRET_BYTES) {
            throw new BackupException(
                'Cette sauvegarde portable annonce des clés de chiffrement d\'une taille impossible — elle ne '
                . 'peut pas servir à repartir ailleurs.',
                0,
                new \RuntimeException('Oversized sealed secret member: ' . $member)
            );
        }
    }

    /**
     * The declared uncompressed size of a member, or null when the archive
     * does not hold it — refusing outright anything past the ceiling.
     *
     * @throws BackupException
     */
    private function ceilingCheckedSize(string $name): ?int
    {
        $stat = $this->zip->statName($name);
        if ($stat === false) {
            return null;
        }
        if ((int) $stat['size'] > self::MAX_RESTORE_UNCOMPRESSED_BYTES) {
            throw new BackupException('Archive de sauvegarde trop volumineuse une fois décompressée.');
        }

        return (int) $stat['size'];
    }

    /**
     * The two secrets, unsealed, keyed by where they belong on the restored
     * installation (relative to the install root).
     *
     * The destination comes from the manifest's `restore_target` rather
     * than from the member's own name, which deliberately says nothing
     * about where it goes — see {@see PortableManifest::SECRET_MEMBERS}.
     *
     * @return array<string, string> restore target => plaintext bytes
     * @throws BackupException
     */
    public function unsealSecrets(): array
    {
        $secrets = [];

        foreach (PortableManifest::SECRET_MEMBERS as $liveRelativePath => $member) {
            // Against the sealed-secret ceiling, before the read rather
            // than after it. These two are small by construction — a key
            // and an encrypted settings blob — but "by construction" is a
            // fact about archives we wrote, and this class exists to read
            // the ones we did not. They are also the only members read
            // whole rather than streamed, because they are unsealed rather
            // than copied.
            $this->assertSealedSecretFits($member);

            $sealed = $this->zip->getFromName($member);
            if ($sealed === false) {
                throw new BackupException(
                    'Cette sauvegarde portable ne contient pas les clés de chiffrement du site — elle ne peut pas '
                    . 'servir à repartir ailleurs.',
                    0,
                    new \RuntimeException('Missing sealed secret member: ' . $member)
                );
            }

            // **The destination comes from THIS side, never from the
            // archive.** The manifest records a `restore_target` for each
            // secret, and reading it back would be reading a filesystem
            // path out of a document the archive's author wrote. The
            // manifest is encrypted, but with a key derived from the
            // passphrase that same author chose — encryption proves who
            // sealed it, and here that is precisely the untrusted party.
            // A hostile archive handed over with its passphrase (the
            // ordinary way this feature is used: "here is your backup from
            // the old host") could then name `../../public/index.php` and
            // have plaintext it also chose written there.
            //
            // Nothing is lost by ignoring it: `SECRET_MEMBERS` is the same
            // map the writer used, and it lives here.
            $secrets['storage/' . $liveRelativePath] = SecretEnvelope::open($sealed, $this->keys->envelopeKey());
        }

        return $secrets;
    }

    /**
     * Refuse an archive whose decompressed data exceeds this.
     *
     * The same ceiling `BackupService` applies to an ordinary restore, and
     * for the same reason: every upload limit on the way in bounds the
     * COMPRESSED file, which says nothing about what it expands to. A
     * portable archive arrives by the same operator-facing upload route
     * the ordinary restore considers dangerous enough to vet.
     */
    private const MAX_RESTORE_UNCOMPRESSED_BYTES = 4 * 1024 * 1024 * 1024;

    /**
     * The entries a restore actually writes: the site's data, and nothing
     * else.
     *
     * Returned as an explicit list rather than filtered afterwards, because
     * there is no undoing an entry already written. See
     * {@see RESTORED_TREE} for why the code trees in the archive are not
     * among them.
     *
     * **Keyed by the entry's index** (issue #1521): the restore writes each
     * entry by its index, the one vetted here, to the canonical path given
     * as its value — never by handing names back to `extractTo()`, which
     * resolves a name to an entry on its own terms.
     *
     * @return array<int, string> entry index => canonical relative path
     * @throws BackupException
     */
    public function restorableEntries(): array
    {
        $entries = [];
        $uncompressed = 0;

        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $stat = $this->zip->statIndex($i);
            if ($stat === false) {
                throw new BackupException('Archive de sauvegarde illisible.');
            }

            // **An allow-list first.** `secrets/`, the manifest and
            // `database.sql` are outside `storage/`, so this one line
            // refuses them the way an allow-list does — by never having
            // said yes, rather than by naming each of them.
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (!str_starts_with($name, self::RESTORED_TREE)) {
                continue;
            }

            // **The name is judged as the filesystem will read it** (issue
            // #1103). The refusals below compare text prefixes, and
            // `storage/./temp/x` or `storage//keys/x` share none with the
            // trees they name — while `extractTo()` collapses both and
            // writes exactly there. So a name must already be canonical:
            // no `.`, `..` or empty segment (one trailing slash is a
            // directory entry, which is how a zip spells one), and no
            // control character. The writer produces nothing else, so an
            // archive that does is not ours, and is refused whole.
            if (!self::isCanonicalEntryName($name)) {
                throw new BackupException('Archive de sauvegarde invalide (chemin non autorisé).');
            }

            // **And inside `storage/`, the trees the WRITER never puts
            // there.** Being under `storage/` is not the same as being
            // data. `storage/temp/twig_cache/` holds compiled templates
            // that the next page render `include`s, so an archive able to
            // plant a file there is an archive able to run code on the
            // site restoring it — and the threat model here is explicitly
            // an archive a stranger hands over along with its passphrase.
            // `storage/keys` and `storage/config` are the live encryption
            // material, written deliberately from the sealed members and
            // never extracted as ordinary files.
            //
            // The list comes from the writer's own, so the two cannot
            // drift: an archive containing any of this is not one we
            // produced, and is refused rather than quietly filtered — the
            // same judgement as for a `..` below.
            // Compared case-INSENSITIVELY, unlike the allow-list above.
            // The two are not symmetrical on purpose: an entry named
            // `Storage/...` fails the allow-list and is simply skipped,
            // while `storage/Temp/twig_cache/x.php` would pass it — and on
            // a case-insensitive filesystem land in `storage/temp/` all the
            // same. A refusal whose subject is "where this file would end
            // up" has to reason about the filesystem's idea of sameness,
            // not PHP's.
            $lowered = strtolower($name);
            foreach (BackupService::NON_ARCHIVED_STORAGE_SUBDIRS as $subdir) {
                $forbidden = strtolower(self::RESTORED_TREE . $subdir);
                if ($lowered === $forbidden || str_starts_with($lowered, $forbidden . '/')) {
                    throw new BackupException(
                        'Archive de sauvegarde invalide (emplacement interdit).',
                        0,
                        new \RuntimeException('Refused portable entry outside the data trees: ' . $name)
                    );
                }
            }

            // A name that begins with `storage/` still has to BE inside
            // it. `extractTo()` normalises `..` itself, but an archive
            // containing one is not an archive we wrote — refuse it rather
            // than trust the library's normalisation, exactly as the
            // ordinary restore does.
            if ($name === '..'
                || str_contains($name, '/../')
                || str_ends_with($name, '/..')
                || preg_match('#^[A-Za-z]:#', $name) === 1
            ) {
                throw new BackupException('Archive de sauvegarde invalide (chemin non autorisé).');
            }

            // Symlinks are never restored: a later write would follow the
            // link out of the install root.
            $opsys = 0;
            $attr = 0;
            if ($this->zip->getExternalAttributesIndex($i, $opsys, $attr)
                && $opsys === \ZipArchive::OPSYS_UNIX
                && ((($attr >> 16) & 0xA000) === 0xA000)
            ) {
                throw new BackupException('Archive de sauvegarde invalide (lien symbolique).');
            }

            // **Only what the encrypted manifest names** (issue #1103, part
            // 2). Since format 3 every file of this tree is listed there
            // with its digest, and verifyDeclaredMembers() checks each one
            // before a byte is written. An entry the manifest does not name
            // is one somebody added without the passphrase — anybody able
            // to write to the remote destination can append one in clear,
            // CRC and all — so the archive is refused whole, before
            // extraction, rather than that entry quietly left out.
            $declared = $this->manifest['members'] ?? [];
            if (!is_array($declared) || !array_key_exists($name, $declared)) {
                throw new BackupException(
                    'Cette sauvegarde portable contient un fichier qu\'elle n\'annonce pas : elle a été modifiée '
                    . 'après sa création. Rien n\'a été modifié. Restaurez une copie intacte.',
                    0,
                    new \RuntimeException('Undeclared portable entry: ' . $name)
                );
            }

            // **Nothing a web server or PHP would execute is written**
            // (issue #1103). Under `storage/` the unit's data has opaque
            // names — EncryptedFileStorageService's random hex plus `.enc`
            // — so a PHP file or an `.htaccess` there is never data. It is
            // left out rather than refusing the archive: a deny-all
            // `.htaccess` the site itself placed in a storage directory is
            // archived like any file, and an archive this site produced
            // must stay restorable. Whatever already protects the
            // directory on disk stays untouched, since extraction only
            // ever adds.
            if (self::isExecutableEntryName($name)) {
                continue;
            }

            $uncompressed += (int) $stat['size'];
            if ($uncompressed > self::MAX_RESTORE_UNCOMPRESSED_BYTES) {
                throw new BackupException('Archive de sauvegarde trop volumineuse une fois décompressée.');
            }

            $entries[$i] = $name;
        }

        return $entries;
    }

    /**
     * Whether the archive carries anything under `storage/` at all —
     * before any entry is vetted or left out.
     *
     * The question {@see restorableEntries()} cannot answer on its own: an
     * empty list means either an archive with no site files, which is not
     * one of ours, or one whose every storage file was a file a web server
     * would run and was left out — a site whose `storage/` held nothing but
     * the deny-all `.htaccess` it wrote itself. The first is refused; the
     * second restores its database and keys and extracts nothing.
     */
    public function hasStorageMembers(): bool
    {
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $name = $this->zip->getNameIndex($i);
            if ($name !== false && str_starts_with(str_replace('\\', '/', $name), self::RESTORED_TREE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $name is spelled the one way the filesystem will read it:
     * slash-separated, with no empty, `.` or `..` segment and no control
     * character. A single trailing slash is allowed — that is a directory
     * entry, as every zip writer spells one.
     */
    private static function isCanonicalEntryName(string $name): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return false;
        }

        $segments = explode('/', str_ends_with($name, '/') ? substr($name, 0, -1) : $name);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether Apache or PHP would act on a file of this name: a per-
     * directory configuration file, or a PHP-family extension anywhere in
     * the name — `photo.php.jpg` included, which an `AddHandler` runs.
     * Case-insensitive, for the reason the forbidden-tree check is.
     */
    private static function isExecutableEntryName(string $name): bool
    {
        $basename = strtolower(basename(rtrim($name, '/')));

        return in_array($basename, ['.htaccess', '.htpasswd', '.user.ini'], true)
            || preg_match('/\.(php\d*|phtml|pht|phps|phpt|phar)(\.|$)/', $basename) === 1;
    }

    /** The open handle, for the caller that extracts. */
    public function handle(): \ZipArchive
    {
        return $this->zip;
    }
}
