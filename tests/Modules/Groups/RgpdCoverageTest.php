<?php

declare(strict_types=1);

namespace Tests\Modules\Groups;

use Core\Config\SettingService;
use Core\Module\ModuleManager;
use Core\View\RgpdContentService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Privacy\BuildsPrivacyOrchestrator;

/**
 * This module processes free text written by members, their photos, and
 * reports — none of which the unit controls the content of. Its privacy
 * documentation (`modules/groups/PRIVACY.md`, moved there from the former
 * default page at IT-05 of the RGPD chantier) has to describe it, and the
 * notice has to give the duration of its messages.
 *
 * These assertions exist because the two are easy to forget: adding a
 * module is a code change, and updating a French legal document is not
 * the same reflex. The assertions on the former generation prompt's
 * rules for this module went with those rules (#616).
 */
class RgpdCoverageTest extends TestCase
{
    use BuildsPrivacyOrchestrator;

    public function testTheDocumentationDescribesTheModule(): void
    {
        $this->assertStringContainsString('Module Discussions', self::documentation());
    }

    /**
     * The specifics a unit's DPO actually needs, not just the heading.
     */
    public function testTheDocumentationCoversWhatIsProcessedAndWhoSeesIt(): void
    {
        $content = self::documentation();

        // Free text written by members, which the unit does not control.
        $this->assertStringContainsString('rédigé librement par les membres', $content);
        // Private by construction.
        $this->assertStringContainsString('privé et invisible aux non-membres', $content);
        // A report is never revealed.
        $this->assertStringContainsString('signalement n\'est jamais révélé', $content);
        // Hiding is the maximum automatic consequence.
        $this->assertStringContainsString('Le masquage est la seule conséquence automatique', $content);
    }

    public function testTheDocumentationStatesTheThreeRetentionDurations(): void
    {
        $content = self::documentation();

        foreach (['archivé', 'supprimé définitivement', 'supprimé intégralement', 'épinglé'] as $needle) {
            $this->assertStringContainsString($needle, $content, "retention wording missing: {$needle}");
        }
        // One state, « archivé », and one starting point for the purge
        // whatever archived the group (#1350): « clôturé » described a
        // second state that no longer exists.
        $this->assertStringContainsString("après la date de son archivage", $content);
        $this->assertStringContainsString("année scoute terminée", $content);
        $this->assertDoesNotMatchRegularExpression('/groupe[^.<]{0,40}cl[ôo]tur/iu', $content);

        // Named in the retention section too, not only in the module's
        // own section — that section is where a reader looks first.
        $this->assertStringContainsString('**Discussions** : trois durées distinctes', $content);
    }

    /**
     * The notice itself gives the messages' duration while the module is
     * active — read from the module's declaration, not written twice.
     */
    public function testTheNoticeGivesTheMessagesDurationWhileTheModuleIsActive(): void
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturn('');
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn(['groups']);

        $notice = (new RgpdContentService($moduleManager, $settings, self::privacyOrchestrator($settings, ['groups'])))
            ->getDefaultContent();

        $this->assertStringContainsString('Messages des groupes de discussion', $notice);
        $this->assertStringContainsString('supprimé 24 mois après sa dernière activité', $notice);
    }

    private static function documentation(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/modules/groups/PRIVACY.md');
    }
}
