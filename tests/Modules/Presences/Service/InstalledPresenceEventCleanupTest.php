<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Service;

use Modules\Presences\Api\PresenceEventCleanupInterface;
use Modules\Presences\Service\InstalledPresenceEventCleanup;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1731: deleting an evening forgets its sheet whether or not the
 * module is enabled, as long as the module's tables exist.
 */
class InstalledPresenceEventCleanupTest extends TestCase
{
    /**
     * @return array{PresenceEventCleanupInterface, \ArrayObject<int, int>}
     */
    private function recordingCleanup(): array
    {
        $forgotten = new \ArrayObject();
        $cleanup = new class ($forgotten) implements PresenceEventCleanupInterface {
            /** @param \ArrayObject<int, int> $forgotten */
            public function __construct(private \ArrayObject $forgotten)
            {
            }

            public function forgetEvent(int $eventId): void
            {
                $this->forgotten[] = $eventId;
            }
        };

        return [$cleanup, $forgotten];
    }

    public function testAnInstalledModuleForgetsTheEvening(): void
    {
        [$inner, $forgotten] = $this->recordingCleanup();

        (new InstalledPresenceEventCleanup($inner, static fn (): bool => true))->forgetEvent(42);

        $this->assertSame([42], $forgotten->getArrayCopy());
    }

    public function testASiteThatNeverInstalledTheModuleHasNothingToForgetAndDoesNotFail(): void
    {
        [$inner, $forgotten] = $this->recordingCleanup();

        (new InstalledPresenceEventCleanup($inner, static fn (): bool => false))->forgetEvent(42);

        $this->assertSame([], $forgotten->getArrayCopy());
    }

    public function testInstallationIsAskedWhenAnEveningIsDeletedNotOnceAndForAll(): void
    {
        [$inner, $forgotten] = $this->recordingCleanup();
        $installed = false;
        $cleanup = new InstalledPresenceEventCleanup($inner, static function () use (&$installed): bool {
            return $installed;
        });

        $cleanup->forgetEvent(1);
        $installed = true;
        $cleanup->forgetEvent(2);

        $this->assertSame([2], $forgotten->getArrayCopy());
    }
}
