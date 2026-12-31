<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Importer;

use Core\Archive\ArchiveLimits;
use Core\Archive\ArchiveRejectedException;
use Core\Import\MemberRepository;
use Modules\DataMigration\Finance\PaymentCampaignsArchive;
use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\Finance\Api\CampaignImportInterface;
use Modules\Finance\Api\CommunicationStanding;
use Modules\Finance\Api\ImportedCampaign;
use Modules\Finance\Api\ImportedCampaignRow;

/**
 * « Campagnes de paiement » (issue #2273, specifications.md §49.14): the
 * campaigns the former site was still running, with the structured
 * communications the families already have. Format
 * `scoutmagic-payment-campaigns` 1.x, documented for exporters in
 * `docs/formats/data-migration/payment-campaigns.md`.
 *
 * Two kinds of item, every campaign before every line, so that a line
 * always finds its campaign written. Each line is written on its own: an
 * interrupted import leaves a campaign with fewer lines than the archive,
 * and running it again adds the missing ones.
 *
 * The former site gave one communication per category and member, year
 * after year. Two campaigns of one category therefore cannot be told apart
 * by a payment, and neither is imported; and a movement older than the
 * campaign never pays for it (`reconcile_from`).
 *
 * What was received is not read from the archive: the bank movements
 * already on file say it.
 */
final class PaymentCampaignsImporter implements ReportingImporter
{
    public const KEY = 'campagnes';
    public const FORMAT = 'scoutmagic-payment-campaigns';
    public const MAJOR_VERSION = 1;
    public const TARGET_CAMPAIGN = 'finance_campaign';
    public const TARGET_ROW = 'finance_campaign_row';

    /** Each of the two files, decompressed. */
    public const MAX_ENTRY_BYTES = 2 * 1024 * 1024;

    /** The two files and the manifest, decompressed as well as dropped. */
    public const MAX_ARCHIVE_BYTES = 3 * self::MAX_ENTRY_BYTES;

    public const REASON_ACCOUNT = 'Compte inconnu dans ScoutMagic';
    public const REASON_SEVERAL_ACCOUNTS = 'Plusieurs comptes portent cet IBAN';
    public const REASON_CATEGORY = 'Catégorie Finances inutilisable';
    public const REASON_SHARED_CATEGORY = 'Une autre campagne de l\'archive porte la même catégorie';
    public const REASON_UNKNOWN_CAMPAIGN = 'Campagne inconnue';
    public const REASON_UNKNOWN_MEMBER = 'Membre introuvable dans ScoutMagic';
    public const REASON_INVALID_COMMUNICATION = 'Communication structurée invalide';
    public const REASON_TAKEN_COMMUNICATION = 'Communication déjà utilisée sur ce site';
    public const REASON_SHARED_COMMUNICATION = 'Une autre ligne de l\'archive porte la même communication';
    public const REASON_AMOUNT = 'Montant illisible';
    public const REASON_NO_AMOUNT = 'Montant nul';
    public const REASON_AMOUNT_TOO_HIGH = 'Montant au-delà du plafond';

    public const TAG_CAMPAIGN = 'campaign';
    /** A line at least one movement on file pays for, and one none does. */
    public const TAG_PAID = 'paid';
    public const TAG_UNPAID = 'unpaid';
    public const TAG_WAIVED = 'waived';
    /** Once per movement set aside for its date. */
    public const TAG_TOO_EARLY = 'too_early';
    /** A line read while some movements on file were not indexed yet. */
    public const TAG_UNLISTED = 'unlisted';

    /** @var \WeakMap<ImportSource, PaymentCampaignsArchive> the archives read in this request */
    private \WeakMap $archives;

