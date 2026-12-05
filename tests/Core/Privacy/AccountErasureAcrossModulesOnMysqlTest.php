<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacyOrchestrator;
use Core\Privacy\PrivacyProviderRegistry;
use Core\Privacy\PrivacySubject;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * An account that wrote in every module can be erased, end to end, on the
 * production engine (chantier #1672, IT-03).
 *
 * Before IT-03 it could not: `news_articles.created_by` and
 * `gallery_albums.created_by` were NOT NULL keys without cascade, so the
 * core's `DELETE FROM user_accounts` failed on the first author of an
 * article or an album. The providers are read from the manifests on disk
 * and built by the registry, as the engine will (IT-04): every one answers
 * without failing, each erases what its preview said, the core's last, and
 * the account is gone while the unit's content stays.
 */
#[Group('database')]
final class AccountErasureAcrossModulesOnMysqlTest extends ModulePrivacyTestCase
{
    public function testAnAuthorInEveryModuleIsErasedAndTheUnitsContentStays(): void
    {
        $author = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $article = $this->insert("INSERT INTO news_articles (title, created_by) VALUES ('Camp d''été', ?)", [$author]);
        $album = $this->insert(
            "INSERT INTO gallery_albums (type, title, album_date, scout_year_id, created_by) VALUES ('local', 'Camp', '2026-10-10', ?, ?)",
            [$this->yearId, $author]
        );
        $this->insert("INSERT INTO calendar_calendars (name) VALUES ('Unité')", []);
        $event = $this->insert(
            "INSERT INTO calendar_events (calendar_id, title, start_date, created_by) VALUES (?, 'Réunion', '2026-10-10', ?)",
            [(int) $this->pdo->lastInsertId(), $author]
        );
        $board = $this->insert(
            "INSERT INTO retro_boards (title, board_date, token_encrypted, token_blind_index, created_by) VALUES ('Camp', '2026-10-10', 'x', ?, ?)",
            [str_repeat('d', 64), $author]
        );
        $this->insert(
            "INSERT INTO social_communications (title, body, created_by, created_at, updated_at) VALUES ('Souper', 'Texte', ?, NOW(), NOW())",
            [$author]
        );
        $document = $this->insert(
            "INSERT INTO documents (slug, title, file_id, created_by, updated_by) VALUES ('reglement', 'Règlement', ?, ?, ?)",
            [$this->file('documents/reglement.pdf'), $author, $author]
        );
        $this->insert("INSERT INTO carpools (address, outbound_date, created_by_user_account_id) VALUES ('Local', '2026-12-12', ?)", [$author]);
        $this->insert("INSERT INTO news_articles (title, created_by) VALUES ('Souper', ?)", [$other]);

        $subject = new PrivacySubject([], [$author], ['chef@example.org']);
        $registry = new PrivacyProviderRegistry(
            self::modulesOnDisk(),
            $this->context,
            null,
            new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption))
        );
        $report = (new PrivacyOrchestrator($registry, $this->context->settings))->erasurePreview($subject, self::erasureContext());
        $this->assertSame([], $report->failures, 'Every provider answers on the production engine.');
        $this->assertTrue($report->isComplete());

        // Keyed by the module id the registry checked, as the orchestrator
        // reads them. The core's last: its rows are what the modules' keys
        // point at.
        $providers = $registry->dataProviders();
        $this->assertArrayHasKey('core', $providers);
        $core = $providers['core'];
        unset($providers['core']);
        $this->pdo->beginTransaction();
        try {
            foreach ($providers + ['core' => $core] as $moduleId => $provider) {
                $preview = $report->previewOf((string) $moduleId);
                if ($preview !== null) {
                    $provider->erase($subject, ErasurePlan::approve((string) $moduleId, $preview), $report->context);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$author]));
        $this->assertSame(1, $this->countWhere('news_articles', 'id = ? AND created_by IS NULL', [$article]));
        $this->assertSame(1, $this->countWhere('gallery_albums', 'id = ? AND created_by IS NULL', [$album]));
        $this->assertSame(1, $this->countWhere('calendar_events', 'id = ? AND created_by IS NULL', [$event]));
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND created_by IS NULL', [$board]));
        $this->assertSame(1, $this->countWhere('documents', 'id = ? AND created_by IS NULL AND updated_by IS NULL', [$document]));
        $this->assertSame(0, $this->countWhere('social_communications', 'created_by = ?', [$author]));
        $this->assertSame(0, $this->countWhere('carpools', 'created_by_user_account_id = ?', [$author]));
        $this->assertSame(1, $this->countWhere('news_articles', 'created_by = ?', [$other]), 'Nobody else is touched.');
    }

    /** @param list<int|string> $parameters */
    private function insert(string $sql, array $parameters): int
    {
        $this->pdo->prepare($sql)->execute($parameters);

        return (int) $this->pdo->lastInsertId();
    }

    /** Every module's manifest on disk, enabled or not — as `ModuleManager` lists them. */
    private static function modulesOnDisk(): ModulePrivacySource
    {
        $entries = [];
        foreach (glob(dirname(__DIR__, 3) . '/modules/*/module.json') ?: [] as $path) {
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($manifest);
            $entries[] = new ModulePrivacyEntry(
                (string) $manifest['id'],
                (string) $manifest['name'],
                false,
                $manifest['privacy']['declarations'] ?? null,
                $manifest['privacy']['data_provider'] ?? null
            );
        }

        return new class ($entries) implements ModulePrivacySource {
            /** @param list<ModulePrivacyEntry> $entries */
            public function __construct(private readonly array $entries)
            {
            }

            public function modulePrivacyEntries(): array
            {
                return $this->entries;
            }
        };
    }
}
