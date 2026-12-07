<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request\Copy;

use Core\Privacy\ModulePersonalData;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataReport;
use Core\Privacy\PersonalFile;
use Core\Privacy\ProviderFailure;
use Core\Privacy\Request\Copy\PersonalDataFingerprint;
use Core\Privacy\Request\Copy\PrivacyExportException;
use Core\Privacy\Request\Copy\PrivacyExportReview;
use Core\Privacy\Request\Copy\PrivacyExportStaleException;
use Core\Privacy\Request\Copy\ReviewedCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The review of a copy of somebody's data (chantier RGPD, IT-11): what the
 * superadmin discards or masks is absent from the copy — not hidden —, a
 * position the data does not have is refused, and the fingerprint moves
 * with every value, so a review never applies to data it did not see.
 */
final class PrivacyExportReviewTest extends TestCase
{
    public function testNothingDiscardedOrMaskedGivesEveryValueAsTextAndSaysNothingWasAltered(): void
    {
        $copy = PrivacyExportReview::none()->apply(self::report());

        $this->assertFalse($copy->altered);
        $this->assertSame(['Cœur du site', 'Inscriptions'], array_column($copy->modules, 'module'));
        $this->assertSame(
            ['Prénom' => 'Léa', 'Accepte les e-mails' => 'oui', 'Âge' => '12', 'Remarque' => null],
            $copy->modules[0]['blocks'][0]['records'][0]
        );
        $this->assertSame(1, $copy->fileCount());
        $this->assertSame([], $copy->unanswered);
    }

