<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Config\SettingService;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\TestCase;

/**
 * The point carried over from the review of IT-06 (chantier RGPD #1672):
 * `source()` read `rgpd_generation_mode`, then the stored text, and a
 * reader between two saves could pair a mode with a text from another
 * instant and archive a text that was never in force.
 *
 * Since IT-07 the text in force is decided by ONE read of ONE row — the
 * unit's text if present and not empty, the living notice otherwise — and
 * every change is one write or one transaction. What is pinned here:
 *
 * - no code path reads a mode setting: the key is spelled as a string
 *   nowhere in the application but in the one-time retirement of
 *   public/index.php;
 * - reading the text in force reads one row once and no setting at all;
 * - saving is one transaction holding the text and its version together.
 */
final class PrivacyPolicySingleReadTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testNoCodePathReadsAModeSetting(): void
    {
        $naming = [];
        foreach (['core', 'modules', 'public'] as $tree) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT . '/' . $tree, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !in_array($file->getExtension(), ['php', 'twig', 'js'], true)) {
                    continue;
                }
                // A quoted key is code that can read it; a docblock telling
                // its history in backticks is not.
                if (preg_match('/[\'"]rgpd_generation_mode[\'"]/', (string) file_get_contents($file->getPathname())) === 1) {
                    $naming[] = substr($file->getPathname(), strlen(self::ROOT) + 1);
                }
            }
        }

        $this->assertSame(['public/index.php'], $naming);

        // And there, only inside the one-time retirement: the marker, the
        // read of the old value handed to the move, and the prune.
        $index = (string) file_get_contents(self::ROOT . '/public/index.php');
        $start = strpos($index, "if (\$settingService->get('rgpd_generation_mode_retired') !== '1') {");
        $this->assertNotFalse($start, 'The retirement block has moved.');
        $end = strpos($index, "\n}\n", $start);
        $this->assertNotFalse($end);
        $outside = substr($index, 0, $start) . substr($index, $end);
        $this->assertDoesNotMatchRegularExpression('/[\'"]rgpd_generation_mode/', $outside);
    }

    public function testTheTextInForceIsOneReadOfOneRowAndNoSetting(): void
    {
        $settings = $this->createMock(SettingService::class);
        $settings->expects($this->never())->method('get');
        $rows = $this->createMock(EditableContentRepository::class);
        $rows->expects($this->once())->method('findByKey')->with(PrivacyPolicyService::STORED_TEXT_KEY)->willReturn([
            'content_key' => PrivacyPolicyService::STORED_TEXT_KEY,
            'content_type' => 'rich_text',
            'content_value' => '<p>Texte de l\'unité</p>',
            'module_id' => null,
            'text_page_id' => null,
            'modified_at' => '2026-01-01 10:00:00',
            'modified_by' => 4,
        ]);

        $policy = $this->policy($settings, new EditableContentService($rows));

        $this->assertSame(['html' => '<p>Texte de l\'unité</p>', 'unitText' => true], $policy->currentText());
    }

    public function testAnAbsentOrEmptyTextIsTheLivingNoticeFromThatSameRead(): void
    {
        $settings = $this->createMock(SettingService::class);
        $settings->expects($this->never())->method('get');
        $rows = $this->createMock(EditableContentRepository::class);
        $rows->expects($this->once())->method('findByKey')->willReturn(null);

        $this->assertSame(
            ['html' => '<h2>Notice</h2>', 'unitText' => false],
            $this->policy($settings, new EditableContentService($rows))->currentText()
        );
    }

    /**
     * The author archived with a text is the one of the same row as the
     * text: no second read can pair a text with someone else's name.
     */
    public function testTheAuthorOfAnArchivedTextComesFromTheSameRead(): void
    {
        $settings = $this->createStub(SettingService::class);
        $rows = $this->createMock(EditableContentRepository::class);
        $rows->expects($this->once())->method('findByKey')->willReturn([
            'content_key' => PrivacyPolicyService::STORED_TEXT_KEY,
            'content_type' => 'rich_text',
            'content_value' => '<p>Texte</p>',
            'module_id' => null,
            'text_page_id' => null,
            'modified_at' => '2026-01-01 10:00:00',
            'modified_by' => 4,
        ]);
        $inserted = [];
        $versions = $this->createStub(PrivacyPolicyVersionRepository::class);
        $versions->method('insert')->willReturnCallback(static function (PrivacyPolicyVersion $version) use (&$inserted): bool {
            $inserted[] = $version;

            return true;
        });

        $current = $this->policy($settings, new EditableContentService($rows), $versions)->current();

        $this->assertSame(4, $current->createdByUserAccountId);
        $this->assertCount(1, $inserted);
    }

    /**
     * Saving is ONE transaction: the text and its version are written inside
     * it, so no reader ever meets one without the other.
     */
    public function testSavingWritesTheTextAndItsVersionInsideOneTransaction(): void
    {
        $events = [];
        $settings = $this->createStub(SettingService::class);
        $settings->method('transactionally')->willReturnCallback(static function (callable $writes) use (&$events): mixed {
            $events[] = 'begin';
            $result = $writes();
            $events[] = 'commit';

            return $result;
        });
        $editable = $this->createStub(EditableContentService::class);
        $editable->method('set')->willReturnCallback(static function (string $key, string $value) use (&$events): string {
            $events[] = 'text ' . $key;

            return $value;
        });
        $versions = $this->createStub(PrivacyPolicyVersionRepository::class);
        $versions->method('insert')->willReturnCallback(static function () use (&$events): bool {
            $events[] = 'version';

            return true;
        });

        AuthSession::login(1, 'super@example.org', 'superadmin');
        $this->policy($settings, $editable, $versions)->saveUnitText('<p>Texte</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);

        $this->assertSame(['begin', 'text ' . PrivacyPolicyService::STORED_TEXT_KEY, 'version', 'commit'], $events);
    }

    private function policy(
        SettingService $settings,
        EditableContentService $editable,
        ?PrivacyPolicyVersionRepository $versions = null
    ): PrivacyPolicyService {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');

        return new PrivacyPolicyService(
            $settings,
            $editable,
            $content,
            $versions ?? $this->createStub(PrivacyPolicyVersionRepository::class),
            $this->createStub(PolicyAcknowledgementRepository::class)
        );
    }
}
