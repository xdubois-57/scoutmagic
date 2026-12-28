<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

class SecretManager
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const KEY_LENGTH = 32;

    public function __construct(
        private string $masterKeyPath,
        private string $secretsPath
    ) {
    }

    /**
     * Check whether the site has been initialized (secrets file exists and is readable).
     */
    public function isInitialized(): bool
    {
        return file_exists($this->secretsPath) && is_readable($this->secretsPath)
            && file_exists($this->masterKeyPath) && is_readable($this->masterKeyPath);
    }

    /**
     * Generate a new master key file. Only called during installation.
     * Creates parent directories if needed. Sets file permissions to 0600.
     * Throws if master.key already exists (safety: never overwrite).
     */
    public function generateMasterKey(): void
    {
        if (file_exists($this->masterKeyPath)) {
            throw new \RuntimeException('Master key already exists. Refusing to overwrite for safety.');
        }

        $dir = dirname($this->masterKeyPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        // A short write leaves a key nothing can use, and which the next
        // attempt would find already there.
        if (@file_put_contents($this->masterKeyPath, random_bytes(self::KEY_LENGTH)) !== self::KEY_LENGTH) {
            @unlink($this->masterKeyPath);
            throw new MasterKeyException(
                'la clé de chiffrement du site (storage/keys/master.key) n\'a pas pu être écrite. Vérifiez '
                . 'l\'espace disque et les droits d\'écriture sur storage/keys/, puis réessayez.'
            );
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($this->masterKeyPath, 0600);
        }
    }

    /**
     * The key the installation will use: the one already there when it is a
     * valid one, a new one otherwise. Says whether it was created here.
     *
     * A key without a secrets file is what a full reset left behind before
     * issue #2138. Refusing it made every later installation fail; it opens
     * nothing any more, and is as good a key as a new one.
     *
     * @return bool true when the key was created by this call — the only
     *         case where a failed installation may delete it
     * @throws MasterKeyException when the file there is not a key, or when a
     *         new one cannot be written
     */
    public function ensureMasterKey(): bool
    {
        if (!file_exists($this->masterKeyPath)) {
            $this->generateMasterKey();

            return true;
        }

        $key = @file_get_contents($this->masterKeyPath);
        if ($key === false) {
            throw new MasterKeyException(
                'le fichier storage/keys/master.key existe, mais le site ne peut pas le lire. Vérifiez ses '
                . 'droits, puis réessayez.'
            );
        }
        if (strlen($key) !== self::KEY_LENGTH) {
            throw new MasterKeyException(sprintf(
                'le fichier storage/keys/master.key n\'est pas une clé valide : il fait %d octets au lieu de %d. '
                . 'Retirez-le de l\'hébergement par FTP, puis relancez l\'installation.',
                strlen($key),
                self::KEY_LENGTH
            ));
        }

        return false;
    }

    /**
     * Read and decrypt all secrets. Returns associative array.
     * Throws if master key or secrets file is missing.
     *
     * @return array<string, mixed>
     */
    public function readSecrets(): array
    {
        if (!file_exists($this->masterKeyPath)) {
            throw new \RuntimeException('Master key file not found: ' . $this->masterKeyPath);
        }

        if (!file_exists($this->secretsPath)) {
            throw new \RuntimeException('Secrets file not found: ' . $this->secretsPath);
        }

        $key = $this->getMasterKey();
        $encoded = file_get_contents($this->secretsPath);

        if ($encoded === false) {
            throw new \RuntimeException('Cannot read secrets file.');
        }

        return self::open($key, $encoded);
    }

    /**
     * Decrypts the bytes of a `secrets.enc` with a master key, both held in
     * memory — whether THIS key opens THESE secrets, asked without either
     * file being on the disk of the site (issue #1228: a portable restore
     * must know that the two halves of an archive belong together BEFORE it
     * writes them over the site's own).
     *
     * @param string $masterKey the 32 key bytes
     * @param string $encoded   the content of the secrets file
     * @return array<string, mixed>
     * @throws \RuntimeException when the key is not 32 bytes
     * @throws DecryptionException when the data is not a sealed secrets file
     *         this key opens
     */
    public static function open(string $masterKey, string $encoded): array
    {
        if (strlen($masterKey) !== self::KEY_LENGTH) {
            throw new \RuntimeException('Master key is invalid (must be exactly 32 bytes).');
        }
        $key = $masterKey;

        $raw = base64_decode($encoded, true);

        if ($raw === false || strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH + 1) {
            throw new DecryptionException('Secrets file is corrupted or invalid.');
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, -self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH, -self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new DecryptionException('Failed to decrypt secrets. Key may be wrong or data corrupted.');
        }

        $decoded = json_decode($plaintext, true);

        if (!is_array($decoded)) {
            throw new DecryptionException('Decrypted secrets are not valid JSON.');
        }

        return $decoded;
    }

    /**
     * Encrypt and write secrets to disk. Creates file if it doesn't exist.
     *
     * @param array<string, mixed> $secrets
     */
    public function writeSecrets(array $secrets): void
    {
        if (!file_exists($this->masterKeyPath)) {
            throw new \RuntimeException('Master key file not found. Generate it first.');
        }

        $key = $this->getMasterKey();
        $plaintext = json_encode($secrets, JSON_THROW_ON_ERROR);

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            throw new \RuntimeException('Failed to encrypt secrets.');
        }

        $raw = $iv . $ciphertext . $tag;
        $encoded = base64_encode($raw);

        $dir = dirname($this->secretsPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        // The return value is checked, and that is not pedantry: every
        // caller that erases a secret — Core\Mail\Transport's provider
        // deletion among them — decides whether the thing the secret
        // described may go away, and decides it on this call not
        // throwing. A silent `false` here turns « the password is gone »
        // into « the password is still on disk and nothing knows it »,
        // which is precisely the failure `TransportService` orders its
        // steps to avoid.
        //
        // Written beside the file and renamed over it, never truncated in
        // place: this blob holds every secret the site has, and a process
        // that dies half-way through an in-place write leaves a file whose
        // GCM tag no longer checks — SMTP password, install identity and
        // backup passwords gone at once. A rename is atomic on the same
        // filesystem: a reader sees the old file or the new one.
        $temporary = $this->secretsPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
        // Short writes too: a disk that fills up mid-write can return a
        // byte count rather than false, and half a blob renamed over the
        // whole one is exactly what the rename is here to prevent.
        if (file_put_contents($temporary, $encoded) !== strlen($encoded)) {
            @unlink($temporary);
            throw new \RuntimeException('Failed to write the secrets file.');
        }
        // Same 0600 as the master key (generateMasterKey): defence in depth so
        // the encrypted blob isn't world-readable under a default umask on
        // shared hosting (audit hardening). Set before the rename, so the
        // live file is never readable by anybody else, not even briefly.
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($temporary, 0600);
        }
        if (!rename($temporary, $this->secretsPath)) {
            @unlink($temporary);
            throw new \RuntimeException('Failed to write the secrets file.');
        }
    }

    /**
     * Reads, changes and writes the secrets while holding an exclusive lock,
     * for a caller that changes one entry and must not lose another
     * process's change to a different one.
     *
     * writeSecrets() replaces the whole file, so two processes that each
     * read, add their own key and write, one after the other, keep only the
     * second key. That used to be rare — an installation, a settings
     * screen — and is routine since backup passwords live here (issue #619,
     * IT-03): a web request issues one while a cron purge forgets another.
     * The lock is advisory, on a file beside the secrets, and only callers
     * that come through here take it.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     *        receives the current secrets and returns the ones to write
     */
    public function updateSecrets(callable $change): void
    {
        $lock = @fopen($this->secretsPath . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open the secrets lock file.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock the secrets file.');
            }
            $this->writeSecrets($change($this->readSecrets()));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Read the master key bytes from disk.
     */
    private function getMasterKey(): string
    {
        $key = file_get_contents($this->masterKeyPath);

        if ($key === false || strlen($key) !== self::KEY_LENGTH) {
            throw new \RuntimeException('Master key is invalid (must be exactly 32 bytes).');
        }

        return $key;
    }
}
