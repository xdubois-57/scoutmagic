<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Core\Config\AppClock;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Module\SectionResponsableProvider;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Presences\Family\FamilyAbsencePageService;
use Modules\Presences\Family\FamilyAbsenceRules;
use Modules\Presences\Family\FamilyAbsenceService;
use Modules\Presences\Repository\FamilyNoteRepository;
use Tests\DatabaseTestHelper;
use Tests\Modules\Presences\PresencesTestHelper;

/**
 * The unit of the mock-up (docs/chantiers/maquettes/presences-absences-
 * familles.html), built for real: a family with Léa and Hugo at the
 * Louveteaux and Tom at the Éclaireurs, another family's child beside
 * them, a third section the family has nobody in, and meetings from
 * Saturday 12 December 2026 on — 14:00 to 17:30, as on the screens.
 *
 * Nothing below the calendar's own Api is mocked: the boundary of the
 * family page is FamilyAbsenceService's, and a stub of it would agree
 * with whatever a test expected.
 */
final class FamilyAbsenceFixture
{
    public const PARENT = 'marie.dupont@example.org';
    public const OTHER_PARENT = 'autre.famille@example.org';
    public const STAFF_ONLY = 'akela@example.org';
    public const MOBILE = '0470 12 34 56';

    public readonly \PDO $pdo;
    public readonly EncryptionService $encryption;
    public readonly int $year;
    public readonly int $louveteaux;
    public readonly int $eclaireurs;
    public readonly int $lutins;
    public readonly int $lea;
    public readonly int $hugo;
    public readonly int $tom;
    public readonly int $stranger;
    public readonly int $parentAccount;
    /** Louveteaux: Jeux de Noël (12/12), Veillée (19/12), Rentrée (09/01). */
    public readonly int $jeux;
    public readonly int $veillee;
    public readonly int $rentree;
    /** Éclaireurs: Hike (12/12). */
    public readonly int $hike;
    /** Lutins: a section the family has nobody in. */
    public readonly int $lutinsMeeting;
    /** Louveteaux, already over by 08/12. */
    public readonly int $past;

    private int $akelaYear;

    public function __construct(private FamilyAbsenceRules $rules = new FamilyAbsenceRules(true, 24, 24))
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        PresencesTestHelper::createTables($this->pdo);
        $this->encryption = PresencesTestHelper::encryption();

        $this->year = PresencesTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $louBranch = PresencesTestHelper::createBranch($this->pdo, 'LOU', 'Louveteaux', 20);
        $eclBranch = PresencesTestHelper::createBranch($this->pdo, 'ECL', 'Éclaireurs', 30);
        $this->louveteaux = PresencesTestHelper::createSection($this->pdo, $louBranch, 'LOU1', 'Meute Seeonee');
        $this->eclaireurs = PresencesTestHelper::createSection($this->pdo, $eclBranch, 'ECL1', 'Troupe Saint-Michel');
        $this->lutins = PresencesTestHelper::createSection($this->pdo, $louBranch, 'LUT1', 'Ronde des Lutins');
        $this->pdo->prepare('UPDATE sections SET email = ? WHERE id = ?')
            ->execute(['meute@example.org', $this->louveteaux]);

