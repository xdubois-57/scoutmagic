<?php

declare(strict_types=1);

namespace Tests\Core\Scheduler;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;

/**
 * The re-arm of a recurring chain never replaces the error of the run it
 * follows (issues #1445, #1601; review of #1596).
 */
final class RecurringRunTest extends TestCase
{
    public function testASuccessfulRunIsRearmed(): void
    {
        $rearmed = false;
        RecurringRun::run(
            $this->context($this->createStub(JournalService::class)),
            'some_module',
            'k',
            static function (): void {
            },
            static function () use (&$rearmed): void {
                $rearmed = true;
            }
        );

        $this->assertTrue($rearmed);
    }

    public function testAFailedRunIsRearmedAndItsErrorPropagates(): void
    {
        $rearmed = false;
        $run = new \RuntimeException('the run');

        try {
            RecurringRun::run(
                $this->context($this->createStub(JournalService::class)),
                'some_module',
                'k',
                static function () use ($run): void {
                    throw $run;
                },
                static function () use (&$rearmed): void {
                    $rearmed = true;
                }
            );
            $this->fail('the run\'s failure propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame($run, $e);
        }

        $this->assertTrue($rearmed);
    }

    public function testAFailedRearmAfterAFailedRunIsJournaledAndTheRunsErrorPropagates(): void
    {
        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'some_module',
            'task_rearm_failed',
            'error',
            $this->isString(),
            ['task_key' => 'k', 'error_class' => \LogicException::class]
        );
        $run = new \RuntimeException('the run');

        try {
            RecurringRun::run(
                $this->context($journal),
                'some_module',
                'k',
                static function () use ($run): void {
                    throw $run;
                },
                static function (): void {
                    throw new \LogicException('the re-arm');
                }
            );
            $this->fail('the run\'s failure propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame($run, $e);
        }
    }

    /** The journal shares the connection that failed: its own failure must not take the run's place either. */
    public function testAJournalThatCannotBeWrittenStillLeavesTheRunsError(): void
    {
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \PDOException('journal down'));
        $run = new \RuntimeException('the run');

        $previous = ini_set('error_log', '/dev/null');
        try {
            RecurringRun::run(
                $this->context($journal),
                'some_module',
                'k',
                static function () use ($run): void {
                    throw $run;
                },
                static function (): void {
                    throw new \LogicException('the re-arm');
                }
            );
            $this->fail('the run\'s failure propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame($run, $e);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
    }

    public function testAFailedRearmAfterASuccessfulRunPropagates(): void
    {
        $rearm = new \LogicException('the re-arm');

        try {
            RecurringRun::run(
                $this->context($this->createStub(JournalService::class)),
                'some_module',
                'k',
                static function (): void {
                },
                static function () use ($rearm): void {
                    throw $rearm;
                }
            );
            $this->fail('the re-arm\'s failure propagates');
        } catch (\LogicException $e) {
            $this->assertSame($rearm, $e);
        }
    }

    private function context(JournalService $journal): TaskContext
    {
        return new TaskContext(
            $this->createStub(Connection::class),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->createStub(MailService::class),
            $journal,
            $this->createStub(SettingService::class),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        );
    }
}
