<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Policy;

use Core\Config\AppClock;
use Core\Privacy\Notice\PrivacyNotice;
use Core\Security\HtmlAttributeBrackets;

/**
 * One archived text of the privacy policy (chantier RGPD #1672, IT-06),
 * as `privacy_policy_versions` keeps it and `/rgpd/{version}` serves it.
 *
 * The hash is taken on the text BEFORE the date is put into it: the date
 * shown is the version's own `createdAt`, so a text that did not change
 * never makes a new version, and nothing that varies from one request to
 * the next may be in the text (Core\Privacy\PrivacyPolicyService).
 */
final class PrivacyPolicyVersion
{
    /** How many characters of the hash name the version. */
    public const VERSION_LENGTH = 12;

    /** The only elements the date paragraph may hold around its words. */
    private const DATE_PARAGRAPH_WRAPPERS = ['em', 'strong', 'b', 'i', 'u', 'br', 'span'];

    /** Where the text came from, for the journal line that announces it. */
    public const ORIGIN_NOTICE = 'notice';
    public const ORIGIN_EDIT = 'edit';
    public const ORIGIN_AI = 'ai';

    public function __construct(
        public readonly string $version,
        public readonly string $textHash,
        public readonly string $bodyHtml,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?int $createdByUserAccountId = null
    ) {
    }

    /**
     * The version a text would be archived under, with the time it is
     * archived at. `$html` is trimmed, as the rental module hashes the
     * texts a renter accepts (Modules\Rental\Service\RentalBookingService::
     * hashAcceptedText()), so a booking's `privacy_hash` is this `textHash`.
     */
    public static function of(string $html, \DateTimeImmutable $createdAt, ?int $createdBy = null): self
    {
        $body = trim($html);
        $hash = self::hashOf($body);

        return new self(self::versionOf($hash), $hash, $body, $createdAt, $createdBy);
    }

    public static function hashOf(string $html): string
    {
        return hash('sha256', trim($html));
    }

    public static function versionOf(string $textHash): string
    {
        return substr($textHash, 0, self::VERSION_LENGTH);
    }

    /** Whether $candidate has the shape of a version name — not whether it exists. */
    public static function isWellFormed(string $candidate): bool
    {
        return preg_match('/^[0-9a-f]{' . self::VERSION_LENGTH . '}$/', $candidate) === 1;
    }

    /**
     * The text as the page shows it. The page prints the version's date on a
     * line of its own (pages/rgpd.html.twig), so the notice's date paragraph
     * is taken out here rather than filled in (issue #1942). Any other place
     * a text puts the placeholder gets the date of this version, on the
     * application clock and unlabelled like every other date the site
     * renders. Only the output changes: the archived text and its hash stay
     * as they are.
     */
    public function renderedHtml(): string
    {
        return str_replace(
            PrivacyNotice::LAST_UPDATED_PLACEHOLDER,
            '<span id="rgpd-last-updated">' . $this->displayDate() . '</span>',
            $this->withoutDateParagraph()
        );
    }

    /**
     * Whether the text still shows the date itself once its date paragraph is
     * out: the page then adds no line of its own.
     */
    public function carriesItsDate(): bool
    {
        return str_contains($this->withoutDateParagraph(), PrivacyNotice::LAST_UPDATED_PLACEHOLDER);
    }

    /**
     * The text without the notice's date paragraph. Found in the parsed
     * document, never by matching the markup: a text saved before issue
     * #2041 holds `<` and `>` in attribute values, so a pattern could remove
     * text from inside an attribute — and turn a link `HtmlSanitizer` had
     * accepted into one it would have refused. A text holding no such paragraph comes back byte
     * for byte.
     */
    private function withoutDateParagraph(): string
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head></head><body>' . $this->bodyHtml . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8'
        );
        $body = $document->body;
        $dateParagraphs = $body === null ? [] : array_filter(
            iterator_to_array($body->querySelectorAll('p'), false),
            self::isDateParagraph(...)
        );
        if ($body === null || $dateParagraphs === []) {
            return $this->bodyHtml;
        }
        foreach ($dateParagraphs as $paragraph) {
            $paragraph->remove();
        }

        $html = '';
        foreach ($body->childNodes as $child) {
            $html .= $document->saveHTML($child);
        }

        return trim(str_replace('&nbsp;', "\u{00A0}", HtmlAttributeBrackets::escape($html)));
    }

    /**
     * The notice's date paragraph and nothing else: « Dernière mise à jour :
     * Date de publication », in emphasis or not, with the placeholder or
     * without it (`HtmlSanitizer` keeps no `span`, so a saved text carries the
     * bare words). A paragraph that says anything more is the unit's own.
     */
    private static function isDateParagraph(\Dom\Element $paragraph): bool
    {
        foreach ($paragraph->querySelectorAll('*') as $element) {
            if (!in_array($element->localName, self::DATE_PARAGRAPH_WRAPPERS, true)) {
                return false;
            }
        }
        $words = trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', (string) $paragraph->textContent));

        return preg_match('/^Dernière mise à jour ?: ?Date de publication ?\.?$/u', $words) === 1;
    }

    /** The version's date as the page shows it. */
    public function displayDate(): string
    {
        return $this->createdAt->setTimezone(AppClock::zone())->format('d/m/Y H:i');
    }
}
