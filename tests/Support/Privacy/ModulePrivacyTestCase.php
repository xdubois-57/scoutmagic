<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Support\Privacy;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * What every module's RGPD provider test (chantier #1672, IT-03) needs:
 * the real schema on the production engine, a `TaskContext` built the way
 * the registry builds providers from it — with NO module capability, so a
 * provider that leaned on another module's `Api\` or on its own module
 * being enabled would fail here — and the three checks the roadmap asks of
 * every module: the declaration is complete, one person's data comes back
 * and another's does not, the preview counts right.
 */
#[Group('database')]
abstract class ModulePrivacyTestCase extends TestCase
{
    use UsesProductionEngine;

    protected \PDO $pdo;

    protected EncryptionService $encryption;

    protected TaskContext $context;

    protected int $yearId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir()
        );
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2026-2027', '2026-09-01', '2027-08-31')"
        );
        $this->yearId = (int) $this->pdo->lastInsertId();
    }

    // ── The three checks ───────────────────────────────────────────────

    /**
     * Every declaration is built (its constructor validates it), its keys
     * are unique, the module answers under its manifest id, the manifest
     * names both classes, and every retention rule read from a setting
     * reads a setting the module's manifest declares.
     */
    protected function assertDeclarationsAreComplete(
        string $moduleId,
        ProcessingDeclarationProvider $declarations,
        PersonalDataProvider $provider
    ): void {
        $this->assertSame($moduleId, $declarations->moduleId());
        $this->assertSame($moduleId, $provider->moduleId());

        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . "/modules/{$moduleId}/module.json"),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($manifest);
        $this->assertSame($declarations::class, $manifest['privacy']['declarations'] ?? null);
        $this->assertSame($provider::class, $manifest['privacy']['data_provider'] ?? null);
        $settings = array_column($manifest['settings'] ?? [], 'key');

        $processings = $declarations->processingDeclarations();
        $this->assertNotEmpty($processings);
        $keys = array_map(static fn($declaration): string => $declaration->key, $processings);
        $this->assertSame(array_values(array_unique($keys)), $keys, 'Each processing has a key of its own.');
        foreach ($processings as $declaration) {
            $rule = $declaration->retention;
            if ($rule->settingKey !== null) {
                $this->assertContains(
                    $rule->settingKey,
                    $settings,
                    "{$declaration->key}: the duration is read from a setting the module declares."
                );
            }
            $this->assertStringNotContainsString(RetentionRule::DURATION_PLACEHOLDER, $rule->describe());
        }

        $document = $declarations->privacyDocument();
        if ($document !== null) {
            $this->assertFileExists(dirname(__DIR__, 3) . '/' . $document);
        }
    }

    // ── Reading what came back ─────────────────────────────────────────

    protected static function erasureContext(): ErasureContext
    {
        return new ErasureContext(ErasureOrigin::Request, new \DateTimeImmutable('2026-12-02 10:00:00'));
    }

    protected static function previewLine(ErasurePreview $preview, string $key): ErasurePreviewLine
    {
        foreach ($preview->lines as $line) {
            if ($line->key === $key) {
                return $line;
            }
        }
        self::fail("No preview line {$key}.");
    }

    protected static function lineCount(ErasurePreview $preview, string $key): ?int
    {
        return self::previewLine($preview, $key)->count;
    }

    /** @return array<string, int|null> key => count, for the lines of $action */
    protected static function counts(ErasurePreview $preview, ErasureAction $action): array
    {
        $counts = [];
        foreach ($preview->lines as $line) {
            if ($line->action === $action) {
                $counts[$line->key] = $line->count;
            }
        }

        return $counts;
    }

    protected static function block(PersonalDataExport $export, string $title): PersonalDataBlock
    {
        foreach ($export->blocks as $block) {
            if ($block->title === $title) {
                return $block;
            }
        }
        self::fail("No export block « {$title} ».");
    }

    /**
     * Erase with every line of the preview approved, inside a transaction
     * the test commits — under $context when the test gives one (the
     * references other modules delete), the default one otherwise.
     */
    protected function eraseAsPreviewed(
        PersonalDataProvider $provider,
        \Core\Privacy\PrivacySubject $subject,
        ?ErasureContext $context = null
    ): \Core\Privacy\ErasureResult {
        $context ??= self::erasureContext();
        $preview = $provider->erasurePreview($subject, $context);
        $this->pdo->beginTransaction();
        try {
            $result = $provider->erase($subject, ErasurePlan::approve($provider->moduleId(), $preview), $context);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $result;
    }

    // ── Fixtures ───────────────────────────────────────────────────────

    /** A member with one year in the current scout year; their id. */
    protected function member(string $deskId, string $lastName = 'Dupont', string $firstName = 'Léa'): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->yearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt($lastName, 'member_years.last_name'),
        ]);

        return $memberId;
    }

    /** The id of $memberId's year row. */
    protected function memberYear(int $memberId): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM member_years WHERE member_id = ? ORDER BY id LIMIT 1');
        $statement->execute([$memberId]);

        return (int) $statement->fetchColumn();
    }

    /** Record $absorbed as merged into $kept, the way the merge leaves it. */
    protected function merge(int $absorbed, int $kept): void
    {
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ?, merged_at = NOW() WHERE id = ?')
            ->execute([$kept, $absorbed]);
    }

    protected function account(string $email): int
    {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
            $this->encryption->encrypt($normalized, 'user_accounts.email'),
            $this->encryption->blindIndex($normalized, 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    protected function section(string $name = 'Louveteaux'): int
    {
        $code = 'T' . bin2hex(random_bytes(4));
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label) VALUES (?, ?)')->execute([$code, $name]);
        $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)')
            ->execute([(int) $this->pdo->lastInsertId(), $code, $name]);

        return (int) $this->pdo->lastInsertId();
    }

    protected function file(string $relativePath, ?int $ownerMemberId = null, bool $encrypted = true): int
    {
        $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, owner_member_id, encrypted)
             VALUES (?, 'x.pdf', 'application/pdf', 10, ?, ?)"
        )->execute([$relativePath, $ownerMemberId, $encrypted ? 1 : 0]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<int|string|null> $parameters */
    protected function countWhere(string $table, string $where, array $parameters = []): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}");
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<string> $tables
     * @return array<string, int>
     */
    protected function tableCounts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }

        return $counts;
    }
}
