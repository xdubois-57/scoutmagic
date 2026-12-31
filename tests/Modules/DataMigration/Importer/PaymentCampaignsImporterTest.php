<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Importer;

use Core\Archive\ArchiveRejectedException;
use Core\Archive\BoundedZipReader;
use Core\Import\MemberRepository;
use Modules\DataMigration\Finance\PaymentCampaignsArchive;
use Modules\DataMigration\Importer\AnalysisSummary;
use Modules\DataMigration\Importer\ImportContext;
use Modules\DataMigration\Importer\ImportSource;
use Modules\DataMigration\Importer\ItemVerdict;
use Modules\DataMigration\Importer\PaymentCampaignsImporter;
use Modules\DataMigration\Importer\PreviewNote;
use Modules\DataMigration\Importer\SourceItem;
use Modules\DataMigration\Repository\ItemMappingRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Support\FakeCampaignImport;
use Tests\Modules\DataMigration\Support\TestArchive;

/** What « Campagnes de paiement » decides of each object of the archive (issue #2273). */
final class PaymentCampaignsImporterTest extends TestCase
{
    private const FREE = '+++412/0000/45144+++';

    private FakeCampaignImport $finance;
    private PaymentCampaignsImporter $importer;

    /** @var array<string, int> campaign id of the archive => id here */
    private array $written = [];

    protected function setUp(): void
    {
        $this->finance = new FakeCampaignImport(
            ['BE68539007547034' => [7], 'BE71096123456769' => [8, 9]],
            ['Cotisations' => 3]
        );
        $members = $this->createStub(MemberRepository::class);
        $members->method('findByDeskId')->willReturnCallback(
            static fn (string $deskId): ?array => $deskId === '004518' ? ['id' => 51, 'desk_id' => $deskId] : null
        );
        $mappings = $this->createStub(ItemMappingRepository::class);
        $mappings->method('findTarget')->willReturnCallback(
            fn (string $installation, string $format, string $kind, string $id): ?array => isset($this->written[$id])
                ? ['target_type' => 'finance_campaign', 'target_id' => (string) $this->written[$id]]
                : null
        );
        $this->importer = new PaymentCampaignsImporter($this->finance, $members, $mappings);
    }

    public function testEveryCampaignComesBeforeEveryLineAndAPositionNeverMoves(): void
    {
        $source = $this->source([self::campaign(), self::campaign(['id' => '418'])], [self::row(), self::row(['id' => '2'])]);

        $all = [...$this->importer->items($source, 0)];

        $this->assertSame(
            ['campaign 412', 'campaign 418', 'row 412', 'row 2'],
            array_map(static fn (SourceItem $i): string => $i->kind . ' ' . $i->sourceId, $all)
        );
        $this->assertSame([2, 3], array_keys(iterator_to_array($this->importer->items($source, 2))));
    }

