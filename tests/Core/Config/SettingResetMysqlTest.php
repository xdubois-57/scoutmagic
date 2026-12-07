<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Maintenance\Remote\RemoteBackupDestination;
use Core\Maintenance\Task\ResetSettingsHandler;
use Core\Module\ModuleManifest;
use Core\Privacy\Policy\GenerationModeRetirement;
use Core\Privacy\Review\PrivacyReviewService;
use Core\View\RgpdContentService;
use Core\View\RgpdGenerationRunner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * « Paramètres par défaut » on the real manifests and the real `settings`
 * table: the configuration a page of its own writes — registered
 * `editable` false because Réglages does not show it — goes back to its
 * default like the rest; only the core keys of
 * ResetSettingsHandler::KEPT_ON_RESET keep their value.
 */
#[Group('database')]
final class SettingResetMysqlTest extends TestCase
{
    use UsesProductionEngine;

    /**
     * Configuration written by a dedicated screen, by module — never on
     * Réglages, so `editable` false in its manifest.
     */
    private const MODULE_CONFIGURATION = [
        'registration' => [
            'registration_auto_accept',
            'registration_auto_accept_from',
            'registration_decision_email_auto_send',
            'registration_decision_email_delay_hours',
            'registration_email_cc_enabled',
            'registration_email_cc_address',
            'registration_priority_order',
        ],
        'fees' => ['fees_guest_from', 'fees_guest_until', 'fees_scale_year'],
        'mass_mail' => ['merge_retention_months'],
        'social' => ['social_card_blur_ratio'],
        'test_tools' => [
            'mail_capture_armed',
            'mail_capture_deliver_magic_links',
            'simulated_telephony_armed',
            'simulated_telephony_forwarding',
        ],
    ];

    private SettingRepository $repository;

    private SettingService $settings;

    protected function setUp(): void
    {
        $this->repository = new SettingRepository($this->productionEngine());
        $this->settings = new SettingService($this->repository);
    }

    public function testTheKeptKeysAreExactlyTheOnesWhoseResetWouldBreakSomething(): void
    {
        $this->assertSame(
            [
                PrivacyReviewService::CONFIRMED_YEAR_SETTING,
                PrivacyReviewService::CONFIRMED_AT_SETTING,
                PrivacyReviewService::CONFIRMED_BY_SETTING,
                PrivacyReviewService::CHANGES_SETTING,
                GenerationModeRetirement::DONE_SETTING,
            ],
            ResetSettingsHandler::KEPT_ON_RESET,
            'A key kept on reset is named in KEPT_ON_RESET with what its reset would break; in doubt it is reset.'
        );
        $this->assertStringContainsString(
            "\$settingService->get('" . GenerationModeRetirement::DONE_SETTING . "') !== '1'",
            (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php'),
            'The marker kept on reset is the one the retirement block reads.'
        );
    }

    public function testTheConfigurationOfDedicatedScreensGoesBackToItsDefault(): void
    {
        $defaults = [];
        foreach (self::MODULE_CONFIGURATION as $moduleId => $keys) {
            $manifest = ModuleManifest::fromFile(dirname(__DIR__, 3) . "/modules/{$moduleId}/module.json");
            $declared = [];
            foreach ($manifest->settings as $setting) {
                $declared[$setting['key']] = $setting;
            }
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $declared, "{$moduleId} no longer declares {$key}.");
                $this->assertFalse($declared[$key]['editable'], "{$moduleId}/{$key} is not written by a screen of its own any more.");
                $this->settings->register(
                    $key,
                    $declared[$key]['default_value'],
                    $declared[$key]['type'],
                    $declared[$key]['label'],
                    $declared[$key]['description'],
                    $moduleId,
                    null,
                    null,
                    false
                );
                $this->repository->updateValue($moduleId, $key, 'configured');
                $defaults["{$moduleId}/{$key}"] = $declared[$key]['default_value'];
            }
        }
        RemoteBackupDestination::register($this->settings);
        $this->settings->register(RgpdContentService::DPO_SETTING, '', 'textarea', 'L', 'D', null, null, null, false);
        $this->settings->register(RgpdGenerationRunner::PROMPT_SETTING_KEY, '', 'textarea', 'L', 'D', null, null, null, false);
        foreach ([RemoteBackupDestination::LOCATION_SETTING, RgpdContentService::DPO_SETTING, RgpdGenerationRunner::PROMPT_SETTING_KEY] as $key) {
            $this->repository->updateValue(null, $key, 'configured');
            $defaults["core/{$key}"] = '';
        }

        $this->repository->resetAllToDefaults(ResetSettingsHandler::KEPT_ON_RESET);

        foreach ($defaults as $where => $default) {
            [$moduleId, $key] = explode('/', $where, 2);
            $this->assertSame(
                $default,
                $this->valueOf($moduleId === 'core' ? null : $moduleId, $key),
                "{$where} is configuration: a reset puts it back to its default."
            );
        }
    }

    public function testTheKeptKeysKeepTheirValue(): void
    {
        PrivacyReviewService::registerSettings($this->settings);
        $this->settings->register(GenerationModeRetirement::DONE_SETTING, '0', 'boolean', 'L', 'D', null, null, null, false);
        $values = [];
        foreach (ResetSettingsHandler::KEPT_ON_RESET as $index => $key) {
            $values[$key] = (string) ($index + 1);
            $this->repository->updateValue(null, $key, $values[$key]);
        }

        $this->repository->resetAllToDefaults(ResetSettingsHandler::KEPT_ON_RESET);

        foreach ($values as $key => $value) {
            $this->assertSame($value, $this->valueOf(null, $key), "{$key} is kept on reset.");
        }
    }

    private function valueOf(?string $moduleId, string $key): mixed
    {
        return $this->repository->findByModuleAndKey($moduleId, $key)['setting_value'] ?? null;
    }
}
