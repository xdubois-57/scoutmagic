<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Policy;

use Core\Config\SettingRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\View\EditableContentRepository;
use Core\View\RgpdGenerationRunner;

/**
 * The one-time move from the three generation modes to one document
 * (chantier RGPD #1672, IT-07, « Reprise des installations »).
 *
 * Before IT-07 a setting chose between « Par défaut » (the living notice),
 * « Personnalisé » and « Généré par IA » (both the text stored under
 * `rgpd.text`). After it, the unit's text is in force whenever it is not
 * empty, under {@see PrivacyPolicyService::STORED_TEXT_KEY}. So:
 *
 * - `custom` or `ai` with a text: the text moves to the new key, byte for
 *   byte, with its date and its author, and is archived as a version with
 *   the origin its mode named (`edit` or `ai`) — the honest origin, which
 *   nothing could tell once the mode is gone;
 * - anything else — `default`, or a mode with no text: the new key gets an
 *   empty text, so the living notice stays in force. A `default`
 *   installation's `rgpd.text` was never published (the old page wrote a
 *   copy of the default content there on every switch to « Par défaut »)
 *   and must not become so now;
 * - a row the new key already had before the upgrade — an `admin` could
 *   create it through the generic editor while the key was not reserved,
 *   and it then had no effect — is never published: its text is replaced
 *   by the one above unless a legitimate writer left it there
 *   ({@see neutralisePreexistingRow()});
 * - an AI outcome stored before the upgrade, unsanitised, is cleared;
 * - in every case `rgpd.text` goes.
 *
 * **Why a new key rather than the old one rewritten in place.** The move
 * runs at the first request after the upgrade, and a superadmin may save a
 * text on the new page at that very moment. Writing the new key only when
 * it has no row ({@see EditableContentRepository::insertIfAbsent()}) lets
 * the unique index decide: whatever a newer writer put there wins,
 * untouched — a concurrent pass, or a save on the new page, which archives
 * its text —, and the old key is never published again whatever the order.
 * The new key always has a row afterwards, which is what lets
 * EditableContentService reserve it to superadmins whatever spelling the
 * generic editing endpoints are sent.
 *
 * The caller passes the mode it read, rather than this class reading it:
 * the mode setting is pruned by the same block in public/index.php that
 * runs this (`Tests\Architecture\PrunedSettingsAreNoLongerDeclaredTest`
 * forbids any other code from naming it), and nothing reads it after.
 *
 * Idempotent: a pass interrupted half-way runs again whole at the next
 * request, and finds what it already did.
 */
final class GenerationModeRetirement
{
    /** Where the unit's text lived before IT-07. */
    public const LEGACY_TEXT_KEY = 'rgpd.text';

    /**
     * The core setting that says this has run (public/index.php, which
     * spells it out: PrivacyPolicySingleReadTest reads that block). Kept by
     * « Paramètres par défaut » (Core\Maintenance\Task\ResetSettingsHandler::
     * KEPT_ON_RESET): back to its default it would run again, with the old
     * mode long deleted — so with nothing to move — and, once the reset
     * has also emptied the version in force, empty the unit's published
     * text as a row it does not recognise.
     */
    public const DONE_SETTING = 'rgpd_generation_mode_retired';

    public const OUTCOME_NOTICE = 'notice';
    public const OUTCOME_UNIT_TEXT = 'unit_text';

    public function __construct(
        private readonly EditableContentRepository $contents,
        private readonly PolicyArchive $archive,
        private readonly SettingRepository $settings
    ) {
    }

