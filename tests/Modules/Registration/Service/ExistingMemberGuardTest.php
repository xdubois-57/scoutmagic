<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Import\MemberYearRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Service\ExistingMemberGuard;
use Modules\Registration\Service\RegistrationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * Issue #2029 — the public refusal of #1518 holds whatever the spelling,
 * and stops there: a child who only resembles the member is accepted, and
 * the admin is warned (ResemblingMemberFinder).
 */
#[Group('database')]
class ExistingMemberGuardTest extends TestCase
{
    private ExistingMemberGuard $guard;
    private int $nextYearId;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $scoutYears = new ScoutYearService($pdo);
        $publicYearId = $scoutYears->ensureYear('2026-2027');
        $this->nextYearId = $scoutYears->ensureYear('2027-2028');
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$');
        $settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $publicYearId);
        RegistrationTestHelper::insertMemberYearRow(
            $pdo,
            $encryption,
            RegistrationTestHelper::insertMember($pdo, 'LEA'),
            $publicYearId,
            'Dupont',
            'Léa',
            '2015-03-04'
        );
        $this->guard = new ExistingMemberGuard(
            new ImportedMemberRepository($pdo, $encryption),
            new ScoutYearResolver($scoutYears, $settings, new MemberYearRepository($pdo))
        );
    }

    #[DataProvider('refusedSpellings')]
    public function testAnotherSpellingOfAMemberIsRefusedWithTheSameSentence(string $last, string $first): void
    {
        $this->expectException(RegistrationException::class);
        $this->expectExceptionMessage(ExistingMemberGuard::MESSAGE);

        $this->guard->assertNotAlreadyMember($this->nextYearId, $last, $first, '2015-03-04');
    }

    /** @return array<string, array{string, string}> */
    public static function refusedSpellings(): array
    {
        return [
            'as registered' => ['Dupont', 'Léa'],
            'capitals' => ['dupont', 'LÉA'],
            'no accent' => ['Dupont', 'Lea'],
            'a decomposed accent' => ['Dupont', "Le\u{0301}a"],
            'a hyphen' => ['Du-pont', 'Léa'],
            'an apostrophe' => ["D'upont", 'Léa'],
            'a typographic apostrophe' => ['D’upont', 'Léa'],
            'spaces' => ['Du pont', 'L éa'],
        ];
    }

    #[DataProvider('acceptedChildren')]
    public function testAChildWhoOnlyResemblesAMemberIsAccepted(string $last, string $first, string $birthDate): void
    {
        $this->assertFalse($this->guard->isAlreadyMember($this->nextYearId, $last, $first, $birthDate));
    }

    /** @return array<string, array{string, string, string}> */
    public static function acceptedChildren(): array
    {
        return [
            'one more first name' => ['Dupont', 'Léa Marie', '2015-03-04'],
            'a day later' => ['Dupont', 'Léa', '2015-03-05'],
            'swapped' => ['Léa', 'Dupont', '2015-03-04'],
            'a twin' => ['Dupont', 'Tom', '2015-03-04'],
        ];
    }
}
