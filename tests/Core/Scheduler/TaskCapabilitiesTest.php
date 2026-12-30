<?php

declare(strict_types=1);

namespace Tests\Core\Scheduler;

use Core\Module\ModuleManager;
use Core\Scheduler\TaskCapabilities;
use PHPUnit\Framework\TestCase;

interface FakeCapabilityInterface
{
}

final class FakeCapability implements FakeCapabilityInterface
{
}

class TaskCapabilitiesTest extends TestCase
{
    /**
     * @param string[] $enabledModuleIds
     * @param string[]|null $installedModuleIds every module ever installed;
     *        null: the enabled ones, which are necessarily installed
     */
    private function capabilities(array $enabledModuleIds, ?array $installedModuleIds = null): TaskCapabilities
    {
        $installed = $installedModuleIds ?? $enabledModuleIds;
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn($enabledModuleIds);
        $moduleManager->method('isInstalled')
            ->willReturnCallback(static fn (string $moduleId): bool => in_array($moduleId, $installed, true));

        return new TaskCapabilities($moduleManager);
    }

    public function testResolvesARegisteredCapabilityWhenItsModuleIsEnabled(): void
    {
        $capabilities = $this->capabilities(['some_module']);
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static fn (): object => new FakeCapability());

        $this->assertInstanceOf(FakeCapability::class, $capabilities->resolve(FakeCapabilityInterface::class));
    }

    public function testResolvesToNullWhenTheProvidingModuleIsDisabled(): void
    {
        $capabilities = $this->capabilities([]);
        $built = false;
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static function () use (&$built): object {
            $built = true;

            return new FakeCapability();
        });

        $this->assertNull($capabilities->resolve(FakeCapabilityInterface::class));
        $this->assertFalse($built, 'The factory must never run for a disabled module.');
    }

    public function testResolvesForErasureWhateverTheProvidersEnablement(): void
    {
        $capabilities = $this->capabilities([], ['some_module']);
        $capabilities->register(
            FakeCapabilityInterface::class,
            'some_module',
            static fn (): object => new FakeCapability()
        );

        $this->assertNull($capabilities->resolve(FakeCapabilityInterface::class), 'a disabled module does nothing');
        $this->assertInstanceOf(
            FakeCapability::class,
            $capabilities->resolveForErasure(FakeCapabilityInterface::class),
            'but what it still holds can be erased'
        );
    }

    /**
     * #1806: a module never installed has no table, so there is nothing to
     * erase from — and a delete aimed at it would fail the whole purge.
     */
    public function testResolvesForErasureToNullWhenTheProvidingModuleWasNeverInstalled(): void
    {
        $capabilities = $this->capabilities([], []);
        $built = false;
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static function () use (&$built): object {
            $built = true;

            return new FakeCapability();
        });

        $this->assertNull($capabilities->resolveForErasure(FakeCapabilityInterface::class));
        $this->assertFalse($built, 'The factory must never run for a module that was never installed.');
    }

    public function testResolvesForErasureToNullForAnInterfaceNobodyRegistered(): void
    {
        $this->assertNull($this->capabilities([])->resolveForErasure(FakeCapabilityInterface::class));
    }

    public function testResolveAndResolveForErasureShareOneInstance(): void
    {
        $capabilities = $this->capabilities(['some_module']);
        $built = 0;
        $capabilities->register(
            FakeCapabilityInterface::class,
            'some_module',
            static function () use (&$built): object {
                $built++;

                return new FakeCapability();
            }
        );

        $this->assertSame(
            $capabilities->resolve(FakeCapabilityInterface::class),
            $capabilities->resolveForErasure(FakeCapabilityInterface::class)
        );
        $this->assertSame(1, $built);
    }

    public function testResolvesToNullForAnInterfaceNobodyRegistered(): void
    {
        $this->assertNull($this->capabilities(['some_module'])->resolve(FakeCapabilityInterface::class));
    }

    public function testTheInstanceIsBuiltOnceAndReused(): void
    {
        $capabilities = $this->capabilities(['some_module']);
        $builds = 0;
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static function () use (&$builds): object {
            $builds++;

            return new FakeCapability();
        });

        $first = $capabilities->resolve(FakeCapabilityInterface::class);
        $second = $capabilities->resolve(FakeCapabilityInterface::class);

        $this->assertSame($first, $second);
        $this->assertSame(1, $builds);
    }

    public function testEnablementIsReReadOnEveryResolve(): void
    {
        // The enabled set can change mid-request on the Modules page, so a
        // snapshot taken at registration time would answer for a state
        // that no longer holds.
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturnOnConsecutiveCalls(['some_module'], []);
        $capabilities = new TaskCapabilities($moduleManager);
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static fn (): object => new FakeCapability());

        $this->assertNotNull($capabilities->resolve(FakeCapabilityInterface::class));
        $this->assertNull($capabilities->resolve(FakeCapabilityInterface::class));
    }

    public function testADuplicateRegistrationIsRefusedLoudly(): void
    {
        $capabilities = $this->capabilities(['some_module']);
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static fn (): object => new FakeCapability());

        $this->expectException(\LogicException::class);
        $capabilities->register(FakeCapabilityInterface::class, 'other_module', static fn (): object => new FakeCapability());
    }

    public function testAFactoryReturningTheWrongTypeIsRefusedLoudly(): void
    {
        $capabilities = $this->capabilities(['some_module']);
        $capabilities->register(FakeCapabilityInterface::class, 'some_module', static fn (): object => new \stdClass());

        $this->expectException(\LogicException::class);
        $capabilities->resolve(FakeCapabilityInterface::class);
    }

    public function testIsModuleEnabledAsksTheModuleManager(): void
    {
        $capabilities = $this->capabilities(['some_module']);

        $this->assertTrue($capabilities->isModuleEnabled('some_module'));
        $this->assertFalse($capabilities->isModuleEnabled('other_module'));
    }

    // ── one answer per module (issue #2188) ───────────────────────────

    public function testEachModuleAnswersAPerModuleHookForItself(): void
    {
        $capabilities = $this->capabilities(['mass_mail', 'rental']);
        $mailing = new FakeCapability();
        $rental = new FakeCapability();
        $capabilities->registerPerModule(FakeCapabilityInterface::class, 'mass_mail', static fn (): object => $mailing);
        $capabilities->registerPerModule(FakeCapabilityInterface::class, 'rental', static fn (): object => $rental);

        $this->assertSame($mailing, $capabilities->resolveForModule(FakeCapabilityInterface::class, 'mass_mail'));
        $this->assertSame($rental, $capabilities->resolveForModule(FakeCapabilityInterface::class, 'rental'));
        $this->assertNull($capabilities->resolveForModule(FakeCapabilityInterface::class, 'registration'));
    }

    public function testADisabledModuleAnswersNothingAndIsNeverBuilt(): void
    {
        $capabilities = $this->capabilities(['mass_mail']);
        $built = false;
        $capabilities->registerPerModule(
            FakeCapabilityInterface::class,
            'rental',
            static function () use (&$built): object {
                $built = true;

                return new FakeCapability();
            }
        );

        $this->assertNull($capabilities->resolveForModule(FakeCapabilityInterface::class, 'rental'));
        $this->assertFalse($built);
    }

    public function testAModuleRegisteringTwiceForTheSameHookIsRefusedLoudly(): void
    {
        $capabilities = $this->capabilities(['rental']);
        $capabilities->registerPerModule(FakeCapabilityInterface::class, 'rental', static fn (): object => new FakeCapability());

        $this->expectException(\LogicException::class);
        $capabilities->registerPerModule(FakeCapabilityInterface::class, 'rental', static fn (): object => new FakeCapability());
    }

    /** A hook is either single-provider or per module: mixing the two would leave one of them unheard. */
    public function testAHookIsNeverBothSingleAndPerModule(): void
    {
        $capabilities = $this->capabilities(['rental']);
        $capabilities->registerPerModule(FakeCapabilityInterface::class, 'rental', static fn (): object => new FakeCapability());

        try {
            $capabilities->register(FakeCapabilityInterface::class, 'mass_mail', static fn (): object => new FakeCapability());
            $this->fail('a single provider over a per-module hook must be refused');
        } catch (\LogicException) {
        }

        $other = $this->capabilities(['rental']);
        $other->register(FakeCapabilityInterface::class, 'mass_mail', static fn (): object => new FakeCapability());
        $this->expectException(\LogicException::class);
        $other->registerPerModule(FakeCapabilityInterface::class, 'rental', static fn (): object => new FakeCapability());
    }

    public function testAPerModuleFactoryReturningTheWrongTypeIsRefusedLoudly(): void
    {
        $capabilities = $this->capabilities(['rental']);
        $capabilities->registerPerModule(FakeCapabilityInterface::class, 'rental', static fn (): object => new \stdClass());

        $this->expectException(\LogicException::class);
        $capabilities->resolveForModule(FakeCapabilityInterface::class, 'rental');
    }
}
