<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Portable;

use Core\Maintenance\BackupException;
use Core\Maintenance\BackupService;
use Core\Security\SecretManager;
use Core\View\CompiledTemplateCache;
use Core\Statistics\InstallationIdentityService;

/**
 * What a portable restore does that an ordinary one does not.
 *
 * An ordinary restore puts an installation back the way it was. A portable
 * restore puts a *different* installation's contents onto *this* machine,
 * and the difference is the whole of this class: the keys have to be
 * installed rather than extracted, the credentials of the machine being
 * restored onto have to survive the contents arriving on top of them, and
 * the result has to be a new installation rather than a second copy of the
 * old one pretending to be it.
 *
 * The database dump and the schema migration are deliberately NOT here.
 * They are the same operations an ordinary restore performs, done by the
 * same code (`BackupService::restoreDatabase()`, `MigrationRunner`), and
 * duplicating them for this path is how the two would drift.
 */
final class PortableRestore
{
    /**
     * Secrets that belong to the MACHINE, never to the backup (D5).
     *
     * These name *where this installation lives* rather than what it
     * contains, and they are the most likely way to brick a fresh
     * installation with a successful restore: writing the origin's
     * `secrets.enc` wholesale hands the new site the old site's database
     * host, name and password — credentials that, on a different host, are
     * either wrong (the site cannot start) or, far worse, right for a
     * database that still belongs to the old installation.
     *
     * `base_url` is here for the same reason at a different layer: the
     * bootstrap copy in `secrets.enc` is inert once a site is initialised,
     * but leaving the origin's URL in it means the one place a diagnostic
     * looks disagrees with the running site.
     *
     * @var string[]
     */
    public const TARGET_OWNED_SECRETS = [
        'db_host',
        'db_port',
        'db_name',
        'db_user',
        'db_password',
        'base_url',
    ];

    /**
     * The setting recording where a restored installation came from.
     *
     * Named by the statistics module, which owns every `statistics_`
     * setting; this class is its only writer. The write below is an UPDATE
     * that tolerates finding nothing, because immediately after a restore
     * the database is the ORIGIN's, and an origin on an older ScoutMagic
     * has no such row. It is created on the next boot — which is why this
     * runs on the resume pass rather than inline, see
     * `Task\RestoreBackupHandler`.
     */
    public const RESTORED_FROM_SETTING = InstallationIdentityService::RESTORED_FROM_SETTING;

    /** What a failed write of the file trees says, whatever the entry. */
    private const EXTRACTION_FAILED = 'L\'extraction de la sauvegarde portable a échoué. Vérifiez l\'espace disque '
        . 'et les droits sur le dossier du site.';

    /**
     * @param string $basePath the install root everything is written
     *        relative to — never the repository, and never derived from
     *        anything the archive says
     * @param string $storagePath this installation's `storage/`, where the
     *        dump and the held-aside secrets are written
     */
    public function __construct(
        private readonly string $basePath,
        private readonly string $storagePath
    ) {
    }

    /**
     * The target's own encryption files, held aside before a restore
     * replaces them.
     *
     * **The safety backup cannot stand in for this**, and that is the
     * whole reason this exists: `BackupService::createFileBackup()`
     * excludes `storage/keys/` and `storage/config/` unconditionally —
     * secrets never travel in an ordinary archive — so the automatic
     * rollback restores the database and the file tree and silently leaves
     * whatever keys are on disk. On this path those are the ARCHIVE's, and
     * the two failure modes are both bad: the recovered installation ends
     * up unable to read its own restored data, or pointed at the origin's
     * database while the journal reports that the previous state came
     * back.
     *
     * A null value means the file was not there, which is the ordinary
     * case in the installation wizard and is itself worth restoring
     * faithfully — see {@see restoreSecretsSnapshot()}.
     *
     * @return array<string, string|null>
     */
    public function secretsSnapshot(): array
    {
        $snapshot = [];
        foreach ($this->writableSecretTargets() as $relativeTarget) {
            $absolute = $this->basePath . '/' . $relativeTarget;
            $contents = is_file($absolute) ? @file_get_contents($absolute) : false;
            $snapshot[$relativeTarget] = $contents === false ? null : $contents;
        }

        return $snapshot;
    }

