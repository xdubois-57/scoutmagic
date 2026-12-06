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
use Core\Privacy\Policy\PolicyArchive;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;

/**
 * The privacy policy in force, its archived versions and the record of who
 * took note of which (chantier RGPD #1672, IT-06 and IT-07).
 *
 * **One document, read in ONE read** ({@see source()}). The text in force
 * is the unit's own text when it has one — the row of
 * {@see STORED_TEXT_KEY}, not empty — and the living notice otherwise,
 * which the site fills with the active modules and the real sub-processors
 * (RgpdContentService::getDefaultContent()). There is no mode any more
 * (IT-07 retired `rgpd_generation_mode`): IT-06 read a mode and then the
 * text it selected, and a reader between two saves could pair a mode with
 * a text from another instant and archive a text that was never in force.
 * Now the value and its author come from the same row, read once
 * (EditableContentService::getWithAuthor()), so no such pair can exist —
 * `Tests\Core\Privacy\PrivacyPolicySingleReadTest` holds it.
 *
 * **One write per change.** {@see saveUnitText()} writes the text, archives
 * it with its true origin (`edit` by hand, `ai` for a saved AI draft) and
 * records the facts it was written against, in one transaction;
 * {@see resetToNotice()} empties the text in a single statement. The row
 * is emptied rather than deleted: it then always exists, which is what
 * lets EditableContentService refuse it to the generic editing endpoints
 * whatever spelling they are sent (its RESERVED_KEYS).
 *
 * The page `/rgpd`, the configuration page, the rental request and the
 * login form all read through here, so they cannot disagree on what is
 * published. `currentHtml()` and `currentText()` only read — the
 * configuration page archives nothing —; `current()` is the read that
 * archives.
 *
 * **Archived on read** ({@see current()}): the living notice changes the
 * moment a module is enabled, without any save, so whoever reads it first
 * after it changed archives it (origin `notice`). Two requests doing so at
 * once both insert on the unique index of the hash: the loser catches the
 * duplicate and reads the winner's row back (PolicyArchive). A unit text
 * is archived by its save; one found unarchived on read — written past
 * {@see saveUnitText()}, by a superadmin through the generic editor — is
 * archived as `edit`, the unit's hand.
 *
 * The text is hashed BEFORE the date is put into it, and the date shown is
 * the version's own `created_at` (PrivacyPolicyVersion::renderedHtml()):
 * nothing in the text may vary from one request to the next, or every
 * reading would make a version.
 */
class PrivacyPolicyService
{
    /**
     * Where the unit's own text lives: empty (or absent) means the living
     * notice is in force. Reserved to superadmins in
     * EditableContentService::RESERVED_KEYS.
     */
    public const STORED_TEXT_KEY = 'privacy.policy_text';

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

    /**
     * The facts the unit's text was last saved or reviewed against
     * (RgpdContentService::factsFingerprint()), so a module enabled or a
     * sub-processor added since can be pointed out (IT-07, « Décidé »).
     * Empty for a text nobody saved since the facts were first recorded,
     * and for one saved while they could not be read (a module's provider
     * failing): either way nobody knows what the text was written against.
     */
    public const REVIEWED_FACTS_SETTING = 'privacy_policy_reviewed_facts';

    /** {@see reviewReason()}: the facts changed since the text was saved or reviewed. */
    public const REVIEW_FACTS_CHANGED = 'facts_changed';

    /**
     * {@see reviewReason()}: the facts the text was saved against were
     * never noted — it predates their record, or they were unreadable.
     */
    public const REVIEW_NOT_RECORDED = 'not_recorded';

    /** The current version, once per request: read, archived if need be. */
    private ?PrivacyPolicyVersion $current = null;

    private PolicyArchive $archive;

    public function __construct(
        private readonly SettingService $settings,
        private readonly EditableContentService $editableContent,
        private readonly RgpdContentService $rgpdContent,
        private readonly PrivacyPolicyVersionRepository $versions,
        private readonly PolicyAcknowledgementRepository $acknowledgements,
        ?JournalService $journal = null
    ) {
        $this->archive = new PolicyArchive($versions, $journal);
    }

    /** The text in force, without its date: the unit's text, or the living notice. */
    public function currentHtml(): string
    {
        return $this->source()['html'];
    }