    public function testAValidCampaignIsImportedWithItsYearAndCreatesItsCategory(): void
    {
        $source = $this->source([self::campaign(['category' => 'Camps', 'merge_columns' => ['Section']])], []);
        [$item] = $this->items($source);

        $verdict = $this->importer->inspect($item, $this->context($source));
        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertSame('2026-2027', $verdict->scoutYearLabel);
        $this->assertArrayNotHasKey('Camps', $this->finance->categories, 'the analysis writes nothing');

        $this->assertSame('1', $this->importer->write($item, $this->context($source, true))->id);

        $this->assertArrayHasKey('Camps', $this->finance->categories);
        $campaign = $this->finance->campaigns[0];
        $this->assertSame(['Cotisations 2026-2027', 26, 7, ['Section'], 5], [
            $campaign->label, $campaign->scoutYearId, $campaign->accountId, $campaign->mergeColumns,
            $campaign->actorUserAccountId,
        ]);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function campaignsLeftOut(): iterable
    {
        $unreadable = static fn (string $field): string => PaymentCampaignsArchive::unreadableField($field);
        $ignored = ItemVerdict::IGNORED;

        yield 'an IBAN of no account' => [
            ['account_iban' => 'BE00 0000 0000 0000'], $ignored, PaymentCampaignsImporter::REASON_ACCOUNT,
        ];
        yield 'an IBAN of two accounts' => [
            ['account_iban' => 'BE71 0961 2345 6769'],
            ItemVerdict::AMBIGUOUS,
            PaymentCampaignsImporter::REASON_SEVERAL_ACCOUNTS,
        ];
        yield 'a disabled category' => [['category' => 'Vieux'], $ignored, PaymentCampaignsImporter::REASON_CATEGORY];
        yield 'an empty name' => [['label' => '  '], $ignored, $unreadable('label')];
        yield 'too long a name' => [['label' => str_repeat('é', 151)], $ignored, $unreadable('label')];
        yield 'no category' => [['category' => null], $ignored, $unreadable('category')];
        yield 'too long a category' => [['category' => str_repeat('a', 101)], $ignored, $unreadable('category')];
        yield 'a year that is none' => [['scout_year' => '2026-2028'], $ignored, $unreadable('scout_year')];
        yield 'no IBAN' => [['account_iban' => ''], $ignored, $unreadable('account_iban')];
        yield 'a date of another shape' => [
            ['reconcile_from' => '01/09/2026'], $ignored, $unreadable('reconcile_from'),
        ];
        yield 'a day that is none' => [['reconcile_from' => '2026-02-30'], $ignored, $unreadable('reconcile_from')];
        yield 'columns that are no list' => [
            ['merge_columns' => ['a' => 'Section']], $ignored, $unreadable('merge_columns'),
        ];
        yield 'column names too heavy to keep' => [
            ['merge_columns' => [str_repeat('a', 60000)]], $ignored, $unreadable('merge_columns'),
        ];
        yield 'a numeric identifier' => [['id' => 412], $ignored, $unreadable('id')];
    }

    /** @param array<string, mixed> $changed */
    #[DataProvider('campaignsLeftOut')]
    public function testACampaignThatCannotBeImportedSaysWhyAndSoDoItsLines(
        array $changed,
        string $outcome,
        string $reason
    ): void {
        $this->finance->disabled = ['Vieux' => true];
        $source = $this->source([self::campaign($changed)], [self::row()]);

        [$campaign, $row] = $this->verdicts($source);

        $this->assertSame([$outcome, $reason], [$campaign->outcome, $campaign->reason]);
        $this->assertSame(
            [ItemVerdict::IGNORED, PaymentCampaignsImporter::REASON_UNKNOWN_CAMPAIGN],
            [$row->outcome, $row->reason]
        );
    }

    /** The former site gave both the same communications, whatever else is wrong with one of them. */
    public function testTwoCampaignsOfOneCategoryAreBothAmbiguous(): void
    {
        $source = $this->source([
            self::campaign(['id' => '1', 'category' => 'Cotisations']),
            self::campaign(['id' => '2', 'category' => 'COTISATIONS ']),
            self::campaign(['id' => '3', 'category' => 'Camps']),
            self::campaign(['id' => '4', 'category' => 'camps', 'label' => '']),
        ], []);

        $this->assertSame([
            PaymentCampaignsImporter::REASON_SHARED_CATEGORY,
            PaymentCampaignsImporter::REASON_SHARED_CATEGORY,
            PaymentCampaignsImporter::REASON_SHARED_CATEGORY,
            PaymentCampaignsArchive::unreadableField('label'),
        ], array_map(static fn (ItemVerdict $v): ?string => $v->reason, $this->verdicts($source)));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function linesLeftOut(): iterable
    {
        $unreadable = static fn (string $field): string => PaymentCampaignsArchive::unreadableField($field);
        $ignored = ItemVerdict::IGNORED;

        yield 'no such campaign' => [
            ['campaign_id' => '999'], $ignored, PaymentCampaignsImporter::REASON_UNKNOWN_CAMPAIGN,
        ];
        yield 'no such member' => [
            ['desk_id' => '4518'], $ignored, PaymentCampaignsImporter::REASON_UNKNOWN_MEMBER,
        ];
        yield 'a wrong check digit' => [
            ['communication' => '+++412/0000/45145+++'],
            $ignored,
            PaymentCampaignsImporter::REASON_INVALID_COMMUNICATION,
        ];
        yield 'eleven digits' => [
            ['communication' => '41200004514'], $ignored, PaymentCampaignsImporter::REASON_INVALID_COMMUNICATION,
        ];
        yield 'a communication of this site' => [
            ['communication' => '412000077375'],
            ItemVerdict::AMBIGUOUS,
            PaymentCampaignsImporter::REASON_TAKEN_COMMUNICATION,
        ];
        yield 'no amount' => [['amount_cents' => null], $ignored, PaymentCampaignsImporter::REASON_AMOUNT];
        yield 'euros' => [['amount_cents' => 45.5], $ignored, PaymentCampaignsImporter::REASON_AMOUNT];
        yield 'a whole number with a decimal point' => [
            ['amount_cents' => 4500.0], $ignored, PaymentCampaignsImporter::REASON_AMOUNT,
        ];
        yield 'an amount as text' => [['amount_cents' => '4500'], $ignored, PaymentCampaignsImporter::REASON_AMOUNT];
        yield 'a negative amount' => [['amount_cents' => -1], $ignored, PaymentCampaignsImporter::REASON_AMOUNT];
        yield 'nothing to pay' => [['amount_cents' => 0], $ignored, PaymentCampaignsImporter::REASON_NO_AMOUNT];
        yield 'above the ceiling' => [
            ['amount_cents' => 500001], $ignored, PaymentCampaignsImporter::REASON_AMOUNT_TOO_HIGH,
        ];
        yield 'a numeric desk id' => [['desk_id' => 4518], $ignored, $unreadable('desk_id')];
        yield 'a waiver that is no boolean' => [['waived' => 1], $ignored, $unreadable('waived')];
        yield 'too long a note' => [['note' => str_repeat('é', 5001)], $ignored, $unreadable('note')];
        yield 'merge fields without names' => [['merge_fields' => ['a', 'b']], $ignored, $unreadable('merge_fields')];
        yield 'merge fields too heavy to keep' => [
            ['merge_fields' => ['Notes' => str_repeat('a', 60000)]], $ignored, $unreadable('merge_fields'),
        ];
        yield 'a merge field that is no text' => [
            ['merge_fields' => ['Âge' => 9]], $ignored, $unreadable('merge_fields'),
        ];
    }

    /** @param array<string, mixed> $changed */
    #[DataProvider('linesLeftOut')]
    public function testALineThatCannotBeImportedSaysWhy(array $changed, string $outcome, string $reason): void
    {
        $this->finance->taken = ['412000077375' => true];
        $source = $this->source([self::campaign()], [self::row($changed)]);

        $verdict = $this->verdicts($source)[1];

        $this->assertSame([$outcome, $reason], [$verdict->outcome, $verdict->reason]);
    }

    public function testTwoLinesOfOneCommunicationAreBothAmbiguousWhateverTheirSpelling(): void
    {
        $source = $this->source([self::campaign()], [
            self::row(['id' => '1']),
            self::row(['id' => '2', 'communication' => '412000045144']),
        ]);

        [, $first, $second] = $this->verdicts($source);

        $this->assertSame(PaymentCampaignsImporter::REASON_SHARED_COMMUNICATION, $first->reason);
        $this->assertSame(PaymentCampaignsImporter::REASON_SHARED_COMMUNICATION, $second->reason);
        $this->assertSame(ItemVerdict::AMBIGUOUS, $second->outcome);
    }

    public function testAnIdentifierGivenTwiceNamesTheFirstLineOnly(): void
    {
        $source = $this->source([self::campaign()], [
            self::row(['id' => '1']),
            self::row(['id' => '1', 'communication' => '+++412/0000/77375+++']),
        ]);

        [, $first, $second] = $this->verdicts($source);

        $this->assertSame(ItemVerdict::IMPORT, $first->outcome);
        $this->assertSame(PaymentCampaignsArchive::REASON_DUPLICATE_ID, $second->reason);
    }

    /** The same line twice is one line: its first occurrence shares nothing with anyone. */
    public function testAnObjectRepeatedAsItIsDoesNotMakeItselfAmbiguous(): void
    {
        $source = $this->source([self::campaign(), self::campaign()], [self::row(), self::row()]);

        $this->assertSame([
            [ItemVerdict::IMPORT, null],
            [ItemVerdict::IGNORED, PaymentCampaignsArchive::REASON_DUPLICATE_ID],
            [ItemVerdict::IMPORT, null],
            [ItemVerdict::IGNORED, PaymentCampaignsArchive::REASON_DUPLICATE_ID],
        ], array_map(static fn (ItemVerdict $v): array => [$v->outcome, $v->reason], $this->verdicts($source)));
    }

    /** An archive put right may name another account: the campaign here does not change its own. */
    public function testALineOfACampaignAlreadyHereIsLookedUpOnTheAccountItHas(): void
    {
        $this->written = ['412' => 31];
        $this->finance->accountsByCampaign = [31 => 12];

        $verdict = $this->verdicts($this->source([self::campaign()], [self::row()]))[1];

        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertSame([12], $this->finance->askedOn);
    }

    /** Each line is short enough; together their columns are not. A line bringing none still passes. */
    public function testALineWhoseColumnsNoLongerFitInItsCampaignIsUnreadable(): void
    {
        $rows = [];
        foreach ([str_repeat('a', 40000), str_repeat('b', 30000), 'Section'] as $i => $column) {
            $base = 4120000001 + $i;
            $rows[] = self::row([
                'id' => (string) $i,
                'communication' => sprintf('%010d%02d', $base, $base % 97 ?: 97),
                'merge_fields' => [$column => 'x'],
            ]);
        }
        $verdicts = $this->verdicts($this->source([self::campaign()], $rows));

        $this->assertSame(
            [null, null, PaymentCampaignsArchive::REASON_TOO_MANY_COLUMNS, null],
            array_map(static fn (ItemVerdict $v): ?string => $v->reason, $verdicts)
        );
    }

    public function testALineOfACampaignDeletedSinceIsIgnored(): void
    {
        $this->written = ['412' => 31];

        $verdict = $this->verdicts($this->source([self::campaign()], [self::row()]))[1];

        $this->assertSame(PaymentCampaignsImporter::REASON_UNKNOWN_CAMPAIGN, $verdict->reason);
    }

    public function testALineIsWrittenUnderItsCampaignAsTheArchiveGivesIt(): void
    {
        $this->written = ['412' => 31];
        $this->finance->accountsByCampaign = [31 => 7];
        $source = $this->source([self::campaign()], [self::row([
            'waived' => true,
            'note' => ' Paie en deux fois ',
            'merge_fields' => ['Section' => 'Louveteaux'],
            'source_line' => 12,
        ])]);
        $item = $this->items($source)[1];

        $verdict = $this->importer->inspect($item, $this->context($source, true));
        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertNull($verdict->scoutYearLabel, 'its campaign is written already');
        $target = $this->importer->write($item, $this->context($source, true));

        $this->assertSame('finance_campaign_row', $target->type);
        [$campaignId, $row] = $this->finance->rows[0];
        $this->assertSame(31, $campaignId);
        $this->assertSame(
            [51, 4500, self::FREE, 3, '2026-09-01', true, 'Paie en deux fois', ['Section' => 'Louveteaux'], 12, 5],
            array_values(get_object_vars($row))
        );
    }

    /** A campaign whose writing failed, or whose year was not created, must not make an error of each line. */
    public function testAtTheExecutionALineWithoutItsCampaignIsIgnored(): void
    {
        $source = $this->source([self::campaign()], [self::row()]);
        $item = $this->items($source)[1];

        $verdict = $this->importer->inspect($item, $this->context($source, true));

        $this->assertSame(PaymentCampaignsImporter::REASON_UNKNOWN_CAMPAIGN, $verdict->reason);
    }

    public function testALineOfACampaignAlreadyHereSaysWhatIsWrongWithItNow(): void
    {
        $this->written = ['412' => 31];
        $this->finance->accountsByCampaign = [31 => 7];
        $this->finance->categories = [];
        $this->finance->disabled = ['Cotisations' => true];

        $verdict = $this->verdicts($this->source([self::campaign()], [self::row()]))[1];

        $this->assertSame(PaymentCampaignsImporter::REASON_CATEGORY, $verdict->reason);
    }

    public function testTheAnalysisCountsWhatPaysAndWhatIsTooOld(): void
    {
        $this->finance->movements = ['412000045144' => ['2024-09-10', '2025-09-10', '2026-09-01']];
        $source = $this->source([self::campaign()], [
            self::row(['id' => '1']),
            self::row(['id' => '2', 'communication' => '+++412/0000/77375+++', 'waived' => true]),
        ]);

        [, $paid, $unpaid] = $this->verdicts($source);

        $this->assertSame('2026-2027', $paid->scoutYearLabel);
        $this->assertSame(
            [PaymentCampaignsImporter::TAG_PAID, PaymentCampaignsImporter::TAG_TOO_EARLY, PaymentCampaignsImporter::TAG_TOO_EARLY],
            $paid->tags
        );
        $this->assertSame([PaymentCampaignsImporter::TAG_UNPAID, PaymentCampaignsImporter::TAG_WAIVED], $unpaid->tags);

        $this->finance->historyComplete = false;
        $this->assertContains(PaymentCampaignsImporter::TAG_UNLISTED, $this->verdicts($source)[1]->tags);
    }

    /** @return iterable<string, array{0: array<string, int>, 1: list<array{0: string, 1: string}>}> */
    public static function notes(): iterable
    {
        yield 'nothing' => [[], []];
        yield 'everything' => [
            ['paid' => 3, 'unpaid' => 1, 'too_early' => 2, 'waived' => 1, 'unlisted' => 4],
            [
                [PreviewNote::INFO, '3 lignes trouvent déjà un virement importé, 1 n\'en trouve aucun.'],
                [PreviewNote::WARNING, '2 virements portent'],
                [PreviewNote::INFO, '1 ligne a été clôturée'],
                [PreviewNote::WARNING, 'pas encore toutes été relevées'],
            ],
        ];
        yield 'all paid' => [
            ['paid' => 1],
            [[PreviewNote::INFO, '1 ligne trouve déjà un virement importé, aucune n\'en manque.']],
        ];
        yield 'statements forgotten' => [
            ['unpaid' => 12],
            [[PreviewNote::WARNING, 'Aucune ligne ne trouve de virement']],
        ];
    }

    /**
     * @param array<string, int> $tags
     * @param list<array{0: string, 1: string}> $expected
     */
    #[DataProvider('notes')]
    public function testThePreviewSaysWhatTheMovementsOnFileSay(array $tags, array $expected): void
    {
        $notes = $this->importer->previewNotes(new AnalysisSummary(5, 5, 0, 0, [], $tags, []));

        $this->assertCount(count($expected), $notes);
        foreach ($expected as $i => [$level, $text]) {
            $this->assertSame($level, $notes[$i]->level);
            $this->assertStringContainsString($text, $notes[$i]->text);
        }
    }

    public function testTheReportSaysHowToCompleteACampaign(): void
    {
        $notes = $this->importer->reportNotes(['campaign' => 1, 'waived' => 2]);

        $this->assertStringContainsString('2 créances ont été abandonnées', $notes[0]->text);
        $this->assertStringContainsString('relancez le même fichier', $notes[1]->text);
        $this->assertSame([], $this->importer->reportNotes([]));
    }

    /** No name, communication or note reaches a screen (conventions.md §8). */
    public function testAReferenceIsTheFormerSitesOwn(): void
    {
        $source = $this->source(
            [self::campaign()],
            [self::row(['id' => '8817', 'note' => 'Paie en deux fois']), self::row(['id' => 9]), 'pas du JSON']
        );

        $this->assertSame(
            ['campagne 412', 'ligne 8817', 'ligne n° 2 du fichier', 'ligne n° 3 du fichier'],
            array_map(static fn (SourceItem $i): string => $i->shownReference(), $this->items($source))
        );
    }

    public function testTooManyCampaignsRefuseTheArchive(): void
    {
        $this->assertTooMany(array_fill(0, 21, self::campaign()), [], 'plus de 20 lignes');
    }

    public function testTooManyLinesRefuseTheArchive(): void
    {
        $this->assertTooMany([self::campaign()], array_fill(0, 5001, self::row()), 'plus de 5000 lignes');
    }

    /**
     * @param list<array<string, mixed>> $campaigns
     * @param list<array<string, mixed>> $rows
     */
    private function assertTooMany(array $campaigns, array $rows, string $expected): void
    {
        $source = $this->source($campaigns, $rows);
        $this->expectException(ArchiveRejectedException::class);
        $this->expectExceptionMessage($expected);
        $this->items($source);
    }

    /** @return list<SourceItem> */
    private function items(ImportSource $source): array
    {
        return array_values(iterator_to_array($this->importer->items($source, 0)));
    }

    /**
     * What the engine makes of each item at the analysis.
     *
     * @return list<ItemVerdict>
     */
    private function verdicts(ImportSource $source): array
    {
        return array_map(
            fn (SourceItem $item): ItemVerdict => $item->isUnreadable()
                ? ItemVerdict::ignored((string) $item->unreadableReason)
                : $this->importer->inspect($item, $this->context($source)),
            $this->items($source)
        );
    }

    private function context(ImportSource $source, bool $executing = false): ImportContext
    {
        return new ImportContext(
            1,
            'ancien-site',
            PaymentCampaignsImporter::FORMAT,
            5,
            $source,
            static fn (string $label): ?int => $label === '2026-2027' ? 26 : null,
            $executing
        );
    }

    /**
     * @param list<array<string, mixed>|string> $campaigns
     * @param list<array<string, mixed>|string> $rows
     */
    private function source(array $campaigns, array $rows): ImportSource
    {
        $lines = static fn (array $objects): string => implode('', array_map(
            static fn (array|string $line): string => (is_string($line)
                ? $line
                : json_encode($line, JSON_PRESERVE_ZERO_FRACTION)) . "\n",
            $objects
        ));
        $zip = TestArchive::build(
            ['campaigns.jsonl' => $lines($campaigns), 'rows.jsonl' => $lines($rows)],
            ['format' => PaymentCampaignsImporter::FORMAT, 'format_version' => '1.0.0']
        );
        $archive = (new BoundedZipReader($this->importer->archiveFormat()->limits))->open($zip);
        @unlink($zip);

        return new ImportSource($archive, null);
    }

    /**
     * @param array<string, mixed> $changed
     * @return array<string, mixed>
     */
    private static function campaign(array $changed = []): array
    {
        return array_replace([
            'id' => '412',
            'label' => 'Cotisations 2026-2027',
            'category' => 'Cotisations',
            'scout_year' => '2026-2027',
            'account_iban' => 'BE68 5390 0754 7034',
            'reconcile_from' => '2026-09-01',
        ], $changed);
    }

    /**
     * @param array<string, mixed> $changed
     * @return array<string, mixed>
     */
    private static function row(array $changed = []): array
    {
        return array_replace([
            'id' => '412',
            'campaign_id' => '412',
            'desk_id' => '004518',
            'communication' => self::FREE,
            'amount_cents' => 4500,
        ], $changed);
    }
}
