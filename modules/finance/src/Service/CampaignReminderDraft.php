<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

/**
 * The reminder draft that was just written, and who is NOT in it: somebody
 * who still owes money and has no address to be written to must be named
 * to the treasurer, not dropped without a word.
 */
final class CampaignReminderDraft
{
    /**
     * @param string $url the composer's screen for this draft
     * @param list<string> $withoutAddress the debtors left out, one name per person
     */
    public function __construct(
        public readonly string $url,
        public readonly array $withoutAddress
    ) {
    }

    /** The sentence naming those left out, or null when nobody was. */
    public function withoutAddressNotice(): ?string
    {
        return self::noticeFor($this->withoutAddress);
    }

    /** @param list<string> $names */
    public static function noticeFor(array $names): ?string
    {
        if ($names === []) {
            return null;
        }

        return (count($names) > 1
            ? count($names) . " personnes doivent encore de l'argent mais n'ont pas d'adresse e-mail dans Desk : "
            : "1 personne doit encore de l'argent mais n'a pas d'adresse e-mail dans Desk : ")
            . implode(', ', $names) . '.';
    }
}
