<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Policy;

use Core\Config\AppClock;
use Core\Database\ConstraintViolation;
use Core\Journal\JournalService;

/**
 * Archiving one text of the privacy policy as a version, and saying so in
 * the journal (chantier RGPD #1672, IT-06 and IT-07).
 *
 * Two steps on purpose. {@see archive()} only writes the row, so a caller
 * can do it inside its own transaction — the configuration page saving the
 * unit's text archives it in the same transaction as the text itself —;
 * {@see announce()} writes the journal line once that is committed, at
 * best: a journal that cannot be written must not take the page, the
 * sign-in or a save down with it.
 */
final class PolicyArchive
{
    public function __construct(
        private readonly PrivacyPolicyVersionRepository $versions,
        private readonly ?JournalService $journal = null
    ) {
    }

    /**
     * The archived row of $html, inserted first if there is none.
     * `created` says whether this call inserted it — only then is there
     * something to announce.
     *
     * Two requests archiving the same text at once both insert on the
     * unique index of the hash: the loser catches the duplicate and reads
     * the winner's row back.
     *
     * @return array{version: PrivacyPolicyVersion, created: bool}
     */
    public function archive(string $html, ?int $author): array
    {
        $hash = PrivacyPolicyVersion::hashOf($html);
        $existing = $this->versions->findByHash($hash);
        if ($existing !== null) {
            return ['version' => $existing, 'created' => false];
        }

        $candidate = PrivacyPolicyVersion::of($html, AppClock::now(), $author);
        try {
            $inserted = $this->versions->insert($candidate);
        } catch (\PDOException $e) {
            // Only the foreign key's refusal is retried: any other failure
            // — a deadlock above all, after which the engine has already
            // rolled the caller's whole transaction back — is thrown, so
            // that the save around it aborts rather than carrying on in
            // autocommit.
            if ($author === null || !ConstraintViolation::isMissingReference($e)) {
                throw $e;
            }
            // The author's account went between the two reads: the
            // foreign key refuses the row. The version is archived
            // without an author rather than not at all.
            $candidate = PrivacyPolicyVersion::of($html, $candidate->createdAt, null);
            $inserted = $this->versions->insert($candidate);
        }

        if (!$inserted) {
            // Another request archived the same text first: its row wins.
            // Read as committed, not through the snapshot the look-up
            // above fixed, in which that row does not exist yet.
            return [
                'version' => $this->versions->findByHashLatest($hash)
                    ?? throw new \RuntimeException('A privacy policy version collides with another text.'),
                'created' => false,
            ];
        }

        return ['version' => $candidate, 'created' => true];
    }

    /** Whether $html is archived as a version — byte for byte, by its hash. */
    public function isArchived(string $html): bool
    {
        return $this->versions->findByHash(PrivacyPolicyVersion::hashOf($html)) !== null;
    }

    /**
     * `core` / `privacy_policy_version_created`, with where the text came
     * from: the living notice, the unit's hand, or an AI draft the unit
     * saved. At best — the version is committed by now, and the PHP error
     * log says when the line is missing.
     */
    public function announce(PrivacyPolicyVersion $version, string $origin): void
    {
        try {
            $this->journal?->log(
                'core',
                'privacy_policy_version_created',
                'info',
                'Nouvelle version de la politique de protection des données archivée.',
                ['version' => $version->version, 'origin' => $origin],
                $version->createdByUserAccountId
            );
        } catch (\Throwable $e) {
            error_log(
                'ScoutMagic: privacy policy version ' . $version->version
                    . ' archived without its journal line (' . $e::class . ').'
            );
        }
    }
}