    /**
     * Puts the snapshot back, and **deletes what was not there before**.
     *
     * The deletion half is not tidiness. On a fresh installation there are
     * no secrets to restore, so a failed restore that left the archive's
     * behind would leave `SecretManager::isInitialized()` answering true —
     * the wizard would then refuse the next attempt as "already
     * configured", on a site that has no database, no account and no way
     * forward. Removing them puts the operator back where they were: able
     * to try again.
     *
     * Best-effort by construction: this runs while something else has
     * already failed, and throwing here would replace a diagnosable
     * failure with a different one.
     *
     * @param array<string, string|null> $snapshot
     */
    public function restoreSecretsSnapshot(array $snapshot): void
    {
        foreach ($snapshot as $relativeTarget => $contents) {
            if (!in_array($relativeTarget, $this->writableSecretTargets(), true)) {
                continue;
            }

            $absolute = $this->basePath . '/' . $relativeTarget;
            if ($contents === null) {
                @unlink($absolute);
                continue;
            }

            @file_put_contents($absolute, $contents);
            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($absolute, 0600);
            }
        }
    }

    /**
     * Writes the snapshot somewhere that outlives this process, and
     * returns where.
     *
     * **Because a restore can fail on a later pass**, after the request
     * that took the snapshot is long gone. The migration is deferred to
     * the scheduler on the Maintenance path, and a failure there rolls
     * back the database and the file tree from the safety archive —
     * which structurally cannot carry `storage/keys/` or
     * `storage/config/` (see {@see secretsSnapshot()}). Held only in
     * memory, the target's own keys would be recoverable on the
     * synchronous failure and lost on the deferred one, which is the
     * worse of the two: the site comes back with its own database and
     * somebody else's key, and the journal reports a clean rollback.
     *
     * The file goes under `storage/temp`, which is the one tree a
     * rollback does not touch, no backup archive ever contains, and a
     * portable archive may not write into. What travels in the scheduler's
     * payload is this PATH — never the key material, which would then sit
     * in a database row read by anything that can read the queue.
     *
     * @param array<string, string|null> $snapshot
     * @throws BackupException
     */
    public function holdSecretsAside(array $snapshot): string
    {
        $directory = $this->storagePath . '/temp';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new BackupException('Le dossier temporaire du site n\'a pas pu être créé.');
        }

        $encoded = [];
        foreach ($snapshot as $relativeTarget => $contents) {
            // Base64 because these are key bytes, not text, and JSON is
            // the format the scheduler's own payloads already use.
            $encoded[$relativeTarget] = $contents === null ? null : base64_encode($contents);
        }

        $path = $directory . '/portable_secrets_' . bin2hex(random_bytes(8)) . '.json';
        if (@file_put_contents($path, (string) json_encode($encoded)) === false) {
            throw new BackupException('Les clés de ce site n\'ont pas pu être mises de côté avant la restauration.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($path, 0600);
        }

        return $path;
    }

    /**
     * Puts back a snapshot held aside by {@see holdSecretsAside()}, and
     * removes the file either way.
     *
     * Best-effort like {@see restoreSecretsSnapshot()}, and for the same
     * reason: this runs while something else has already failed.
     */
    public function restoreSecretsHeldAside(string $path): void
    {
        $this->restoreSecretsFromHold($path);
        @unlink($path);
    }

    /**
     * The same, keeping the file: a rollback that may be interrupted and
     * started again needs it until it has succeeded (issue #2139), and
     * deletes it then.
     */
    public function restoreSecretsFromHold(string $path): void
    {
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if ($raw === false) {
            return;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return;
        }

        $snapshot = [];
        foreach ($decoded as $relativeTarget => $contents) {
            if (!is_string($relativeTarget)) {
                continue;
            }
            $snapshot[$relativeTarget] = is_string($contents) ? (base64_decode($contents, true) ?: null) : null;
        }

        $this->restoreSecretsSnapshot($snapshot);
    }

    /**
     * The whole restore, in the order that matters, shared by both entry
     * points.
     *
     * The wizard and the scheduled task differ in what surrounds this —
     * one has a safety backup to take and a resume pass to queue, the
     * other migrates on the spot — but the middle is identical: put the
     * database back, put the data back, put the keys back. A copy of these
     * four steps in each caller would be a copy to keep in step, and the
     * order is not arbitrary: the secrets go in LAST, so that an
     * installation whose restore died half way still holds the keys to the
     * database it had before rather than the keys to one it never
     * received.
     *
     * The dump is written under `storage/` rather than the system temp
     * directory: it is the size of the whole database, and a shared host's
     * `/tmp` is routinely the smallest filesystem on the machine — the one
     * place a restore must not run out of room. It is removed in a
     * `finally`, whatever happens.
     *
     * The file entries are vetted FIRST, before the dump is even written.
     * They used to be vetted where they are used, inside
     * {@see extractFiles()}, which runs after the database has already been
     * replaced — so an archive carrying a `..` path, a symlink or a payload
     * over the ceiling was refused by an installation whose data had just
     * been overwritten with the origin's. That is the one order this class
     * promises not to use: the refusals exist so that a bad archive costs
     * nothing, and `PortableArchive::restorableEntries()` reads the zip's
     * central directory only, so hoisting it is free.
     *
     * @param array<string, mixed> $targetOwnedSecrets {@see installSecrets()}
     * @param \PDO $pdo The same target database used by $backupService.
     * @throws BackupException
     */
    public function apply(
        PortableArchive $archive,
        BackupService $backupService,
        array $targetOwnedSecrets,
        \PDO $pdo,
    ): void
    {
        $entries = $this->plannedEntries($archive);

        // **The keys are unsealed before anything is written** (#1245).
        // Unsealing writes nothing, and it is the one check that depends on
        // the passphrase itself — AES-GCM, not the zip's. It used to be the
        // last step, after the database had been replaced and the files
        // extracted, so an archive whose secrets would not open was refused
        // by an installation that no longer had its own data. An archive
        // that cannot give up its keys cannot serve a restore: it is refused
        // here, while the target is still whole.
        $secrets = $archive->unsealSecrets();
        // And the two halves must open EACH OTHER (#1228): a key that cannot
        // read its own secrets is an archive nothing can run from, and it is
        // found here, while the database and the files are still the site's.
        $this->assertTheKeyOpensTheSecrets($secrets);

        $dumpPath = $this->writeDump($archive);

        try {
            $backupService->restoreDatabase($dumpPath);
            // Before replacing files: use this version's loaded classes,
            // without requiring the restored schema to have been migrated.
            \Core\Security\SessionGeneration::invalidateRestoredDatabase($pdo);
        } finally {
            @unlink($dumpPath);
        }

        $this->extractFiles($archive, $entries);
        $this->installSecrets($archive, $targetOwnedSecrets, $secrets);
    }

    /**
     * The archive's database dump, written where the restore can read it.
     *
     * @throws BackupException
     */
    private function writeDump(PortableArchive $archive): string
    {
        // Through the archive, which checks the declared size against its
        // own ceiling before decompressing anything — a dump is the most
        // compressible member there is.
        $expected = $archive->databaseDumpSize();

        $directory = $this->storagePath . '/temp';
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new BackupException('Le dossier temporaire du site n\'a pas pu être créé.');
        }

        $path = $directory . '/portable_restore_' . bin2hex(random_bytes(8)) . '.sql';
        $destination = @fopen($path, 'wb');
        if ($destination === false) {
            throw new BackupException(
                'La base de données de l\'archive n\'a pas pu être écrite sur le disque — vérifiez les droits '
                . 'sur storage/.'
            );
        }

        // **Copied, never held.** The dump is the size of the whole
        // database and the ceiling above it is four gigabytes, which no
        // host has as `memory_limit`: reading it into a string first would
        // make the peak memory of a restore depend on the size of the site
        // being restored.
        //
        // **And bounded by the declared size, not merely compared to it
        // afterwards.** That number comes from the zip's central
        // directory, which is to say from whoever wrote the archive: an
        // entry may declare a few kilobytes and inflate to gigabytes,
        // DEFLATE ratios past 1000:1 being ordinary. An unbounded copy
        // would fill the disk and only then discover the disagreement, so
        // the cap goes on the copy itself.
        $source = $archive->databaseDumpStream();
        $written = @stream_copy_to_stream($source, $destination, $expected);

        // One byte past what was declared. Capping alone would turn a
        // payload longer than its own header claims into a SILENT
        // truncation — a dump cut at a statement boundary restores without
        // complaint, which is the failure this whole method is written
        // against.
        $overrun = @fread($source, 1);
        fclose($source);
        $closed = fclose($destination);

        // The BYTE COUNT, not just `false`. A quota reached mid-write
        // returns a short count and no error, and a dump truncated at a
        // statement boundary restores without complaint — leaving a site
        // with some of its tables and a message saying it succeeded.
        if (!$closed || $written === false || $written !== $expected || (is_string($overrun) && $overrun !== '')) {
            @unlink($path);

            throw new BackupException(
                'La base de données de l\'archive n\'a pas pu être écrite en entier sur le disque — vérifiez '
                . 'l\'espace disponible.'
            );
        }

        return $path;
    }

    /**
     * Extracts the file trees, and only those.
     *
     * `secrets/` and the manifest are excluded by
     * {@see PortableArchive::restorableEntries()} rather than deleted
     * afterwards: there is no un-writing an entry already written.
     *
     * **Each entry is written by its index, to the path computed here**
     * (issue #1521). `ZipArchive::extractTo()` took the vetted NAMES and
     * found the entries itself, and wrote each under its raw name: an entry
     * named `storage\x` beside the checked `storage/x` was compared as the
     * one and written as the other. Reading the vetted index and writing
     * the canonical path makes the file on disk the entry that was checked.
     *
     * @param array<int, string>|null $entries the vetted list, entry index
     *        => canonical relative path, when the caller has already
     *        obtained one — {@see apply()} does so before touching the
     *        database, so that a refusal costs nothing. Null means vet now,
     *        for a caller that extracts and nothing else.
     * @throws BackupException
     */
    public function extractFiles(PortableArchive $archive, ?array $entries = null): void
    {
        $entries ??= $this->plannedEntries($archive);

        // Whatever the guards above let through, no compiled template
        // survives a restore (issue #1103) — a failed one included: the
        // entries are written one by one and nothing undoes those written
        // before a failure, hence the finally.
        try {
            foreach ($entries as $index => $relativePath) {
                $this->writeEntry($archive->handle(), $index, $relativePath);
            }
        } finally {
            CompiledTemplateCache::clear($this->basePath);
        }
    }

    /**
     * One vetted entry, written where its canonical name says — a directory
     * created, a file copied in fixed-size pieces and bounded by the size
     * its header declares, one byte past it refused.
     *
     * @throws BackupException
     */
    private function writeEntry(\ZipArchive $zip, int $index, string $relativePath): void
    {
        $target = $this->basePath . '/' . rtrim($relativePath, '/');
        if (str_ends_with($relativePath, '/')) {
            if (!is_dir($target) && !@mkdir($target, 0755, true) && !is_dir($target)) {
                throw new BackupException(self::EXTRACTION_FAILED);
            }

            return;
        }

        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new BackupException(self::EXTRACTION_FAILED);
        }

        $stat = $zip->statIndex($index);
        $source = $zip->getStreamIndex($index);
        if ($stat === false || $source === false) {
            throw new BackupException(self::EXTRACTION_FAILED);
        }
        $declared = (int) $stat['size'];

        $destination = @fopen($target, 'wb');
        if ($destination === false) {
            fclose($source);
            throw new BackupException(self::EXTRACTION_FAILED);
        }

        $written = $declared > 0 ? @stream_copy_to_stream($source, $destination, $declared) : 0;
        $overrun = @fread($source, 1);
        fclose($source);
        $closed = fclose($destination);

        // The digest already refused a member longer than declared, before
        // anything was written; this is the same rule at the one place a
        // byte reaches the disk, so the two can never disagree.
        if (!$closed || $written !== $declared || (is_string($overrun) && $overrun !== '')) {
            @unlink($target);
            throw new BackupException(self::EXTRACTION_FAILED);
        }
    }

    /**
     * The entries this restore will write, refused here or nowhere.
     *
     * Separate from the extraction so that it can run before it — the whole
     * point being that {@see PortableArchive::restorableEntries()} reads
     * nothing but the zip's central directory, and so can be asked while
     * the installation being restored onto is still entirely intact.
     *
     * @return array<int, string> entry index => canonical relative path
     * @throws BackupException
     */
    private function plannedEntries(PortableArchive $archive): array
    {
        $entries = $archive->restorableEntries();
        // Empty because the archive has no site files at all: not one of
        // ours. Empty because each of them was a file a web server would
        // run, left out on purpose (issue #1103): the database and the keys
        // still restore, and nothing is extracted.
        if ($entries === [] && !$archive->hasStorageMembers()) {
            throw new BackupException('Cette sauvegarde portable ne contient aucun fichier à restaurer.');
        }

        return $entries;
    }

    /**
     * Installs the origin's encryption keys, keeping this machine's
     * database credentials (D5).
     *
     * The sequence is the delicate part:
     *
     * 1. the origin's `master.key` is written — without it, nothing else
     *    here can be read;
     * 2. the origin's `secrets.enc` is written — which at this instant
     *    still carries the ORIGIN's database credentials;
     * 3. it is immediately re-opened with the key from step 1, the
     *    machine's own credentials are put back, and it is written again.
     *
     * Step 3 is not a tidy-up: between steps 2 and 3 the installation is
     * pointing at somebody else's database, and that window is exactly why
     * this is one method rather than three calls a caller could interleave
     * or forget the end of.
     *
     * @param array<string, mixed> $targetOwnedSecrets this machine's values
     *        for {@see TARGET_OWNED_SECRETS}; on a fresh install these come
     *        from the wizard's own form, on an existing one from the
     *        secrets being replaced. A key absent here is simply not
     *        overridden — the wizard has no `base_url` to give at the step
     *        where the restore happens.
     * @param array<string, string>|null $unsealed the archive's secrets, when
     *        the caller has already unsealed them — {@see apply()} does so
     *        before touching the database, so that keys that will not open
     *        cost nothing. Null means unseal now.
     * @throws BackupException
     */
    public function installSecrets(
        PortableArchive $archive,
        array $targetOwnedSecrets,
        ?array $unsealed = null
    ): void {
        $secrets = $unsealed ?? $archive->unsealSecrets();

        // Before the first byte reaches the disk: a direct caller (the
        // installation wizard) has no rollback to fall back on, and would be
        // left with a key and a blob that open nothing and without its own
        // database credentials (#1228).
        $this->assertTheKeyOpensTheSecrets($secrets);

        foreach ($secrets as $relativeTarget => $plaintext) {
            // Belt and braces over {@see PortableArchive::unsealSecrets()},
            // which already derives these paths locally rather than reading
            // them out of the archive. This method is public and writes
            // files: the day a second caller hands it a map built some
            // other way, the difference between a fixed vocabulary and a
            // string joined onto the install root is arbitrary file write.
            // Two known names, compared whole — no traversal to reason
            // about, because nothing is parsed.
            if (!in_array($relativeTarget, $this->writableSecretTargets(), true)) {
                throw new BackupException(
                    'Cette sauvegarde portable désigne un emplacement de clé que ce site refuse d\'écrire.',
                    0,
                    new \RuntimeException('Refused portable secret destination: ' . $relativeTarget)
                );
            }

            $absolute = $this->basePath . '/' . $relativeTarget;
            $directory = dirname($absolute);
            if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new BackupException(
                    'Le dossier des clés du site n\'a pas pu être créé. Vérifiez les droits sur storage/.',
                    0,
                    new \RuntimeException('Cannot create secret directory: ' . $directory)
                );
            }
            if (@file_put_contents($absolute, $plaintext) === false) {
                throw new BackupException(
                    'Les clés de chiffrement n\'ont pas pu être écrites. Vérifiez les droits sur storage/.',
                    0,
                    new \RuntimeException('Cannot write restored secret: ' . $absolute)
                );
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($absolute, 0600);
            }
        }

        $this->putBackTargetCredentials($targetOwnedSecrets);
    }

    /**
     * Refuses an archive whose master key does not open its own secrets,
     * without anything having been written (issue #1228).
     *
     * Both are in memory by now — unsealed from the archive — so the answer
     * costs no file on the site's disk. What was found only AFTER the
     * writing (`putBackTargetCredentials()` re-opens what it just wrote) is
     * now found before; that later check stays, as the last word on what
     * actually reached the disk.
     *
     * @param array<string, string> $secrets restore target => plaintext bytes
     * @throws BackupException
     */
    private function assertTheKeyOpensTheSecrets(array $secrets): void
    {
        $key = $secrets['storage/keys/master.key'] ?? null;
        $blob = $secrets['storage/config/secrets.enc'] ?? null;
        if ($key === null || $blob === null) {
            // Nothing to compare: the caller's own vocabulary check names
            // what is missing or refused.
            return;
        }

        try {
            SecretManager::open($key, $blob);
        } catch (\Throwable $e) {
            throw new BackupException(
                'Les clés de cette sauvegarde ne permettent pas de lire ses propres secrets — l\'archive est '
                . 'inutilisable.',
                0,
                $e
            );
        }
    }

    /**
     * The only paths a portable restore may write a secret to.
     *
     * Computed from the writer's own map rather than copied beside it: a
     * second hand-written list is a second list to keep right, and the day
     * it fell behind this guard would start refusing honest archives —
     * a fixed vocabulary that has quietly become the wrong one. Compared
     * as whole strings, so there is no path to parse and therefore nothing
     * for a traversal to hide in.
     *
     * @return string[]
     */
    private function writableSecretTargets(): array
    {
        $targets = [];
        foreach (array_keys(PortableManifest::SECRET_MEMBERS) as $liveRelativePath) {
            $targets[] = 'storage/' . $liveRelativePath;
        }

        return $targets;
    }

    /**
     * Re-opens the freshly installed `secrets.enc` and restores this
     * machine's own entries in it.
     *
     * @param array<string, mixed> $targetOwnedSecrets
     * @throws BackupException
     */
    private function putBackTargetCredentials(array $targetOwnedSecrets): void
    {
        $manager = new SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        );

        try {
            $secrets = $manager->readSecrets();
        } catch (\Throwable $e) {
            // The key and the blob have just been written together, from
            // one archive, so this means the archive's own two halves do
            // not match each other — not a wrong passphrase, which was
            // settled long before anything was written.
            throw new BackupException(
                'Les clés de cette sauvegarde ne permettent pas de lire ses propres secrets — l\'archive est '
                . 'inutilisable.',
                0,
                $e
            );
        }

        foreach (self::TARGET_OWNED_SECRETS as $key) {
            if (array_key_exists($key, $targetOwnedSecrets)) {
                $secrets[$key] = $targetOwnedSecrets[$key];
            }
        }

        $manager->writeSecrets($secrets);
    }

    /**
     * Makes the restored installation a NEW one rather than a second copy
     * of the old.
     *
     * Three things, and each is a different kind of "the old site is still
     * in here":
     *
     * - **A new identity (D6).** The installation identifier is blanked
     *   rather than replaced, so `InstallationIdentityService` mints and
     *   claims the next one through the path that already handles
     *   concurrency. Two installations reporting the same identifier would
     *   not read as two sites; they would read as one site with impossible
     *   statistics.
     * - **Where it came from.** The origin's identifier is kept, once, so
     *   supervision can relate the two installations without merging them,
     *   and so the old one going quiet reads as a move rather than an
     *   abandonment.
     * - **The push subscriptions go.** A service worker is bound to its
     *   origin; carried to another domain, every endpoint is dead and each
     *   send would collect a 410 before pruning it. Emptying the table
     *   follows the precedent of the notification migration's `TRUNCATE`
     *   (ARCHITECTURE.md §8.24): this is ephemeral operational state, never
     *   a register.
     *
     * Runs on the resume pass, after the migration — by then the schema
     * matches the code and every setting row this touches exists.
     *
     * @param string|null $baseUrl this machine's own URL, when the caller
     *        knows it; null leaves whatever the restore brought.
     */
    public function adoptNewIdentity(\PDO $pdo, ?string $originInstallationId, ?string $baseUrl): void
    {
        $this->writeSetting($pdo, InstallationIdentityService::INSTALLATION_ID_SETTING, '');

        if ($originInstallationId !== null) {
            $this->writeSetting($pdo, self::RESTORED_FROM_SETTING, $originInstallationId);
        }
        if ($baseUrl !== null && $baseUrl !== '') {
            $this->writeSetting($pdo, 'base_url', $baseUrl);
        }

        // Guarded, because this can run against a schema the migration has
        // not finished bringing forward: the dump is the ORIGIN's, and an
        // origin old enough may predate this table. A table that is not
        // there holds no subscriptions, which is the state this line is
        // trying to reach — so its absence is the outcome, not an error.
        try {
            $pdo->exec('DELETE FROM push_subscriptions');
        } catch (\PDOException) {
            // Nothing to empty.
        }
    }

    /**
     * Updates a setting row if it is there.
     *
     * Deliberately an UPDATE and not an upsert: `settings` rows carry a
     * label, a type and a default that only the module registering them
     * knows, and inventing those here would produce a row that looks
     * registered and behaves like nothing. A row that does not exist yet
     * is created on the next boot with its proper declaration — and for the
     * identifier, absent and blank mean the same thing to
     * `InstallationIdentityService`, which is exactly the outcome wanted.
     */
    private function writeSetting(\PDO $pdo, string $key, string $value): void
    {
        $statement = $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?');
        $statement->execute([$value, $key]);
    }
}