        $this->lea = $this->member('Léa', 'Dupont', 'animated', $this->louveteaux, self::PARENT);
        $this->hugo = $this->member('Hugo', 'Dupont', 'animated', $this->louveteaux, self::PARENT);
        $this->pdo->prepare('UPDATE member_years SET totem_encrypted = ? WHERE member_id = ?')
            ->execute([$this->encryption->encrypt('Frère Gris', 'member_years.totem'), $this->hugo]);
        $this->tom = $this->member('Tom', 'Dupont', 'animated', $this->eclaireurs, self::PARENT);
        $this->stranger = $this->member('Côme', 'Rolin', 'animated', $this->louveteaux, self::OTHER_PARENT);
        $akela = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->year, 'Paul', 'Lambert', 'chief', $this->louveteaux, self::STAFF_ONLY
        );
        $this->akelaYear = $akela['memberYearId'];
        $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = ? WHERE id = ?')
            ->execute([$this->encryption->encrypt(self::MOBILE, 'member_years.mobile'), $this->akelaYear]);

        $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, first_name_encrypted, last_name_encrypted)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $this->encryption->encrypt(self::PARENT, 'user_accounts.email'),
            $this->encryption->blindIndex(self::PARENT, 'email'),
            $this->encryption->encrypt('Marie', 'user_accounts.first_name'),
            $this->encryption->encrypt('Dupont', 'user_accounts.last_name'),
        ]);
        $this->parentAccount = (int) $this->pdo->lastInsertId();

        $louCalendar = PresencesTestHelper::createSectionCalendar($this->pdo, $this->louveteaux);
        $eclCalendar = PresencesTestHelper::createSectionCalendar($this->pdo, $this->eclaireurs);
        $lutCalendar = PresencesTestHelper::createSectionCalendar($this->pdo, $this->lutins);
        $this->past = $this->event($louCalendar, 'Réunion de novembre', '2026-11-28');
        $this->jeux = $this->event($louCalendar, 'Jeux de Noël', '2026-12-12');
        $this->hike = $this->event($eclCalendar, 'Hike en forêt de Soignes', '2026-12-12');
        $this->veillee = $this->event($louCalendar, 'Veillée de Noël', '2026-12-19');
        $this->rentree = $this->event($louCalendar, 'Réunion de rentrée', '2027-01-09');
        $this->lutinsMeeting = $this->event($lutCalendar, 'Goûter des Lutins', '2026-12-12');
    }

    public function absences(): FamilyAbsenceService
    {
        return new FamilyAbsenceService(
            new MemberService(
                new MemberYearRepository($this->pdo, $this->encryption),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
            ),
            PresencesTestHelper::sectionService($this->pdo, $this->encryption),
            PresencesTestHelper::calendarService($this->pdo, $this->encryption),
            new FamilyNoteRepository($this->pdo, $this->encryption),
            $this->rules,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    /**
     * The page service as the composition root builds it, with the
     * trombinoscope's responsable hook answering Akela for the Louveteaux.
     */
    public function pageService(?FamilyAbsenceService $absences = null): FamilyAbsencePageService
    {
        $sections = PresencesTestHelper::sectionService($this->pdo, $this->encryption);
        $akela = $sections->hydrateMemberProfile($this->akelaYear);
        $louveteaux = $this->louveteaux;
        $responsables = new class ($akela, $louveteaux) implements SectionResponsableProvider {
            public function __construct(private ?MemberProfile $akela, private int $louveteaux)
            {
            }

            public function getResponsable(int $sectionId, int $scoutYearId): ?MemberProfile
            {
                return $sectionId === $this->louveteaux ? $this->akela : null;
            }

            public function getResponsables(array $sectionIds, int $scoutYearId): array
            {
                return array_combine(
                    $sectionIds,
                    array_map(fn(int $id): ?MemberProfile => $this->getResponsable($id, $scoutYearId), $sectionIds)
                );
            }
        };

        return new FamilyAbsencePageService(
            $absences ?? $this->absences(),
            PresencesTestHelper::calendarService($this->pdo, $this->encryption),
            $sections,
            new UserAccountRepository($this->pdo, $this->encryption),
            $responsables
        );
    }

    /**
     * The repository stamps a write with the real clock, not the moment a
     * test pretends it is: put the moment of the scenario back on the row.
     */
    public function pinNoteTimes(string $column, string $at): void
    {
        $sql = match ($column) {
            'excused_at' => 'UPDATE presences_family_notes SET excused_at = ? WHERE excused_at IS NOT NULL',
            'comment_at' => 'UPDATE presences_family_notes SET comment_at = ? WHERE comment_at IS NOT NULL',
        };
        $this->pdo->prepare($sql)->execute([$at]);
    }

    public static function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment, AppClock::zone());
    }

    private function member(string $first, string $last, string $role, int $section, string $email): int
    {
        return PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->year, $first, $last, $role, $section, $email
        )['memberId'];
    }

    private function event(int $calendarId, string $title, string $date): int
    {
        $this->pdo->prepare(
            'INSERT INTO calendar_events (calendar_id, title, start_date, end_date, start_time, end_time)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$calendarId, $title, $date, $date, '14:00', '17:30']);

        return (int) $this->pdo->lastInsertId();
    }
}
