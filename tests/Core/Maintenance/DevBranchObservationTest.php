<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Maintenance\DevBranchObservation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1869 review: an observation only counts for the repository and
 * branch it was read from.
 */
#[Group('database')]
final class DevBranchObservationTest extends TestCase
{
    private SettingService $settings;

    protected function setUp(): void
    {
        $this->settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        foreach (['update_dev_checked_at', 'update_dev_latest_version', 'update_dev_checked_source'] as $key) {
            $this->settings->register($key, '', 'text', $key, $key);
        }
        $this->settings->register('update_github_owner', 'Owner', 'text', 'L', 'D');
        $this->settings->register('update_github_repo', 'Repo', 'text', 'L', 'D');
        $this->settings->register('dev_update_branch', 'main', 'text', 'L', 'D');
    }

    public function testAnObservationOfTheTrackedSourceIsRead(): void
    {
        DevBranchObservation::record($this->settings, 'dev-a1b2c3d', 'owner/repo@main');
        $this->settings->clearCache();

        $seen = DevBranchObservation::read($this->settings);

        $this->assertSame('dev-a1b2c3d', $seen['latest']);
        $this->assertNotSame('', $seen['checked_at']);
    }

    public function testAnObservationOfAnotherBranchOrRepositoryIsNoCheck(): void
    {
        DevBranchObservation::record($this->settings, 'dev-a1b2c3d', 'owner/repo@next');
        $this->settings->clearCache();
        $this->assertSame(['checked_at' => '', 'latest' => ''], DevBranchObservation::read($this->settings));

        DevBranchObservation::record($this->settings, 'dev-a1b2c3d', 'someone/fork@main');
        $this->settings->clearCache();
        $this->assertSame(['checked_at' => '', 'latest' => ''], DevBranchObservation::read($this->settings));
    }

    public function testAnObservationWrittenBeforeTheSourceWasStoredIsNoCheck(): void
    {
        $this->settings->setManyInternal([
            'update_dev_checked_at' => '2026-12-01 10:00:00',
            'update_dev_latest_version' => 'dev-a',
        ]);
        $this->settings->clearCache();

        $this->assertSame(['checked_at' => '', 'latest' => ''], DevBranchObservation::read($this->settings));
    }
}
