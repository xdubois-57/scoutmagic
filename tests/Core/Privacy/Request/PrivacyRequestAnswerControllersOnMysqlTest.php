<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request;

use Core\Config\AppClock;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\PrivacyRequestController;
use Core\Http\Controller\PrivacyRequestCopyController;
use Core\Http\Controller\PrivacyRequestErasureController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\Request\Copy\PrivacyExportArchive;
use Core\Privacy\Request\Copy\PrivacyExportRepository;
use Core\Privacy\Request\Copy\PrivacyExportService;
use Core\Privacy\Request\PrivacyRequestErasureService;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Scheduler\TaskContext;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * The pages that answer a request (chantier RGPD, IT-11) through their
 * controllers, on the engine production runs: the review shows the data
 * escaped, the preparation shows the password in its own answer and never
 * stores it in the session, the status says no name, the download streams
 * the archive once and deletes it, and the erasure page asks for the counts
 * before it erases anything.
 */
#[Group('database')]
final class PrivacyRequestAnswerControllersOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;

    private EncryptionService $encryption;

    private string $storage;

    private int $accountId;

    private int $yearId;

    private PrivacyRequestService $requests;

    private PrivacyRequestCopyController $copy;

    private PrivacyRequestErasureController $erasure;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
        $this->storage = sys_get_temp_dir() . '/privacy-pages-' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0777, true);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $this->accountId = $accounts->create('demandes@test.be', true)->id;
        AuthSession::login($this->accountId, 'demandes@test.be', 'superadmin');
        // The scout year under way whenever this runs: the erasure page's
        // « active member » warning depends on it not having ended.
        $now = AppClock::now();
        $start = (int) $now->format('Y') - ((int) $now->format('n') < 9 ? 1 : 0);
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
            ->execute([$start . '-' . ($start + 1), $start . '-09-01', ($start + 1) . '-08-31']);
        $this->yearId = (int) $this->pdo->lastInsertId();

        $journal = new JournalService(new JournalRepository($this->pdo));
        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            $journal,
            new SettingService(new SettingRepository($this->pdo)),
            $accounts,
            $this->storage,
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
        $this->requests = new PrivacyRequestService(
            new PrivacyRequestRepository($this->pdo, $this->encryption),
            new PrivacySubjectRepository($this->pdo, $this->encryption),
            $accounts,
            null,
            new PrivacyExportRepository($this->pdo, $this->encryption),
            new PrivacyExportArchive($this->storage, $this->encryption)
        );
        $twig = TestTwig::create();
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('current_path', PrivacyRequestController::PATH);
        $twig->addGlobal('route_breadcrumb', ['label' => 'Copie des données', 'parents' => ['Configuration']]);
        $twig->addGlobal('route_breadcrumb_ancestors', [['label' => 'RGPD', 'url' => '/config/rgpd']]);
        $this->copy = new PrivacyRequestCopyController($twig, $this->requests, PrivacyExportService::fromContext($context), $journal);
        $this->erasure = new PrivacyRequestErasureController($twig, $this->requests, PrivacyRequestErasureService::fromContext($context), $journal);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        exec('rm -rf ' . escapeshellarg($this->storage));
    }

    public function testTheReviewShowsEveryBlockEscapedWithItsCheckboxesAndIsJournaledInNumbers(): void
    {
        $lea = $this->member('Léa', '<b>Dupont</b>');
        $id = $this->filed('access', $lea);

        $response = $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $body = $response->getBody();
        $this->assertStringContainsString('&lt;b&gt;Dupont&lt;/b&gt;', $body);
        $this->assertStringNotContainsString('<b>Dupont</b>', $body);
        $this->assertMatchesRegularExpression('/name="discard_block\[\]" value="0\.0"/', $body);
        $this->assertMatchesRegularExpression('/name="fingerprint" value="[a-f0-9]{64}"/', $body);
        $this->assertStringContainsString('Préparer la copie chiffrée', $body);
        $line = $this->journal('privacy_export_reviewed');
        // by key: MySQL 8 hands a JSON column back in its own key order
        $context = $line['context'];
        ksort($context);
        $this->assertSame(['failures' => 0, 'modules' => 1, 'request_id' => $id], $context);
        $this->assertStringNotContainsString('Dupont', (string) json_encode($line));
    }

    public function testThePasswordIsInThePreparationsOwnAnswerAndNowhereElse(): void
    {
        $id = $this->filed('access', $this->member('Léa', 'Dupont'));
        preg_match('/name="fingerprint" value="([a-f0-9]{64})"/', $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id])->getBody(), $m);

        $response = $this->copy->prepare($this->post($id, '/copie', ['fingerprint' => $m[1], 'masks' => '', 'review_complete' => '1']), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode(), 'Rendered, not redirected: the password is never in a flash.');
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertMatchesRegularExpression('/id="rgpd-copy-password-value">([^<]{30,})</', $response->getBody());
        preg_match('/id="rgpd-copy-password-value">([^<]+)</', $response->getBody(), $password);
        $this->assertStringContainsString('data-under-way="1"', $response->getBody());
        $this->assertStringNotContainsString($password[1], (string) json_encode($_SESSION));
        $this->assertStringNotContainsString($password[1], (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll()));
        $this->assertStringNotContainsString($password[1], (string) $this->pdo->query('SELECT GROUP_CONCAT(COALESCE(payload, \'\')) FROM scheduled_actions')->fetchColumn());

        $again = $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id])->getBody();
        $this->assertStringNotContainsString($password[1], $again, 'Shown once.');

        $status = $this->copy->status($this->get($id, '/copie/etat'), ['id' => (string) $id]);
        $this->assertSame('no-store', $status->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame(
            ['status' => 'pending', 'label' => 'En attente de préparation', 'ready' => false, 'under_way' => true, 'failure' => null],
            json_decode($status->getBody(), true)
        );
    }

    public function testAForgedReviewIsRefusedWith422AndQueuesNothing(): void
    {
        $id = $this->filed('access', $this->member('Léa', 'Dupont'));

        $response = $this->copy->prepare($this->post($id, '/copie', ['fingerprint' => str_repeat('0', 64)]), ['id' => (string) $id]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('ont changé depuis l&#039;affichage de la relecture', $response->getBody());
        $this->assertStringNotContainsString('rgpd-copy-password', $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_exports')->fetchColumn());
    }

    public function testARefusedReviewComesBackWithItsChoicesAndAFirstOneDoesNotAsk(): void
    {
        $id = $this->filed('access', $this->member('Léa', 'Dupont'));
        $page = $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id])->getBody();
        preg_match('/name="fingerprint" value="([a-f0-9]{64})"/', $page, $m);
        preg_match('/name="discard_record\[\]" value="([0-9.]+)"/', $page, $record);
        $this->assertNotEmpty($record);
        $this->assertDoesNotMatchRegularExpression('/id="rgpd-copy-review"\s+data-confirm/', $page, 'No copy yet: nothing is replaced.');
        $this->assertMatchesRegularExpression('/<input type="hidden" name="review_complete" value="1">\s*<\/form>/', $page, 'The last field.');

        // One passage too short: the review comes back as it was posted.
        $response = $this->copy->prepare($this->post($id, '/copie', [
            'fingerprint' => $m[1],
            'discard_record' => [$record[1]],
            'masks' => "Paul Martin\nx",
            'review_complete' => '1',
        ]), ['id' => (string) $id]);

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString("Paul Martin\nx</textarea>", $body);
        $this->assertMatchesRegularExpression('/value="' . preg_quote($record[1], '/') . '" id="[^"]+" checked>/', $body);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_exports')->fetchColumn());

        // Posted on other data: the passages come back, the ticks do not —
        // a position names another line there.
        $stale = $this->copy->prepare($this->post($id, '/copie', [
            'fingerprint' => str_repeat('0', 64),
            'discard_record' => [$record[1]],
            'masks' => 'Paul Martin',
            'review_complete' => '1',
        ]), ['id' => (string) $id])->getBody();
        $this->assertStringContainsString('Paul Martin</textarea>', $stale);
        $this->assertStringNotContainsString(' checked>', $stale);
    }

    public function testTheDownloadStreamsTheArchiveOnceAndDeletesIt(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $id = $this->filed('access', $this->member('Léa', 'Dupont'));
        preg_match('/name="fingerprint" value="([a-f0-9]{64})"/', $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id])->getBody(), $m);
        $this->copy->prepare($this->post($id, '/copie', ['fingerprint' => $m[1], 'review_complete' => '1']), ['id' => (string) $id]);
        $exportId = (int) $this->pdo->query('SELECT id FROM privacy_exports')->fetchColumn();
        (new \Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler())->handle(['export_id' => $exportId], $this->contextForTask());
        $ready = $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id])->getBody();
        $this->assertStringContainsString('rgpd-copy-download', $ready);
        $this->assertMatchesRegularExpression(
            '/id="rgpd-copy-review"\s+data-confirm="Préparer une nouvelle copie \?/',
            $ready,
            'Preparing again deletes the copy that is ready: it asks first.'
        );

        $response = $this->copy->download($this->post($id, '/copie/telecharger', []), ['id' => (string) $id]);

        // Not spent yet (issue #1748): the answer waits for the transfer to
        // be accepted — the installed application may still refuse it.
        $this->assertTrue($response->hasPendingAcceptance());
        $this->assertSame('ready', $this->pdo->query('SELECT status FROM privacy_exports')->fetchColumn());
        $response = $response->settle();

        $this->assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        $this->assertSame('application/zip', $headers['Content-Type'] ?? null);
        $this->assertSame('attachment; filename="copie-donnees-demande-' . $id . '.zip"', $headers['Content-Disposition'] ?? null);
        $this->assertSame('no-store', $headers['Cache-Control'] ?? null);
        $file = $response->getBodyFilePath();
        $this->assertNotNull($file);
        $this->assertStringStartsWith($this->storage . '/' . PrivacyExportArchive::DIRECTORY . '/', $file);
        $this->assertTrue($response->deletesBodyFileAfterSend(), 'Deleted once sent.');
        unlink($file);
        $this->assertSame('downloaded', $this->pdo->query('SELECT status FROM privacy_exports')->fetchColumn());

        $second = $this->copy->download($this->post($id, '/copie/telecharger', []), ['id' => (string) $id]);
        $this->assertSame(302, $second->getStatusCode());
        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
    }

    /**
     * Issue #1748: a transfer the installed application refuses leaves the
     * copy ready and downloadable. The refusal never settles the answer.
     */
    public function testARefusedTransferLeavesTheCopyReadyToDownload(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $id = $this->readyCopy();
        $response = $this->copy->download($this->post($id, '/copie/telecharger', []), ['id' => (string) $id]);
        $inPlace = $response->getBodyFilePath();
        $this->assertNotNull($inPlace);
        $this->assertFalse($response->deletesBodyFileAfterSend(), 'The archive is not deleted before it is spent.');

        // The answer is dropped, as the interceptor drops it when it refuses.
        unset($response);

        $this->assertFileExists($inPlace);
        $this->assertSame('ready', $this->pdo->query('SELECT status FROM privacy_exports')->fetchColumn());
        $again = $this->copy->download($this->post($id, '/copie/telecharger', []), ['id' => (string) $id]);
        $this->assertSame(200, $again->getStatusCode(), 'The copy downloads.');
        $file = $again->settle()->getBodyFilePath();
        $this->assertNotNull($file);
        unlink($file);
    }

    /**
     * Two downloads cleared at once: the first to settle spends the copy,
     * the other is told so and nothing is sent.
     */
    public function testTheSecondOfTwoConcurrentDownloadsIsRefusedWithoutAFile(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $id = $this->readyCopy();
        $first = $this->copy->download($this->post($id, '/copie/telecharger', []), ['id' => (string) $id]);
        $second = $this->copy->download($this->post($id, '/copie/telecharger', []), ['id' => (string) $id]);

        $sent = $first->settle();
        $refused = $second->settle();

        $this->assertSame(200, $sent->getStatusCode());
        $this->assertNotNull($sent->getBodyFilePath());
        $this->assertSame(302, $refused->getStatusCode(), 'The copy was spent by the other: a page, not a file.');
        $this->assertNull($refused->getBodyFilePath());
        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        unlink((string) $sent->getBodyFilePath());
    }

    public function testTheRequestPageOffersTheCopyOrTheErasureByType(): void
    {
        $lea = $this->member('Léa', 'Dupont');
        $controller = new PrivacyRequestController(TestTwig::create(), $this->requests, new JournalService(new JournalRepository($this->pdo)));
        $access = $this->filed('access', $lea);
        $erasure = $this->filed('erasure', $lea);

        $accessPage = $controller->show($this->get($access, ''), ['id' => (string) $access])->getBody();
        $erasurePage = $controller->show($this->get($erasure, ''), ['id' => (string) $erasure])->getBody();

        $this->assertStringContainsString('href="/config/rgpd/demandes/' . $access . '/copie"', $accessPage);
        $this->assertStringNotContainsString('/effacement"', $accessPage);
        $this->assertStringContainsString('href="/config/rgpd/demandes/' . $erasure . '/effacement"', $erasurePage);
        $this->assertStringNotContainsString('/copie"', $erasurePage);
    }

    public function testTheErasurePageCitesTheCountsAndErasesOnlyOnTheExactConfirmation(): void
    {
        $lea = $this->member('Léa', 'Dupont');
        $id = $this->filed('erasure', $lea);

        $page = $this->erasure->show($this->get($id, '/effacement'), ['id' => (string) $id]);

        $this->assertSame(200, $page->getStatusCode());
        $body = $page->getBody();
        $this->assertStringContainsString('le prochain import', $body, 'An active member: the page warns.');
        preg_match('/name="token" value="([a-f0-9]{64})"/', $body, $token);
        preg_match('/Tapez « (EFFACER \d+) » pour confirmer/', $body, $expected);
        $this->assertNotEmpty($token);
        $this->assertNotEmpty($expected);
        $this->assertMatchesRegularExpression('/J\'efface définitivement cette personne : \d+ donnée\(s\) supprimée\(s\)/', $body);
        $this->assertMatchesRegularExpression(
            '/id="rgpd-erasure-confirm"\s+data-confirm="Effacer définitivement cette personne \? \d+ donnée\(s\) supprimée\(s\)/',
            $body,
            'The site\'s dialog asks once more before the POST that deletes.'
        );
        $this->assertSame($id, $this->journal('privacy_erasure_previewed')['context']['request_id']);

        $refused = $this->erasure->execute($this->post($id, '/effacement', [
            'revision' => '1', 'token' => $token[1], 'confirmation' => 'EFFACER', 'acknowledged' => '1',
        ]), ['id' => (string) $id]);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM members')->fetchColumn());

        $done = $this->erasure->execute($this->post($id, '/effacement', [
            'revision' => '1', 'token' => $token[1], 'confirmation' => $expected[1], 'acknowledged' => '1',
        ]), ['id' => (string) $id]);
        $this->assertSame(302, $done->getStatusCode());
        $this->assertSame(PrivacyRequestController::PATH . '/' . $id, $done->getHeaders()['Location'] ?? null);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM members')->fetchColumn());
        $this->assertSame('request', $this->journal('privacy_erasure_done')['context']['origin']);
    }

    /** A copy built and ready, the request id. */
    private function readyCopy(): int
    {
        $id = $this->filed('access', $this->member('Léa', 'Dupont'));
        preg_match('/name="fingerprint" value="([a-f0-9]{64})"/', $this->copy->show($this->get($id, '/copie'), ['id' => (string) $id])->getBody(), $m);
        $this->copy->prepare($this->post($id, '/copie', ['fingerprint' => $m[1], 'review_complete' => '1']), ['id' => (string) $id]);
        $exportId = (int) $this->pdo->query('SELECT id FROM privacy_exports')->fetchColumn();
        (new \Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler())->handle(['export_id' => $exportId], $this->contextForTask());

        return $id;
    }

    private function contextForTask(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storage,
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
    }

    private function member(string $first, string $last): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['DESK-' . bin2hex(random_bytes(3))]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->yearId,
            $this->encryption->encrypt($first, 'member_years.first_name'),
            $this->encryption->encrypt($last, 'member_years.last_name'),
        ]);

        return $memberId;
    }

    private function filed(string $type, int $memberId): int
    {
        return $this->requests->create([
            'type' => $type,
            'subject_kind' => 'member',
            'subject_member_id' => (string) $memberId,
            'subject_email' => '',
            'requester' => '',
            'details' => '',
            'received_on' => (new \DateTimeImmutable())->format('Y-m-d'),
            'extension_notified_on' => '',
        ], new \DateTimeImmutable())->requestId;
    }

    private function get(int $id, string $suffix): Request
    {
        return new Request('GET', PrivacyRequestController::PATH . '/' . $id . $suffix, [], [], [], []);
    }

    /** @param array<string, string> $fields */
    private function post(int $id, string $suffix, array $fields): Request
    {
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', PrivacyRequestController::PATH . '/' . $id . $suffix, [], $fields + ['_csrf_token' => $token], [], []);
    }

    /** @return array{level: string, context: array<string, mixed>} */
    private function journal(string $type): array
    {
        $statement = $this->pdo->prepare("SELECT level, context FROM event_log WHERE event_type = ? ORDER BY id DESC LIMIT 1");
        $statement->execute([$type]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "No journal line {$type}.");
        $context = json_decode((string) $row['context'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($context);

        return ['level' => (string) $row['level'], 'context' => $context];
    }
}
