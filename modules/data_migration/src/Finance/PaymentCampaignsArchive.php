<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Finance;

use Core\Archive\ArchiveRejectedException;
use Core\Service\DateInput;
use Core\Service\TextNormalizerService;
use Modules\DataMigration\Importer\ImportSource;
use Modules\DataMigration\Importer\SourceItem;
use Modules\DataMigration\Service\MissingScoutYears;
use Modules\Finance\Api\CampaignImportInterface;

/**
 * A `scoutmagic-payment-campaigns` 1.x archive, read
 * (docs/formats/data-migration/payment-campaigns.md, issue #2273): the
 * campaigns of `campaigns.jsonl`, then the lines of `rows.jsonl`, with what
 * can be said of them without looking at the site.
 *
 * Read whole at every slice: whether a campaign shares its category, or a
 * line its communication, depends on every other one of the file.
 *
 * A field of the wrong type makes its line unreadable, and is never
 * converted: an amount written `45.5`, or a `waived` written `1`, would
 * otherwise ask a family for the wrong sum, or ask again one that was let
 * off.
 */
final class PaymentCampaignsArchive
{
    public const CAMPAIGNS = 'campaigns.jsonl';
    public const ROWS = 'rows.jsonl';
    public const KIND_CAMPAIGN = 'campaign';
    public const KIND_ROW = 'row';

    public const MAX_CAMPAIGNS = 20;
    public const MAX_ROWS = 5000;
    public const MAX_NOTE_LENGTH = 5000;

    public const REASON_NOT_AN_OBJECT = 'Ligne illisible : pas un objet JSON';
    public const REASON_DUPLICATE_ID = 'Identifiant déjà porté par une ligne précédente du fichier';
    public const REASON_TOO_MANY_COLUMNS = 'Trop de colonnes différentes dans les lignes de cette campagne';
    private const REASON_FIELD = 'Ligne illisible : champ « %s » absent ou invalide';

    /** `finance_campaign_rows.source_line` is an INT UNSIGNED; a file has fewer lines than this. */
    private const MAX_SOURCE_LINE = 1000000;

    /** @var array<string, array<string, mixed>> campaign id => its fields */
    private array $campaigns = [];

    /** @var array<string, list<string>> campaign id => its columns, with those its lines add */
    private array $columns = [];

    /** @var array<string, int> category, folded as the finance module compares it => campaigns naming it */
    private array $categories = [];

    /** @var array<string, int> twelve digits => lines carrying them */
    private array $communications = [];

    /** @var list<SourceItem> */
    private array $items = [];

    /** @throws ArchiveRejectedException when a file is missing or has too many lines */
    public function __construct(ImportSource $source)
    {
        $seen = [];
        foreach (self::lines($source, self::CAMPAIGNS, self::MAX_CAMPAIGNS) as $position => $line) {
            $this->items[] = $item = self::item(self::KIND_CAMPAIGN, 'campagne', $position, $line, $seen);
            // Counted even when the rest of its line cannot be read: the
            // two campaigns were given the same communications all the same.
            // Not when it repeats an identifier: it is then no other campaign.
            if ($item->unreadableReason !== self::REASON_DUPLICATE_ID) {
                self::count($this->categories, self::categoryKey($line['category'] ?? null));
            }
            if (!$item->isUnreadable()) {
                $this->campaigns[$item->sourceId] = $item->data;
                $this->columns[$item->sourceId] = $item->data['merge_columns'];
            }
        }

        $seen = [];
        foreach (self::lines($source, self::ROWS, self::MAX_ROWS) as $position => $line) {
            $item = self::item(self::KIND_ROW, 'ligne', $position, $line, $seen);
            if (!$item->isUnreadable() && !$this->takesColumnsOf($item)) {
                $item = SourceItem::unreadable(self::KIND_ROW, $item->shownReference(), self::REASON_TOO_MANY_COLUMNS);
            }
            $this->items[] = $item;
            if ($item->unreadableReason !== self::REASON_DUPLICATE_ID) {
                self::count($this->communications, self::communicationKey($line['communication'] ?? null));
            }
        }
    }

    /**
     * The finance module adds to a campaign the columns its lines bring
     * without its announcing them: false when they no longer fit.
     */
    private function takesColumnsOf(SourceItem $row): bool
    {
        $campaignId = $row->data['campaign_id'];
        $known = $this->columns[$campaignId] ?? null;
        if ($known === null) {
            return true;
        }
        $new = array_diff(array_map('strval', array_keys($row->data['merge_fields'])), $known);
        if ($new === []) {
            return true;
        }
        $all = [...$known, ...array_values($new)];
        if (!self::isStorable($all)) {
            return false;
        }
        $this->columns[$campaignId] = $all;

        return true;
    }

    /** @return list<SourceItem> every campaign, then every line */
    public function items(): array
    {
        return $this->items;
    }

    /** @return array<string, mixed>|null */
    public function campaign(string $id): ?array
    {
        return $this->campaigns[$id] ?? null;
    }

    public function sharesCategory(string $category): bool
    {
        return ($this->categories[(string) self::categoryKey($category)] ?? 0) > 1;
    }

    public function sharesCommunication(string $communication): bool
    {
        return ($this->communications[(string) self::communicationKey($communication)] ?? 0) > 1;
    }

