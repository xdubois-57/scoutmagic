<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Support\Privacy;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacyOrchestrator;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;

/**
 * A real PrivacyOrchestrator over the modules on disk, without a database —
 * for the tests of what the privacy notice says (chantier RGPD, IT-05).
 *
 * Built the only way the code may build one: through a TaskContext
 * (Tests\Architecture\PrivacyContractIsKeptTest). Reading the declarations
 * needs no database; the settings that carry the durations are whatever
 * SettingService the test hands in.
 *
 * Meant for a PHPUnit TestCase, whose static createStub() it uses.
 */
trait BuildsPrivacyOrchestrator
{
    /**
     * @param list<string> $enabledModuleIds the modules to treat as active
     */
    protected static function privacyOrchestrator(SettingService $settings, array $enabledModuleIds): PrivacyOrchestrator
    {
        $context = new TaskContext(
            self::createStub(Connection::class),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            self::createStub(MailService::class),
            self::createStub(JournalService::class),
            $settings,
            self::createStub(UserAccountRepository::class),
            sys_get_temp_dir(),
            null,
            null,
            null,
            self::modulesOnDisk($enabledModuleIds)
        );

        return $context->privacy();
    }

    /**
     * @return list<string> every module present in modules/
     */
    protected static function everyModuleId(): array
    {
        $ids = [];
        foreach (glob(dirname(__DIR__, 3) . '/modules/*/module.json') ?: [] as $manifest) {
            $ids[] = basename(dirname($manifest));
        }

        return $ids;
    }

    /**
     * @param list<string> $enabledModuleIds
     */
    private static function modulesOnDisk(array $enabledModuleIds): ModulePrivacySource
    {
        $entries = [];
        foreach (glob(dirname(__DIR__, 3) . '/modules/*/module.json') ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);
            if (!is_array($manifest)) {
                continue;
            }
            $id = basename(dirname($file));
            $privacy = is_array($manifest['privacy'] ?? null) ? $manifest['privacy'] : [];
            $entries[] = new ModulePrivacyEntry(
                $id,
                is_string($manifest['name'] ?? null) ? $manifest['name'] : $id,
                in_array($id, $enabledModuleIds, true),
                is_string($privacy['declarations'] ?? null) ? $privacy['declarations'] : null,
                is_string($privacy['data_provider'] ?? null) ? $privacy['data_provider'] : null
            );
        }

        return new class ($entries) implements ModulePrivacySource {
            /**
             * @param list<ModulePrivacyEntry> $entries
             */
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
