<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Task;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\Repository\UnitStaffSectionRepository;
use Core\Member\UnitStaffSectionService;
use Core\Member\MemberProfile;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Module\ModuleManager;
use Core\Module\SectionResponsableProvider;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskCapabilities;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\SosStaff\Api\ForwardingState;
use Modules\SosStaff\Api\PhoneProviderInterface;
use Modules\SosStaff\Api\ProviderException;
use Modules\SosStaff\Repository\OnCallAssignment;
use Modules\SosStaff\Repository\OnCallRepository;
use Modules\SosStaff\Repository\SosSettingsRepository;
use Modules\SosStaff\Service\SosSettingsService;
use Modules\SosStaff\Task\SosTaskServices;
use Modules\SosStaff\Task\ApplyRedirectHandler;
use Modules\SosStaff\Task\ReconcileRedirectHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\SosStaff\SosStaffTestHelper;

/**
 * Issue #1102, parts 2 and 3: the line checked against the planning by the
 * scheduler itself — the real service graph SosTaskServices builds, the
 * real scheduler chains; only the operator's line and SMTP are replaced.
 *
 * Nobody is on duty in these tests, so the line is due on the default
 * number (+32470000099): what is checked is the comparison, the correction,
 * the retries and the alert, not the roster rule OnCallServiceTest covers.
 */
#[Group('database')]
final class ReconcileRedirectHandlerTest extends TestCase
{
    private const DEFAULT_NUMBER = '+32470000099';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private SchedulerRepository $tasks;
    private SchedulerService $scheduler;
    private SchedulerRunner $runner;
    private SettingService $settings;
    private int $year;
    private ForwardingState $forwarding;
    private bool $refuse = false;
    private TaskContext $context;
    private SectionResponsableProvider $responsables;
    /** The member year of the Staff d'U responsable, null for none. */
    private ?int $responsableMemberYearId = null;
    private bool $unreadable = false;
    /** An error nobody planned for, thrown by the operator's line (issue #1520). */
    private ?\Throwable $crash = null;
    /** @var list<string> */
    private array $changes = [];
    /** @var list<string> */
    private array $mailedTo = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SosStaffTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register('transition_hour', '10:00', 'text', 'Heure', 'desc', 'sos_staff');
        $this->settings->register('email_notifications_enabled', '0', 'boolean', 'Emails', 'desc', 'sos_staff');
        // Where the outage is remembered, as module.json declares it: the
        // attention point reads it, and it is what makes one alert per outage.
        $this->settings->register('redirect_last_failure_at', '', 'text', 'Échec', 'desc', 'sos_staff');
        // Who is on duty but unreachable (issue #1260): what keeps the urgent
        // attention point up, and what makes one alert per episode.
        $this->settings->register('redirect_unreachable_member_id', '', 'text', 'GSM', 'desc', 'sos_staff');
        // The coming duties nobody will hold (issue #1520).
        $this->settings->register('oncall_uncovered_duties', '', 'textarea', 'Gardes', 'desc', 'sos_staff');
        // Since when nobody at all can take the calls (issue #2039).
        $this->settings->register('redirect_no_destination_since', '', 'text', 'Destination', 'desc', 'sos_staff');
        $this->settings->register('redirect_last_check_at', '', 'text', 'Contrôle', 'desc', 'sos_staff');
        $this->year = (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->tasks = new SchedulerRepository($this->pdo);
        $this->scheduler = new SchedulerService($this->tasks);

        $this->forwarding = new ForwardingState(true, '+32470000001');
        $provider = $this->createStub(PhoneProviderInterface::class);
        $provider->method('readForwardingState')->willReturnCallback(function () {
            if ($this->crash !== null) {
                throw $this->crash;
            }
            if ($this->unreadable) {
                throw new ProviderException('Identifiants expirés.');
            }
            return $this->forwarding;
        });
        $provider->method('setForwarding')->willReturnCallback(function (string $number): void {
            if ($this->refuse) {
                throw new ProviderException('Opérateur indisponible.');
            }
            $this->changes[] = $number;
            $this->forwarding = new ForwardingState(true, $number);
        });
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('getEnabledModuleIds')->willReturn(['test_tools', 'trombinoscope']);
        $capabilities = new TaskCapabilities($modules);
        $capabilities->register(PhoneProviderInterface::class, 'test_tools', fn() => $provider);
        // The Staff d'U responsable (issue #1448), as the trombinoscope
        // designates one. Nobody until a test names somebody.
        $this->responsables = $this->responsableProvider();
        $capabilities->register(SectionResponsableProvider::class, 'trombinoscope', fn() => $this->responsables);

        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(function (string $to): void {
            $this->mailedTo[] = $to;
        });

        $this->runner = new SchedulerRunner($this->tasks, $journal);
        $this->runner->setTaskContext($this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $mail,
            $journal,
            $this->settings,
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            null,
            $capabilities
        ));
        $this->runner->registerHandler('sos_staff', 'apply_redirect', new ApplyRedirectHandler());
        $this->runner->registerHandler('sos_staff', 'reconcile_redirect', new ReconcileRedirectHandler());

