<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Security\EncryptionService;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalTemplateVersionRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/** Two saves of one asset's templates go one after the other (issue #1921), on the production engine. */
#[Group('database')]
final class TemplateSaveLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testASecondSaveWaitsForTheFirst(): void
    {
        $pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $assetId = (new RentalAssetRepository($pdo, $encryption))
            ->create('Local', 'Local', 'local', 60, 1, null, null, null, true);

        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $theirs = new RentalTemplateVersionRepository($other);

        $blocked = (new RentalTemplateVersionRepository($pdo))->serialised(
            $assetId,
            function () use ($theirs, $assetId): bool {
                try {
                    $theirs->serialised($assetId, static fn(): bool => true);
                } catch (\PDOException) {
                    return true;
                }

                return false;
            }
        );

        $this->assertTrue($blocked, 'the second save ran while the first was still writing');
        $this->assertTrue($theirs->serialised($assetId, static fn(): bool => true), 'the lock was kept');
    }
}
