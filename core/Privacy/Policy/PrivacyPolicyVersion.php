<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Policy;

use Core\Config\AppClock;
use Core\Privacy\Notice\PrivacyNotice;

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
     * The text as the page shows it: the date of this version in the
     * « Dernière mise à jour » placeholder, on the application clock and
     * unlabelled like every other date the site renders.
     */
    public function renderedHtml(): string
    {
        return str_replace(
            PrivacyNotice::LAST_UPDATED_PLACEHOLDER,
            '<span id="rgpd-last-updated">' . $this->displayDate() . '</span>',
            $this->bodyHtml
        );
    }

    /**
     * Whether the text carries the date placeholder. A text the unit wrote
     * may not: the page then shows the version's date on its own line,
     * since it is that version's only date (the text itself is unchanged,
     * and so is its hash).
     */
    public function carriesItsDate(): bool
    {
        return str_contains($this->bodyHtml, PrivacyNotice::LAST_UPDATED_PLACEHOLDER);
    }

    /** The version's date as the page shows it. */
    public function displayDate(): string
    {
        return $this->createdAt->setTimezone(AppClock::zone())->format('d/m/Y H:i');
    }
}