    /**
     * The text in force and whether it is the unit's own — from the same
     * single read, for a page that says which of the two it shows.
     *
     * @return array{html: string, unitText: bool}
     */
    public function currentText(): array
    {
        $source = $this->source();

        return ['html' => $source['html'], 'unitText' => $source['origin'] !== PrivacyPolicyVersion::ORIGIN_NOTICE];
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

        $archived = $this->archive->archive($source['html'], $source['author']);
        if ($archived['created']) {
            $this->archive->announce($archived['version'], $source['origin']);
        }

        return $this->current = $this->inForce($archived['version']);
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
     * Publish $html as the unit's text: sanitised and written, archived as
     * a version with its origin, remembered as the version in force, the
     * facts it was written against recorded — in ONE transaction, so no
     * reader can see the text without its version or the version without
     * its text. $alsoInTheSameTransaction runs inside it last, and throwing
     * from it undoes everything (the AI draft is consumed that way, so a
     * draft cannot be saved twice nor a newer one in its place).
     *
     * @param string $origin PrivacyPolicyVersion::ORIGIN_EDIT or ::ORIGIN_AI
     * @param (callable(): void)|null $alsoInTheSameTransaction
     * @return string what was stored, which the sanitiser may have pruned
     * @throws \InvalidArgumentException when nothing is left to publish —
     *         an empty text is the living notice, {@see resetToNotice()}
     * @throws \RuntimeException when $alsoInTheSameTransaction refuses —
     *         nothing is then written
     */
    public function saveUnitText(
        string $html,
        string $origin,
        int $authorId,
        ?callable $alsoInTheSameTransaction = null
    ): string {
        if (!in_array($origin, [PrivacyPolicyVersion::ORIGIN_EDIT, PrivacyPolicyVersion::ORIGIN_AI], true)) {
            throw new \InvalidArgumentException('A unit text comes from an edit or from an AI draft.');
        }
        // Unreadable facts are recorded as none: REVIEW_NOT_RECORDED then
        // asks for a reread once they can be read again, rather than a
        // stale fingerprint passing for the one this text was saved against.
        $facts = $this->rgpdContent->factsFingerprint() ?? '';

        /** @var array{stored: string, version: PrivacyPolicyVersion, created: bool} $saved */
        $saved = $this->settings->transactionally(
            function () use ($html, $authorId, $facts, $alsoInTheSameTransaction): array {
                $stored = $this->editableContent->set(self::STORED_TEXT_KEY, $html, 'rich_text', $authorId);
                if (trim($stored) === '') {
                    throw new \InvalidArgumentException('Nothing is left of this text once sanitised.');
                }
                $archived = $this->archive->archive($stored, $authorId);
                $this->settings->setInternal(self::REVIEWED_FACTS_SETTING, $facts);
                try {
                    $this->settings->setInternal(self::IN_FORCE_SETTING, $archived['version']->version);
                } catch (SettingException) {
                    // Not declared by this composition root: see inForce().
                }
                if ($alsoInTheSameTransaction !== null) {
                    $alsoInTheSameTransaction();
                }

                return ['stored' => $stored] + $archived;
            }
        );

        if ($saved['created']) {
            $this->archive->announce($saved['version'], $origin);
        }
        $this->current = $saved['version'];

        return $saved['stored'];
    }

    /**
     * « Réinitialiser »: the unit's text goes and the living notice is in
     * force again — one statement, emptying the row (see the class
     * docblock for why it is not deleted). The notice is archived by its
     * first reading, like any change of the notice. Whether there was a
     * text to remove.
     */
    public function resetToNotice(int $authorId): bool
    {
        if (!$this->currentText()['unitText']) {
            return false;
        }
        $this->editableContent->set(self::STORED_TEXT_KEY, '', 'rich_text', $authorId);
        $this->current = null;

        return true;
    }

    /**
     * Why the unit's text should be reread, or null: nothing to say while
     * the living notice is in force — it follows the facts by itself —,
     * nor when the facts cannot be read whole (a module that could not
     * answer would otherwise look like a change).
     *
     * @return self::REVIEW_*|null
     */
    public function reviewReason(): ?string
    {
        if (!$this->currentText()['unitText']) {
            return null;
        }
        $now = $this->rgpdContent->factsFingerprint();
        if ($now === null) {
            return null;
        }
        $reviewed = (string) ($this->settings->get(self::REVIEWED_FACTS_SETTING, null, '') ?? '');
        if ($reviewed === '') {
            return self::REVIEW_NOT_RECORDED;
        }

        return hash_equals($reviewed, $now) ? null : self::REVIEW_FACTS_CHANGED;
    }

    /**
     * « Confirmer la relecture » : the unit's text stays as it is, and the
     * facts of today become the ones it was reviewed against. False when
     * there is nothing to review — no unit text, or facts unreadable now.
     */
    public function markReviewed(): bool
    {
        $now = $this->rgpdContent->factsFingerprint();
        if ($now === null || !$this->currentText()['unitText']) {
            return false;
        }
        $this->settings->setInternal(self::REVIEWED_FACTS_SETTING, $now);

        return true;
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
     * The text in force, where it came from and who wrote it — from ONE
     * read of the unit's row: its value and its author are the same
     * instant's, and no setting is read beside it. A text found unarchived
     * here is the unit's hand (`edit`): every save through this class
     * archives its own, with its true origin.
     *
     * @return array{html: string, origin: string, author: ?int}
     */
    private function source(): array
    {
        $stored = $this->editableContent->getWithAuthor(self::STORED_TEXT_KEY);
        if ($stored !== null && trim($stored['value']) !== '') {
            return [
                'html' => $stored['value'],
                'origin' => PrivacyPolicyVersion::ORIGIN_EDIT,
                'author' => $stored['modifiedBy'],
            ];
        }

        return [
            'html' => $this->rgpdContent->getDefaultContent(),
            'origin' => PrivacyPolicyVersion::ORIGIN_NOTICE,
            'author' => null,
        ];
    }
}
