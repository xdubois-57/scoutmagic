<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/*
 * One collection pass over a box holding a hostile message, then an ordinary
 * one, through the production mail library — in its own process, because what
 * is asserted is that it neither runs out of the reference host's memory nor
 * of time, and neither can be caught from inside.
 *
 *   php -d memory_limit=128M collect_worker.php <file holding the raw message>
 *
 * Prints one JSON object. Command line only.
 */

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Config\SettingService;
use Core\Config\SettingRepository;
use Modules\InboundMail\Client\ImapMailboxClient;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Service\MailboxClientFactory;
use Modules\InboundMail\Service\MailboxSyncServiceFactory;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\Client\ScriptedImapManager;
use Tests\Modules\InboundMail\Client\ScriptedImapServer;
use Tests\Modules\InboundMail\HostileMail\HostileMail;
use Tests\Modules\InboundMail\InboundMailTestHelper;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$pdo = DatabaseTestHelper::createTestDatabase();
InboundMailTestHelper::createTables($pdo);
$encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
$settings = new SettingService(new SettingRepository($pdo));
$storage = $argv[1] . '.storage';
mkdir($storage, 0700, true);

$server = new ScriptedImapServer();
$server->folders['INBOX'] = [
    5 => (string) file_get_contents($argv[1]),
    6 => HostileMail::ordinary(),
];
$clients = new MailboxClientFactory();
$clients->register(ProviderType::FAKE, new ImapMailboxClient(new ScriptedImapManager($server)));

$mailboxes = new InboundMailboxRepository($pdo, $encryption);
$mailboxes->create(ProviderType::FAKE, 'imap.test', 993, 'ssl', 'unite@example.be', 'secret', ['INBOX'], true);

$service = MailboxSyncServiceFactory::create(
    $pdo,
    $encryption,
    $storage,
    $settings,
    new JournalService(new JournalRepository($pdo)),
    new MessageConsumerRegistry(),
    null,
    $clients
);

memory_reset_peak_usage();
// A pass out of time leaves the rest to the next: each is measured alone.
$seconds = 0.0;
for ($pass = 0; $pass < 2; $pass++) {
    $started = microtime(true);
    $report = $service->syncAll(new DateTimeImmutable('2027-07-12 10:00:00'));
    $seconds = max($seconds, microtime(true) - $started);
    if (!$report->stoppedOnBudget) {
        break;
    }
}

$rows = [];
foreach ($pdo->query('SELECT * FROM inbound_messages ORDER BY imap_uid')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $rows[] = [
        'uid' => (int) $row['imap_uid'],
        'subject' => $encryption->decrypt((string) $row['subject_encrypted'], 'inbound_messages.subject'),
        'from' => $encryption->decrypt((string) $row['from_email_encrypted'], 'inbound_messages.from_email'),
        'html_bytes' => strlen(
            $encryption->decrypt((string) $row['body_html_encrypted'], 'inbound_messages.body_html')
        ),
        'unread_reason' => $row['unread_reason'] ?? null,
        'size_bytes' => $row['size_bytes'] ?? null,
    ];
}
$attachments = $pdo->query(
    'SELECT omission_reason, COUNT(*) FROM inbound_message_attachments GROUP BY omission_reason'
)->fetchAll(PDO::FETCH_NUM);

echo json_encode([
    'rows' => $rows,
    'attachments' => array_map(static fn(array $a): array => [$a[0], (int) $a[1]], $attachments),
    'seconds' => round($seconds, 2),
    'peak_mb' => round(memory_get_peak_usage() / 1024 / 1024, 1),
], JSON_THROW_ON_ERROR);
