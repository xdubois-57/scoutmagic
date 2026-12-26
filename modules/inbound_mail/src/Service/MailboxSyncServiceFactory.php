<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Core\Security\UserAccountRepository;
use Core\Storage\DiskBudget;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;

/**
 * The one place a `MailboxSyncService` is assembled (issue #1489).
 *
 * « Relever le courrier maintenant » and the scheduled relève used to build
 * their own, in two composition roots. Every optional dependency the
 * service grew was then one more argument that could be filled on one path
 * and left `null` on the other — the analysis journal (#1406), the storage
 * quota (#1534), the alert — and nothing in the service could tell: the
 * omission is in the wiring, which no unit test reaches.
 *
 * Both paths now call {@see self::create()}, so a dependency added here
 * reaches both at once, and a difference between them has nowhere to hide:
 * it is a parameter of this method, with its reason beside it.
 *
 * **There is no such parameter today.** The manual relève once went without
 * the superadmin's quota alert, on the reasoning that the chief who pressed
 * the button is reading the page. That was a difference of behaviour
 * nobody could see from the outside: a quota reached during a manual
 * relève left the unit unwarned for up to a day, because the alert is
 * throttled to once a day across both paths and the scheduled pass that
 * would have sent it had not yet run. It is the same alert, throttled by
 * the same stamp.
 */
final class MailboxSyncServiceFactory
{
    /**
     * @param \PDO $pdo the connection the repositories read and write through
     * @param string $storagePath where attachments are stored
     * @param NotificationService|null $notifications who the quota alert is sent through;
     *        null sends none (a test, or a host with notifications switched off)
     * @param MailboxClientFactory|null $clientFactory only a test passes one, to feed the sync
     *        from a scripted mailbox rather than a network; no path may use it to differ
     */
    public static function create(
        \PDO $pdo,
        EncryptionService $encryption,
        string $storagePath,
        SettingService $settings,
        JournalService $journal,
        MessageConsumerRegistry $registry,
        ?NotificationService $notifications,
        ?MailboxClientFactory $clientFactory = null,
        int $passBudgetSeconds = MailboxSyncService::PASS_BUDGET_SECONDS
    ): MailboxSyncService {
        $mailboxes = new InboundMailboxRepository($pdo, $encryption);
        $messages = new InboundMessageRepository($pdo, $encryption);
        $files = new FileRepository($pdo);
        $encryptedFiles = new EncryptedFileStorageService($files, $encryption, $storagePath);

        return new MailboxSyncService(
            $mailboxes,
            $messages,
            $registry,
            new MessageContentSanitizer(new HtmlSanitizer()),
            new AttachmentPolicy(),
            new MailboxErrorFormatter(),
            $clientFactory ?? new MailboxClientFactory(),
            new AnalysisResultApplier($messages),
            // A received mail's attachments are stored encrypted (issue #1733).
            new UploadHandler($files, $storagePath, new DiskBudget($storagePath, $settings), $encryptedFiles),
            self::quota($pdo, $encryption, $settings, $journal, $notifications, $messages),
            $encryptedFiles,
            // One journal line per message stored, saying what each
            // module made of it. A null here also CLEARS the consumers'
            // journal, since the sync service hands its own to the registry.
            new AnalysisJournal($journal),
            // The signed reply addresses this site minted, read off the
            // recipients before any consumer is asked (§8.58).
            new ReplyAddressService($mailboxes, $encryption, $settings),
            journal: $journal,
            maxMessageMb: self::maxMessageMb($settings),
            passBudgetSeconds: $passBudgetSeconds
        );
    }

    /**
     * `inbound_mail_max_message_mb`, or null for the default when it is
     * not a whole number between 1 and 1 000 (#1542). Never « no ceiling »:
     * the ceiling is what keeps one message from exhausting the host.
     */
    public static function maxMessageMb(SettingService $settings): ?int
    {
        $value = trim((string) ($settings->get('inbound_mail_max_message_mb', 'inbound_mail', '') ?? ''));
        if (preg_match('/^\d{1,4}$/', $value) !== 1) {
            return null;
        }
        $megabytes = (int) $value;

        return $megabytes >= 1 && $megabytes <= 1000 ? $megabytes : null;
    }

    /**
     * The disk ceiling and the intake budget (D5, issue #1534).
     *
     * The alert is a CLOSURE rather than the notification service itself,
     * so the quota logic stays testable without a mail stack.
     */
    private static function quota(
        \PDO $pdo,
        EncryptionService $encryption,
        SettingService $settings,
        JournalService $journal,
        ?NotificationService $notifications,
        InboundMessageRepository $messages
    ): StorageQuotaService {
        return new StorageQuotaService(
            $messages,
            $settings,
            new SettingRepository($pdo),
            $journal,
            $notifications === null ? null : static function (int $quotaMb, int $purged) use (
                $pdo,
                $encryption,
                $notifications
            ): void {
                // Only a superadmin can raise the quota or buy space, so
                // only a superadmin is told. Nothing about any message is
                // named — a count and a number of megabytes (§8.6).
                $accounts = new UserAccountRepository($pdo, $encryption);
                foreach ($accounts->findSuperAdmins() as $entry) {
                    $notifications->notify(
                        $entry['account']->id,
                        'Espace de stockage du courrier entrant saturé',
                        sprintf(
                            'La limite de %d Mo est atteinte : les pièces jointes entrantes ne sont plus '
                            . 'enregistrées. %d message(s) sans association ont été purgés pour libérer de '
                            . 'la place. Les messages eux-mêmes restent conservés.',
                            $quotaMb,
                            $purged
                        ),
                        '/config/settings'
                    );
                }
            }
        );
    }
}
