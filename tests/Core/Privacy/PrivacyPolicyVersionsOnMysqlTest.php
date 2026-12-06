<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Config\AppClock;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PolicyArchive;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Privacy\Task\PurgePolicyAcknowledgementsHandler;
use Core\Scheduler\TaskContext;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use Modules\Rental\Privacy\RentalPersonalDataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The privacy policy's versions and acknowledgements on the production
 * engine (chantier RGPD #1672, IT-06): two requests archiving the same text
 * at once — the loser's insert meets the unique index of the hash, catches
 * the duplicate and reads the winner's row back; the foreign keys SQLite
 * does not enforce by default (an author whose account went, an
 * acknowledgement citing a version); and the daily purge's statements,
 * whose self-referencing select MySQL would refuse in a DELETE (1093).
 */
#[Group('database')]
final class PrivacyPolicyVersionsOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const NOTICE = '<h2>Protection des données</h2><p>La notice.</p>';

    private \PDO $pdo;
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    public function testThisEngineIsTheProductionOne(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /**
     * The race the roadmap names: another request committed the same text
     * between this one's look-up and its insert. The insert meets the unique
     * index, the duplicate is caught, the winner's row is the version — one
     * row, and no second journal line.
     */
    public function testTheRequestThatLosesTheRaceReadsTheWinnersVersionBack(): void
    {
        $other = $this->secondConnection();
        $winner = PrivacyPolicyVersion::of(self::NOTICE, new \DateTimeImmutable('2026-01-15 08:00:00', AppClock::zone()));
        $versions = new class ($this->pdo, static function () use ($other, $winner): void {
            (new PrivacyPolicyVersionRepository($other))->insert($winner);
        }) extends PrivacyPolicyVersionRepository {
            private bool $missed = false;

            public function __construct(\PDO $pdo, private readonly \Closure $meanwhile)
            {
                parent::__construct($pdo);
            }

            public function findByHash(string $textHash): ?PrivacyPolicyVersion
            {
                if (!$this->missed) {
                    // The look-up finds nothing; the other request then
                    // archives the same text and commits.
                    $this->missed = true;
                    ($this->meanwhile)();

                    return null;
                }

                return parent::findByHash($textHash);
            }
        };

        $current = $this->service($versions)->current();

        $this->assertSame($winner->version, $current->version);
        $this->assertEquals($winner->createdAt, $current->createdAt, 'The winner\'s row, not the loser\'s candidate.');
        $this->assertSame(1, $this->rows('privacy_policy_versions'));
        $this->assertSame(0, $this->journalLines('privacy_policy_version_created'), 'The loser wrote no line.');
    }

    /**
     * The same race inside the save's transaction, as « Enregistrer » runs
     * it: the loser's look-up fixed a REPEATABLE READ snapshot in which the
     * winner's row does not exist, so a plain read after the refused insert
     * would find nothing and fail the save. The read after the refusal is a
     * locking one, and sees the row committed meanwhile.
     */
    public function testTheLoserInsideATransactionReadsTheRowCommittedAfterItsSnapshot(): void
    {
        $other = $this->secondConnection();
        $winner = PrivacyPolicyVersion::of(self::NOTICE, new \DateTimeImmutable('2026-01-15 08:00:00', AppClock::zone()));
        $versions = new class ($this->pdo, static function () use ($other, $winner): void {
            (new PrivacyPolicyVersionRepository($other))->insert($winner);
        }) extends PrivacyPolicyVersionRepository {
            private bool $missed = false;

            public function __construct(\PDO $pdo, private readonly \Closure $meanwhile)
            {
                parent::__construct($pdo);
            }

            public function findByHash(string $textHash): ?PrivacyPolicyVersion
            {
                // A real read: it is what fixes the snapshot.
                $found = parent::findByHash($textHash);
                if (!$this->missed) {
                    $this->missed = true;
                    ($this->meanwhile)();
                }

                return $found;
            }
        };

        $this->pdo->beginTransaction();
        try {
            $archived = (new PolicyArchive($versions))->archive(self::NOTICE, null);
            $this->assertNull(
                $versions->findByHash($winner->textHash),
                'Premise: a plain read in this transaction still does not see the winner\'s row.'
            );
        } finally {
            $this->pdo->rollBack();
        }

        $this->assertFalse($archived['created']);
        $this->assertSame($winner->version, $archived['version']->version);
        $this->assertEquals($winner->createdAt, $archived['version']->createdAt, 'The winner\'s row.');
    }

    public function testTwoRequestsInTurnArchiveTheTextOnceAndJournalItOnce(): void
    {
        $first = $this->service()->current();
        $second = $this->service()->current();

        $this->assertSame($first->version, $second->version);
        $this->assertSame(1, $this->rows('privacy_policy_versions'));
        $this->assertSame(1, $this->journalLines('privacy_policy_version_created'));
    }

    /**
     * The account that saved the text went between the two reads: the
     * foreign key refuses the author, and the version is archived without
     * one rather than not at all.
     */
    public function testATextWhoseAuthorIsGoneIsArchivedWithoutAnAuthor(): void
    {
        $editable = $this->createStub(EditableContentService::class);
        $editable->method('getWithAuthor')->willReturn(['value' => '<p>Le texte de l\'unité.</p>', 'modifiedBy' => 999999]);

        $current = $this->service(null, $editable)->current();

        $this->assertNull($current->createdByUserAccountId);
        $stored = (new PrivacyPolicyVersionRepository($this->pdo))->find($current->version);
        $this->assertNotNull($stored);
        $this->assertNull($stored->createdByUserAccountId);
        $this->assertSame(1, $this->journalLines('privacy_policy_version_created'));
    }

    public function testAnAcknowledgementIsRecordedAndCannotCiteAVersionNeverArchived(): void
    {
        $service = $this->service();
        $account = $this->account('parent@example.org');

        $service->acknowledge($account, 'Parent@Example.org', null);

        $row = $this->pdo->query('SELECT * FROM privacy_policy_acknowledgements')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame($service->current()->version, $row['policy_version']);
        $this->assertSame($account, (int) $row['user_account_id']);
        $this->assertSame(
            'parent@example.org',
            $this->encryption->decrypt((string) $row['email_encrypted'], PolicyAcknowledgementRepository::EMAIL_CONTEXT)
        );

        $this->expectException(\PDOException::class);
        $this->acknowledgements()->record(null, 'x@example.org', 'ffffffffffff', AppClock::now());
    }

    public function testAnAccountThatGoesLeavesItsAcknowledgementsAndVersionsInPlace(): void
    {
        $account = $this->account('parent@example.org');
        $version = $this->archive('<p>Texte</p>', '2026-01-01 00:00:00', $account);
        $this->acknowledgements()->record($account, 'parent@example.org', $version, AppClock::now());

        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$account]);

        $this->assertSame(1, $this->countWhere('privacy_policy_acknowledgements', 'user_account_id IS NULL'));
        $this->assertSame(1, $this->countWhere('privacy_policy_versions', 'created_by_user_account_id IS NULL'));
    }

    /**
     * The retention: older than three years goes, except the latest row of
     * an address a member of the current year is attached to — through one
     * of their years or a confirmed address on their record.
     */
    public function testThePurgeKeepsTheLatestOfAnAddressAMemberOfTheCurrentYearHas(): void
    {
        $version = $this->archive('<p>Texte</p>', '2020-01-01 00:00:00');
        $current = $this->scoutYear('2026-2027', true);
        $past = $this->scoutYear('2022-2023', false);
        $this->memberYear($current, 'member@example.org');
        $this->memberYear($past, 'former@example.org');
        $confirmed = $this->memberYear($current, null);
        $this->memberEmail($confirmed, 'added@example.org', 'valid');
        $this->memberEmail($confirmed, 'pending@example.org', 'pending');

        $acks = $this->acknowledgements();
        foreach (['member@example.org', 'former@example.org', 'added@example.org', 'pending@example.org', 'renter@example.org'] as $email) {
            $acks->record(null, $email, $version, new \DateTimeImmutable('2021-03-01 10:00:00'));
            $acks->record(null, $email, $version, new \DateTimeImmutable('2022-03-01 10:00:00'));
        }
        $acks->record(null, 'renter@example.org', $version, new \DateTimeImmutable('2026-06-01 10:00:00'));

        $deleted = $acks->purgeOlderThan(new \DateTimeImmutable('2023-12-06 00:00:00'), $current);

        $this->assertSame(8, $deleted);
        $latest = $acks->latestForAddresses([
            'member@example.org', 'former@example.org', 'added@example.org', 'pending@example.org', 'renter@example.org',
        ]);
        $this->assertSame('2022-03-01 10:00:00', $latest['member@example.org']['acknowledged_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2022-03-01 10:00:00', $latest['added@example.org']['acknowledged_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-01 10:00:00', $latest['renter@example.org']['acknowledged_at']->format('Y-m-d H:i:s'));
        $this->assertArrayNotHasKey('former@example.org', $latest, 'A member of a past year only: the row goes.');
        $this->assertArrayNotHasKey('pending@example.org', $latest, 'An address never confirmed is not attached.');
        $this->assertSame(3, $this->rows('privacy_policy_acknowledgements'));
    }

    /**
     * Years made the way the site makes them (review of #1708):
     * ScoutYearService::ensureYear() writes `is_current = 1` on every one
     * and nothing clears it. The daily task asks the public year instead —
     * `current_scout_year_id`, as every page does —, so a former member's
     * address loses its exemption while the current member's keeps it.
     */
    public function testTheDailyTaskExemptsOnlyMembersOfThePublicYear(): void
    {
        $years = new ScoutYearService($this->pdo);
        $past = $years->ensureYear('2022-2023');
        $current = $years->ensureYear('2026-2027');
        $this->assertSame(2, $this->countWhere('scout_years', 'is_current = 1'), 'The flag the purge must not read.');
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'x', 'x', null, '^[0-9]+$', null, false);
        $settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $current);
        $this->memberYear($current, 'member@example.org');
        $this->memberYear($past, 'former@example.org');
        $version = $this->archive('<p>Texte</p>', '2020-01-01 00:00:00');
        $acks = $this->acknowledgements();
        $acks->record(null, 'member@example.org', $version, new \DateTimeImmutable('2021-03-01 10:00:00'));
        $acks->record(null, 'former@example.org', $version, new \DateTimeImmutable('2021-03-01 10:00:00'));

        (new PurgePolicyAcknowledgementsHandler())->handle([], $this->context(withRental: false, settings: $settings));

        $this->assertSame(
            ['member@example.org'],
            array_keys($acks->latestForAddresses(['member@example.org', 'former@example.org']))
        );
    }

    /**
     * An address a current member attaches between the purge's select and
     * its delete (review of #1708) — they confirm it as a second address —
     * keeps its latest row: the delete re-checks the attachment. The rows
     * that a newer one superseded still go.
     */
    public function testAnAddressAttachedDuringThePurgeKeepsItsLatestRow(): void
    {
        $version = $this->archive('<p>Texte</p>', '2020-01-01 00:00:00');
        $current = $this->scoutYear('2026-2027', true);
        $member = $this->memberYear($current, null);
        $acks = $this->acknowledgements();
        $acks->record(null, 'late@example.org', $version, new \DateTimeImmutable('2021-03-01 10:00:00'));
        $acks->record(null, 'late@example.org', $version, new \DateTimeImmutable('2022-03-01 10:00:00'));
        $purge = new class ($this->pdo, $this->encryption, function () use ($member): void {
            $this->memberEmail($member, 'late@example.org', 'valid');
        }) extends PolicyAcknowledgementRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private readonly \Closure $meanwhile)
            {
                parent::__construct($pdo, $encryption);
            }

            protected function purgeCandidates(\DateTimeImmutable $before, int $currentYearId): array
            {
                $candidates = parent::purgeCandidates($before, $currentYearId);
                ($this->meanwhile)();

                return $candidates;
            }
        };

        $this->assertSame(1, $purge->purgeOlderThan(new \DateTimeImmutable('2023-12-06 00:00:00'), $current));
        $this->assertSame(
            '2022-03-01 10:00:00',
            $acks->latestForAddresses(['late@example.org'])['late@example.org']['acknowledged_at']->format('Y-m-d H:i:s')
        );
        $this->assertSame(1, $this->rows('privacy_policy_acknowledgements'));
    }

    public function testAVersionGoesOnlyWhenOldAndCitedByNothing(): void
    {
        $versions = new PrivacyPolicyVersionRepository($this->pdo);
        $acknowledged = $this->archive('<p>Lue</p>', '2020-01-01 00:00:00');
        $cited = $this->archive('<p>Citée</p>', '2020-02-01 00:00:00');
        $forgotten = $this->archive('<p>Oubliée</p>', '2020-03-01 00:00:00');
        $recent = $this->archive('<p>Récente</p>', '2025-01-01 00:00:00');
        $this->acknowledgements()->record(null, 'a@example.org', $acknowledged, new \DateTimeImmutable('2020-01-02'));

        $deleted = $versions->deleteUncited(new \DateTimeImmutable('2023-12-06 00:00:00'), [$cited]);

        $this->assertSame(1, $deleted);
        $this->assertNull($versions->find($forgotten));
        $this->assertNotNull($versions->find($acknowledged));
        $this->assertNotNull($versions->find($cited));
        $this->assertNotNull($versions->find($recent));
    }

    public function testTheVersionArchivedLastIsNeverPurgedHoweverOld(): void
    {
        $versions = new PrivacyPolicyVersionRepository($this->pdo);
        $older = $this->archive('<p>Avant</p>', '2019-01-01 00:00:00');
        $last = $this->archive('<p>En vigueur</p>', '2020-01-01 00:00:00');

        $this->assertSame(1, $versions->deleteUncited(new \DateTimeImmutable('2023-12-06 00:00:00'), []));
        $this->assertNull($versions->find($older));
        $this->assertSame([$last], $versions->latestVersions());
    }

    /**
     * `created_at` keeps the second only (review of #1708): two versions
     * archived within it cannot be ordered by anything stored — never by
     * their hash —, so both are kept as « the last ».
     */
    public function testVersionsArchivedInTheSameSecondAreAllKeptAsTheLast(): void
    {
        $versions = new PrivacyPolicyVersionRepository($this->pdo);
        $older = $this->archive('<p>Avant</p>', '2019-01-01 00:00:00');
        $tied = [
            $this->archive('<p>Première</p>', '2020-01-01 00:00:00'),
            $this->archive('<p>Seconde</p>', '2020-01-01 00:00:00'),
        ];
        sort($tied);

        $this->assertSame(1, $versions->deleteUncited(new \DateTimeImmutable('2023-12-06 00:00:00'), []));
        $this->assertNull($versions->find($older));
        $kept = $versions->latestVersions();
        sort($kept);
        $this->assertSame($tied, $kept);
        $this->assertSame(2, $this->rows('privacy_policy_versions'));
    }

    /**
     * A magic link still able to open a session carries the version its box
     * ticked, recorded when the session opens (review of #1708): that
     * version stays. A link expired or already collected protects nothing.
     */
    public function testAVersionAWaitingMagicLinkCarriesIsKept(): void
    {
        $versions = new PrivacyPolicyVersionRepository($this->pdo);
        $waiting = $this->archive('<p>Lien en attente</p>', '2019-01-01 00:00:00');
        $expired = $this->archive('<p>Lien expiré</p>', '2019-02-01 00:00:00');
        $collected = $this->archive('<p>Lien utilisé</p>', '2019-03-01 00:00:00');
        $this->archive('<p>En vigueur</p>', '2020-01-01 00:00:00');
        $this->magicLink($waiting, '+10 minutes', false);
        $this->magicLink($expired, '-10 minutes', false);
        $this->magicLink($collected, '+10 minutes', true);

        $this->assertSame(2, $versions->deleteUncited(new \DateTimeImmutable('2023-12-06 00:00:00'), []));
        $this->assertNotNull($versions->find($waiting));
        $this->assertNull($versions->find($expired));
        $this->assertNull($versions->find($collected));
    }

    /**
     * The daily task end to end, with the rental module's bookings asked
     * which versions they cite: the old history goes, the booking's version
     * stays, one journal line gives the counts, and the task is re-armed.
     */
    public function testTheDailyTaskPurgesKeepsWhatABookingCitesAndRearms(): void
    {
        $booked = $this->archive('<p>Réservée</p>', '2019-01-01 00:00:00');
        $forgotten = $this->archive('<p>Oubliée</p>', '2019-02-01 00:00:00');
        $this->archive('<p>En vigueur</p>', '2019-03-01 00:00:00');
        $acks = $this->acknowledgements();
        $acks->record(null, 'old@example.org', $forgotten, new \DateTimeImmutable('2019-02-02 10:00:00'));
        $this->booking($booked);

        (new PurgePolicyAcknowledgementsHandler())->handle([], $this->context(withRental: true));

        $versions = new PrivacyPolicyVersionRepository($this->pdo);
        $this->assertSame(0, $this->rows('privacy_policy_acknowledgements'));
        $this->assertNull($versions->find($forgotten));
        $this->assertNotNull($versions->find($booked), 'A booking cites it.');
        $line = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'privacy_policy_acknowledgements_purged'"
        )->fetchColumn();
        $this->assertIsString($line);
        // assertEquals, not assertSame: MySQL 8 reorders the keys of a JSON
        // column (shorter first), MariaDB keeps them as written.
        $this->assertEquals(['acknowledgements' => 1, 'versions' => 1], json_decode($line, true));
        $this->assertSame(1, $this->countWhere(
            'scheduled_actions',
            "status = 'pending' AND task_key = '" . PurgePolicyAcknowledgementsHandler::TASK_KEY . "'"
        ));
    }

    /** No module could be asked: the history still goes, but no version does. */
    public function testWithoutTheModulesTheDailyTaskDeletesNoVersion(): void
    {
        $forgotten = $this->archive('<p>Oubliée</p>', '2019-02-01 00:00:00');
        $this->archive('<p>En vigueur</p>', '2019-03-01 00:00:00');
        $this->acknowledgements()->record(null, 'old@example.org', $forgotten, new \DateTimeImmutable('2019-02-02 10:00:00'));

        (new PurgePolicyAcknowledgementsHandler())->handle([], $this->context(withRental: false, withSource: false));

        $this->assertSame(0, $this->rows('privacy_policy_acknowledgements'));
        $this->assertSame(2, $this->rows('privacy_policy_versions'));
    }

    /**
     * The version in force is kept however old, even when it is not the one
     * archived last — an earlier text came back into force (review of
     * #1708). The pages record it (PrivacyPolicyService::IN_FORCE_SETTING).
     */
    public function testTheDailyTaskKeepsTheVersionInForce(): void
    {
        $inForce = $this->archive('<p>Revenue en vigueur</p>', '2019-01-01 00:00:00');
        $forgotten = $this->archive('<p>Oubliée</p>', '2019-02-01 00:00:00');
        $this->archive('<p>Archivée en dernier</p>', '2019-03-01 00:00:00');
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(PrivacyPolicyService::IN_FORCE_SETTING, '', 'text', 'x', 'x', null, '^[0-9a-f]{12}$', null, false);
        $settings->setInternal(PrivacyPolicyService::IN_FORCE_SETTING, $inForce);

        (new PurgePolicyAcknowledgementsHandler())->handle([], $this->context(withRental: false, settings: $settings));

        $versions = new PrivacyPolicyVersionRepository($this->pdo);
        $this->assertNotNull($versions->find($inForce));
        $this->assertNull($versions->find($forgotten));
        $this->assertSame(2, $this->rows('privacy_policy_versions'));
    }

    // ── Fixtures ───────────────────────────────────────────────────────

    private function service(
        ?PrivacyPolicyVersionRepository $versions = null,
        ?EditableContentService $editable = null
    ): PrivacyPolicyService {
        $settings = $this->createStub(SettingService::class);
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn(self::NOTICE);

        return new PrivacyPolicyService(
            $settings,
            $editable ?? new EditableContentService(new EditableContentRepository($this->pdo)),
            $content,
            $versions ?? new PrivacyPolicyVersionRepository($this->pdo),
            $this->acknowledgements(),
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function acknowledgements(): PolicyAcknowledgementRepository
    {
        return new PolicyAcknowledgementRepository($this->pdo, $this->encryption);
    }

    private function archive(string $html, string $at, ?int $author = null): string
    {
        $version = PrivacyPolicyVersion::of($html, new \DateTimeImmutable($at, AppClock::zone()), $author);
        $this->assertTrue((new PrivacyPolicyVersionRepository($this->pdo))->insert($version));

        return $version->version;
    }

    private function context(bool $withRental, bool $withSource = true, ?SettingService $settings = null): TaskContext
    {
        $entries = $withRental
            ? [new ModulePrivacyEntry('rental', 'Location', true, null, RentalPersonalDataProvider::class)]
            : [];

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $settings ?? new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            privacySource: $withSource ? new class ($entries) implements ModulePrivacySource {
                /** @param list<ModulePrivacyEntry> $entries */
                public function __construct(private readonly array $entries)
                {
                }

                public function modulePrivacyEntries(): array
                {
                    return $this->entries;
                }
            } : null
        );
    }

    private function account(string $email): int
    {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
            $this->encryption->encrypt($normalized, 'user_accounts.email'),
            $this->encryption->blindIndex($normalized, 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function scoutYear(string $label, bool $current): int
    {
        $start = substr($label, 0, 4);
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, ?)')
            ->execute([$label, "{$start}-09-01", ((int) $start + 1) . '-08-31', $current ? 1 : 0]);

        return (int) $this->pdo->lastInsertId();
    }

    /** A member with one year, under $email or none; returns the member's id. */
    private function memberYear(int $yearId, ?string $email): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['DESK-' . bin2hex(random_bytes(4))]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $yearId,
            $this->encryption->encrypt('Léa', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $email === null ? null : $this->encryption->encrypt($email, 'member_years.email'),
            $email === null ? null : $this->encryption->blindIndex($email, 'email'),
        ]);

        return $memberId;
    }

    private function memberEmail(int $memberId, string $email, string $status): void
    {
        $this->pdo->prepare(
            'INSERT INTO member_emails (member_id, email_encrypted, email_blind_index, status) VALUES (?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->encryption->encrypt($email, 'member_emails.email'),
            $this->encryption->blindIndex($email, 'email'),
            $status,
        ]);
    }

    /** A magic link carrying $version, expiring at $expires (relative), collected or not. */
    private function magicLink(string $version, string $expires, bool $collected): void
    {
        $now = new \DateTimeImmutable();
        $this->pdo->prepare(
            'INSERT INTO magic_links (email_blind_index, token_hash, expires_at, used, confirmed_at, collected_at,
                created_at, policy_version) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            str_repeat('c', 64),
            bin2hex(random_bytes(16)),
            $now->modify($expires)->format('Y-m-d H:i:s'),
            $collected ? 1 : 0,
            $collected ? $now->format('Y-m-d H:i:s') : null,
            $collected ? $now->format('Y-m-d H:i:s') : null,
            $now->format('Y-m-d H:i:s'),
            $version,
        ]);
    }

    private function booking(string $version): void
    {
        $this->pdo->exec("INSERT INTO rental_assets (asset_type, name, slug) VALUES ('local', 'Local', 'local')");
        $asset = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO rental_bookings (asset_id, reference, arrival_date, departure_date, status,
                renter_name_encrypted, renter_email_encrypted, renter_email_blind_index, tracking_token_encrypted,
                privacy_version)
             VALUES (?, 'LOC-1', '2027-07-10', '2027-07-20', 'pending', ?, ?, ?, 'x', ?)"
        )->execute([
            $asset,
            $this->encryption->encrypt('Renter', 'rental_bookings.renter_name'),
            $this->encryption->encrypt('renter@example.org', 'rental_bookings.renter_email'),
            $this->encryption->blindIndex('renter@example.org', 'rental_renter_email'),
            $version,
        ]);
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    private function countWhere(string $table, string $where): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$where}")->fetchColumn();
    }

    private function journalLines(string $type): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $statement->execute([$type]);

        return (int) $statement->fetchColumn();
    }

    private function secondConnection(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        return self::productionEngineConnection($database)->getPdo();
    }
}
