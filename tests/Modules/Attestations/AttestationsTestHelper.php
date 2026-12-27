<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations;

use Core\Security\EncryptionService;

/**
 * Fixtures for the attestations module.
 *
 * The SQLite mirror of `modules/attestations/schema.sql` — same precedent
 * as Tests\Modules\Leadership\LeadershipTestHelper. Keep the two in step:
 * the real schema is MySQL, this copy is what the repository tests run
 * against.
 */
final class AttestationsTestHelper
{
    public static function createTables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE attestation_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scout_year_id INTEGER NOT NULL,
            category TEXT NOT NULL,
            label TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'draft\',
            page_count INTEGER NOT NULL DEFAULT 0,
            pages_per_document INTEGER NOT NULL DEFAULT 0,
            document_count INTEGER NOT NULL DEFAULT 0,
            discarded_count INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            published_at TEXT NULL,
            distribution_started_at TEXT NULL,
            notified_at TEXT NULL,
            only_animes_ticked INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NULL,
            FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
            FOREIGN KEY (created_by) REFERENCES user_accounts(id)
        )');

        $pdo->exec('CREATE TABLE attestation_batch_lines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id INTEGER NOT NULL,
            position INTEGER NOT NULL,
            first_page INTEGER NOT NULL,
            last_page INTEGER NOT NULL,
            read_name_encrypted BLOB NULL,
            member_id INTEGER NULL,
            state TEXT NOT NULL,
            file_id INTEGER NOT NULL,
            is_selected INTEGER NOT NULL DEFAULT 1,
            check_reason TEXT NULL,
            check_page INTEGER NULL,
            section_code TEXT NULL,
            several_sections INTEGER NOT NULL DEFAULT 0,
            member_document_id INTEGER NULL,
            delivery_state TEXT NOT NULL DEFAULT \'pending\',
            sent_at TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(batch_id, position),
            FOREIGN KEY (batch_id) REFERENCES attestation_batches(id),
            FOREIGN KEY (member_id) REFERENCES members(id),
            FOREIGN KEY (file_id) REFERENCES files(id)
        )');

        $pdo->exec('CREATE TABLE attestation_line_candidates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            line_id INTEGER NOT NULL,
            member_id INTEGER NOT NULL,
            UNIQUE(line_id, member_id),
            FOREIGN KEY (line_id) REFERENCES attestation_batch_lines(id),
            FOREIGN KEY (member_id) REFERENCES members(id)
        )');
    }

    /** The two 32-byte keys every test in this tree encrypts with. */
    public static function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    /**
     * Defaults to the year the application is actually in. It used to
     * default to '2025-2026', which was the current year when it was
     * written and last year from 1 September 2026 — see
     * Tests\DatabaseTestHelper::scoutYear().
     */
    public static function createScoutYear(\PDO $pdo, ?string $label = null): int
    {
        $label ??= \Tests\DatabaseTestHelper::scoutYear()[0];
        $stmt = $pdo->prepare(
            'INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$label, substr($label, 0, 4) . '-09-01', substr($label, 5, 4) . '-08-31']);

        return (int) $pdo->lastInsertId();
    }

    /**
     * One member with one year row carrying the encrypted name — the only
     * two tables the name directory reads.
     *
     * @return int the persistent members.id
     */
    public static function createMember(
        \PDO $pdo,
        int $scoutYearId,
        string $firstName,
        string $lastName,
        ?string $deskId = null
    ): int {
        $stmt = $pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute([$deskId ?? ('D' . bin2hex(random_bytes(4)))]);
        $memberId = (int) $pdo->lastInsertId();

        self::addMemberYear($pdo, $memberId, $scoutYearId, $firstName, $lastName);

        return $memberId;
    }

    /** A second (or third) season for a member who already exists. */
    public static function addMemberYear(
        \PDO $pdo,
        int $memberId,
        int $scoutYearId,
        string $firstName,
        string $lastName
    ): int {
        $encryption = self::encryption();

        $stmt = $pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt($firstName, 'member_years.first_name'),
            $encryption->encrypt($lastName, 'member_years.last_name'),
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * A Desk function, and the member-year row that carries it as its main
     * one — what the verification screen's filter groups by.
     */
    public static function createFunction(
        \PDO $pdo,
        string $deskCode,
        string $label,
        string $role = 'identified',
        bool $confirmed = true
    ): int {
        $stmt = $pdo->prepare('INSERT INTO functions (desk_code, label, role, confirmed) VALUES (?, ?, ?, ?)');
        $stmt->execute([$deskCode, $label, $role, $confirmed ? 1 : 0]);

        return (int) $pdo->lastInsertId();
    }

    public static function attachMainFunction(\PDO $pdo, int $memberYearId, int $functionId): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, start_date, is_main_function)
             VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, '2025-09-01']);
    }

    /**
     * A member who holds a main function — the ordinary shape a Desk
     * import produces, and the one the function filter needs.
     *
     * @return int the persistent members.id
     */
    public static function createMemberWithFunction(
        \PDO $pdo,
        int $scoutYearId,
        string $firstName,
        string $lastName,
        int $functionId
    ): int {
        $stmt = $pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute(['D' . bin2hex(random_bytes(4))]);
        $memberId = (int) $pdo->lastInsertId();

        $memberYearId = self::addMemberYear($pdo, $memberId, $scoutYearId, $firstName, $lastName);
        self::attachMainFunction($pdo, $memberYearId, $functionId);

        return $memberId;
    }

    /** A section as a Desk import creates it: a code, and perhaps a name. */
    public static function createSection(\PDO $pdo, string $deskCode, ?string $name = null): int
    {
        $pdo->prepare('INSERT INTO age_branches (desk_code, label) VALUES (?, ?)')
            ->execute(['B-' . $deskCode, 'Branche']);
        $pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)')
            ->execute([(int) $pdo->lastInsertId(), $deskCode, $name]);

        return (int) $pdo->lastInsertId();
    }

    /** One function held in a year: in a section or not, main or not. */
    public static function attachFunction(
        \PDO $pdo,
        int $memberId,
        int $scoutYearId,
        int $functionId,
        ?int $sectionId = null,
        bool $main = false
    ): void {
        $stmt = $pdo->prepare('SELECT id FROM member_years WHERE member_id = ? AND scout_year_id = ?');
        $stmt->execute([$memberId, $scoutYearId]);
        $pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function)
             VALUES (?, ?, ?, ?)'
        )->execute([(int) $stmt->fetchColumn(), $functionId, $sectionId, $main ? 1 : 0]);
    }

    public static function functionResolver(\PDO $pdo): \Modules\Attestations\Service\LineFunctionResolver
    {
        return new \Modules\Attestations\Service\LineFunctionResolver(
            new \Modules\Attestations\Repository\MemberFunctionRepository(
                \Core\Database\Connection::withPdo($pdo)
            )
        );
    }

    /**
     * A throwaway storage root, with the temp directory the deposit
     * controller writes its plaintext window into. The caller removes it.
     */
    public static function createStorageRoot(): string
    {
        $root = sys_get_temp_dir() . '/attestations_storage_' . bin2hex(random_bytes(6));
        mkdir($root . '/temp', 0755, true);

        return $root;
    }

    public static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($path);
    }

    /** The committed golden fixture: five certificates of two pages. */
    public static function goldenFixturePath(): string
    {
        return dirname(__DIR__, 2) . '/fixtures/pdf/attestations_batch_sample.pdf';
    }

    /**
     * A throwaway PDF written to the system temp directory, for the cases
     * the golden fixture deliberately does not cover (an odd page count, a
     * file that is not a PDF at all). The caller unlinks it.
     *
     * @param list<list<string>|null> $pages null for a damaged page (AttestationsPdfBuilder::build())
     */
    public static function writeTemporaryPdf(array $pages): string
    {
        $path = sys_get_temp_dir() . '/attestations_test_' . bin2hex(random_bytes(6)) . '.pdf';
        file_put_contents($path, AttestationsPdfBuilder::build($pages));

        return $path;
    }
}
