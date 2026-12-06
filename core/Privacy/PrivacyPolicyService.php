<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Config\AppClock;
use Core\Config\SettingException;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;

/**
 * The privacy policy in force, its archived versions and the record of who
 * took note of which (chantier RGPD #1672, IT-06).
 *
 * **One reading of the text in force**: {@see source()}, behind
 * {@see currentHtml()} and {@see current()}. The page `/rgpd`, the
 * configuration page, the rental request and the login form all go through
 * it, so they cannot disagree on what is published. `currentHtml()` only
 * reads — the configuration page's preview archives nothing —; `current()`
 * is the read that archives.
 *
 * **Archived on read** ({@see current()}): the text reaches the site
 * through several doors — the live notice, which changes the moment a
 * module is enabled; a text saved by hand; a text the AI wrote in a
 * background task — and only one of them passes through a controller.
 * Whoever reads the text first after it changed archives it. Two requests
 * doing so at once both insert on the unique index of the hash: the loser
 * catches the duplicate and reads the winner's row back.
 *
 * The text is hashed BEFORE the date is put into it, and the date shown is
 * the version's own `created_at` (PrivacyPolicyVersion::renderedHtml()):
 * nothing in the text may vary from one request to the next, or every
 * reading would make a version.
 */
class PrivacyPolicyService
{
    /** Where the text in force lives when the unit wrote or generated one. */
    public const STORED_TEXT_KEY = 'rgpd.text';

    /**
     * How long an acknowledgement is kept, beyond the latest of an address
     * a member of the current year is attached to (IT-06, « Décidé »), and
     * how old an uncited version must be before it goes.
     */
    public const RETENTION_YEARS = 3;

    /**
     * The version {@see current()} last found in force, kept as a setting so
     * the daily purge — which cannot render the live notice the way a page
     * does — never deletes it, even when an older text came back into force
     * and it is not the version archived last. Written only when it changes.
     */
    public const IN_FORCE_SETTING = 'privacy_policy_version_in_force';

    /** The current version, once per request: read, archived if need be. */
    private ?PrivacyPolicyVersion $current = null;

    public function __construct(
        private readonly SettingService $settings,
        private readonly EditableContentService $editableContent,
        private readonly RgpdContentService $rgpdContent,
        private readonly PrivacyPolicyVersionRepository $versions,
        private readonly PolicyAcknowledgementRepository $acknowledgements,
        private readonly ?JournalService $journal = null
    ) {
    }

    /**
     * The text in force, without its date: the live notice in the
     * « Par défaut » mode or when no text is stored, the unit's text
     * otherwise.
     */
    public function currentHtml(): string
    {
        return $this->source()['html'];
    }

    /**
     * The version in force, archived first if this text never was. Read
     * once per request.
     */
    public function current(): PrivacyPolicyVersion
    {
        $source = $this->source();
        $hash = PrivacyPolicyVersion::hashOf($source['html']);
        if ($this->current !== null && $this->current->textHash === $hash) {
            return $this->current;
        }

        return $this->current = $this->inForce($this->archived($source, $hash));
    }

    /**
     * Whether $version is the text in force — compared on the hash of the
     * live text, so serving an archive never has to archive anything.
     */
    public function isInForce(PrivacyPolicyVersion $version): bool
    {
        return hash_equals($version->textHash, PrivacyPolicyVersion::hashOf($this->source()['html']));
    }

