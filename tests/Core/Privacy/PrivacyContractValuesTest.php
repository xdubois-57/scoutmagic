<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Privacy\BusinessReference;
use Core\Privacy\DataSubjectCategory;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\LegalBasis;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalFile;
use Core\Privacy\PrivacySubject;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProviderFailure;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The values a module hands the core (chantier #1672 IT-02): what they
 * refuse, and the few behaviours the notice and the erasure rely on.
 */
final class PrivacyContractValuesTest extends TestCase
{
    public function testARetentionSettingFallsBackOnItsDefaultRatherThanOnZero(): void
    {
        $rule = RetentionRule::fromSetting('x_retention_days', 90, RetentionUnit::Days, 'Lues : {duration}.');

        $this->assertSame('Lues : 90 jours.', $rule->describe());
        $this->assertSame('Lues : 30 jours.', $rule->describe('30'));
        $this->assertSame('Lues : 1 jour.', $rule->describe(' 1 '));
        foreach (['0', '00', '', '-5', 'abc', '1.5', '1e3', '99999999999999999999'] as $unusable) {
            $this->assertSame(90, $rule->amount($unusable), "« {$unusable} » is not a duration.");
        }
        $this->assertTrue($rule->enforced);
    }

    public function testARetentionSettingReadsTheDurationThePurgeApplies(): void
    {
        $rule = RetentionRule::fromSetting('x_retention_days', 90, RetentionUnit::Days, 'Lues : {duration}.');

        // A `number` setting stores '030' as typed, and the purge's (int)
        // cast reads 30: the notice must say the same duration.
        $this->assertSame(30, $rule->amount('030'));
        $this->assertSame($rule->amount('30'), $rule->amount('030'));
        // No ceiling the purge does not have: a long duration is said as set.
        $this->assertSame(1000000, $rule->amount('1000000'));
        $this->assertSame(PHP_INT_MAX, $rule->amount((string) PHP_INT_MAX));
    }

    public function testAFixedOrDescribedRuleIgnoresAnySettingValue(): void
    {
        $fixed = RetentionRule::fixed(15, RetentionUnit::Minutes, 'Valables {duration}.');
        $this->assertSame('Valables 15 minutes.', $fixed->describe('60'));

        $described = RetentionRule::described('Avec la fiche du membre.', false);
        $this->assertSame('Avec la fiche du membre.', $described->describe('60'));
        $this->assertNull($described->amount());
        $this->assertFalse($described->enforced);
    }

    public function testRetentionUnitsSpeakFrench(): void
    {
        $this->assertSame('2 années scoutes', RetentionUnit::ScoutYears->format(2));
        $this->assertSame('1 an', RetentionUnit::Years->format(1));
        $this->assertSame('18 mois', RetentionUnit::Months->format(18));
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function refusedValues(): iterable
    {
        yield 'a zero duration' => [static fn() => RetentionRule::fixed(0, RetentionUnit::Days, '{duration}')];
        yield 'a duration nowhere in its sentence' => [static fn() => RetentionRule::fixed(3, RetentionUnit::Days, 'Trois jours.')];
        yield 'a described rule naming a duration' => [static fn() => RetentionRule::described('{duration}', true)];
        yield 'a declaration without a legal basis' => [static fn() => self::declaration(legalBases: [])];
        yield 'a declaration without a data subject' => [static fn() => self::declaration(subjects: [])];
        yield 'a declaration with a camelCase key' => [static fn() => self::declaration(key: 'memberRecords')];
        yield 'a key longer than the register column' => [static fn() => self::declaration(key: 'k' . str_repeat('_', 64))];
        yield 'a keep line without its reason' => [static fn() => new ErasurePreviewLine('a', 'A', ErasureAction::Keep, 1)];
        yield 'a deadline on a deleted line' => [static fn() => new ErasurePreviewLine(
            'a',
            'A',
            ErasureAction::Delete,
            1,
            null,
            new \DateTimeImmutable()
        )];
        yield 'a negative count' => [static fn() => new ErasurePreviewLine('a', 'A', ErasureAction::Delete, -1)];
        yield 'two lines under one key' => [static fn() => new ErasurePreview([
            new ErasurePreviewLine('a', 'A', ErasureAction::Delete, 1),
            new ErasurePreviewLine('a', 'B', ErasureAction::Delete, 1),
        ])];
        yield 'a file outside the storage' => [static fn() => new PersonalFile('Photo', '../secrets/x.jpg', false)];
        yield 'a file at an absolute path' => [static fn() => new PersonalFile('Photo', '/etc/passwd', false)];
        yield 'a block without a title' => [static fn() => new PersonalDataBlock(' ', [])];
        yield 'a value without a label' => [static fn() => new PersonalDataBlock('Bloc', [['' => 'x']])];
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('refusedValues')]
    public function testAMalformedValueIsRefusedWhereItIsBuilt(\Closure $build): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $build();
    }

    public function testAKeepLineMayCarryItsDeadline(): void
    {
        $line = new ErasurePreviewLine(
            'invoices',
            'Factures',
            ErasureAction::Keep,
            null,
            'Obligation comptable',
            new \DateTimeImmutable('2033-12-31')
        );

        $this->assertFalse($line->isNothing(), 'An unknown count is not « nothing ».');
        $preview = new ErasurePreview([$line]);
        $this->assertTrue($preview->hasUnknownCount());
        $this->assertFalse($preview->isNothing());
    }

    public function testAPlanCoversOnlyTheLinesShownAndNeverWhatIsKept(): void
    {
        $plan = ErasurePlan::approve('core', new ErasurePreview([
            new ErasurePreviewLine('notes', 'Notes', ErasureAction::Delete, 2),
            new ErasurePreviewLine('journal', 'Journal', ErasureAction::Keep, null, 'Preuve de l\'effacement'),
        ]));

        $this->assertTrue($plan->covers('notes'));
        $this->assertFalse($plan->covers('journal'));
        $this->assertFalse($plan->covers('members'), 'A line nobody was shown is never executed.');
    }

    public function testAnExportDropsItsEmptyBlocks(): void
    {
        $export = new PersonalDataExport([new PersonalDataBlock('Vide', []), new PersonalDataBlock('Plein', [['A' => 1]])]);

        $this->assertCount(1, $export->blocks);
        $this->assertTrue(PersonalDataExport::none()->isEmpty());
        $this->assertTrue((new PersonalDataExport([new PersonalDataBlock('Vide', [])]))->isEmpty());
    }

    public function testAnErasureContextAccumulatesItsReferencesOnce(): void
    {
        $context = new ErasureContext(ErasureOrigin::Retention, new \DateTimeImmutable('2026-12-02'));
        $grown = $context->withDeletedReferences([
            new BusinessReference('booking', '42'),
            new BusinessReference('booking', '42'),
            new BusinessReference('camp', '7'),
        ]);

        $this->assertSame([], $context->deletedReferences(), 'A context is never changed in place.');
        $this->assertCount(2, $grown->deletedReferences());
        $this->assertSame(['42'], $grown->deletedReferencesOf('booking'));
        $this->assertTrue($grown->isDeleted('camp', '7'));
        $this->assertFalse($grown->isDeleted('camp', '42'));
    }

    public function testASubjectNormalisesAndNeverPrintsItsKeys(): void
    {
        $subject = new PrivacySubject([3, 3, 1], [], [' Parent@Example.org ', 'parent@example.org'], ['key', ' key ']);

        $this->assertSame([1, 3], $subject->memberIds());
        $this->assertSame(['parent@example.org'], $subject->emailAddresses());
        $this->assertSame(['key'], $subject->nameDobKeys());
        $this->assertStringNotContainsString('example.org', print_r($subject, true));
        $this->assertTrue((new PrivacySubject())->isEmpty());

        $this->assertTrue($subject->isComplete());
        $this->assertFalse(
            $subject->with(new PrivacySubject([5], [], [], [], false))->isComplete(),
            'Joining a subject whose keys are incomplete keeps saying so.'
        );
        $joined = $subject->with(new PrivacySubject([], [9]));
        $this->assertSame([9], $joined->userAccountIds());
        $this->assertSame([1, 3], $joined->memberIds());
    }

    public function testASubjectIsNeverSerialised(): void
    {
        $this->expectException(\LogicException::class);

        serialize(new PrivacySubject([1]));
    }

    public function testEachModuleDerivesItsOwnBlindIndexFromTheAddresses(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $subject = new PrivacySubject([], [], ['parent@example.org']);

        $this->assertSame(
            [$encryption->blindIndex('parent@example.org', 'registration_email')],
            $subject->emailBlindIndexes($encryption, 'registration_email')
        );
        $this->assertNotSame(
            $subject->emailBlindIndexes($encryption, 'email'),
            $subject->emailBlindIndexes($encryption, 'registration_email')
        );
    }

    public function testEveryFailureHasAFrenchMessage(): void
    {
        $reasons = (new \ReflectionClass(ProviderFailure::class))->getConstants();
        foreach ($reasons as $reason) {
            if (!is_string($reason)) {
                continue;
            }
            $this->assertNotSame('', (new ProviderFailure('x', 'X', $reason))->message());
        }
    }

    public function testAKeyAsLongAsTheRegisterColumnIsAccepted(): void
    {
        $key = 'k' . str_repeat('_', ProcessingDeclaration::KEY_MAX_LENGTH - 1);

        $this->assertSame($key, self::declaration(key: $key)->key);
        $this->assertSame(
            'processing_key VARCHAR(' . ProcessingDeclaration::KEY_MAX_LENGTH . ')',
            self::registerKeyColumn(),
            'The bound is the column\'s: change both together.'
        );
    }

    public function testLegalBasesNameTheirArticle(): void
    {
        $this->assertSame('article 6.1.f', LegalBasis::LegitimateInterest->article());
    }

    /**
     * @param list<LegalBasis> $legalBases
     * @param list<DataSubjectCategory> $subjects
     */
    private static function declaration(
        string $key = 'records',
        array $legalBases = [LegalBasis::LegitimateInterest],
        array $subjects = [DataSubjectCategory::Member]
    ): ProcessingDeclaration {
        return new ProcessingDeclaration(
            $key,
            'Nom',
            'But',
            $subjects,
            ['Identité'],
            'Source',
            ['Staff'],
            $legalBases,
            RetentionRule::described('Avec la fiche.', true)
        );
    }

    /** The column definition of the key in schema/core.sql, as written there. */
    private static function registerKeyColumn(): string
    {
        $schema = (string) file_get_contents(dirname(__DIR__, 3) . '/schema/core.sql');
        preg_match(
            '/CREATE TABLE IF NOT EXISTS privacy_register_complements \((.*?)\) ENGINE/s',
            $schema,
            $table
        );
        preg_match('/processing_key VARCHAR\(\d+\)/', $table[1] ?? '', $column);

        return $column[0] ?? '';
    }

    public function testASettingBelowTheMinimumIsAnnouncedAsTheMinimum(): void
    {
        $rule = RetentionRule::fromSetting(
            'x_retention_years',
            5,
            RetentionUnit::Years,
            'Conservés {duration}.',
            minimumAmount: 2
        );

        $this->assertSame(2, $rule->amount('1'));
        $this->assertSame(3, $rule->amount('3'));
        $this->assertSame(5, $rule->amount('0'));
    }

}
