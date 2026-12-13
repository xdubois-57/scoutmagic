<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Config\SettingService;
use Core\Security\HtmlSanitizer;
use Core\View\RgpdContentService;
use Core\View\RgpdDraftChangedException;

/**
 * The one draft of the privacy policy (issue #1756): what « Modifier »
 * and « Proposer un brouillon » both write, and what only « Publier »
 * makes public.
 *
 * Before it there were two paths that disagreed. « Modifier » →
 * « Enregistrer » published at once, through
 * PrivacyPolicyService::saveUnitText(); the AI wrote a separate draft into
 * the outcome of its run, shown beside the text in force, and « Enregistrer »
 * under it published that one. So the hand published without a review and
 * the AI did not, and an AI draft could not be corrected before it went
 * public. Now both write here, nothing here is public, and publishing is
 * one explicit action that consumes the draft in the same transaction as
 * the text it makes public (RgpdConfigController::publishDraft()).
 *
 * **At most one draft per installation**, kept in one settings row as JSON:
 * its HTML — sanitised before it is stored, since it is shown as HTML and
 * may be a model's output (SECURITY.md §7) —, where it came from, and when.
 * Never in `privacy.policy_text` or the archive: /rgpd, its versions, the
 * acknowledgement at sign-in and the review all go on reading the text in
 * force while a draft exists.
 *
 * **Every change names the draft it replaces** by a token, the hash of the
 * stored row, and is one compare-and-swap on that row
 * (SettingService::replaceIfUnchanged()): an editor opened on an older
 * draft, a second tab, a double click or an AI run that finishes after a
 * hand correction cannot overwrite, publish or discard a draft nobody read.
 * The empty token names « no draft ».
 */
class PrivacyPolicyDraftService
{
    public const SETTING_KEY = 'privacy_policy_draft';

    /** Written by hand, from the text in force or an earlier hand draft. */
    public const ORIGIN_EDIT = 'edit';
    /** Proposed by the AI, untouched since. */
    public const ORIGIN_AI = 'ai';
    /** Proposed by the AI, then corrected by hand. */
    public const ORIGIN_AI_EDITED = 'ai_edited';

    private const ORIGINS = [self::ORIGIN_EDIT, self::ORIGIN_AI, self::ORIGIN_AI_EDITED];

    public function __construct(private readonly SettingService $settings)
    {
    }

    /**
     * The draft, or null when there is none: its HTML, where it came from,
     * its length in words and the token naming exactly this draft.
     *
     * @return array{content: string, origin: string, words: int, token: string}|null
     */
    public function current(): ?array
    {
        $this->settings->clearCache();

        return self::decode($this->raw());
    }

    /**
     * The token of the draft as it stands, or '' when there is none — what
     * an AI run remembers when it is queued.
     */
    public function currentToken(): string
    {
        return $this->current()['token'] ?? '';
    }

    /**
     * « Enregistrer » in the editor: the draft named by $expectedToken (''
     * for none) becomes $html — never published. A correction of an AI
     * draft says so in its origin.
     *
     * @return array{content: string, origin: string, token: string} what
     *         was stored, which the sanitiser may have pruned, its origin
     *         and its new token
     * @throws \InvalidArgumentException when nothing is left once sanitised
     * @throws RgpdDraftChangedException when the draft is no longer the one
     *         named — nothing is then written
     */
    public function save(string $html, string $expectedToken, ?int $authorId): array
    {
        $content = self::sanitize($html);
        $raw = $this->raw();
        $draft = self::decode($raw);
        if (!hash_equals($draft['token'] ?? '', $expectedToken)) {
            throw new RgpdDraftChangedException('The draft changed since the editor was opened.');
        }
        $origin = in_array($draft['origin'] ?? null, [self::ORIGIN_AI, self::ORIGIN_AI_EDITED], true)
            ? self::ORIGIN_AI_EDITED
            : self::ORIGIN_EDIT;

        $stored = $this->replace($raw, $content, $origin, $authorId);
        if ($stored === null) {
            throw new RgpdDraftChangedException('The draft changed while it was being saved.');
        }

        return ['content' => $content, 'origin' => $origin, 'token' => $stored];
    }