    /**
     * @param string|null $legacyMode the value `rgpd_generation_mode` held,
     *        null when the installation never had one (a fresh install)
     * @return self::OUTCOME_* what is in force afterwards
     */
    public function run(?string $legacyMode): string
    {
        $legacy = $this->contents->findByKey(self::LEGACY_TEXT_KEY);
        $text = (string) ($legacy['content_value'] ?? '');
        $origin = match ($legacyMode) {
            'custom' => PrivacyPolicyVersion::ORIGIN_EDIT,
            'ai' => PrivacyPolicyVersion::ORIGIN_AI,
            default => null,
        };
        $moving = $origin !== null && trim($text) !== '';
        // What the new key must hold once this has run: the unit's text, or
        // nothing — the living notice.
        $target = $moving ? $text : '';
        $author = $moving && isset($legacy['modified_by']) && (int) $legacy['modified_by'] > 0
            ? (int) $legacy['modified_by']
            : null;
        $modifiedAt = $moving && is_string($legacy['modified_at'] ?? null) ? $legacy['modified_at'] : null;

        $key = PrivacyPolicyService::STORED_TEXT_KEY;
        if (!$this->contents->insertIfAbsent($key, 'rich_text', $target, $modifiedAt, $author)) {
            $this->neutralisePreexistingRow($target, $modifiedAt, $author);
        }

        if ($moving) {
            // Archived whenever the new key holds this very text — also on
            // a second pass, after an interruption between the two writes.
            $moved = $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY);
            if (($moved['content_value'] ?? null) === $text) {
                $archived = $this->archive->archive($text, $author);
                if ($archived['created']) {
                    $this->archive->announce($archived['version'], $origin);
                }
                // Named as the version in force, as a save on the new page
                // names its own: a later pass knows this row by it
                // (isTheVersionInForce()).
                $this->settings->updateValue(
                    null,
                    PrivacyPolicyService::IN_FORCE_SETTING,
                    $archived['version']->version
                );
            }
        }

        // A draft the AI wrote before IT-07 was stored unsanitised — the
        // old runner only stripped the document's wrapper — and was the
        // text it had just published. It is neither a draft nor safe to
        // render as one now.
        $this->settings->updateValue(null, RgpdGenerationRunner::OUTCOME_SETTING_KEY, '');

        $this->contents->delete(self::LEGACY_TEXT_KEY);

        $inForce = $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY);

        return trim((string) ($inForce['content_value'] ?? '')) !== ''
            ? self::OUTCOME_UNIT_TEXT
            : self::OUTCOME_NOTICE;
    }

    /**
     * The new key already had a row when this pass tried to create it.
     * Either a concurrent pass or a save on the new page put it there —
     * and both are kept —, or it predates the upgrade: before IT-07 the key
     * was not reserved, an `admin` could create it through the generic
     * editor, and it had no effect. Published now, it would be a text no
     * superadmin ever saved as the policy.
     *
     * They are told apart by what every legitimate writer leaves behind:
     * a concurrent pass writes the same $target, and a save on the new page
     * archives its text and names that version as the one in force, in
     * the same transaction (PrivacyPolicyService::saveUnitText()). Being
     * archived is not enough: an older version, archived before the
     * upgrade and copied into the row, was not saved by anyone either. A
     * text that is neither is replaced by $target — one conditional write on its exact
     * bytes, which yields to any save landing in between. Kept or
     * replaced, the row takes the key's own spelling, whatever spelling
     * the collation equated with it (case, accents, trailing spaces,
     * fullwidth forms).
     */
    private function neutralisePreexistingRow(string $target, ?string $modifiedAt, ?int $author): void
    {
        $row = $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY);
        if ($row === null) {
            return;
        }
        if ($row['content_key'] !== PrivacyPolicyService::STORED_TEXT_KEY) {
            // Kept or not, the row is the policy's from now on: under the
            // key's own spelling.
            $this->contents->canonicaliseKey(PrivacyPolicyService::STORED_TEXT_KEY);
        }
        $value = (string) ($row['content_value'] ?? '');
        // An empty row is no save to keep either: left as it is, the text
        // the mode designated would be deleted below without ever having
        // been moved.
        if ($value === $target || $this->isTheVersionInForce($value)) {
            return;
        }

        $key = PrivacyPolicyService::STORED_TEXT_KEY;
        $this->contents->replaceIfUnchanged($key, $value, $target, $modifiedAt, $author);
    }

    /** Whether $html is, byte for byte, the archived version the site names as in force. */
    private function isTheVersionInForce(string $html): bool
    {
        if (!$this->archive->isArchived($html)) {
            return false;
        }
        $row = $this->settings->findByModuleAndKey(null, PrivacyPolicyService::IN_FORCE_SETTING);
        $inForce = (string) ($row['setting_value'] ?? '');

        return $inForce !== ''
            && hash_equals($inForce, PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf($html)));
    }
}