    public function __construct(
        private ?CampaignImportInterface $finance,
        private MemberRepository $members,
        private ItemMappingRepository $mappings
    ) {
        $this->archives = new \WeakMap();
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function requiredModule(): string
    {
        return 'finance';
    }

    public function title(): string
    {
        return 'Campagnes de paiement';
    }

    public function description(): string
    {
        return 'Les campagnes encore ouvertes sur l\'ancien site, avec les communications structurées que les '
            . 'familles ont déjà reçues.';
    }

    public function unitLabel(): string
    {
        return 'éléments';
    }

    public function archiveFormat(): ArchiveFormat
    {
        return new ArchiveFormat(
            self::FORMAT,
            self::MAJOR_VERSION,
            // manifest.json, campaigns.jsonl, rows.jsonl, and nothing else.
            new ArchiveLimits(3, self::MAX_ENTRY_BYTES, self::MAX_ARCHIVE_BYTES, ['json', 'jsonl']),
            self::MAX_ARCHIVE_BYTES
        );
    }

    /** @throws ArchiveRejectedException when a file is missing or has too many lines */
    public function items(ImportSource $source, int $from): iterable
    {
        foreach ($this->archive($source)->items() as $position => $item) {
            if ($position >= $from) {
                yield $position => $item;
            }
        }
    }

    public function inspect(SourceItem $item, ImportContext $context): ItemVerdict
    {
        return $item->kind === PaymentCampaignsArchive::KIND_CAMPAIGN
            ? $this->inspectCampaign($item->data, $context)
            : $this->inspectRow($item->data, $context);
    }

    public function write(SourceItem $item, ImportContext $context): WrittenTarget
    {
        return $item->kind === PaymentCampaignsArchive::KIND_CAMPAIGN
            ? new WrittenTarget(self::TARGET_CAMPAIGN, (string) $this->writeCampaign($item->data, $context))
            : new WrittenTarget(self::TARGET_ROW, (string) $this->writeRow($item->data, $context));
    }

    public function previewNotes(AnalysisSummary $summary): array
    {
        $notes = [];
        $paid = $summary->tag(self::TAG_PAID);
        $unpaid = $summary->tag(self::TAG_UNPAID);
        if ($paid > 0) {
            $notes[] = PreviewNote::info(sprintf(
                '%s déjà un virement importé, %s.',
                self::counted($paid, 'ligne trouve', 'lignes trouvent'),
                $unpaid === 0
                    ? 'aucune n\'en manque'
                    : self::counted($unpaid, 'n\'en trouve aucun', 'n\'en trouvent aucun')
            ));
        } elseif ($unpaid > 0) {
            $notes[] = PreviewNote::warning(
                'Aucune ligne ne trouve de virement qui la paie. Si des familles ont déjà payé, abandonnez cet '
                . 'import, chargez les extraits bancaires de toute la période, puis déposez à nouveau l\'archive.'
            );
        }

        $early = $summary->tag(self::TAG_TOO_EARLY);
        if ($early > 0) {
            $notes[] = PreviewNote::warning(
                ($early === 1
                    ? '1 virement porte une communication de l\'archive mais date d\'avant sa campagne : il ne '
                        . 'paiera rien ici.'
                    : $early . ' virements portent une communication de l\'archive mais datent d\'avant leur '
                        . 'campagne : ils ne paieront rien ici.')
                . ' C\'est normal pour les années précédentes. Si ce nombre vous étonne, vérifiez la date de début '
                . 'de chaque campagne dans l\'archive.'
            );
        }

        $waived = $summary->tag(self::TAG_WAIVED);
        if ($waived > 0) {
            $notes[] = PreviewNote::info($waived === 1
                ? '1 ligne a été clôturée à la main sans être soldée : sa créance sera abandonnée.'
                : $waived . ' lignes ont été clôturées à la main sans être soldées : leur créance sera abandonnée.');
        }

        if ($summary->tag(self::TAG_UNLISTED) > 0) {
            $notes[] = PreviewNote::warning(
                'Les communications des mouvements bancaires n\'ont pas encore toutes été relevées : des virements '
                . 'peuvent manquer à ces chiffres. Si les extraits viennent d\'être chargés, abandonnez et déposez à '
                . 'nouveau l\'archive demain ; sinon, vérifiez les lignes impayées après l\'import.'
            );
        }

        return $notes;
    }

    public function reportNotes(array $tags): array
    {
        $notes = [];
        $waived = $tags[self::TAG_WAIVED] ?? 0;
        if ($waived > 0) {
            $notes[] = PreviewNote::info($waived === 1
                ? '1 créance a été abandonnée, comme sur l\'ancien site.'
                : $waived . ' créances ont été abandonnées, comme sur l\'ancien site.');
        }
        if ($tags !== []) {
            $notes[] = PreviewNote::info(
                'S\'il manque des lignes à une campagne, corrigez leur motif puis relancez le même fichier : seules '
                . 'les lignes manquantes sont ajoutées.'
            );
        }

        return $notes;
    }

    public function effects(): array
    {
        return [
            'Chaque campagne est créée ouverte, sans classeur Excel ; les familles gardent leur communication '
                . 'structurée.',
            'Les virements déjà importés qui portent ces communications paient la ligne, sauf ceux d\'avant le '
                . 'début de la campagne.',
            'Une catégorie Finances que ScoutMagic ne connaît pas est créée.',
            'Les montants reçus et les statuts de l\'ancien site ne sont pas repris.',
            'Aucun courriel, aucune notification.',
        ];
    }

    /** @param array<string, mixed> $campaign */
    private function inspectCampaign(array $campaign, ImportContext $context): ItemVerdict
    {
        return $this->campaignProblem($campaign, $context)
            ?? ItemVerdict::import()->needingScoutYear($campaign['scout_year'])->tagged(self::TAG_CAMPAIGN);
    }

    /**
     * Why this campaign cannot be imported, its scout year aside, or null.
     *
     * @param array<string, mixed> $campaign
     */
    private function campaignProblem(array $campaign, ImportContext $context): ?ItemVerdict
    {
        $accounts = $this->finance()->accountIdsForIban($campaign['account_iban']);
        if (count($accounts) !== 1) {
            return $accounts === []
                ? ItemVerdict::ignored(self::REASON_ACCOUNT)
                : ItemVerdict::ambiguous(self::REASON_SEVERAL_ACCOUNTS);
        }

        return $this->categoryProblem($campaign['category'], $context);
    }

    private function categoryProblem(string $category, ImportContext $context): ?ItemVerdict
    {
        if ($this->finance()->categoryIdByName($category) === null && !$this->finance()->canCreateCategory($category)) {
            return ItemVerdict::ignored(self::REASON_CATEGORY);
        }

        return $this->archive($context->source)->sharesCategory($category)
            ? ItemVerdict::ambiguous(self::REASON_SHARED_CATEGORY)
            : null;
    }

    /** @param array<string, mixed> $row */
    private function inspectRow(array $row, ImportContext $context): ItemVerdict
    {
        $campaign = $this->archive($context->source)->campaign($row['campaign_id']);
        $campaignId = $this->campaignId($row, $context);
        // A campaign already here keeps its account, whatever a later
        // archive names; the line is paid on that one.
        $accountId = $campaignId !== null ? $this->finance()->accountIdOf($campaignId) : null;
        if ($campaign === null || ($campaignId !== null && $accountId === null)) {
            return ItemVerdict::ignored(self::REASON_UNKNOWN_CAMPAIGN);
        }
        // Once the import runs, every campaign that could be written is: one
        // that is not here failed, or its scout year was not created.
        if (
            $campaignId === null
            && ($context->executing || $this->campaignProblem($campaign, $context) !== null)
        ) {
            return ItemVerdict::ignored(self::REASON_UNKNOWN_CAMPAIGN);
        }
        $problem = $this->categoryProblem($campaign['category'], $context);
        if ($problem !== null) {
            // The campaign is here, and its category no longer usable: that
            // is what has to be put right.
            return $problem;
        }
        if ($this->members->findByDeskId($row['desk_id']) === null) {
            return ItemVerdict::ignored(self::REASON_UNKNOWN_MEMBER);
        }

        $standing = $this->finance()->communicationStanding(
            $row['communication'],
            $accountId ?? $this->finance()->accountIdsForIban($campaign['account_iban'])[0]
        );
        $refused = $this->communicationProblem($row, $standing, $context) ?? self::amountProblem($row['amount_cents']);
        if ($refused !== null) {
            return $refused;
        }

        $from = $campaign['reconcile_from'];
        $tags = [
            $standing->paying($from) !== [] ? self::TAG_PAID : self::TAG_UNPAID,
            ...array_fill(0, count($standing->tooEarly($from)), self::TAG_TOO_EARLY),
        ];
        if ($row['waived']) {
            $tags[] = self::TAG_WAIVED;
        }
        if (!$standing->isHistoryComplete()) {
            $tags[] = self::TAG_UNLISTED;
        }
        $verdict = ItemVerdict::import()->tagged(...$tags);

        // Not written yet: the line goes with its campaign's year.
        return $campaignId !== null ? $verdict : $verdict->needingScoutYear($campaign['scout_year']);
    }

    /** @param array<string, mixed> $row */
    private function communicationProblem(
        array $row,
        CommunicationStanding $standing,
        ImportContext $context
    ): ?ItemVerdict {
        if (!$standing->isValid()) {
            return ItemVerdict::ignored(self::REASON_INVALID_COMMUNICATION);
        }
        if ($standing->isTaken()) {
            return ItemVerdict::ambiguous(self::REASON_TAKEN_COMMUNICATION);
        }

        return $this->archive($context->source)->sharesCommunication($row['communication'])
            ? ItemVerdict::ambiguous(self::REASON_SHARED_COMMUNICATION)
            : null;
    }

    private static function amountProblem(mixed $cents): ?ItemVerdict
    {
        return match (true) {
            !is_int($cents) || $cents < 0 => ItemVerdict::ignored(self::REASON_AMOUNT),
            $cents === 0 => ItemVerdict::ignored(self::REASON_NO_AMOUNT),
            $cents > CampaignImportInterface::MAX_AMOUNT_CENTS => ItemVerdict::ignored(self::REASON_AMOUNT_TOO_HIGH),
            default => null,
        };
    }

    /** @param array<string, mixed> $campaign */
    private function writeCampaign(array $campaign, ImportContext $context): int
    {
        // Created with the campaign rather than with its first line, so
        // that every line finds it.
        $this->categoryId($campaign, $context);

        return $this->finance()->createCampaign(new ImportedCampaign(
            $campaign['label'],
            $context->scoutYearId($campaign['scout_year'])
                ?? throw new \RuntimeException('The scout year of an imported campaign is missing.'),
            $this->finance()->accountIdsForIban($campaign['account_iban'])[0]
                ?? throw new \RuntimeException('The account of an imported campaign is gone.'),
            $campaign['merge_columns'],
            $context->userAccountId
        ));
    }

    /** @param array<string, mixed> $row */
    private function writeRow(array $row, ImportContext $context): int
    {
        $campaign = $this->archive($context->source)->campaign($row['campaign_id']);
        $campaignId = $this->campaignId($row, $context);
        $member = $this->members->findByDeskId($row['desk_id']);
        if ($campaign === null || $campaignId === null || $member === null) {
            // Its campaign failed a moment ago, or the member just went:
            // an error, tried again on the next run.
            throw new \RuntimeException('The campaign or the member of an imported line is missing.');
        }

        $line = new ImportedCampaignRow(
            $member['id'],
            $row['amount_cents'],
            $row['communication'],
            $this->categoryId($campaign, $context),
            $campaign['reconcile_from'],
            $row['waived'],
            $row['note'],
            $row['merge_fields'],
            $row['source_line'],
            $context->userAccountId
        );

        return $this->finance()->addRow($campaignId, $line);
    }

    /** @param array<string, mixed> $campaign */
    private function categoryId(array $campaign, ImportContext $context): int
    {
        return $this->finance()->categoryIdByName($campaign['category'])
            ?? $this->finance()->createCategory($campaign['category'], $context->userAccountId)
            ?? throw new \RuntimeException('The category of an imported campaign can no longer be used.');
    }

    /**
     * The campaign this line's one became here, or null.
     *
     * @param array<string, mixed> $row
     */
    private function campaignId(array $row, ImportContext $context): ?int
    {
        $target = $this->mappings->findTarget(
            $context->installationId,
            $context->format,
            PaymentCampaignsArchive::KIND_CAMPAIGN,
            $row['campaign_id']
        );

        return $target !== null && $target['target_type'] === self::TARGET_CAMPAIGN ? (int) $target['target_id'] : null;
    }

    private function archive(ImportSource $source): PaymentCampaignsArchive
    {
        return $this->archives[$source] ??= new PaymentCampaignsArchive($source);
    }

    private function finance(): CampaignImportInterface
    {
        return $this->finance ?? throw new \LogicException('The finance module is not enabled.');
    }

    private static function counted(int $count, string $one, string $many): string
    {
        return $count . ' ' . ($count > 1 ? $many : $one);
    }
}