        $default = $this->member('default', self::DEFAULT_NUMBER, 'chef@example.test');
        (new SosSettingsRepository($this->pdo))->saveDefaultNumberMember($default);
        (new UserAccountRepository($this->pdo, $this->encryption))->create('chef@example.test');
    }

    /**
     * The line rings somewhere the planning does not say — a transition
     * that failed, a change made at the operator: the hourly check puts it
     * back, and the chain carries on an hour later.
     */
    public function testTheHourlyCheckPutsADriftedLineBackAndRearmsItself(): void
    {
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame(['redirect_drift_detected' => 'warning'], $this->journal('redirect_drift_detected'));
        $next = $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY);
        self::assertCount(1, $next);
        self::assertGreaterThan(new \DateTimeImmutable('+50 minutes'), new \DateTimeImmutable($next[0]['run_at']));
        self::assertSame([], $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY));
    }

    /**
     * Issue #1520: each hourly check leaves its time behind — what tells
     * the chefs d'unité, when it grows old, that the scheduler stopped.
     */
    public function testTheHourlyCheckRecordsWhenItRan(): void
    {
        self::assertSame('', $this->settings->get('redirect_last_check_at', 'sos_staff', ''));
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $before = new \DateTimeImmutable('-1 second');

        $this->runner->processOverdue();

        $recorded = new \DateTimeImmutable((string) $this->settings->get('redirect_last_check_at', 'sos_staff', ''));
        self::assertGreaterThanOrEqual($before, $recorded);
    }

    /** A check that crashed records nothing: the line was not checked. */
    public function testACrashedCheckRecordsNothing(): void
    {
        $this->crash = new \RuntimeException('boom');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame('', $this->settings->get('redirect_last_check_at', 'sos_staff', ''));
    }

    public function testALineAlreadyWhereItShouldBeIsLeftAlone(): void
    {
        $this->forwarding = new ForwardingState(true, self::DEFAULT_NUMBER);
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([], $this->changes);
        self::assertSame([], $this->journal('redirect_drift_detected'));
    }

    /**
     * Issue #1448: nothing chosen, a responsable designated for the Staff
     * d'U. The page resolves the default number to them, and so must the
     * hourly check — a line already on their GSM is left alone, instead of
     * being « corrected » to the first member of the roster.
     */
    public function testALineOnTheResponsableIsLeftAloneWhenNothingWasChosen(): void
    {
        $this->pdo->exec('UPDATE sos_settings SET default_number_member_id = NULL');
        $this->designateResponsable('lead', '+32470000055');
        $this->forwarding = new ForwardingState(true, '+32470000055');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([], $this->changes);
        self::assertSame([], $this->journal('redirect_drift_detected'));
    }

    /**
     * Issue #1448: the page and the scheduled path, given the same
     * situation, resolve the same default number — the page's graph is the
     * one public/index.php builds, the other the one SosTaskServices builds.
     */
    public function testThePageAndTheScheduledPathResolveTheSameDefaultNumber(): void
    {
        $this->pdo->exec('UPDATE sos_settings SET default_number_member_id = NULL');
        $leadId = $this->designateResponsable('lead', '+32470000055');

        $page = new SosSettingsService(
            new \Modules\SosStaff\Repository\ExcludedSectionRepository($this->pdo),
            new SosSettingsRepository($this->pdo),
            $this->sectionService(),
            new \Core\Import\MemberYearRepository($this->pdo),
            new UnitStaffSectionService(new UnitStaffSectionRepository($this->pdo)),
            $this->settings,
            $this->responsables
        );
        $scheduled = SosTaskServices::build($this->context)->reconciler->expectedDestination($this->year);

        self::assertSame($leadId, $page->resolveDefaultNumberMemberId($this->year));
        self::assertSame($page->getDefaultNumber($this->year), $scheduled['number']);
        self::assertSame('+32470000055', $scheduled['number']);
    }

    /**
     * Issue #1448: the correction says why the line goes where it goes —
     * which step of the resolution answered, and who the line is leaving.
     * Ids and a word, never a number.
     */
    public function testTheCorrectionJournalsItsResolution(): void
    {
        $this->pdo->exec('UPDATE sos_settings SET default_number_member_id = NULL');
        $leaving = $this->member('leaving', '+32470000077', 'leaving@example.test');
        $this->designateResponsable('lead', '+32470000055');
        $this->forwarding = new ForwardingState(true, '+32470000077');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame(['+32470000055'], $this->changes);
        $row = $this->pdo->query(
            "SELECT context FROM event_log WHERE category = 'sos_staff' AND event_type = 'redirect_drift_detected'"
        )->fetchColumn();
        $context = json_decode((string) $row, true);
        self::assertSame('responsable', $context['resolution']);
        self::assertSame($leaving, $context['previous_member_id']);
        self::assertNull($context['expected_member_id']);
        self::assertStringNotContainsString('+3247', (string) $row);
    }

    /**
     * Issue #1448: on duty, but with a GSM that is no number (#1260) — the
     * calls go to the default number, and the journal says how that was
     * resolved rather than « planning ».
     */
    public function testAnUnreachableMemberOnDutyJournalsTheDefaultNumbersResolution(): void
    {
        $this->onDuty('unusable', '0470');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE category = 'sos_staff' AND event_type = 'redirect_drift_detected'"
        )->fetchColumn(), true);
        self::assertSame('explicit', $context['resolution']);
    }

    /**
     * Issue #1125: the operator answers in its own spelling (« 0032… ») — the
     * line is where it should be, and the hourly check leaves it alone
     * rather than « correcting » it every hour.
     */
    public function testALineOnTheRightNumberInTheOperatorsSpellingIsLeftAlone(): void
    {
        $this->forwarding = new ForwardingState(true, '0032470000099');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([], $this->changes);
        self::assertSame([], $this->journal('redirect_drift_detected'));
    }

    /**
     * Issue #1260 (which replaces the #1125 rule that left the line alone):
     * the member on duty has a Desk GSM that is no phone number. The hourly
     * check puts the line on the DEFAULT number instead of leaving it with
     * the previous holder, alerts the chefs d'unité once, and — it read the
     * operator first — still clears a failure recorded for an earlier outage.
     */
    public function testAnUnusableGsmOnDutySendsTheLineToTheDefaultNumber(): void
    {
        $baloo = $this->onDuty('baloo', '0470 12 34');
        $this->settings->setInternal('redirect_last_failure_at', '2026-01-01 10:00:00', 'sos_staff');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes, 'never left with the previous holder');
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame(
            ['redirect_planned_gsm_unusable' => 'warning'],
            $this->journal('redirect_planned_gsm_unusable')
        );
        self::assertSame((string) $baloo, $this->settings->get('redirect_unreachable_member_id', 'sos_staff', ''));
        self::assertSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));
    }

    /** One alert per episode, and the signal stays up while the GSM is wrong. */
    public function testTheUnusableGsmIsAlertedOnceAndTheSignalStaysUp(): void
    {
        $baloo = $this->onDuty('baloo', '0470 12 34');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $this->runner->processOverdue();

        // An hour later: the line is on the default number, the plan says the
        // default number — aligned — and Desk still holds the wrong GSM.
        $next = $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY);
        $this->makeDue((int) $next[0]['id']);
        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame((string) $baloo, $this->settings->get('redirect_unreachable_member_id', 'sos_staff', ''));
    }

    /**
     * The line was already on the default number (nobody had the duty
     * yesterday): no change is made, so apply() never runs — and the chefs
     * d'unité must still be told, once, and the signal raised.
     */
    public function testAnUnusableGsmIsAlertedEvenWhenTheLineAlreadySitsOnTheDefaultNumber(): void
    {
        $baloo = $this->onDuty('baloo', '0470 12 34');
        $this->forwarding = new ForwardingState(true, self::DEFAULT_NUMBER);
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([], $this->changes);
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame((string) $baloo, $this->settings->get('redirect_unreachable_member_id', 'sos_staff', ''));
    }

    /**
     * Nobody can take the calls: the person on duty has an unusable GSM AND
     * no Staff d'U member holds a usable one, so there is no default number
     * to fall back on. Nothing below can fix that, but the Desk fact is still
     * a fact — the signal is raised and the chefs d'unité told once, instead
     * of the pass returning before it ever looked (review of #1375).
     */
    public function testAnUnusableGsmIsRecordedEvenWhenThereIsNoDefaultNumberToFallBackOn(): void
    {
        $baloo = $this->onDuty('baloo', '0470 12 34');
        $this->setDefaultHoldersGsm('0470');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([], $this->changes, 'nowhere to move the line to');
        self::assertSame((string) $baloo, $this->settings->get('redirect_unreachable_member_id', 'sos_staff', ''));
        // Two facts, two alerts: whose GSM to correct, and — issue #2039 —
        // that nobody at all can take the calls.
        self::assertSame(['chef@example.test', 'chef@example.test'], $this->mailedTo);
        self::assertSame(
            ['redirect_reconcile_no_destination' => 'warning'],
            $this->journal('redirect_reconcile_no_destination')
        );
    }

    /**
     * Issue #2039: nobody on duty and no usable default number used to leave
     * a journal line and nothing else, hour after hour. The chefs d'unité
     * are told once per episode; a destination found again ends it, so the
     * next one is told as well.
     */
    public function testNoDestinationIsAlertedOncePerEpisode(): void
    {
        $this->setDefaultHoldersGsm('0470');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $this->runner->processOverdue();

        self::assertSame([], $this->changes, 'nowhere to move the line to');
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertNotSame('', $this->settings->get('redirect_no_destination_since', 'sos_staff', ''));

        $this->nextHourlyCheck();
        self::assertSame(['chef@example.test'], $this->mailedTo, 'the same episode is told once');

        $this->setDefaultHoldersGsm(self::DEFAULT_NUMBER);
        $this->nextHourlyCheck();
        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame('', $this->settings->get('redirect_no_destination_since', 'sos_staff', ''));

        $this->setDefaultHoldersGsm('0470');
        $this->nextHourlyCheck();
        self::assertSame(['chef@example.test', 'chef@example.test'], $this->mailedTo, 'a new episode is told');
    }

    /**
     * The start of a year, before the staff's functions are imported: nobody
     * to warn. The episode is not « told » for all that — the first chef
     * d'unité to exist is.
     */
    public function testAnAlertThatReachedNobodyIsTriedAgain(): void
    {
        $this->setDefaultHoldersGsm('0470');
        $this->pdo->exec('UPDATE user_accounts SET is_active = 0');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $this->runner->processOverdue();

        self::assertSame([], $this->mailedTo);
        self::assertSame(['admin_alert_skipped' => 'warning'], $this->journal('admin_alert_skipped'));
        self::assertSame('', $this->settings->get('redirect_no_destination_since', 'sos_staff', ''));

        $this->pdo->exec('UPDATE user_accounts SET is_active = 1');
        $this->nextHourlyCheck();
        self::assertSame(['chef@example.test'], $this->mailedTo);

        $this->nextHourlyCheck();
        self::assertSame(['chef@example.test'], $this->mailedTo, 'told once it has reached somebody');
    }

    /** The scheduled transitions find the same gap: they share the episode, and never alert on their own. */
    public function testATransitionWithNoDestinationSharesTheEpisode(): void
    {
        $this->setDefaultHoldersGsm('0470');
        foreach (['2026-12-20', '2026-12-21'] as $reference) {
            $this->tasks->create(
                'sos_staff',
                'apply_redirect',
                (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
                null,
                $reference
            );
        }
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame(['redirect_failure' => 'warning'], $this->journal('redirect_failure'));
        self::assertSame(['chef@example.test'], $this->mailedTo);
    }

    /** Desk corrected and re-imported: the next pass puts the line on the person, and the signal goes. */
    public function testTheSignalClearsOnceTheGsmIsCorrected(): void
    {
        $baloo = $this->onDuty('baloo', '0470 12 34');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $this->runner->processOverdue();
        self::assertSame((string) $baloo, $this->settings->get('redirect_unreachable_member_id', 'sos_staff', ''));

        $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = ? WHERE member_id = ?')
            ->execute([$this->encryption->encrypt('+32470000055', 'member_years.mobile'), $baloo]);
        $next = $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY);
        $this->makeDue((int) $next[0]['id']);
        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER, '+32470000055'], $this->changes);
        self::assertSame('', $this->settings->get('redirect_unreachable_member_id', 'sos_staff', ''));
    }

    /**
     * Issue #1260, the point on the destination frozen at planning time: a
     * scheduled transition applies the planning AS IT IS when it runs, not the
     * member written in its payload when the month was saved.
     */
    public function testAScheduledTransitionAppliesTheCurrentPlanningNotThePayload(): void
    {
        $akela = $this->member('akela', '+32470000077', 'akela@example.test');
        // Nobody is on duty any more, whatever the payload still says.
        $this->tasks->create(
            'sos_staff',
            'apply_redirect',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            json_encode([
                'date' => date('Y-m-d'), 'member_id' => $akela, 'previous_member_id' => null,
                'scout_year_id' => $this->year,
            ]),
            date('Y-m-d')
        );

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
    }

    /** The planning changed to somebody else since the month was saved. */
    public function testAScheduledTransitionFollowsAPlanningThatChangedSinceItWasSaved(): void
    {
        $akela = $this->member('akela', '+32470000077', 'akela@example.test');
        $baloo = $this->onDuty('baloo', '+32470000088');
        $this->tasks->create(
            'sos_staff',
            'apply_redirect',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            json_encode([
                'date' => date('Y-m-d'), 'member_id' => $akela, 'previous_member_id' => null,
                'scout_year_id' => $this->year,
            ]),
            date('Y-m-d')
        );

        $this->runner->processOverdue();

        self::assertSame(['+32470000088'], $this->changes);
        self::assertGreaterThan(0, $baloo);
    }

    /**
     * The payload's year is never trusted: a payload written before #1102 can
     * carry a preview year, and the roster must be the one the SOS pages and
     * the hourly check work in.
     */
    public function testAScheduledTransitionIgnoresTheYearOfItsPayload(): void
    {
        $baloo = $this->onDuty('baloo', '+32470000088');
        $this->tasks->create(
            'sos_staff',
            'apply_redirect',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            json_encode([
                'date' => date('Y-m-d'), 'member_id' => $baloo, 'previous_member_id' => null,
                'scout_year_id' => $this->year + 500,
            ]),
            date('Y-m-d')
        );

        $this->runner->processOverdue();

        self::assertSame(['+32470000088'], $this->changes);
    }

    /**
     * Part 2: a scheduled transition the operator refused used to stay
     * failed until the next handover. It still shows as failed, and now
     * arms a retry 5 minutes later; the chefs d'unité are alerted once.
     */
    public function testAFailedTransitionArmsARetryThatPutsTheLineRight(): void
    {
        $this->refuse = true;
        $id = $this->tasks->create(
            'sos_staff',
            'apply_redirect',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            json_encode([
                'date' => date('Y-m-d'), 'member_id' => null, 'previous_member_id' => null,
                'scout_year_id' => $this->year,
            ]),
            date('Y-m-d')
        );

        $this->runner->processOverdue();

        self::assertSame('failed', $this->tasks->findById($id)['status']);
        $retry = $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY);
        self::assertCount(1, $retry);
        self::assertSame(['attempt' => 1], json_decode((string) $retry[0]['payload'], true));
        self::assertEqualsWithDelta(
            (new \DateTimeImmutable('+5 minutes'))->getTimestamp(),
            (new \DateTimeImmutable($retry[0]['run_at']))->getTimestamp(),
            60
        );
        self::assertSame(['chef@example.test'], $this->mailedTo);
        // What keeps the urgent attention point up meanwhile.
        self::assertNotSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));

        // The operator answers again by the time the retry runs.
        $this->refuse = false;
        $this->makeDue((int) $retry[0]['id']);
        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame([], $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY));
        self::assertSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));
        // A retry is not a link of the hourly chain.
        self::assertSame([], $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY));
    }

    /**
     * 5, 15, 60 minutes, then the hourly check alone — and one alert for
     * the whole outage, not one per attempt.
     */
    public function testRetriesBackOffThenStop(): void
    {
        $this->refuse = true;
        ReconcileRedirectHandler::scheduleRetry($this->scheduler);
        $delays = [];

        for ($i = 0; $i < 4; $i++) {
            $retry = $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY);
            if ($retry === []) {
                break;
            }
            $payload = json_decode((string) $retry[0]['payload'], true);
            $delays[] = $payload['attempt'];
            $this->makeDue((int) $retry[0]['id']);
            $this->runner->processOverdue();
        }

        self::assertSame([1, 2, 3], $delays);
        self::assertSame([], $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY));
        self::assertSame(['chef@example.test'], $this->mailedTo);
    }

    /**
     * An operator that cannot even be read is an outage too: urgent
     * attention point, one alert, quick retries — and it clears once the
     * line reads back right (review of #1135).
     */
    public function testAnUnreadableOperatorIsReportedOnceAndClearsWhenReadableAgain(): void
    {
        $this->unreadable = true;
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $this->runner->processOverdue();
        $retry = $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY);
        $this->makeDue((int) $retry[0]['id']);
        $this->runner->processOverdue();

        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertNotSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));

        $this->unreadable = false;
        $this->forwarding = new ForwardingState(true, self::DEFAULT_NUMBER);
        $retry = $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY);
        $this->makeDue((int) $retry[0]['id']);
        $this->runner->processOverdue();

        self::assertSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));
    }

    /**
     * Issue #1520, the first way out of the list: the member on duty left
     * the Staff d'U of the year. The line goes to the default number — and
     * this is no longer silent: the chefs d'unité are told once, with the
     * coming duties of theirs, and the list the attention point reads is
     * kept, ids and dates only.
     */
    public function testADutyOfSomebodyWhoLeftTheStaffIsAlertedOnceAndRecorded(): void
    {
        $baloo = $this->onDuty('baloo', '+32470000055');
        $inFiveDays = $this->planDuty($baloo, '+5 days');
        $this->leaveTheStaff($baloo);
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes, 'the line goes to the default number');
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame(['oncall_duty_uncovered' => 'warning'], $this->journal('oncall_duty_uncovered'));
        $recorded = $this->uncoveredDuties();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        self::assertContains(['date' => $today, 'member_id' => $baloo], $recorded);
        self::assertContains(['date' => $inFiveDays, 'member_id' => $baloo], $recorded);
        self::assertStringNotContainsString(
            '+3247',
            (string) $this->settings->get('oncall_uncovered_duties', 'sos_staff', '')
        );

        // An hour later, nothing new: no second alert, the list stays.
        $this->makeDue((int) $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY)[0]['id']);
        $this->runner->processOverdue();

        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame($recorded, $this->uncoveredDuties());
    }

    /** The second way out: Desk no longer holds a GSM for them at all. */
    public function testADutyOfSomebodyWithoutAGsmAnyMoreIsUncovered(): void
    {
        $baloo = $this->onDuty('baloo', '+32470000055');
        $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = NULL WHERE member_id = ?')->execute([$baloo]);
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertContains(
            ['date' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'member_id' => $baloo],
            $this->uncoveredDuties()
        );
    }

    /**
     * A duty added since the last pass is alerted on its own; one handed to
     * somebody of the list drops out of the list without a word.
     */
    public function testANewUncoveredDutyIsAlertedAndACoveredOneDropsOut(): void
    {
        $baloo = $this->onDuty('baloo', '+32470000055');
        $this->leaveTheStaff($baloo);
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);
        $this->runner->processOverdue();
        self::assertCount(1, $this->mailedTo);

        $inThreeDays = $this->planDuty($baloo, '+3 days');
        $this->makeDue((int) $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY)[0]['id']);
        $this->runner->processOverdue();
        self::assertCount(2, $this->mailedTo, 'the new duty is alerted');
        self::assertContains(['date' => $inThreeDays, 'member_id' => $baloo], $this->uncoveredDuties());

        // Somebody of the list takes every one of baloo's days.
        $akela = $this->member('akela', '+32470000077', 'akela@example.test');
        foreach ($this->uncoveredDuties() as $duty) {
            $this->pdo->prepare(
                'INSERT INTO sos_oncall_assignments (member_id, assignment_date, state) VALUES (?, ?, ?)'
            )->execute([$akela, $duty['date'], OnCallAssignment::STATE_ONCALL]);
        }
        $this->makeDue((int) $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY)[0]['id']);
        $this->runner->processOverdue();

        self::assertSame([], $this->uncoveredDuties());
        self::assertSame('', $this->settings->get('oncall_uncovered_duties', 'sos_staff', ''));
        self::assertCount(2, $this->mailedTo, 'nothing to alert about a duty that is covered');
    }

    /**
     * Issue #1520, part 2: an exception no code planned for, in the hourly
     * check. It used to stop at the scheduler's journal line. It is now an
     * outage: journaled with its class only, recorded for the urgent point,
     * alerted once, and the quick retries armed — the hourly chain going on.
     */
    public function testAnUnexpectedErrorInTheHourlyCheckIsAnOutageAlertedOnceAndRetried(): void
    {
        $this->crash = new \RuntimeException('SQLSTATE[HY000] quoting +32470000099');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame(['redirect_task_failed' => 'error'], $this->journal('redirect_task_failed'));
        $context = (string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'redirect_task_failed'"
        )->fetchColumn();
        self::assertStringContainsString('RuntimeException', $context);
        self::assertStringNotContainsString('+3247', $context, 'the class, never the text');
        self::assertNotSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));
        $retry = $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY);
        self::assertCount(1, $retry);
        self::assertSame(['attempt' => 1], json_decode((string) $retry[0]['payload'], true));
        self::assertCount(1, $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY), 'the chain goes on');

        // Still failing at the retry: no second alert, the next retry armed.
        $this->makeDue((int) $retry[0]['id']);
        $this->runner->processOverdue();
        self::assertSame(['chef@example.test'], $this->mailedTo);
        $retry = $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY);
        self::assertSame(['attempt' => 2], json_decode((string) $retry[0]['payload'], true));

        // The error goes away: the line is read, put right, the outage over.
        $this->crash = null;
        $this->makeDue((int) $retry[0]['id']);
        $this->runner->processOverdue();
        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame('', $this->settings->get('redirect_last_failure_at', 'sos_staff', ''));
    }

    /** The same for a scheduled transition: it stays failed, and is reported and retried. */
    public function testAnUnexpectedErrorInAScheduledTransitionIsReportedAndRetried(): void
    {
        $this->crash = new \TypeError('boom');
        $id = $this->tasks->create(
            'sos_staff',
            'apply_redirect',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            json_encode(['date' => date('Y-m-d'), 'member_id' => null, 'previous_member_id' => null]),
            date('Y-m-d')
        );

        $this->runner->processOverdue();

        self::assertSame('failed', $this->tasks->findById($id)['status']);
        self::assertSame(['chef@example.test'], $this->mailedTo);
        self::assertSame(['redirect_task_failed' => 'error'], $this->journal('redirect_task_failed'));
        self::assertCount(1, $this->pending(ReconcileRedirectHandler::REFERENCE_RETRY));
    }

    /**
     * A changeover hour that is no hour — the generic settings page used to
     * take any text — no longer stops every transition and check: the
     * default hour is used, and the line is checked as usual.
     */
    public function testAStoredHourThatIsNoHourDoesNotStopTheCheck(): void
    {
        $this->settings->setInternal('transition_hour', '10h', 'sos_staff');
        $this->queueNow(ReconcileRedirectHandler::REFERENCE_HOURLY, []);

        $this->runner->processOverdue();

        self::assertSame([self::DEFAULT_NUMBER], $this->changes);
        self::assertSame([], $this->journal('redirect_task_failed'));
        self::assertSame([], $this->mailedTo);
    }

    public function testBootstrapSeedsTheHourlyChainOnce(): void
    {
        ReconcileRedirectHandler::bootstrap($this->scheduler);
        ReconcileRedirectHandler::bootstrap($this->scheduler);

        self::assertCount(1, $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY));
    }

    /** What Desk holds for the only member who may be the default number. */
    private function setDefaultHoldersGsm(string $mobile): void
    {
        $this->pdo->prepare(
            'UPDATE member_years SET mobile_encrypted = ?
              WHERE member_id = (SELECT id FROM members WHERE desk_id = ?)'
        )->execute([$this->encryption->encrypt($mobile, 'member_years.mobile'), 'default']);
    }

    private function nextHourlyCheck(): void
    {
        $this->makeDue((int) $this->pending(ReconcileRedirectHandler::REFERENCE_HOURLY)[0]['id']);
        $this->runner->processOverdue();
    }

    /** @param array<string, mixed> $payload */
    private function queueNow(string $reference, array $payload): void
    {
        $this->tasks->create(
            'sos_staff',
            'reconcile_redirect',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            $payload === [] ? null : json_encode($payload),
            $reference
        );
    }

    private function makeDue(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE scheduled_actions SET run_at = ? WHERE id = ?');
        $stmt->execute([(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $id]);
    }

    /** @return list<array<string, mixed>> */
    private function pending(string $reference): array
    {
        return array_values(array_filter(
            $this->scheduler->findAllForTask('sos_staff', 'reconcile_redirect', 100),
            static fn(array $row): bool => $row['status'] === 'pending' && $row['reference'] === $reference
        ));
    }

    /** @return array<string, string> event type => level */
    private function journal(string $type): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT event_type, level FROM event_log WHERE category = 'sos_staff' AND event_type = ?"
        );
        $stmt->execute([$type]);

        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function sectionService(): SectionService
    {
        $connection = Connection::withPdo($this->pdo);

        return new SectionService(
            new SectionRepository($connection),
            new MemberProfileRepository($connection, $this->encryption)
        );
    }

    /** The Staff d'U responsable the trombinoscope would designate: a member of it, with a GSM. */
    private function designateResponsable(string $code, string $mobile): int
    {
        $memberId = $this->member($code, $mobile, $code . '@example.test');
        $this->responsableMemberYearId = (int) $this->pdo->query(
            'SELECT id FROM member_years WHERE member_id = ' . $memberId
        )->fetchColumn();

        return $memberId;
    }

    private function responsableProvider(): SectionResponsableProvider
    {
        $test = $this;

        return new class ($test) implements SectionResponsableProvider {
            public function __construct(private ReconcileRedirectHandlerTest $test)
            {
            }

            public function getResponsable(int $sectionId, int $scoutYearId): ?MemberProfile
            {
                return $this->test->responsableProfile();
            }

            public function getResponsables(array $sectionIds, int $scoutYearId): array
            {
                return array_fill_keys($sectionIds, $this->test->responsableProfile());
            }
        };
    }

    /** @internal for the provider above */
    public function responsableProfile(): ?MemberProfile
    {
        return $this->responsableMemberYearId === null
            ? null
            : $this->sectionService()->hydrateMemberProfile($this->responsableMemberYearId);
    }

    /** A member of the Staff d'U planned on duty yesterday and today, so the duty is current. */
    private function onDuty(string $code, string $mobile): int
    {
        $member = $this->member($code, $mobile, $code . '@example.test');
        $repository = new OnCallRepository($this->pdo);
        foreach (['yesterday', 'today'] as $day) {
            $date = (new \DateTimeImmutable($day))->format('Y-m-d');
            $repository->replaceRange($date, $date, [
                new OnCallAssignment($member, $date, OnCallAssignment::STATE_ONCALL),
            ]);
        }

        return $member;
    }

    /** One more on-call day, $relative from today; returns its date. */
    private function planDuty(int $memberId, string $relative): string
    {
        $date = (new \DateTimeImmutable($relative))->format('Y-m-d');
        $this->pdo->prepare(
            'INSERT INTO sos_oncall_assignments (member_id, assignment_date, state) VALUES (?, ?, ?)'
        )->execute([$memberId, $date, OnCallAssignment::STATE_ONCALL]);

        return $date;
    }

    /** The member is no longer in the Staff d'U of the year (their function there is gone). */
    private function leaveTheStaff(int $memberId): void
    {
        $this->pdo->prepare(
            'DELETE FROM member_functions WHERE member_year_id IN (SELECT id FROM member_years WHERE member_id = ?)'
        )->execute([$memberId]);
    }

    /** @return array<int, array{date: string, member_id: int}> */
    private function uncoveredDuties(): array
    {
        $this->settings->clearCache();
        $decoded = json_decode((string) $this->settings->get('oncall_uncovered_duties', 'sos_staff', ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function member(string $code, string $mobile, string $email): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute([$code]);
        $id = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
             mobile_encrypted, email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$id, $this->year,
            $this->encryption->encrypt('Membre', 'member_years.first_name'),
            $this->encryption->encrypt('Test', 'member_years.last_name'),
            $this->encryption->encrypt($mobile, 'member_years.mobile'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
        $memberYear = (int) $this->pdo->lastInsertId();
        // A chef d'unité: the alert's recipient — and a member of the Staff
        // d'U, since only one of those may hold the default number (#1125).
        $this->pdo->exec(
            "INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) "
                . "VALUES ('CU', 'Chef d''unité', 'admin', 1)"
        );
        $function = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'CU'")->fetchColumn();
        $staffdu = (new UnitStaffSectionService(new UnitStaffSectionRepository($this->pdo)))->ensureSection();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYear, $function, $staffdu]);

        return $id;
    }
}
