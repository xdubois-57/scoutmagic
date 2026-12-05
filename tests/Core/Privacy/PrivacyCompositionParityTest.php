<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Privacy\PersonalDataProvider;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Scheduler\TaskContext;
use PHPUnit\Framework\TestCase;
use Tests\Core\Privacy\Fixtures\AbstractSilentDataProvider;
use Tests\Core\Privacy\Fixtures\NotAProvider;
use Tests\Core\Privacy\Fixtures\OwnerDataProvider;
use Tests\Core\Privacy\Fixtures\OwnerProcessingDeclarations;

require_once __DIR__ . '/Fixtures/MisbehavingDataProviders.php';

/**
 * The RGPD providers are the same on a page as under cron (chantier #1672
 * IT-02): both composition roots get them from the one place that builds
 * the scheduler's TaskContext, and every provider a manifest names can be
 * built from that context. A provider wired in one root only is how an
 * access request's copy — or the purge — silently stops covering a module
 * (ARCHITECTURE.md §8.17).
 */
final class PrivacyCompositionParityTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testTheSchedulerBootstrapHandsTheModuleManagerToTheTaskContext(): void
    {
        $bootstrap = (string) file_get_contents(self::ROOT . '/public/scheduler-bootstrap.php');

        $this->assertSame(1, substr_count($bootstrap, 'new \\Core\\Scheduler\\TaskContext('));
        $this->assertMatchesRegularExpression(
            '/new \\\\Core\\\\Scheduler\\\\TaskContext\((?:(?!\n    \);).)*privacySource: \$moduleManager/s',
            $bootstrap,
            'The context both roots share must carry the module manager as its privacy source.'
        );
    }

    public function testBothEntryPointsTakeTheirContextFromTheBootstrapAndBuildNoneOfTheirOwn(): void
    {
        foreach (['public/index.php', 'public/cron.php'] as $entryPoint) {
            $source = (string) file_get_contents(self::ROOT . '/' . $entryPoint);

            $this->assertStringContainsString('scoutmagicBootstrapScheduler(', $source, $entryPoint);
            $this->assertDoesNotMatchRegularExpression(
                '/new\s+\\\\?(Core\\\\Scheduler\\\\)?TaskContext\s*\(/',
                $source,
                "{$entryPoint} must not build a second TaskContext: its providers would differ from the other root's."
            );
            $this->assertDoesNotMatchRegularExpression(
                '/PrivacyProviderRegistry|new\s+\\\\?(Core\\\\Privacy\\\\)?PrivacyOrchestrator/',
                $source,
                "{$entryPoint} must reach privacy through the TaskContext, never wire it by hand."
            );
        }
    }

    public function testEveryProviderAManifestNamesExistsImplementsItsInterfaceAndIsBuiltFromATaskContext(): void
    {
        $problems = [];
        $declared = 0;
        foreach (glob(self::ROOT . '/modules/*/module.json') ?: [] as $path) {
            $module = basename(dirname($path));
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $privacy = is_array($manifest) ? ($manifest['privacy'] ?? []) : [];
            foreach ([
                'declarations' => ProcessingDeclarationProvider::class,
                'data_provider' => PersonalDataProvider::class,
            ] as $key => $interface) {
                if (!is_array($privacy) || !isset($privacy[$key])) {
                    continue;
                }
                $declared++;
                $problem = self::problemWith((string) $privacy[$key], $interface);
                if ($problem !== null) {
                    $problems[] = "{$module}: privacy.{$key} {$problem}";
                }
            }
        }

        $this->assertSame([], $problems);
        $this->addToAssertionCount($declared);
    }

    public function testTheCheckAboveCatchesWhatItIsThereToCatch(): void
    {
        $this->assertNull(self::problemWith(OwnerDataProvider::class, PersonalDataProvider::class));
        $this->assertNull(self::problemWith(OwnerProcessingDeclarations::class, ProcessingDeclarationProvider::class));
        $this->assertNotNull(self::problemWith('Modules\\Nowhere\\Privacy\\Missing', PersonalDataProvider::class));
        $this->assertNotNull(self::problemWith(NotAProvider::class, PersonalDataProvider::class));
        $this->assertNotNull(self::problemWith(OwnerDataProvider::class, ProcessingDeclarationProvider::class));
        $this->assertNotNull(self::problemWith(NeedsMoreThanAContext::class, PersonalDataProvider::class));
        $this->assertNotNull(
            self::problemWith(AbstractSilentDataProvider::class, PersonalDataProvider::class),
            'An abstract class implements the interface and cannot be built.'
        );
        $this->assertNotNull(self::problemWith(PrivateConstructorProvider::class, PersonalDataProvider::class));
    }

    /**
     * @param class-string $interface
     */
    private static function problemWith(string $class, string $interface): ?string
    {
        if (!class_exists($class)) {
            return "names {$class}, which does not exist";
        }
        if (!is_subclass_of($class, $interface)) {
            return "names {$class}, which does not implement {$interface}";
        }
        $reflection = new \ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            return "names {$class}, which cannot be instantiated (abstract, or a constructor that is not public)";
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return null;
        }
        if ($constructor->getNumberOfRequiredParameters() > 1) {
            return "names {$class}, whose constructor needs more than the TaskContext it is given";
        }
        $parameters = $constructor->getParameters();
        if ($parameters === []) {
            return null;
        }
        $type = $parameters[0]->getType();
        if (!$type instanceof \ReflectionNamedType || $type->getName() !== TaskContext::class) {
            return "names {$class}, whose constructor does not take the TaskContext it is given";
        }

        return null;
    }
}

final class NeedsMoreThanAContext extends AbstractSilentDataProvider
{
    public function __construct(TaskContext $context, \PDO $pdo)
    {
    }
}

final class PrivateConstructorProvider extends AbstractSilentDataProvider
{
    private function __construct(TaskContext $context)
    {
    }
}
