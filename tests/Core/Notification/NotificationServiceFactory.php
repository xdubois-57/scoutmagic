<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;

/**
 * A real NotificationService over the test database, with no Web Push
 * transport — for a test whose subject is something that takes devices
 * away or lists them (issue #1531: « Déconnecter partout », a password
 * reset, « Mon compte »), where what must be asserted is the rows left in
 * `push_subscriptions`, not a mock's call.
 *
 * Not a TestCase — it holds no assertions and runs no tests.
 */
final class NotificationServiceFactory
{
    public static function overTestDatabase(\PDO $pdo, EncryptionService $encryption): NotificationService
    {
        return new NotificationService(
            new NotificationRepository($pdo, $encryption),
            new PushSubscriptionRepository($pdo, $encryption),
            new NotificationPreferenceRepository($pdo),
            null,
            new SettingService(new SettingRepository($pdo)),
            new JournalService(new JournalRepository($pdo)),
            new SchedulerService(new SchedulerRepository($pdo)),
            new UserAccountRepository($pdo, $encryption)
        );
    }
}