    /**
     * @return \Generator<int, array<string, mixed>|null>
     *
     * @throws ArchiveRejectedException
     */
    private static function lines(ImportSource $source, string $member, int $max): \Generator
    {
        foreach ($source->jsonLines($member) as $position => $line) {
            if ($position >= $max) {
                throw new ArchiveRejectedException(
                    sprintf('Le fichier « %s » compte plus de %d lignes.', $member, $max)
                );
            }
            yield $position => $line;
        }
    }

    /**
     * @param array<string, mixed>|null $line
     * @param array<string, true> $seen the identifiers of the lines before
     */
    private static function item(string $kind, string $noun, int $position, ?array $line, array &$seen): SourceItem
    {
        $number = $noun . ' n° ' . ($position + 1) . ' du fichier';
        if ($line === null) {
            return SourceItem::unreadable($kind, $number, self::REASON_NOT_AN_OBJECT);
        }
        $id = SourceItem::idFrom($line['id'] ?? null);
        if ($id === null) {
            return SourceItem::unreadable($kind, $number, self::unreadableField('id'));
        }
        $reference = $noun . ' ' . $id;
        if (isset($seen[$id])) {
            return SourceItem::unreadable($kind, $reference, self::REASON_DUPLICATE_ID);
        }
        $seen[$id] = true;
        $data = $kind === self::KIND_CAMPAIGN ? self::campaignFields($line) : self::rowFields($line);

        return is_string($data)
            ? SourceItem::unreadable($kind, $reference, self::unreadableField($data))
            : new SourceItem($kind, $id, $data, $reference);
    }

    public static function unreadableField(string $field): string
    {
        return sprintf(self::REASON_FIELD, $field);
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>|string the fields, or the name of the first one that cannot be read
     */
    private static function campaignFields(array $line): array|string
    {
        $label = self::text($line['label'] ?? null);
        if ($label === null || mb_strlen($label) > CampaignImportInterface::MAX_LABEL_LENGTH) {
            return 'label';
        }
        $category = self::text($line['category'] ?? null);
        if (
            $category === null || self::categoryKey($category) === null
            || mb_strlen($category) > CampaignImportInterface::MAX_CATEGORY_NAME
        ) {
            return 'category';
        }
        $year = self::text($line['scout_year'] ?? null);
        if ($year === null || !MissingScoutYears::isLabel($year)) {
            return 'scout_year';
        }
        $iban = self::text($line['account_iban'] ?? null);
        if ($iban === null) {
            return 'account_iban';
        }
        $from = $line['reconcile_from'] ?? null;
        if (!is_string($from) || !DateInput::isIso($from)) {
            return 'reconcile_from';
        }
        $columns = $line['merge_columns'] ?? [];
        if (!is_array($columns) || !array_is_list($columns) || !self::isStorable($columns)) {
            return 'merge_columns';
        }

        return [
            'label' => $label,
            'category' => $category,
            'scout_year' => $year,
            'account_iban' => $iban,
            'reconcile_from' => $from,
            'merge_columns' => array_values(array_unique($columns)),
        ];
    }

    /**
     * The amount is left as it is: its own reasons are the import's
     * ({@see \Modules\DataMigration\Importer\PaymentCampaignsImporter}).
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>|string the fields, or the name of the first one that cannot be read
     */
    private static function rowFields(array $line): array|string
    {
        foreach (['campaign_id', 'desk_id'] as $field) {
            if (SourceItem::idFrom($line[$field] ?? null) === null) {
                return $field;
            }
        }
        $communication = self::text($line['communication'] ?? null);
        if ($communication === null) {
            return 'communication';
        }
        $waived = $line['waived'] ?? false;
        if (!is_bool($waived)) {
            return 'waived';
        }
        $note = $line['note'] ?? null;
        if ($note !== null && (!is_string($note) || mb_strlen($note) > self::MAX_NOTE_LENGTH)) {
            return 'note';
        }
        $fields = $line['merge_fields'] ?? [];
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields)) || !self::isStorable($fields)) {
            return 'merge_fields';
        }
        $sourceLine = $line['source_line'] ?? null;

        return [
            'campaign_id' => $line['campaign_id'],
            'desk_id' => $line['desk_id'],
            'communication' => $communication,
            'amount_cents' => $line['amount_cents'] ?? null,
            'waived' => $waived,
            'note' => self::text($note),
            'merge_fields' => $fields,
            // Only a landmark in the former file: wrong, it is left out.
            'source_line' => is_int($sourceLine) && $sourceLine > 0 && $sourceLine <= self::MAX_SOURCE_LINE
                ? $sourceLine
                : null,
        ];
    }

    /** Trimmed, or null when it is no text or says nothing. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Texts only, and short enough together for the finance module to keep.
     *
     * @param array<array-key, mixed> $values
     */
    private static function isStorable(array $values): bool
    {
        $bytes = strlen((string) json_encode($values, JSON_UNESCAPED_UNICODE));

        return array_filter($values, 'is_string') === $values && $bytes <= CampaignImportInterface::MAX_MERGE_BYTES;
    }

    private static function categoryKey(mixed $category): ?string
    {
        $key = is_string($category) ? TextNormalizerService::fold($category) : '';

        return $key !== '' ? $key : null;
    }

    /** The twelve digits, whatever the spelling; null when there are not twelve. */
    private static function communicationKey(mixed $communication): ?string
    {
        $digits = is_string($communication) ? (string) preg_replace('/\D+/', '', $communication) : '';

        return strlen($digits) === 12 ? $digits : null;
    }

    /** @param array<string, int> $counts */
    private static function count(array &$counts, ?string $key): void
    {
        if ($key !== null) {
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
    }
}