    public function testADiscardedBlockLineOrFileIsAbsentAndAModuleLeftEmptyGoes(): void
    {
        $review = PrivacyExportReview::fromForm([
            'discard_block' => ['0.1'],
            'discard_record' => ['1.0.0'],
            'discard_file' => ['0.0'],
            'masks' => '',
        ], self::report());

        $copy = $review->apply(self::report());

        $this->assertTrue($copy->altered);
        $this->assertSame(['Cœur du site'], array_column($copy->modules, 'module'), 'Its only line discarded, the module goes.');
        $this->assertSame(['Fiche'], array_column($copy->modules[0]['blocks'], 'title'));
        $this->assertSame(0, $copy->fileCount());
        $this->assertStringNotContainsString('Paul', (string) json_encode($copy->modules, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Tom', (string) json_encode($copy->modules, JSON_UNESCAPED_UNICODE));
    }

    public function testAPositionWithLeadingZerosDiscardsTheSameLineAsItsPlainForm(): void
    {
        $review = PrivacyExportReview::fromForm([
            'discard_block' => ['00.01'],
            'discard_record' => ['01.000.0'],
            'discard_file' => ['0.00', '0.0'],
            'masks' => '',
        ], self::report());

        $this->assertSame(['blocks' => ['0.1'], 'records' => ['1.0.0'], 'files' => ['0.0']], $review->discarded());
        $json = (string) json_encode($review->apply(self::report())->modules, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Paul', $json, 'A position is never accepted and then matched to nothing.');
        $this->assertStringNotContainsString('Tom', $json);
    }

    public function testAMaskedPassageIsReplacedEverywhereWhateverItsCaseTheLongestFirst(): void
    {
        $review = PrivacyExportReview::fromForm(['masks' => "paul\r\nPaul Martin\n\n  \x07 \nPAUL"], self::report());

        $this->assertSame(
            ['paul', 'paul martin'],
            array_map('mb_strtolower', $review->masks()),
            'Deduplicated without regard to case, blank and control-only lines dropped.'
        );
        $json = (string) json_encode($review->apply(self::report())->modules, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsStringIgnoringCase('paul', $json);
        $this->assertStringNotContainsString('Martin', $json, 'The longer passage won, not « [passage masqué] Martin ».');
        $this->assertStringContainsString('Vu avec ' . PrivacyExportReview::MASK . ' au camp', $json);
    }

    public function testAMaskIsAPassageNotARegularExpression(): void
    {
        $review = PrivacyExportReview::fromForm(['masks' => '.*'], self::report());

        $json = (string) json_encode($review->apply(self::report())->modules, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Léa', $json);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function forgedForms(): array
    {
        return [
            'a block the data does not have' => [['discard_block' => ['0.9']]],
            'a line the data does not have' => [['discard_record' => ['0.0.5']]],
            'a file the data does not have' => [['discard_file' => ['1.0']]],
            'a module the data does not have' => [['discard_block' => ['7.0']]],
            'a malformed position' => [['discard_block' => ['0.0.0']]],
            'a position that is not text' => [['discard_record' => [['0.0.0']]]],
            'a list that is not a list' => [['discard_file' => '0.0']],
        ];
    }

    /** @param array<string, mixed> $form */
    #[DataProvider('forgedForms')]
    public function testAPositionTheDataDoesNotHaveIsRefusedAsStale(array $form): void
    {
        $this->expectException(PrivacyExportStaleException::class);

        PrivacyExportReview::fromForm($form + ['masks' => ''], self::report());
    }

    public function testAMaskTooShortTooLongOrTooManyIsRefusedInFrench(): void
    {
        foreach (['x', str_repeat('a', PrivacyExportReview::MASK_MAX_LENGTH + 1)] as $mask) {
            try {
                PrivacyExportReview::fromForm(['masks' => $mask], self::report());
                self::fail('Accepted a passage of ' . mb_strlen($mask) . ' characters.');
            } catch (PrivacyExportException $e) {
                $this->assertStringContainsString('Chaque passage à masquer compte', $e->getMessage());
                $this->assertStringNotContainsString($mask, $e->getMessage(), 'Never repeats what was typed.');
            }
        }

        $this->expectException(PrivacyExportException::class);
        $this->expectExceptionMessage('Au plus ' . PrivacyExportReview::MAX_MASKS . ' passages à masquer.');
        PrivacyExportReview::fromForm(['masks' => implode("\n", array_map(
            static fn (int $i): string => 'passage ' . $i,
            range(1, PrivacyExportReview::MAX_MASKS + 1)
        ))], self::report());
    }

    public function testTheReviewedCopySurvivesItsJsonAndTheUnansweredModulesAreNamed(): void
    {
        $report = new PersonalDataReport(self::report()->modules, [
            new ProviderFailure('finance', 'Finances', ProviderFailure::PROVIDER_FAILED, \RuntimeException::class),
        ]);
        $copy = PrivacyExportReview::fromForm(['discard_block' => ['0.1'], 'masks' => 'Paul'], $report)->apply($report);

        $json = $copy->toJson();
        $again = ReviewedCopy::fromJson($json);

        $this->assertEquals($copy, $again);
        $this->assertSame(['Finances'], $again->unanswered);
        $this->assertTrue($again->altered);
        $this->assertStringNotContainsString('Paul', $json, 'What was masked is not kept either.');
    }

    public function testAStoredCopyOfAnotherShapeIsRefusedWhole(): void
    {
        foreach ([
            'pas du json',
            '[]',
            '{"modules": [], "unanswered": [], "altered": "oui"}',
            '{"modules": [{"module": "Cœur", "blocks": [{"title": "Notes", "records": [{"Note": 3}]}], "files": []}], "unanswered": [], "altered": false}',
            '{"modules": [{"module": "Cœur", "blocks": [], "files": [{"label": "Pièce", "path": "../../etc/passwd", "encrypted": false}]}], "unanswered": [], "altered": false}',
        ] as $json) {
            try {
                ReviewedCopy::fromJson($json);
                self::fail($json . ' was read.');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheFingerprintMovesWithAValueAFileAFailureAndTheRequest(): void
    {
        $base = PersonalDataFingerprint::of(1, self::report());

        $this->assertSame($base, PersonalDataFingerprint::of(1, self::report()), 'The same data, the same fingerprint.');
        $this->assertNotSame($base, PersonalDataFingerprint::of(2, self::report()));
        $this->assertNotSame($base, PersonalDataFingerprint::of(1, self::report('Léo')));
        $this->assertNotSame($base, PersonalDataFingerprint::of(1, new PersonalDataReport(self::report()->modules, [
            new ProviderFailure('finance', 'Finances', ProviderFailure::PROVIDER_FAILED),
        ])));
    }

    private static function report(string $firstName = 'Léa'): PersonalDataReport
    {
        return new PersonalDataReport([
            new ModulePersonalData('core', 'Cœur du site', new PersonalDataExport([
                new PersonalDataBlock('Fiche', [
                    ['Prénom' => $firstName, 'Accepte les e-mails' => true, 'Âge' => 12, 'Remarque' => null],
                ]),
                new PersonalDataBlock('Notes internes du staff', [
                    ['Note' => 'Vu avec Paul Martin au camp'],
                    ['Note' => 'Vu avec paul au camp'],
                ], 'Notes écrites par le Staff d\'unité.'),
            ], [
                new PersonalFile('Photo de Tom', 'members/photo.jpg', true, 'image/jpeg'),
            ])),
            new ModulePersonalData('registration', 'Inscriptions', new PersonalDataExport([
                new PersonalDataBlock('Demande', [['Frère' => 'Tom']]),
            ])),
        ], []);
    }
}
