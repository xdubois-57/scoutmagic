<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\GitHubReleaseClientInterface;
use Core\Maintenance\GitHubWebhookService;
use Core\Maintenance\ReleaseInfo;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class GitHubWebhookServiceTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;
    private SchedulerRepository $schedulerRepository;
    private UpdateHistoryRepository $updateHistoryRepository;
    private string $basePath;

    /**
     * The branch head the fake GitHub client reports (issue #1873): the
     * webhook installs it rather than the payload's commit. pushPayload()
     * moves it to the commit it builds while $headFollowsPush holds — a push
     * normally IS the new head — and the ordering tests pin it instead.
     */
    private ?string $branchHead = null;
    private bool $headFollowsPush = true;
    /** @var list<string|null> successive answers, consumed before $branchHead */
    private array $headSequence = [];
    /** Every head read, in order — what the race tests count. */
    private int $headReads = 0;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();

        $this->settings = new SettingService(new SettingRepository($this->pdo));
        foreach (['update_latest_version', 'update_checked_at', 'update_release_notes', 'update_release_html_url', 'update_download_url', 'update_github_owner', 'update_github_repo'] as $key) {
            $this->settings->register($key, '', 'text', $key, $key);
        }
        // The site is configured to update from github.com/owner/repo — every
        // release/push fixture below carries a matching repository.full_name so
        // it passes the isConfiguredRepository() gate (a dedicated test drives
        // the mismatch case).
        $this->settings->set('update_github_owner', 'owner');
        $this->settings->set('update_github_repo', 'repo');
        $this->settings->register('update_dependencies_changed', '0', 'boolean', 'D', 'D');
        $this->settings->register('auto_update_enabled', '0', 'boolean', 'D', 'D');
        $this->settings->register('auto_update_level', 'patch', 'select', 'D', 'D', null, null, ['patch', 'minor', 'major', 'dev']);
        $this->settings->register('auto_update_day', 'monday', 'select', 'D', 'D', null, null, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);
        $this->settings->register('auto_update_time', '03:00', 'text', 'D', 'D');
        $this->settings->register('dev_update_branch', 'main', 'text', 'D', 'D');
        $this->settings->register('auto_update_last_push_at', '', 'text', 'D', 'D');
        $this->settings->register('auto_update_last_push_result', '', 'text', 'D', 'D');

        $this->schedulerRepository = new SchedulerRepository($this->pdo);
        $this->updateHistoryRepository = new UpdateHistoryRepository($this->pdo);

        $this->basePath = sys_get_temp_dir() . '/github_webhook_service_test_' . uniqid();
        mkdir($this->basePath, 0755, true);
        file_put_contents($this->basePath . '/VERSION', "2.4.1\n");
    }

    private function fakeClient(bool $composerLockChanged = false, ?\Throwable $throws = null, ?ReleaseInfo $latestRelease = null, ?\Closure $onCompare = null): GitHubReleaseClientInterface
    {
        $head = function (): ?string {
            $this->headReads++;
            return $this->headSequence !== [] ? array_shift($this->headSequence) : $this->branchHead;
        };

        return new class ($composerLockChanged, $throws, $latestRelease, $head, $onCompare) implements GitHubReleaseClientInterface {
            public ?string $lastCompareBase = null;

            public function __construct(
                private bool $changed,
                private ?\Throwable $throws,
                private ?ReleaseInfo $latestRelease,
                private \Closure $head,
                private ?\Closure $onCompare = null
            ) {
            }

            public function getLatestRelease(): ?ReleaseInfo
            {
                return $this->latestRelease;
            }

            public function getReleaseByTag(string $tag): ?ReleaseInfo
            {
                return null;
            }

            /** @return array<int, ReleaseInfo> */
            public function listReleases(): array
            {
                return $this->latestRelease !== null ? [$this->latestRelease] : [];
            }

            public function composerLockChanged(string $base, string $head): bool
            {
                $this->lastCompareBase = $base;
                if ($this->onCompare !== null) {
                    ($this->onCompare)();
                }
                if ($this->throws !== null) {
                    throw $this->throws;
                }
                return $this->changed;
            }

            public function getLatestCommit(string $branch): ?\Core\Maintenance\CommitInfo
            {
                $sha = ($this->head)();
                if ($sha === '') {
                    throw new \Core\Maintenance\UpdateException('GitHub injoignable');
                }

                return $sha === null ? null : new \Core\Maintenance\CommitInfo($sha, 'message', 'https://github.com/owner/repo/commit/' . $sha);
            }

            public function getCommit(string $sha): ?\Core\Maintenance\CommitInfo
            {
                return null;
            }
        };
    }

    private function service(?GitHubReleaseClientInterface $client = null): GitHubWebhookService
    {
        return new GitHubWebhookService(
            $this->settings,
            new SchedulerService($this->schedulerRepository),
            $this->updateHistoryRepository,
            new JournalService(new JournalRepository($this->pdo)),
            $this->basePath,
            $client ?? $this->fakeClient()
        );
    }

    // --- verifySignature() ---

    public function testVerifySignatureAcceptsAValidSignature(): void
    {
        $service = $this->service();
        $body = '{"action":"published"}';
        $secret = 'test-secret';
        $signature = 'sha256=' . hash_hmac('sha256', $body, $secret);

        $this->assertTrue($service->verifySignature($body, $signature, $secret));
    }

    public function testVerifySignatureRejectsAnIncorrectSignature(): void
    {
        $service = $this->service();
        $this->assertFalse($service->verifySignature('{"a":1}', 'sha256=deadbeef', 'test-secret'));
    }

    public function testVerifySignatureRejectsAnEmptySecret(): void
    {
        $service = $this->service();
        $body = '{"a":1}';
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'anything');

        $this->assertFalse($service->verifySignature($body, $signature, ''));
    }

    public function testVerifySignatureRejectsAMissingSignatureHeader(): void
    {
        $service = $this->service();
        $this->assertFalse($service->verifySignature('{"a":1}', '', 'test-secret'));
    }

    // --- handleReleaseEvent() ---

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    /**
     * A genuine GitHub release-asset download URL: the asset of the release
     * tagged $tag (issue #1261 binds the address to the tag announced).
     */
    private static function assetUrl(string $tag): string
    {
        return 'https://github.com/owner/repo/releases/download/' . $tag . '/scoutmagic.zip';
    }

    private function releasePayload(string $tag, array $overrides = []): array
    {
        return [
            'action' => 'published',
            'repository' => ['full_name' => 'owner/repo'],
            'release' => array_merge([
                'tag_name' => $tag,
                'body' => 'Notes',
                'html_url' => 'https://github.com/owner/repo/releases/tag/' . $tag,
                'assets' => [['name' => 'scoutmagic.zip', 'browser_download_url' => self::assetUrl($tag)]],
            ], $overrides),
        ];
    }

    public function testHandleReleaseEventIgnoresNonPublishedActions(): void
    {
        $result = $this->service()->handleReleaseEvent(['action' => 'created', 'release' => ['tag_name' => 'v2.5.0']]);
        $this->assertSame(['status' => 'ignored', 'reason' => 'action_not_published'], $result);
    }

    public function testHandleReleaseEventIgnoresInvalidPayload(): void
    {
        $result = $this->service()->handleReleaseEvent(['action' => 'published']);
        $this->assertSame('ignored', $result['status']);
        $this->assertSame('invalid_payload', $result['reason']);
    }

    public function testHandleReleaseEventIgnoresAnEventForADifferentRepository(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        // A validly-signed release for a repository this site is NOT
        // configured to update from must never schedule an install — the
        // download URL it carries would otherwise install that repo's code.
        $payload = $this->releasePayload('v3.0.0', []);
        $payload['repository'] = ['full_name' => 'attacker/evil'];

        $result = $this->service()->handleReleaseEvent($payload);

        $this->assertSame(['status' => 'ignored', 'reason' => 'repository_mismatch'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions")->fetchColumn();
        $this->assertSame(0, $count);
        // Nothing about the untrusted event may reach the settings cache.
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('update_latest_version'));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unstableReleases(): array
    {
        return [
            'the rolling development build' => ['dev-latest', ['prerelease' => true]],
            'a flagged candidate' => ['v3.0.0', ['prerelease' => true]],
            'a draft' => ['v3.0.0', ['draft' => true]],
            'a candidate nobody flagged' => ['v3.0.0-rc1', ['prerelease' => false, 'draft' => false]],
            'a candidate written without a dash' => ['3.0.0rc1', []],
        ];
    }

    /**
     * The polling path never sees these, GitHub's `/releases/latest`
     * leaving them out; the webhook announces every one (issue #1919).
     *
     * @param array<string, mixed> $release
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unstableReleases')]
    public function testTheStableChannelIgnoresWhatIsNotAStableRelease(string $tag, array $release): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();
        $service = $this->service();
        $service->handleReleaseEvent($this->releasePayload('v2.5.0'));
        $before = $this->updateState();

        $result = $service->handleReleaseEvent($this->releasePayload($tag, $release));

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_a_stable_release'], $result);
        $this->assertSame($before, $this->updateState());
        $this->assertSame('2.5.0', $before['update_latest_version']);
        $this->assertSame(1, $before['queued']);
    }

    public function testAReleaseSaidToBeStableStillInstalls(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        $this->assertSame(['status' => 'ok'], $this->service()->handleReleaseEvent(
            $this->releasePayload('v3.0.0', ['prerelease' => false, 'draft' => false])
        ));
    }

    /** The development channel reads the event as before, and installs nothing from it. */
    public function testTheDevelopmentChannelKeepsReadingThePrerelease(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent(
            $this->releasePayload('dev-latest', ['prerelease' => true])
        );

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_newer'], $result);
        $this->assertSame('dev-latest', $this->updateState()['update_latest_version']);
        $this->assertSame(0, $this->updateState()['queued']);
    }

    /**
     * @return array<string, mixed>
     */
    private function updateState(): array
    {
        $this->settings->clearCache();
        $state = [];
        foreach ([
            'update_latest_version',
            'update_release_notes',
            'update_release_html_url',
            'update_download_url',
            'update_checked_at',
        ] as $key) {
            $state[$key] = $this->settings->get($key);
        }
        $state['queued'] = (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn();

        return $state;
    }

    public function testHandleReleaseEventRefusesADownloadUrlThatIsNotAGitHubHost(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        // The release is newer and from the configured repo, but its asset
        // URL points off GitHub — the updater must refuse it rather than
        // fetch and unpack an arbitrary host's archive over the live tree.
        $result = $this->service()->handleReleaseEvent($this->releasePayload('v3.0.0', [
            'assets' => [['name' => 'scoutmagic.zip', 'browser_download_url' => 'https://evil.example/artifact.zip']],
        ]));

        $this->assertSame(['status' => 'ignored', 'reason' => 'download_url_refused'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions")->fetchColumn();
        $this->assertSame(0, $count);
        // The poisoned URL must not have been cached for the manual button.
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('update_download_url'));
    }

    /**
     * A signed event whose repository.full_name is the configured one, but
     * whose download URL points into another GitHub repository. The host is
     * GitHub's, so the host allowlist alone lets it through; only binding
     * the URL to the configured repository refuses it.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function releasesPointingIntoAnotherRepository(): array
    {
        return [
            'asset of another repository' => [[
                'assets' => [[
                    'name' => 'scoutmagic.zip',
                    'browser_download_url' => 'https://github.com/other/depot/releases/download/v9.9.9/x.zip',
                ]],
            ]],
            'zipball of another repository' => [[
                'assets' => [],
                'zipball_url' => 'https://api.github.com/repos/other/depot/zipball/v9.9.9',
            ]],
            'pull request head of the configured repository' => [[
                'assets' => [],
                'zipball_url' => 'https://api.github.com/repos/owner/repo/zipball/refs/pull/7/head',
            ]],
            'zipball of a ref that is not the release tag' => [[
                'assets' => [],
                'zipball_url' => 'https://api.github.com/repos/owner/repo/zipball/0123456789abcdef0123456789abcdef01234567',
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $release
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('releasesPointingIntoAnotherRepository')]
    public function testHandleReleaseEventRefusesADownloadUrlOfAnotherRepository(array $release): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v9.9.9', $release));

        $this->assertSame(['status' => 'ignored', 'reason' => 'download_url_refused'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions")->fetchColumn();
        $this->assertSame(0, $count, 'no install may be scheduled');
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('update_download_url'), 'nothing may be cached for the manual button');
    }

    public function testTheRepositoryTheDownloadIsBoundToIsTheSettingsNotThePayload(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        // The payload announces — and links to — "owner/repo", but the site
        // is configured to update from somewhere else: the event is for the
        // wrong repository and nothing is installed.
        $this->settings->set('update_github_owner', 'someone');
        $this->settings->set('update_github_repo', 'else');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v9.9.9'));

        $this->assertSame('ignored', $result['status']);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testACommitShaIsNotAcceptedEvenWhenItIsBothTheTagAndTheArchiveRef(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        // Whoever signs the event writes tag_name and the link, so equality
        // between them proves nothing; GitHub resolves a sha across the fork
        // network, so this would fetch a commit a stranger pushed to a fork.
        // All digits, which can be ground out: any other sha is refused
        // sooner, as a tag that is not a stable number.
        $sha = '9901020304050607182930405060708090010203';
        $this->assertTrue(
            \Core\Maintenance\VersionFile::isNewerThan($sha, \Core\Maintenance\VersionFile::read(sys_get_temp_dir())),
            'precondition: the sha must pass the « is it newer » gate, or this test proves nothing'
        );

        $result = $this->service()->handleReleaseEvent($this->releasePayload($sha, [
            'assets' => [],
            'zipball_url' => 'https://api.github.com/repos/owner/repo/zipball/' . $sha,
        ]));

        $this->assertSame(['status' => 'ignored', 'reason' => 'download_url_refused'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testARefusedNewerReleaseDoesNotLeaveTheOlderDownloadUrlCached(): void
    {
        // Auto-update off: a genuine release only refreshes the caches the
        // « Installer maintenant » button reads.
        $this->settings->set('auto_update_enabled', '0');
        $this->settings->clearCache();
        $first = $this->service()->handleReleaseEvent($this->releasePayload('v2.5.0'));
        $this->assertSame('auto_update_disabled', $first['reason']);
        $this->settings->clearCache();
        $this->assertSame(self::assetUrl('v2.5.0'), (string) $this->settings->get('update_download_url'));

        // A newer release whose link is refused moves the version cache on.
        // The address of the OLD archive must not stay behind, or the button
        // would pair the new version with the old code and write the new
        // number over it.
        $second = $this->service()->handleReleaseEvent($this->releasePayload('v2.6.0', [
            'assets' => [[
                'name' => 'scoutmagic.zip',
                'browser_download_url' => 'https://github.com/other/depot/releases/download/v2.6.0/x.zip',
            ]],
        ]));

        $this->assertSame(['status' => 'ignored', 'reason' => 'download_url_refused'], $second);
        $this->settings->clearCache();
        $this->assertSame('2.6.0', (string) $this->settings->get('update_latest_version'));
        $this->assertSame('', (string) $this->settings->get('update_download_url'));
    }

    public function testANewerReleaseWithNoDownloadUrlDoesNotLeaveTheOlderOneCachedEither(): void
    {
        $this->settings->set('auto_update_enabled', '0');
        $this->settings->clearCache();
        $this->service()->handleReleaseEvent($this->releasePayload('v2.5.0'));
        $this->settings->clearCache();
        $this->assertSame(self::assetUrl('v2.5.0'), (string) $this->settings->get('update_download_url'));

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.6.0', ['assets' => []]));

        $this->assertSame(['status' => 'ignored', 'reason' => 'no_download_url'], $result);
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('update_download_url'));
    }

    public function testAGenuineReleaseOfTheConfiguredRepositoryStillInstalls(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v9.9.9'));

        $this->assertSame('ok', $result['status']);
        $scheduled = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $payload = json_decode((string) $scheduled['payload'], true);
        $this->assertSame(self::assetUrl('v9.9.9'), $payload['download_url']);
    }

    public function testHandleReleaseEventUpdatesTheSettingsCacheEvenWhenNotNewer(): void
    {
        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.1'));

        $this->assertSame('ignored', $result['status']);
        $this->assertSame('not_newer', $result['reason']);
        $this->settings->clearCache();
        $this->assertSame('2.4.1', $this->settings->get('update_latest_version'));
    }

    /**
     * While the configured channel is still 'dev', a dev build installed
     * from the branch is always ahead of any stable release, so a release
     * event must be treated as "not newer" (never a downgrade) even though
     * PHP's version_compare would call it newer.
     */
    public function testHandleReleaseEventDoesNotScheduleAStableReleaseOverAnInstalledDevBuildWhileStayingOnDevChannel(): void
    {
        file_put_contents($this->basePath . '/VERSION', "dev-a1b2c3d\n");
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v3.0.0'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_newer'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'install_update'")->fetchColumn();
        $this->assertSame(0, $count);
        $historyCount = (int) $this->pdo->query("SELECT COUNT(*) FROM update_history")->fetchColumn();
        $this->assertSame(0, $historyCount);
    }

    /**
     * Once the admin has switched the configured channel away from 'dev'
     * to a numbered level (e.g. deliberately moving off a leftover dev
     * build back to stable), an installed dev build must no longer mask a
     * genuinely newer release — it must be detected and scheduled exactly
     * like any other stable update.
     */
    public function testHandleReleaseEventSchedulesAStableReleaseOverAnInstalledDevBuildWhenChannelIsNoLongerDev(): void
    {
        file_put_contents($this->basePath . '/VERSION', "dev-a1b2c3d\n");
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v3.0.0'));

        $this->assertSame(['status' => 'ok'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'install_update'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    /**
     * The reported production bug: a dev build's version components parse
     * as 0.0.0, so classifying the bump type called EVERY release a major
     * bump — an admin who switched the channel from 'dev' back to the
     * default 'minor' (or 'patch') never got the release installed at all
     * ('version_type_not_allowed' on every event and daily check). Moving
     * off a dev build must be allowed at any stable level.
     */
    public function testHandleReleaseEventSchedulesAReleaseOverAnInstalledDevBuildEvenAtPatchLevel(): void
    {
        file_put_contents($this->basePath . '/VERSION', "dev-a1b2c3d\n");
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v3.0.0'));

        $this->assertSame(['status' => 'ok'], $result);
        $scheduled = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $this->assertNotNull($scheduled);
    }

    /**
     * "vdev-{sha}" is never a real tag — the composer.lock compare for an
     * installed dev build must run from the commit sha itself, not from a
     * "v" + VERSION ref that always 404s (and therefore always reported
     * "dependencies changed" on a dev-build → release transition).
     */
    public function testHandleReleaseEventComparesComposerLockFromTheDevBuildCommitSha(): void
    {
        file_put_contents($this->basePath . '/VERSION', "dev-a1b2c3d\n");
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'minor');
        $this->settings->clearCache();

        $client = $this->fakeClient();
        $this->service($client)->handleReleaseEvent($this->releasePayload('v3.0.0'));

        $this->assertSame('a1b2c3d', $client->lastCompareBase);
    }

    public function testHandleReleaseEventIgnoredWhenAutoUpdateDisabled(): void
    {
        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'auto_update_disabled'], $result);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testHandleReleaseEventIgnoredWhenDevModeActive(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'dev_mode_active'], $result);
    }

    public function testHandleReleaseEventIgnoredWhenVersionBumpExceedsAllowedLevel(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        // 2.4.1 -> 2.5.0 is a minor bump, level only allows patch.
        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.5.0'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'version_type_not_allowed'], $result);
    }

    public function testHandleReleaseEventSchedulesInstallWhenPatchBumpAllowedAtPatchLevel(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame('ok', $result['status']);
        $scheduled = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $this->assertNotNull($scheduled);
        $payload = json_decode((string) $scheduled['payload'], true);
        $this->assertSame('release', $payload['source_type']);
        $this->assertSame(self::assetUrl('v2.4.2'), $payload['download_url']);
    }

    public function testHandleReleaseEventSchedulesInstallWhenMinorBumpAllowedAtMinorLevel(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'minor');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.5.0'));

        $this->assertSame('ok', $result['status']);
    }

    public function testHandleReleaseEventSchedulesInstallWhenMajorBumpAllowedAtMajorLevel(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v3.0.0'));

        $this->assertSame('ok', $result['status']);
    }

    public function testHandleReleaseEventCancelsAPreviouslyScheduledInstallBeforeSchedulingANewOne(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));
        $first = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $this->assertNotNull($first);

        // A second, newer patch release replaces the first pending slot.
        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.3'));

        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $pending = array_filter($all, fn($a) => $a['status'] === 'pending');
        $this->assertCount(1, $pending);
    }

    public function testHandleReleaseEventPushesAWithinFiveMinuteSlotToNextWeek(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        // Configure the slot for right now (within the next 5 minutes).
        $now = new \DateTimeImmutable();
        $this->settings->set('auto_update_day', strtolower($now->format('l')));
        $this->settings->set('auto_update_time', $now->modify('+2 minutes')->format('H:i'));
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $scheduled = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $this->assertNotNull($scheduled);
        $runAt = new \DateTimeImmutable($scheduled['run_at']);
        $this->assertGreaterThan($now->modify('+6 days'), $runAt, 'a near-immediate slot must be pushed a full week out');
    }

    public function testHandleReleaseEventMarksDependenciesChangedWhenComposerLockDiffers(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->clearCache();

        $service = $this->service($this->fakeClient(true));
        $service->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->settings->clearCache();
        $this->assertSame('1', $this->settings->get('update_dependencies_changed'));
    }

    public function testHandleReleaseEventAssumesDependenciesChangedWhenCompareFails(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->clearCache();

        $service = $this->service($this->fakeClient(false, new \RuntimeException('compare failed')));
        $service->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->settings->clearCache();
        $this->assertSame('1', $this->settings->get('update_dependencies_changed'));
    }

    public function testHandleReleaseEventIgnoresWhenNoDownloadUrlIsAvailable(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2', ['assets' => []]));

        $this->assertSame(['status' => 'ignored', 'reason' => 'no_download_url'], $result);
    }

    public function testHandleReleaseEventFallsBackToZipballUrl(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->clearCache();

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2', [
            'assets' => [],
            'zipball_url' => 'https://api.github.com/repos/owner/repo/zipball/v2.4.2',
        ]));

        $this->assertSame('ok', $result['status']);
        $scheduled = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $payload = json_decode((string) $scheduled['payload'], true);
        $this->assertSame('https://api.github.com/repos/owner/repo/zipball/v2.4.2', $payload['download_url']);
    }

    // --- checkForNewRelease() ---

    public function testCheckForNewReleaseIgnoresWhenNoReleaseIsFound(): void
    {
        $result = $this->service($this->fakeClient())->checkForNewRelease();

        $this->assertSame(['status' => 'ignored', 'reason' => 'no_release_found'], $result);
    }

    public function testCheckForNewReleaseSchedulesInstallWhenAllowedBumpIsFound(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'minor');
        $this->settings->clearCache();

        $release = new ReleaseInfo('v2.5.0', 'Notes', 'https://github.com/owner/repo/releases/tag/v2.5.0', self::assetUrl('v2.5.0'));
        $result = $this->service($this->fakeClient(false, null, $release))->checkForNewRelease();

        $this->assertSame('ok', $result['status']);
        $scheduled = $this->schedulerRepository->findByModuleAndKey('core', 'install_update', 'scheduled_install');
        $this->assertNotNull($scheduled);
    }

    public function testCheckForNewReleaseIgnoredWhenDevModeActive(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->clearCache();

        $release = new ReleaseInfo('v2.5.0', 'Notes', 'https://github.com/owner/repo/releases/tag/v2.5.0', self::assetUrl('v2.5.0'));
        $result = $this->service($this->fakeClient(false, null, $release))->checkForNewRelease();

        $this->assertSame(['status' => 'ignored', 'reason' => 'dev_mode_active'], $result);
    }

    // --- handlePushEvent() ---

    /**
     * @return array<string, mixed>
     */
    private function pushPayload(string $branch, string $sha = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2'): array
    {
        if ($this->headFollowsPush) {
            $this->branchHead = $sha;
        }

        return [
            'ref' => 'refs/heads/' . $branch,
            'after' => $sha,
            'repository' => ['full_name' => 'owner/repo'],
        ];
    }

    public function testHandlePushEventIgnoredWhenDevModeDisabled(): void
    {
        $result = $this->service()->handlePushEvent($this->pushPayload('main'));
        $this->assertSame(['status' => 'ignored', 'reason' => 'dev_mode_disabled'], $result);
    }

    public function testHandlePushEventIgnoredWhenBranchDoesNotMatch(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $result = $this->service()->handlePushEvent($this->pushPayload('feature/x'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'branch_mismatch'], $result);
    }

    public function testHandlePushEventIgnoresAnEventForADifferentRepository(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        // A push on the right branch but for a repo this site is not
        // configured to update from must never schedule an install — the
        // artifact URL is built from the payload's full_name.
        $payload = $this->pushPayload('main', 'a1b2c3d4e5f6');
        $payload['repository'] = ['full_name' => 'attacker/evil'];

        $result = $this->service()->handlePushEvent($payload);

        $this->assertSame(['status' => 'ignored', 'reason' => 'repository_mismatch'], $result);
        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $this->assertCount(0, $all);
    }

    /**
     * The development channel installs the CI-built artifact attached to
     * the rolling `dev-latest` prerelease, never GitHub's zipball of the
     * commit. The zipball is the git tree: no vendor/ (gitignored) and
     * tests/, .github/, bootstrap/ and scripts/ all copied to a production
     * webroot — and since installFiles() copies additively, the live
     * vendor/ was never replaced while composer.lock on disk was. Measured
     * on scoutmagic.be: vendor/'s mtime stayed at the original install
     * date across roughly 40 dev updates.
     */
    public function testHandlePushEventSchedulesImmediateInstallWhenBranchMatches(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $result = $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $this->assertSame('ok', $result['status']);
        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $this->assertCount(1, $all);
        $payload = json_decode((string) $all[0]['payload'], true);
        $this->assertSame(
            'https://github.com/owner/repo/releases/download/dev-latest/scoutmagic-dev-a1b2c3d.zip',
            $payload['download_url']
        );
        // 'release', not 'branch': the artifact is FLAT (scripts/build-artifact.sh
        // zips `.` from the repository root), exactly like a release
        // artifact. resolveBranchArchiveRoot() exists for the zipball's
        // single wrapping "{owner}-{repo}-{sha}/" directory and would strip
        // a real top-level entry off this one.
        $this->assertSame('release', $payload['source_type']);

        $history = $this->updateHistoryRepository->findById((int) $payload['history_id']);
        $this->assertSame('dev-a1b2c3d', $history->versionTo);

        // Immediate — runs at once (delay 0), unlike the release path's
        // weekly slot — but still carries its own reference so a rapid
        // follow-up push can dedup it (see the test below).
        $this->assertSame('push_install', $all[0]['reference']);
    }

    /**
     * The URL the push path builds must survive the allowlist the
     * downloader applies before the first byte
     * (Core\Maintenance\GitHubUrlValidator): a release-asset download
     * starts on github.com and redirects to objects.githubusercontent.com,
     * both of which the stable channel's own asset installs already
     * needed. Asserted here rather than assumed, because the failure mode
     * is an update refused on every push with nothing else to explain it.
     */
    public function testTheDevArtifactUrlIsAcceptedByTheDownloadAllowlist(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $payload = json_decode((string) $all[0]['payload'], true);

        $this->assertTrue(\Core\Maintenance\GitHubUrlValidator::isAllowed((string) $payload['download_url']));
        $this->assertTrue(\Core\Maintenance\GitHubUrlValidator::isAllowed(
            'https://objects.githubusercontent.com/github-production-release-asset/1/2?token=x'
        ));
    }

    /**
     * The webhook fires the instant the push lands; the artifact only
     * exists once CI has resolved dependencies, zipped the tree and
     * uploaded the asset. The deadline in the payload is how long
     * Task\InstallUpdateHandler may keep waiting for it before failing —
     * without it, the very first install attempt would 404 and roll back.
     */
    public function testHandlePushEventGivesTheInstallADeadlineToWaitForTheArtifact(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $before = time();
        $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));
        $after = time();

        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $payload = json_decode((string) $all[0]['payload'], true);

        // From the constant, not a copy of its value: the deadline written
        // into the payload IS that constant, and a test spelling 600 here
        // went on passing when the constant moved (issue #683). The value
        // itself is pinned once, by the test below.
        $wait = GitHubWebhookService::ARTIFACT_WAIT_SECONDS;
        $this->assertArrayHasKey('wait_for_artifact_until', $payload);
        $this->assertGreaterThanOrEqual($before + $wait, (int) $payload['wait_for_artifact_until']);
        $this->assertLessThanOrEqual($after + $wait, (int) $payload['wait_for_artifact_until']);

        // The handler is never told its own reference, so it travels in
        // the payload: a retry scheduled while waiting must stay findable
        // by supersedeQueuedInstall(), or a newer push would leave two
        // installs due at once.
        $this->assertSame('push_install', $payload['reference']);
    }

    /**
     * **45 minutes, and the number is the point** (issue #683). Ten minutes
     * was set against the build time alone — 30 to 40 seconds — and ignored
     * the wait for a GitHub runner, which measured 18 and 20 minutes on a
     * busy evening. The site gave up first and wrote « Échouée » against
     * builds that had succeeded; their archives appeared 8 to 10 minutes
     * later, by which time nothing was watching for them.
     *
     * Pinned here rather than left to the deadline test above, which now
     * reads the constant and so would follow it anywhere: one test proves
     * the payload carries the constant, this one proves the constant is
     * still the value that was reasoned about.
     */
    public function testTheArtifactWaitIsThreeQuartersOfAnHour(): void
    {
        $this->assertSame(2700, GitHubWebhookService::ARTIFACT_WAIT_SECONDS);
    }

    /**
     * This used to be hardcoded false, so the update history's
     * "dépendances" column read "non" on the development channel however
     * much composer.lock had moved.
     */
    public function testHandlePushEventRecordsThatDependenciesChanged(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $client = $this->fakeClient(true);
        $this->service($client)->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $rows = $this->updateHistoryRepository->findRecent(10);
        $this->assertTrue($rows[0]->dependenciesChanged);
        // Compared from the installed version's tag to the pushed commit
        // itself — there is no release tag to compare against here.
        $this->assertSame('v2.4.1', $client->lastCompareBase);
    }

    public function testHandlePushEventComparesFromTheCommitShaWhenADevBuildIsInstalled(): void
    {
        file_put_contents($this->basePath . '/VERSION', "dev-a1b2c3d\n");
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $client = $this->fakeClient(false);
        $this->service($client)->handlePushEvent($this->pushPayload('main', 'ffffffffffff'));

        // "vdev-a1b2c3d" is never a real tag; the bare sha is.
        $this->assertSame('a1b2c3d', $client->lastCompareBase);
    }

    /**
     * The release path assumes "changed" when the compare fails, because
     * there the flag warns an admin about dependencies they cannot install
     * by hand. The development path must not: its artifact carries vendor/
     * itself, so the flag is a note about what happened — and a GitHub API
     * hiccup must never block the install or dress the history row up as
     * something it is not.
     */
    public function testHandlePushEventDegradesToUnchangedWhenTheCompareFails(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $service = $this->service($this->fakeClient(true, new \RuntimeException('compare failed')));
        $result = $service->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $this->assertSame('ok', $result['status'], 'a failed compare must never stop the install');
        $rows = $this->updateHistoryRepository->findRecent(10);
        $this->assertFalse($rows[0]->dependenciesChanged);
    }

    public function testHandlePushEventCancelsAStillPendingEarlierPushInstall(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $this->service()->handlePushEvent($this->pushPayload('main', 'aaaaaaaaaaaa'));
        $this->service()->handlePushEvent($this->pushPayload('main', 'bbbbbbbbbbbb'));

        // Two rapid pushes must never leave two tasks both due at once —
        // that's exactly what once let two InstallUpdateHandler runs copy
        // over the live install directory at the same time. Only the
        // second (newest) commit's install should still be pending.
        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $this->assertCount(2, $all);
        $statuses = array_column($all, 'status');
        sort($statuses);
        $this->assertSame(['canceled', 'pending'], $statuses);

        $pending = array_values(array_filter($all, static fn(array $row) => $row['status'] === 'pending'))[0];
        $payload = json_decode((string) $pending['payload'], true);
        $this->assertSame(
            'https://github.com/owner/repo/releases/download/dev-latest/scoutmagic-dev-bbbbbbb.zip',
            $payload['download_url']
        );
    }

    /**
     * Observed on scoutmagic.be: two pushes two minutes apart left the
     * first push's update_history row at 'pending' forever, because
     * cancelling the scheduled action was all that happened. Nothing else
     * could ever move that row — findInProgress() and
     * markOtherInProgressAsFailed() both deliberately exclude 'pending',
     * and the staleness net only looks at rows already running — so the
     * maintenance page showed two updates "En cours" from the same
     * version, which reads exactly like two migrations in parallel.
     */
    public function testASupersededPushInstallDoesNotLeaveItsHistoryRowPendingForever(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $this->service()->handlePushEvent($this->pushPayload('main', 'aaaaaaaaaaaa'));
        $this->service()->handlePushEvent($this->pushPayload('main', 'bbbbbbbbbbbb'));

        $rows = $this->updateHistoryRepository->findRecent(10);
        $byVersion = [];
        foreach ($rows as $row) {
            $byVersion[$row->versionTo] = $row;
        }

        $this->assertSame('skipped', $byVersion['dev-aaaaaaa']->status);
        $this->assertStringContainsString('version plus récente', (string) $byVersion['dev-aaaaaaa']->errorMessage);
        $this->assertSame('pending', $byVersion['dev-bbbbbbb']->status, 'the newest push is the one still to install');
    }

    /**
     * **The same supersede, with the older install already CLAIMED** (issue
     * #689). `SchedulerRepository::claimOverdue()` flips the row to
     * `processing` before `Task\InstallUpdateHandler` runs, and the handler
     * then spends seconds probing GitHub for its artifact — up to ~30 times
     * now that the wait is 45 minutes (#683). A push landing in that window
     * asked the `pending` question, got null, and superseded nothing: the
     * older install kept its `pending` history row and the newer one queued
     * itself under the same reference, so the older commit could install
     * after the newer.
     *
     * The claimed row is deliberately NOT cancelled — it belongs to a process
     * already running, and deleting its bookkeeping would not stop it. The
     * history row is what carries the news, and the handler reads it before
     * it queues a retry or installs anything.
     */
    public function testAPushDuringTheArtifactProbeStillSupersedesTheClaimedInstall(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $this->service()->handlePushEvent($this->pushPayload('main', 'aaaaaaaaaaaa'));

        // The state this test exists for: the first install has been claimed
        // and is probing, so the row is 'processing' rather than 'pending'.
        $this->pdo->exec(
            "UPDATE scheduled_actions SET status = 'processing' WHERE task_key = 'install_update'"
        );

        $this->service()->handlePushEvent($this->pushPayload('main', 'bbbbbbbbbbbb'));

        $byVersion = [];
        foreach ($this->updateHistoryRepository->findRecent(10) as $row) {
            $byVersion[$row->versionTo] = $row;
        }

        $this->assertSame(
            'skipped',
            $byVersion['dev-aaaaaaa']->status,
            'a push during the probe left the older install pending, so two installs were due at once'
        );
        $this->assertStringContainsString('version plus récente', (string) $byVersion['dev-aaaaaaa']->errorMessage);
        $this->assertSame('pending', $byVersion['dev-bbbbbbb']->status);

        // The claimed row is left alone; only the newer one is queued.
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'install_update' AND status = 'processing'"
            )->fetchColumn(),
            'the running install was cancelled instead of being told to stand down'
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'install_update' AND status = 'pending'"
            )->fetchColumn(),
            'more than one install is queued under the same reference'
        );
    }

    public function testASupersededReleaseInstallDoesNotLeaveItsHistoryRowPendingForever(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'major');
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.5.0'));
        $this->service()->handleReleaseEvent($this->releasePayload('v2.6.0'));

        $rows = $this->updateHistoryRepository->findRecent(10);
        $byVersion = [];
        foreach ($rows as $row) {
            $byVersion[$row->versionTo] = $row;
        }

        // The tag's leading "v" is stripped on the way into update_history.
        $this->assertSame('skipped', $byVersion['2.5.0']->status);
        $this->assertStringContainsString('release plus récente', (string) $byVersion['2.5.0']->errorMessage);
        $this->assertSame('pending', $byVersion['2.6.0']->status);
    }

    public function testHandlePushEventIgnoresAPushWhileAnotherUpdateIsActivelyInstalling(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $runningId = $this->updateHistoryRepository->create('1.0.0', 'dev-running', false, null);
        $this->updateHistoryRepository->setStatus($runningId, 'downloading');

        $result = $this->service()->handlePushEvent($this->pushPayload('main', 'cccccccccccc'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'update_in_progress'], $result);
        $all = $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10);
        $this->assertCount(0, $all);
    }

    public function testHandlePushEventIgnoresAPushWithNoCommitSha(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();

        $result = $this->service()->handlePushEvent(['ref' => 'refs/heads/main', 'after' => '', 'repository' => ['full_name' => 'owner/repo']]);

        $this->assertSame(['status' => 'ignored', 'reason' => 'invalid_payload'], $result);
    }

    // --- isBumpAllowed() ---

    public function testIsBumpAllowedGatesSemverBumpsByLevel(): void
    {
        $this->assertTrue(GitHubWebhookService::isBumpAllowed('2.4.1', '2.4.2', 'patch'));
        $this->assertFalse(GitHubWebhookService::isBumpAllowed('2.4.1', '2.5.0', 'patch'));
        $this->assertTrue(GitHubWebhookService::isBumpAllowed('2.4.1', '2.5.0', 'minor'));
        $this->assertFalse(GitHubWebhookService::isBumpAllowed('2.4.1', '3.0.0', 'minor'));
        $this->assertTrue(GitHubWebhookService::isBumpAllowed('2.4.1', '3.0.0', 'major'));
    }

    public function testIsBumpAllowedAlwaysAllowsLeavingAnInstalledDevBuild(): void
    {
        $this->assertTrue(GitHubWebhookService::isBumpAllowed('dev-a1b2c3d', '2.4.2', 'patch'));
        $this->assertTrue(GitHubWebhookService::isBumpAllowed('dev-a1b2c3d', '3.0.0', 'minor'));
    }

    // --- nextOccurrence() ---

    /**
     * The configured slot is wall-clock Brussels time, never the server's
     * PHP timezone (frequently UTC on shared hosting): "monday 03:00" is
     * 02:00 UTC in winter (CET, +01:00)…
     */
    public function testNextOccurrenceInterpretsTheSlotInBrusselsWinterTime(): void
    {
        // Wednesday 2026-01-07 noon UTC → next Monday is 2026-01-12.
        $now = new \DateTimeImmutable('2026-01-07 12:00:00', new \DateTimeZone('UTC'));

        $runAt = GitHubWebhookService::nextOccurrence('monday', '03:00', $now);

        $this->assertSame('2026-01-12 02:00:00', $runAt->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $runAt->getTimezone()->getName(), 'must be converted back to the caller\'s timezone for naive run_at storage');
    }

    /**
     * …and 01:00 UTC in summer (CEST, +02:00) — the DST shift must follow
     * the local wall clock, not a fixed offset.
     */
    public function testNextOccurrenceInterpretsTheSlotInBrusselsSummerTime(): void
    {
        // Wednesday 2026-07-08 noon UTC → next Monday is 2026-07-13.
        $now = new \DateTimeImmutable('2026-07-08 12:00:00', new \DateTimeZone('UTC'));

        $runAt = GitHubWebhookService::nextOccurrence('monday', '03:00', $now);

        $this->assertSame('2026-07-13 01:00:00', $runAt->format('Y-m-d H:i:s'));
    }

    public function testNextOccurrencePushesANearImmediateSlotAFullWeekOut(): void
    {
        // Monday 2026-01-12 01:58 UTC = 02:58 Brussels — the "monday 03:00"
        // slot is only 2 minutes away, inside the 5-minute guard.
        $now = new \DateTimeImmutable('2026-01-12 01:58:00', new \DateTimeZone('UTC'));

        $runAt = GitHubWebhookService::nextOccurrence('monday', '03:00', $now);

        $this->assertSame('2026-01-19 02:00:00', $runAt->format('Y-m-d H:i:s'));
    }

    /**
     * The reason a push was dropped used to live only in the HTTP response
     * and was then forgotten, while GitHub logged a 200 either way — so
     * nothing on the site could say why the channel had gone quiet.
     */
    public function testAnIgnoredPushRecordsItsReasonForTheMaintenancePage(): void
    {
        $this->service()->handlePushEvent($this->pushPayload('main'));

        $this->settings->clearCache();
        $this->assertSame('dev_mode_disabled', $this->settings->get('auto_update_last_push_result'));
        $this->assertNotSame('', (string) $this->settings->get('auto_update_last_push_at'));
    }

    /**
     * GitHub sends a push event for every ref, so feature branches and tags
     * land here constantly and are rightly dropped. Recording them would
     * overwrite the last meaningful outcome within minutes and leave the
     * page reporting noise as the diagnosis.
     */
    public function testAPushToAnotherBranchIsNotRecorded(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->clearCache();

        $result = $this->service()->handlePushEvent($this->pushPayload('claude/some-feature'));

        $this->assertSame('branch_mismatch', $result['reason']);
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('auto_update_last_push_result'));
        $this->assertSame('', (string) $this->settings->get('auto_update_last_push_at'));
    }

    /**
     * A branch_mismatch arriving after a real outcome must not erase it —
     * that is the case that makes the record useless in practice, since
     * other branches are pushed far more often than the tracked one.
     */
    public function testABranchMismatchDoesNotOverwriteAnEarlierRecordedOutcome(): void
    {
        $this->service()->handlePushEvent($this->pushPayload('main'));
        $this->settings->clearCache();
        $this->assertSame('dev_mode_disabled', $this->settings->get('auto_update_last_push_result'));

        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->clearCache();
        $this->service()->handlePushEvent($this->pushPayload('claude/other'));

        $this->settings->clearCache();
        $this->assertSame('dev_mode_disabled', $this->settings->get('auto_update_last_push_result'));
    }

    /**
     * An install predating the two bookkeeping settings — its migration not
     * run yet — has no row for setInternal() to update, and setInternal()
     * refuses an unregistered key. The push has already scheduled its
     * install by then; the refusal must not turn that into a failed webhook,
     * nor invent the rows it could not find.
     */
    public function testAPushStillSchedulesItsInstallWhenTheBookkeepingSettingsAreNotRegisteredYet(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->pdo->exec(
            "DELETE FROM settings WHERE setting_key IN ('auto_update_last_push_at', 'auto_update_last_push_result')"
        );
        $this->settings->clearCache();

        $result = $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $this->assertSame(['status' => 'ok'], $result);
        $this->assertCount(1, $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 10));
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'auto_update_last_push_%'"
            )->fetchColumn()
        );
    }

    // ———— Issue #1869: one installation per target, whoever asks ————

    private function enableDev(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'dev');
        $this->settings->set('dev_update_branch', 'main');
        $this->settings->clearCache();
    }

    /** @return list<array<string, mixed>> */
    private function liveInstallTasks(): array
    {
        return array_values(array_filter(
            $this->schedulerRepository->findByModuleAndTaskKey('core', 'install_update', 50),
            static fn(array $row): bool => in_array($row['status'], ['pending', 'processing'], true)
        ));
    }

    /**
     * A signed push of the configured branch is the development channel's
     * « dernière vérification » (issue #1869) — a push from another
     * repository is not.
     */
    public function testAnAcceptedPushRecordsTheBranchHeadAsTheDevCheck(): void
    {
        $this->settings->register('update_dev_checked_at', '', 'text', 'L', 'D');
        $this->settings->register('update_dev_latest_version', '', 'text', 'L', 'D');
        $this->settings->register('update_dev_checked_source', '', 'text', 'L', 'D');
        $this->enableDev();

        $foreign = $this->pushPayload('main', 'bbbbbbbbbbbb');
        $foreign['repository']['full_name'] = 'attacker/repo';
        $this->service()->handlePushEvent($foreign);
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('update_dev_latest_version'));

        $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $this->settings->clearCache();
        $this->assertSame('dev-a1b2c3d', $this->settings->get('update_dev_latest_version'));
        $this->assertNotSame('', (string) $this->settings->get('update_dev_checked_at'));
        $this->assertSame('owner/repo@main', $this->settings->get('update_dev_checked_source'));
    }

    public function testABranchDeletionIsNeitherInstalledNorRecordedAsSeen(): void
    {
        $this->settings->register('update_dev_checked_at', '', 'text', 'L', 'D');
        $this->settings->register('update_dev_latest_version', '', 'text', 'L', 'D');
        $this->settings->register('update_dev_checked_source', '', 'text', 'L', 'D');
        $this->enableDev();
        $payload = $this->pushPayload('main', str_repeat('0', 40));
        $payload['deleted'] = true;

        $result = $this->service()->handlePushEvent($payload);

        $this->assertSame(['status' => 'ignored', 'reason' => 'branch_deleted'], $result);
        $this->assertSame([], $this->liveInstallTasks());
        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get('update_dev_latest_version'));
    }

    /**
     * An administrator clicked « Installer maintenant » for this commit while
     * its artifact was still building; the push webhook for that same commit
     * then arrives. Before, it queued a second install of the same version.
     */
    public function testAPushForACommitAlreadyQueuedManuallyQueuesNothingMore(): void
    {
        $this->enableDev();
        $manual = $this->updateHistoryRepository->create('2.4.1', 'dev-a1b2c3d', false, 7);
        $this->schedulerRepository->create('core', 'install_update', '2000-01-01 00:00:00', (string) json_encode([
            'history_id' => $manual,
            'download_url' => 'https://github.com/owner/repo/releases/download/dev-latest/scoutmagic-dev-a1b2c3d.zip',
        ]), null);

        $result = $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'already_scheduled'], $result);
        $this->assertCount(1, $this->liveInstallTasks());
        $this->assertSame('pending', $this->updateHistoryRepository->findById($manual)?->status);
    }

    public function testTheSamePushDeliveredTwiceIsInstalledOnce(): void
    {
        $this->enableDev();

        $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));
        $second = $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));

        $this->assertSame('already_scheduled', $second['reason'] ?? null);
        $this->assertCount(1, $this->liveInstallTasks());
    }

    /**
     * The supersede chain is untouched: a newer commit still replaces the
     * install still waiting for an older one.
     */
    public function testANewerPushStillSupersedesTheWaitingOne(): void
    {
        $this->enableDev();

        $this->service()->handlePushEvent($this->pushPayload('main', 'a1b2c3d4e5f6'));
        $newer = $this->service()->handlePushEvent($this->pushPayload('main', 'f6e5d4c3b2a1'));

        $this->assertSame('ok', $newer['status']);
        $live = $this->liveInstallTasks();
        $this->assertCount(1, $live);
        $this->assertStringContainsString('dev-f6e5d4c', (string) $live[0]['payload']);
    }

    public function testARedeliveredReleaseKeepsTheSlotAlreadyQueued(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));
        $first = $this->liveInstallTasks();
        $again = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'already_scheduled'], $again);
        $this->assertSame(array_column($first, 'id'), array_column($this->liveInstallTasks(), 'id'));
        $this->assertSame([], array_filter(
            $this->updateHistoryRepository->findRecent(10),
            static fn($row): bool => $row->status === 'skipped'
        ), 'nothing was superseded by itself');
    }

    public function testAnOlderReleaseDeliveredLateDoesNotReplaceTheNewerQueuedOne(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));
        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.3'));
        $queued = $this->liveInstallTasks();

        $late = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_newer_than_queued'], $late);
        $this->assertSame(array_column($queued, 'id'), array_column($this->liveInstallTasks(), 'id'));
        $this->assertSame('2.4.3', $this->settings->get('update_latest_version'));
        $pending = array_filter(
            $this->updateHistoryRepository->findRecent(10),
            static fn($row): bool => $row->status === 'pending'
        );
        $this->assertSame(['2.4.3'], array_values(array_map(static fn($row): string => $row->versionTo, $pending)));
    }

    public function testAnOlderManualAttemptCreatedLaterDoesNotHideTheNewerScheduledInstall(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.4'));
        // « Installer maintenant » on the cached 2.4.2, created after the
        // scheduled 2.4.4: the newest attempt is no longer the highest.
        $manualId = $this->updateHistoryRepository->create('2.4.1', '2.4.2', false, null);
        $this->schedulerRepository->create(
            'core',
            'install_update',
            (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s'),
            (string) json_encode(['history_id' => $manualId, 'download_url' => 'https://example.test/x']),
            null
        );

        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.3'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_newer_than_queued'], $result);
        $this->assertSame('2.4.4', $this->settings->get('update_latest_version'));
    }

    public function testAnOlderDeliveryDoesNotOverwriteANewerCachedRelease(): void
    {
        // Auto-update off: nothing is ever queued, only the cache holds the
        // newer release — the window between a newer delivery's cache write
        // and the queueing of its install.
        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.4'));

        $late = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_newer_than_cached'], $late);
        $this->assertSame('2.4.4', $this->settings->get('update_latest_version'));
    }

    public function testAWarmSettingsCacheDoesNotHideWhatAnotherProcessJustWrote(): void
    {
        // This process read its settings at bootstrap...
        $this->settings->get('update_latest_version');
        $service = $this->service();

        // ...then another one took the lock first and cached a newer release.
        $other = new SettingService(new SettingRepository($this->pdo));
        $other->setInternal('update_latest_version', '2.4.4');

        $late = $service->handleReleaseEvent($this->releasePayload('v2.4.2'));

        $this->assertSame(['status' => 'ignored', 'reason' => 'not_newer_than_cached'], $late);
        $fresh = new SettingService(new SettingRepository($this->pdo));
        $this->assertSame('2.4.4', $fresh->get('update_latest_version'));
    }

    public function testTheDailyCheckStillLowersTheCacheToWhatGitHubSaysIsLatest(): void
    {
        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.4'));

        // The poll asks GitHub itself: its answer is the current truth, not a
        // late delivery.
        $release = new ReleaseInfo(
            'v2.4.2',
            'Notes',
            'https://github.com/owner/repo/releases/tag/v2.4.2',
            self::assetUrl('v2.4.2')
        );
        $this->service($this->fakeClient(false, null, $release))->checkForNewRelease();

        $this->assertSame('2.4.2', $this->settings->get('update_latest_version'));
    }

    public function testANewerReleaseStillReplacesTheOlderQueuedOne(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'patch');
        $this->settings->clearCache();

        $this->service()->handleReleaseEvent($this->releasePayload('v2.4.2'));
        $result = $this->service()->handleReleaseEvent($this->releasePayload('v2.4.3'));

        $this->assertSame('ok', $result['status']);
        $this->assertSame('2.4.3', $this->settings->get('update_latest_version'));
    }

    // --- issue #1873: the branch's head, not the payload's commit ---

    private const OLDER = 'aaaaaaa1111111111111111111111111111111111';
    private const NEWER = 'bbbbbbb2222222222222222222222222222222222';

    public function testAnOlderPushDeliveredLateDoesNotReplaceTheNewerInstall(): void
    {
        $this->enableDev();
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;

        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));
        $late = $this->service()->handlePushEvent($this->pushPayload('main', self::OLDER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'already_scheduled'], $late);
        $live = $this->liveInstallTasks();
        $this->assertCount(1, $live);
        $this->assertStringContainsString('dev-bbbbbbb', (string) $live[0]['payload']);
        $rows = $this->updateHistoryRepository->findRecent(10);
        $this->assertSame(['dev-bbbbbbb'], array_map(static fn($row): string => $row->versionTo, $rows));
        $this->assertSame('pending', $rows[0]->status, 'the newer install is not marked « Ignorée »');
    }

    public function testAReplayedPushAfterItsInstallDoesNotReinstall(): void
    {
        $this->enableDev();
        file_put_contents($this->basePath . '/VERSION', "dev-bbbbbbb\n");
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;

        $result = $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'up_to_date'], $result);
        $this->assertSame([], $this->liveInstallTasks());
        $this->assertSame([], $this->updateHistoryRepository->findRecent(10));
    }

    public function testAPushIsIgnoredWhenGitHubCannotTellTheBranchHead(): void
    {
        $this->enableDev();
        $this->headFollowsPush = false;
        $this->branchHead = '';

        $result = $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'head_unavailable'], $result);
        $this->assertSame([], $this->liveInstallTasks(), 'the payload commit is never the fallback');
        $this->assertSame([], $this->updateHistoryRepository->findRecent(10));
    }

    public function testTheHeadIsNotReadAgainUnderTheLockWhenNothingElseIsQueued(): void
    {
        $this->enableDev();

        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        $this->assertSame(1, $this->headReads);
    }

    public function testAPushThatReadTheHeadBeforeANewerOneWasQueuedDefersToIt(): void
    {
        $this->enableDev();
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;
        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        // This request read the head while it was still the older commit,
        // then got the lock after the newer install was queued.
        $this->headSequence = [self::OLDER];
        $result = $this->service()->handlePushEvent($this->pushPayload('main', self::OLDER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'already_scheduled'], $result);
        $live = $this->liveInstallTasks();
        $this->assertCount(1, $live);
        $this->assertStringContainsString('dev-bbbbbbb', (string) $live[0]['payload']);
        $this->assertSame('pending', $this->updateHistoryRepository->findRecent(10)[0]->status);
    }

    public function testAnInstallThatStartedWhileThisPushWaitedForTheLockIsNotJoinedBySecondOne(): void
    {
        $this->enableDev();
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;
        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));
        $newer = $this->updateHistoryRepository->findRecent(10)[0];

        // This request read the older head; while it compares and waits for
        // the lock, the newer install is claimed and starts (#1877 review).
        $this->headSequence = [self::OLDER];
        $client = $this->fakeClient(false, null, null, function () use ($newer): void {
            $this->updateHistoryRepository->setStatus($newer->id, 'backing_up');
        });
        $result = $this->service($client)->handlePushEvent($this->pushPayload('main', self::OLDER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'update_in_progress'], $result);
        $versions = array_map(static fn($row): string => $row->versionTo, $this->updateHistoryRepository->findRecent(10));
        $this->assertSame(['dev-bbbbbbb'], $versions, 'no install of the older commit beside the running one');
    }

    public function testABranchResetToTheInstalledVersionClosesTheInstallStillWaiting(): void
    {
        $this->enableDev();
        file_put_contents($this->basePath . '/VERSION', "dev-aaaaaaa\n");
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;
        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        // Force-pushed back to the installed commit before the install began.
        $this->branchHead = self::OLDER;
        $result = $this->service()->handlePushEvent($this->pushPayload('main', self::OLDER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'up_to_date'], $result);
        $this->assertSame([], $this->liveInstallTasks(), 'the install against the branch is cancelled');
        $row = $this->updateHistoryRepository->findRecent(10)[0];
        $this->assertSame('dev-bbbbbbb', $row->versionTo);
        $this->assertSame('skipped', $row->status);
        $this->assertStringContainsString('revenue à la version installée', (string) $row->errorMessage);
    }

    public function testAFailedSecondReadLeavesTheQueuedInstallAlone(): void
    {
        $this->enableDev();
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;
        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        // First read: the older head; second read under the lock: GitHub fails.
        $this->headSequence = [self::OLDER, ''];
        $result = $this->service()->handlePushEvent($this->pushPayload('main', self::OLDER));

        $this->assertSame(['status' => 'ignored', 'reason' => 'head_unavailable'], $result);
        $live = $this->liveInstallTasks();
        $this->assertCount(1, $live);
        $this->assertStringContainsString('dev-bbbbbbb', (string) $live[0]['payload']);
        $this->assertSame('pending', $this->updateHistoryRepository->findRecent(10)[0]->status);
    }

    public function testTheHeadReadAgainUnderTheLockIsTheOneRecordedAsSeen(): void
    {
        $this->settings->register('update_dev_checked_at', '', 'text', 'L', 'D');
        $this->settings->register('update_dev_latest_version', '', 'text', 'L', 'D');
        $this->settings->register('update_dev_checked_source', '', 'text', 'L', 'D');
        $this->enableDev();
        $this->headFollowsPush = false;
        $this->branchHead = self::NEWER;
        $this->service()->handlePushEvent($this->pushPayload('main', self::NEWER));

        $this->headSequence = [self::OLDER];
        $this->service()->handlePushEvent($this->pushPayload('main', self::OLDER));

        $this->settings->clearCache();
        $this->assertSame('dev-bbbbbbb', $this->settings->get('update_dev_latest_version'));
    }

    public function testTheCatchUpQueuesTheHeadTheBranchReachedDuringTheInstall(): void
    {
        $this->enableDev();
        file_put_contents($this->basePath . '/VERSION', "dev-aaaaaaa\n");
        $this->branchHead = self::NEWER;

        $result = $this->service()->catchUpDevBranch();

        $this->assertSame(['status' => 'ok'], $result);
        $live = $this->liveInstallTasks();
        $this->assertCount(1, $live);
        $this->assertStringContainsString('dev-bbbbbbb', (string) $live[0]['payload']);
        $this->assertStringContainsString('push_install', (string) $live[0]['payload']);
    }

    public function testTheCatchUpDoesNothingWhenTheBranchDidNotMove(): void
    {
        $this->enableDev();
        file_put_contents($this->basePath . '/VERSION', "dev-bbbbbbb\n");
        $this->branchHead = self::NEWER;

        $this->assertSame(['status' => 'ignored', 'reason' => 'up_to_date'], $this->service()->catchUpDevBranch());
        $this->assertSame([], $this->liveInstallTasks());
    }

    public function testTheCatchUpDoesNothingOffTheDevelopmentChannel(): void
    {
        $this->settings->set('auto_update_enabled', '1');
        $this->settings->set('auto_update_level', 'minor');
        $this->settings->clearCache();
        $this->branchHead = self::NEWER;

        $this->assertSame(['status' => 'ignored', 'reason' => 'dev_mode_disabled'], $this->service()->catchUpDevBranch());
        $this->assertSame(0, $this->headReads);
    }

    public function testADeliveryIsRecognisedTheSecondTime(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();

        $this->assertFalse($service->isRepeatedDelivery('72d3162e-cc78-11e3-81ab-4c9367dc0958'));
        $this->assertTrue($service->isRepeatedDelivery('72d3162e-cc78-11e3-81ab-4c9367dc0958'));
        $this->assertTrue($service->isRepeatedDelivery('72D3162E-CC78-11E3-81AB-4C9367DC0958'), 'case does not matter');
        $this->assertFalse($service->isRepeatedDelivery('72d3162e-cc78-11e3-81ab-4c9367dc0959'));
    }

    public function testOnlyTheLatestDeliveriesAreRemembered(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();

        for ($i = 0; $i <= 50; $i++) {
            $service->isRepeatedDelivery(sprintf('%08x', $i));
        }

        $this->assertFalse($service->isRepeatedDelivery('00000000'), 'the oldest was forgotten');
        $this->assertTrue($service->isRepeatedDelivery(sprintf('%08x', 50)));
    }

    public function testTwoProcessesWithWarmCachesNeverDropEachOthersDelivery(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        // Two PHP processes: each read its settings at bootstrap, before
        // either took the lock (#1877 review).
        $settingsB = new SettingService(new SettingRepository($this->pdo));
        $settingsB->get(GitHubWebhookService::RECENT_DELIVERIES_KEY);
        $this->settings->get(GitHubWebhookService::RECENT_DELIVERIES_KEY);
        $serviceB = new GitHubWebhookService(
            $settingsB,
            new SchedulerService($this->schedulerRepository),
            $this->updateHistoryRepository,
            new JournalService(new JournalRepository($this->pdo)),
            $this->basePath,
            $this->fakeClient()
        );

        $this->service()->isRepeatedDelivery('aaaaaaaa');
        $serviceB->isRepeatedDelivery('bbbbbbbb');

        $fresh = new SettingService(new SettingRepository($this->pdo));
        $remembered = json_decode((string) $fresh->get(GitHubWebhookService::RECENT_DELIVERIES_KEY), true);
        $this->assertSame(['aaaaaaaa', 'bbbbbbbb'], array_column($remembered, 'id'));
    }

    /** The stored list, whatever mix of reserved and confirmed entries it holds. */
    private function rememberedDeliveries(): array
    {
        $fresh = new SettingService(new SettingRepository($this->pdo));

        return json_decode((string) $fresh->get(GitHubWebhookService::RECENT_DELIVERIES_KEY), true);
    }

    /** Makes every reservation older than the window, as if time had passed. */
    private function ageEveryReservation(): void
    {
        $aged = array_map(
            static fn($entry) => is_array($entry)
                ? ['id' => $entry['id'], 'at' => time() - GitHubWebhookService::DELIVERY_RESERVATION_SECONDS - 5]
                : $entry,
            $this->rememberedDeliveries()
        );
        $this->settings->setInternal(GitHubWebhookService::RECENT_DELIVERIES_KEY, (string) json_encode($aged));
    }

    /**
     * Issue #1878: the processing failed AND the clean-up failed (the database
     * was still down): nothing took the reservation back. GitHub's redelivery,
     * once the reservation has lapsed, is acted on — it used to be answered
     * `duplicate_delivery` for ever.
     */
    public function testAReservationNobodyConfirmedOrTookBackLapsesAndTheRedeliveryIsActedOn(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();
        $this->assertFalse($service->isRepeatedDelivery('aaaaaaaa'));
        // A retry racing the first attempt is still a repeat.
        $this->assertTrue($service->isRepeatedDelivery('aaaaaaaa'));

        $this->ageEveryReservation();

        $this->assertFalse($service->isRepeatedDelivery('aaaaaaaa'), 'acted on again');
        $this->assertTrue($service->isRepeatedDelivery('aaaaaaaa'), 'and reserved afresh');
        $this->assertCount(1, $this->rememberedDeliveries(), 'one entry for the delivery, not two');
    }

    public function testAConfirmedDeliveryStaysARepeatWhateverTheTimePassed(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();
        $service->isRepeatedDelivery('aaaaaaaa');
        $service->confirmDelivery('AAAAAAAA');

        $this->ageEveryReservation();

        $this->assertSame(['aaaaaaaa'], $this->rememberedDeliveries(), 'confirmed: a plain identifier');
        $this->assertTrue($service->isRepeatedDelivery('aaaaaaaa'));
    }

    public function testConfirmingADeliveryNobodyReservedChangesNothing(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();
        $service->isRepeatedDelivery('aaaaaaaa');

        $service->confirmDelivery('bbbbbbbb');
        $service->confirmDelivery('');

        $this->assertSame(['aaaaaaaa'], array_column($this->rememberedDeliveries(), 'id'));
        $this->assertFalse($service->isRepeatedDelivery('bbbbbbbb'));
    }

    public function testAListWrittenBeforeReservationsReadsAsConfirmed(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $this->settings->setInternal(
            GitHubWebhookService::RECENT_DELIVERIES_KEY,
            (string) json_encode(['aaaaaaaa', 'bbbbbbbb'])
        );
        $service = $this->service();

        $this->assertTrue($service->isRepeatedDelivery('aaaaaaaa'));
        $this->assertFalse($service->isRepeatedDelivery('cccccccc'));
        $this->assertTrue($service->isRepeatedDelivery('bbbbbbbb'), 'the others are kept');
    }

    public function testAMalformedStoredListIsReadAsEmpty(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $this->settings->setInternal(
            GitHubWebhookService::RECENT_DELIVERIES_KEY,
            (string) json_encode([['id' => 'aaaaaaaa'], 42, ['id' => 7, 'at' => 1], 'bbbbbbbb'])
        );

        $this->assertFalse($this->service()->isRepeatedDelivery('aaaaaaaa'));
        $this->assertTrue($this->service()->isRepeatedDelivery('bbbbbbbb'));
    }

    public function testAForgottenDeliveryIsActedOnWhenGitHubRetriesIt(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();
        $service->isRepeatedDelivery('aaaaaaaa');
        $service->isRepeatedDelivery('bbbbbbbb');

        $service->forgetDelivery('AAAAAAAA');

        $this->assertFalse($service->isRepeatedDelivery('aaaaaaaa'), 'the retry is acted on');
        $this->assertTrue($service->isRepeatedDelivery('bbbbbbbb'), 'the others are kept');
    }

    public function testADeliveryWithoutAnIdentifierIsNeverARepeat(): void
    {
        $this->settings->register(GitHubWebhookService::RECENT_DELIVERIES_KEY, '', 'text', 'D', 'D');
        $service = $this->service();

        $this->assertFalse($service->isRepeatedDelivery(''));
        $this->assertFalse($service->isRepeatedDelivery(''));
        $this->assertFalse($service->isRepeatedDelivery('not a delivery id'));
    }

    public function testAnUnregisteredDeliverySettingDoesNotBreakTheWebhook(): void
    {
        $service = $this->service();

        $this->assertFalse($service->isRepeatedDelivery('72d3162e-cc78-11e3-81ab-4c9367dc0958'));
        $this->assertFalse($service->isRepeatedDelivery('72d3162e-cc78-11e3-81ab-4c9367dc0958'));
    }
}
