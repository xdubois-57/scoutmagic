<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\OfficialDocuments\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacyRows;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\OfficialDocuments\Repository\HealthSheetRepository;
use Modules\OfficialDocuments\Value\HealthSheet;

/**
 * A member's health sheet, copied and erased (docs/privacy/inventory.md,
 * « official_documents »). One sheet per member id; a person merged from
 * two records may hold one under each, and both are theirs.
 *
 * The erasure deletes the row, as the family's own « Tout effacer » does
 * (`HealthSheetRepository::delete()`): a sheet emptied but kept would still
 * be a health record.
 */
final class OfficialDocumentsPersonalDataProvider implements PersonalDataProvider
{
    private const SHEETS = 'health_sheets';

    /** The screen's words for each box (`views/health_sheet.html.twig`). */
    private const CONDITION_LABELS = [
        'diabetes' => 'Diabète',
        'car_sickness' => 'Mal des transports',
        'heart_condition' => 'Affection cardiaque',
        'mental_disability' => 'Handicap mental',
        'asthma' => 'Asthme',
        'rheumatism' => 'Rhumatisme',
        'skin_condition' => 'Affection cutanée',
        'motor_disability' => 'Handicap moteur',
        'epilepsy' => 'Épilepsie',
        'bedwetting' => 'Énurésie nocturne',
        'sleepwalking' => 'Somnambulisme',
        'headaches' => 'Maux de tête / migraines',
    ];

    private const ANSWER_LABELS = [
        'yes' => 'oui',
        'no' => 'non',
        'very_good' => 'très bien',
        'good' => 'bien',
        'fair' => 'moyennement bien',
        'poor' => 'difficilement',
        'not_at_all' => 'pas du tout',
    ];

    private HealthSheetRepository $sheets;

    public function __construct(TaskContext $context)
    {
        $this->sheets = new HealthSheetRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'official_documents';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $records = [];
        foreach ($subject->memberIds() as $memberId) {
            if (!$this->sheets->exists($memberId)) {
                continue;
            }
            $sheet = $this->sheets->findForMember($memberId);
            $record = [
                'Dernière utilisation' => $this->sheets->lastUsedAt($memberId)?->format('Y-m-d H:i'),
                'Accord donné le' => $this->sheets->consentGivenAt($memberId)?->format('Y-m-d H:i'),
            ];
            $records[] = $sheet === null
                ? [...$record, 'Contenu' => PrivacyRows::UNREADABLE]
                : [...$record, ...self::content($sheet)];
        }

        return new PersonalDataExport([new PersonalDataBlock('Fiche santé', $records)]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->memberIds() === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::SHEETS,
                'Fiche santé, avec les personnes à contacter et le médecin',
                ErasureAction::Delete,
                count(array_filter($subject->memberIds(), $this->sheets->exists(...)))
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        if (!$plan->covers(self::SHEETS)) {
            return ErasureResult::nothing();
        }

        $deleted = 0;
        foreach ($subject->memberIds() as $memberId) {
            $deleted += $this->sheets->delete($memberId) ? 1 : 0;
        }

        return new ErasureResult($deleted, 0);
    }

    /**
     * Every answer given, under the label the form shows.
     *
     * @return array<string, string>
     */
    private static function content(HealthSheet $sheet): array
    {
        $content = [];
        foreach ($sheet->toArray() as $key => $value) {
            if ($key === 'conditions' && is_array($value)) {
                $ticked = array_keys(array_filter($value));
                $content['Problèmes de santé cochés'] = implode(', ', array_map(
                    static fn(string $condition): string => self::CONDITION_LABELS[$condition] ?? $condition,
                    $ticked
                ));
                continue;
            }
            if (!is_string($value) || $value === '' || !isset(HealthSheet::LABELS[$key])) {
                continue;
            }
            $content[HealthSheet::LABELS[$key]] = self::ANSWER_LABELS[$value] ?? $value;
        }

        return $content;
    }
}