    /**
     * The archived row of this text, inserted first if there is none.
     *
     * @param array{html: string, origin: string} $source
     */
    private function archived(array $source, string $hash): PrivacyPolicyVersion
    {
        $existing = $this->versions->findByHash($hash);
        if ($existing !== null) {
            return $existing;
        }

        $author = $source['origin'] === PrivacyPolicyVersion::ORIGIN_NOTICE
            ? null
            : $this->editableContent->getLastModifiedBy(self::STORED_TEXT_KEY);
        $candidate = PrivacyPolicyVersion::of($source['html'], AppClock::now(), $author);

        try {
            $inserted = $this->versions->insert($candidate);
        } catch (\PDOException $e) {
            if ($author === null) {
                throw $e;
            }
            // The author's account went between the two reads: the
            // foreign key refuses the row. The version is archived
            // without an author rather than not at all.
            $candidate = PrivacyPolicyVersion::of($source['html'], $candidate->createdAt, null);
            $inserted = $this->versions->insert($candidate);
        }

        if (!$inserted) {
            // Another request archived the same text first: its row wins.
            return $this->versions->findByHash($hash)
                ?? throw new \RuntimeException('A privacy policy version collides with another text.');
        }

        // The version is committed: a journal that cannot be written must
        // not take the page and the sign-in down with it. The line is
        // then missing, and the PHP error log says so.
        try {
            $this->journal?->log(
                'core',
                'privacy_policy_version_created',
                'info',
                'Nouvelle version de la politique de protection des données archivée.',
                ['version' => $candidate->version, 'origin' => $source['origin']],
                $candidate->createdByUserAccountId
            );
        } catch (\Throwable $e) {
            error_log(
                'ScoutMagic: privacy policy version ' . $candidate->version
                    . ' archived without its journal line (' . $e::class . ').'
            );
        }

        return $candidate;
    }

    /**
     * Remember $version as the one in force ({@see IN_FORCE_SETTING}),
     * at best: a failure leaves the purge protecting the version archived
     * last only, as it would anyway.
     */
    private function inForce(PrivacyPolicyVersion $version): PrivacyPolicyVersion
    {
        try {
            if ((string) $this->settings->get(self::IN_FORCE_SETTING, null, '') !== $version->version) {
                $this->settings->setInternal(self::IN_FORCE_SETTING, $version->version);
            }
        } catch (SettingException) {
            // Not declared by this composition root (public/index.php
            // declares it): nothing is kept, and the purge protects the
            // version archived last only.
        } catch (\Throwable $e) {
            error_log('ScoutMagic: the privacy policy version in force could not be recorded (' . $e::class . ').');
        }

        return $version;
    }

    /** An archived version, or null — unknown, or not a version name at all. */
    public function find(string $version): ?PrivacyPolicyVersion
    {
        if (!PrivacyPolicyVersion::isWellFormed($version)) {
            return null;
        }
        if ($this->current !== null && $this->current->version === $version) {
            return $this->current;
        }

        return $this->versions->find($version);
    }

    /**
     * The version a ticked box stands for: the one the form showed, when
     * it names an archived version — a stale one included, since a stale
     * version does not block the login and is what the person read — and
     * the version in force for anything else (a form from before IT-06, or
     * one that could not say). Null when even that cannot be read.
     */
    public function acknowledgedVersion(?string $shown): ?string
    {
        try {
            if ($shown !== null && $this->find($shown) !== null) {
                return $shown;
            }

            return $this->current()->version;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Record that $email took note of the policy when its session opened.
     * No journal line: it would be one per sign-in, and the table holds it.
     */
    public function acknowledge(?int $userAccountId, string $email, ?string $shown): void
    {
        $version = $this->acknowledgedVersion($shown);
        if ($version === null || trim($email) === '') {
            return;
        }

        $this->acknowledgements->record($userAccountId, $email, $version, AppClock::now());
    }

    /**
     * The text in force and where it came from, for the journal line of a
     * new version.
     *
     * @return array{html: string, origin: string}
     */
    private function source(): array
    {
        $mode = (string) $this->settings->get('rgpd_generation_mode', null, 'default');
        if ($mode !== 'default') {
            $stored = (string) ($this->editableContent->get(self::STORED_TEXT_KEY, '') ?? '');
            if (trim($stored) !== '') {
                return [
                    'html' => $stored,
                    'origin' => $mode === 'ai' ? PrivacyPolicyVersion::ORIGIN_AI : PrivacyPolicyVersion::ORIGIN_EDIT,
                ];
            }
        }

        return ['html' => $this->rgpdContent->getDefaultContent(), 'origin' => PrivacyPolicyVersion::ORIGIN_NOTICE];
    }
}
