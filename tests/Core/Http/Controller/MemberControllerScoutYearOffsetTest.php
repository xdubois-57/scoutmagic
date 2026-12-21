<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\MemberController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\DepartureRepository;
use Core\Member\DepartureService;
use Core\Member\MemberPageService;
use Core\Member\MemberService;
use Core\Member\MemberYearService;
use Core\Badge\MemberBadgeRepository;
use Core\Member\SectionService;
use Core\Member\SectionStaffAuthorizationService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Config\ScoutYearService;
use Core\Security\AuthSession;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * MemberController::updateScoutYearOffset — the AJAX save behind the "Décalage
 * année scoute" control: CSRF, offset validation, persistence, and journaling.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MemberControllerScoutYearOffsetTest extends TestCase
{
    private \PDO $pdo;
    private MemberController $controller;
    private MemberService $memberService;
    private EncryptionService $encryption;
    private int $scoutYearId;
    private int $pastYearId;
    private int $nextYearId;
    private SettingService $settingService;
    private int $sectionId;
    private int $otherSectionId;
    private int $staffFunctionId;
    private int $animeFunctionId;

    /** The address the signed-in chief of these tests uses. */
    private const CHIEF_EMAIL = 'chief@test.example';

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $this->memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);

        $this->controller = new MemberController(
            $this->createStub(Environment::class),
            $this->memberService,
            new MemberYearService(),
            $journalService,
            $this->createStub(MemberPageService::class),
            new DepartureService(new DepartureRepository($this->pdo, $this->encryption), $journalService),
            new SectionStaffAuthorizationService(
    new \Core\Member\Repository\StaffedSectionRepository($connection, $this->encryption),
    $sectionService
),
            $this->resolver($memberYearRepo)
        );

        // A past year first, then the one served: 2025-2026 → reference
        // year 2025, then the next one, prepared ahead of the transition.
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute(['2023-2024', '2023-09-01', '2024-08-31']);
        $this->pastYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute(['2026-2027', '2026-09-01', '2027-08-31']);
        $this->nextYearId = (int) $this->pdo->lastInsertId();
        $this->settingService->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->scoutYearId);

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 2)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (age_branch_id, desk_code, name) VALUES ({$branchId}, 'lou1', 'Meute')");
        $this->sectionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (age_branch_id, desk_code, name) VALUES ({$branchId}, 'lou2', 'Autre meute')");
        $this->otherSectionId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('ANIM', 'Animateur', 'chief', 1)");
        $this->staffFunctionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('MEMBRE', 'Membre', 'identified', 1)");
        $this->animeFunctionId = (int) $this->pdo->lastInsertId();

        // The signed-in chief, an animateur of the first section: the write
        // guard resolves them by e-mail, exactly as the site does.
        $this->staffMemberYear(self::CHIEF_EMAIL, $this->sectionId);
    }

    /**
     * The real resolver, so the write asks in the year the site serves —
     * the authorization year — exactly as in production.
     */
    private function resolver(MemberYearRepository $memberYearRepo): ScoutYearResolver
    {
        $this->settingService = new SettingService(new SettingRepository($this->pdo));
        $this->settingService->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'P', 'P', null, '^[0-9]+$', null, false);
        $this->settingService->register(ScoutYearResolver::SETTING_STAFF_YEAR, '0', 'number', 'S', 'S', null, '^[0-9]+$', null, false);

        return new ScoutYearResolver(new ScoutYearService($this->pdo), $this->settingService, $memberYearRepo);
    }

    /** Creates a staff member_year for $email, animating $sectionId. */
    private function staffMemberYear(string $email, int $sectionId, ?int $yearId = null): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('STAFF_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                 email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $yearId ?? $this->scoutYearId,
            $this->encryption->encrypt('Akela', 'member_years.first_name'),
            $this->encryption->encrypt('Loup', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)'
        );
        $stmt->execute([$memberYearId, $this->staffFunctionId, $sectionId]);

        return $memberYearId;
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /**
     * Creates a member_year with the given birth date. Reference year is 2025,
     * so a birth date of 2014-01-01 gives a raw age of 11 (louveteaux 4e année).
     */
    private function createMemberYear(string $birthDate, ?int $sectionId = null, ?int $yearId = null): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('TEST_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $yearId ?? $this->scoutYearId,
            $this->encryption->encrypt('John', 'member_years.first_name'),
            $this->encryption->encrypt('Doe', 'member_years.last_name'),
            $this->encryption->encrypt($birthDate, 'member_years.birth_date'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        // An animé of the section, which is what makes the caller's own
        // staffed section the one being written into.
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)'
        );
        $stmt->execute([$memberYearId, $this->animeFunctionId, $sectionId ?? $this->sectionId]);

        return $memberYearId;
    }

    private function startSessionWithCsrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        AuthSession::login(1, self::CHIEF_EMAIL, 'chief');

        return $token;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonRequest(array $data): Request
    {
        $request = new RequestWithInput('POST', '/members/1/scout-year-offset', [], [], [], [], json_encode($data));

        return $request;
    }

    public function testValidOffsetIsPersistedAndReturnsBranchYearLabel(): void
    {
        $token = $this->startSessionWithCsrfToken();
        // 2014-01-01 → raw age 11 in 2025 (louveteaux 4e année). Offset -1 moves
        // the effective age to 10 → louveteaux 3e année.
        $memberYearId = $this->createMemberYear('2014-01-01');

        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => -1, '_csrf_token' => $token]),
            ['id' => (string) $memberYearId]
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('3e année louveteaux', $decoded['branch_year_label']);
        $this->assertSame('#639922', $decoded['branch_color']);

        $stmt = $this->pdo->prepare('SELECT scout_year_offset FROM member_years WHERE id = ?');
        $stmt->execute([$memberYearId]);
        $this->assertSame(-1, (int) $stmt->fetchColumn());
    }

    public function testBoundaryOffsetMovesAMemberIntoTheNextBranch(): void
    {
        $token = $this->startSessionWithCsrfToken();
        // 2014-01-01 → raw age 11 (louveteaux 4e) → offset +1 → effective age 12 → éclaireurs 1ère année.
        $memberYearId = $this->createMemberYear('2014-01-01');

        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => 1, '_csrf_token' => $token]),
            ['id' => (string) $memberYearId]
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('1ère année éclaireurs', $decoded['branch_year_label']);
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $this->startSessionWithCsrfToken();
        $memberYearId = $this->createMemberYear('2014-01-01');

        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => -1, '_csrf_token' => 'wrong-token']),
            ['id' => (string) $memberYearId]
        );

        $this->assertSame(403, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testOutOfRangeOffsetIsRejected(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $memberYearId = $this->createMemberYear('2014-01-01');

        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => 2, '_csrf_token' => $token]),
            ['id' => (string) $memberYearId]
        );

        $this->assertSame(400, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);

        $stmt = $this->pdo->prepare('SELECT scout_year_offset FROM member_years WHERE id = ?');
        $stmt->execute([$memberYearId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testNonExistentMemberYearReturns404(): void
    {
        $token = $this->startSessionWithCsrfToken();

        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => 1, '_csrf_token' => $token]),
            ['id' => '999999']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * #221. `role_min: chief` proves the caller animates something, not
     * that they animate THIS animé — the same rule the Départs write on the
     * same card has always applied.
     */
    public function testAChiefOfAnotherSectionIsRefused(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $memberYearId = $this->createMemberYear('2014-01-01', $this->otherSectionId);

        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => 1, '_csrf_token' => $token]),
            ['id' => (string) $memberYearId]
        );

        $this->assertSame(403, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);

        $stmt = $this->pdo->prepare('SELECT scout_year_offset FROM member_years WHERE id = ?');
        $stmt->execute([$memberYearId]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'the offset was written despite the refusal');
    }

    /**
     * The write rule is animé-only by construction — a section's own staff
     * are not among « the animés of my section », and a chief has no branch
     * year to shift. Pinned here because the member page renders the card
     * from the SAME predicate (Core\Member\Controller\
     * MemberSearchController::show()), so this refusal is what stops the
     * buttons being drawn rather than a dead end somebody can click.
     */
    /**
     * #1933. A former animateur of a section — staffing it on an older
     * year, another one today — is refused on that section's older
     * records, as on its current ones: "is it my section" is asked in the
     * authorization year, never in the year of the record named by the URL.
     */
    public function testAFormerAnimateurIsRefusedOnAPastYearRecord(): void
    {
        $former = 'former@test.example';
        $this->staffMemberYear($former, $this->sectionId, $this->pastYearId);
        $this->staffMemberYear($former, $this->otherSectionId);
        $memberYearId = $this->createMemberYear('2012-01-01', $this->sectionId, $this->pastYearId);

        $token = $this->startSessionWithCsrfToken();
        AuthSession::login(2, $former, 'chief');
        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['_csrf_token' => $token, 'offset' => 1]),
            ['id' => (string) $memberYearId]
        );

        $this->assertSame(403, $response->getStatusCode());
        $stmt = $this->pdo->prepare('SELECT scout_year_offset FROM member_years WHERE id = ?');
        $stmt->execute([$memberYearId]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'the offset was written despite the refusal');
    }

    /**
     * #1933, the other side, decided with the maintainer: whoever staffs
     * the section today may still correct its older records.
     */
    public function testTheCurrentAnimateurMayWriteOnAPastYearRecordOfTheirSection(): void
    {
        $memberYearId = $this->createMemberYear('2012-01-01', $this->sectionId, $this->pastYearId);

        $token = $this->startSessionWithCsrfToken();
        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['_csrf_token' => $token, 'offset' => 1]),
            ['id' => (string) $memberYearId]
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $stmt = $this->pdo->prepare('SELECT scout_year_offset FROM member_years WHERE id = ?');
        $stmt->execute([$memberYearId]);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    /**
     * #1933, the other direction: a record of a LATER year is still judged
     * in its own year, so today's animateur of a section gains nothing over
     * next year's roster, which its own staff keep.
     */
    public function testANextYearRecordIsJudgedInItsOwnYear(): void
    {
        $memberYearId = $this->createMemberYear('2014-01-01', $this->sectionId, $this->nextYearId);

        $token = $this->startSessionWithCsrfToken();
        $refused = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['_csrf_token' => $token, 'offset' => 1]),
            ['id' => (string) $memberYearId]
        );
        $this->assertSame(403, $refused->getStatusCode(), 'staffing the section only this year');

        $this->staffMemberYear(self::CHIEF_EMAIL, $this->sectionId, $this->nextYearId);
        $accepted = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['_csrf_token' => $token, 'offset' => 1]),
            ['id' => (string) $memberYearId]
        );
        $this->assertSame(200, $accepted->getStatusCode(), $accepted->getBody());
    }

    public function testAStaffMemberYearIsRefused(): void
    {
        $colleagueId = $this->staffMemberYear('colleague@example.test', $this->sectionId);

        $token = $this->startSessionWithCsrfToken();
        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['_csrf_token' => $token, 'offset' => 1]),
            ['id' => (string) $colleagueId]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testAnInactiveMemberYearIsRefused(): void
    {
        $memberYearId = $this->createMemberYear('2014-01-01');
        $this->pdo->exec("UPDATE member_years SET is_active = 0 WHERE id = {$memberYearId}");

        $token = $this->startSessionWithCsrfToken();
        $response = $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['_csrf_token' => $token, 'offset' => 1]),
            ['id' => (string) $memberYearId]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testOffsetChangeIsJournaled(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $memberYearId = $this->createMemberYear('2014-01-01');

        $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => 1, '_csrf_token' => $token]),
            ['id' => (string) $memberYearId]
        );

        $stmt = $this->pdo->prepare("SELECT * FROM event_log WHERE event_type = 'member_scout_year_offset_changed'");
        $stmt->execute();
        $entries = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $entries);
        $this->assertSame('core', $entries[0]['category']);
        // No personal data in the journal — only the FK and the offset values.
        $context = json_decode($entries[0]['context'], true);
        $this->assertSame($memberYearId, $context['member_year_id']);
        $this->assertSame(0, $context['old_offset']);
        $this->assertSame(1, $context['new_offset']);
    }

    public function testNoOffsetChangeDoesNotJournal(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $memberYearId = $this->createMemberYear('2014-01-01');

        // Default offset is already 0.
        $this->controller->updateScoutYearOffset(
            $this->jsonRequest(['offset' => 0, '_csrf_token' => $token]),
            ['id' => (string) $memberYearId]
        );

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_scout_year_offset_changed'");
        $stmt->execute();
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }
}