    /**
     * An AI run's result: it becomes the draft only if the draft is still
     * the one the run was queued against ($baseToken, '' for none) — never
     * over a draft corrected or replaced meanwhile. Whether it was stored.
     *
     * @throws \InvalidArgumentException when nothing is left once sanitised
     */
    public function propose(string $html, string $baseToken, ?int $authorId): bool
    {
        $content = self::sanitize($html);
        $raw = $this->raw();
        if (!hash_equals(self::decode($raw)['token'] ?? '', $baseToken)) {
            return false;
        }

        return $this->replace($raw, $content, self::ORIGIN_AI, $authorId) !== null;
    }

    /**
     * Take the draft named by $token away: true when it was that draft,
     * which is now gone. Called inside the transaction that publishes it,
     * or alone to discard it.
     */
    public function consume(string $token): bool
    {
        $raw = $this->raw();
        if ($token === '' || !hash_equals(self::decode($raw)['token'] ?? '', $token)) {
            return false;
        }

        return $this->settings->replaceIfUnchanged(self::SETTING_KEY, $raw, '');
    }

    /**
     * The archive origin a published draft carries: `ai` for an AI draft
     * nobody corrected, `edit` for anything a hand wrote or touched.
     */
    public static function versionOrigin(string $draftOrigin): string
    {
        return $draftOrigin === self::ORIGIN_AI
            ? \Core\Privacy\Policy\PrivacyPolicyVersion::ORIGIN_AI
            : \Core\Privacy\Policy\PrivacyPolicyVersion::ORIGIN_EDIT;
    }

    private function raw(): string
    {
        $this->settings->clearCache();

        return (string) ($this->settings->get(self::SETTING_KEY) ?? '');
    }

    /**
     * One compare-and-swap from $expectedRaw to the new draft; its token,
     * or null when the row was no longer $expectedRaw.
     */
    private function replace(string $expectedRaw, string $content, string $origin, ?int $authorId): ?string
    {
        $this->register();
        $raw = (string) json_encode([
            'content' => $content,
            'origin' => $origin,
            'saved_at' => time(),
            'saved_by' => $authorId,
            // Every write differs from the one it replaces, even the same
            // text saved twice in one second: a compare-and-swap that finds
            // its new value equal to the old one succeeds without asking
            // the database (SettingRepository::replaceIfUnchanged()), and
            // would hand back a token for a draft another save had already
            // replaced.
            'revision' => bin2hex(random_bytes(8)),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->settings->replaceIfUnchanged(self::SETTING_KEY, $expectedRaw, $raw)
            ? hash('sha256', $raw)
            : null;
    }

    /**
     * @return array{content: string, origin: string, words: int, token: string}|null
     */
    private static function decode(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_string($decoded['content'] ?? null) || trim($decoded['content']) === '') {
            return null;
        }
        $origin = in_array($decoded['origin'] ?? null, self::ORIGINS, true)
            ? (string) $decoded['origin']
            : self::ORIGIN_EDIT;

        return [
            'content' => $decoded['content'],
            'origin' => $origin,
            'words' => RgpdContentService::wordCount($decoded['content']),
            'token' => hash('sha256', $raw),
        ];
    }

    /**
     * @throws \InvalidArgumentException when nothing readable is left
     */
    private static function sanitize(string $html): string
    {
        $content = (new HtmlSanitizer())->sanitize($html);
        if (trim(strip_tags($content)) === '') {
            throw new \InvalidArgumentException('Nothing is left of this draft once sanitised.');
        }

        return $content;
    }

    private function register(): void
    {
        $this->settings->register(
            self::SETTING_KEY,
            '',
            'text',
            'Brouillon de la politique RGPD',
            'Indicateur interne — ne pas modifier.',
            null,
            null,
            null,
            false
        );
    }
}
