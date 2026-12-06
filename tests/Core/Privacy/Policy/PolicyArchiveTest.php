<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Policy;

use Core\Privacy\Policy\PolicyArchive;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use PHPUnit\Framework\TestCase;

/**
 * Which refusal of the insert PolicyArchive::archive() retries without an
 * author (review of #1715): the foreign key's alone. A deadlock or a lock
 * wait timeout may already have rolled the caller's transaction back, and a
 * retry would then write outside it, in autocommit. The foreign key path on
 * the real engine is PrivacyPolicyVersionsOnMysqlTest's.
 */
final class PolicyArchiveTest extends TestCase
{
    public function testADeadlockIsThrownWithoutARetry(): void
    {
        $versions = $this->createMock(PrivacyPolicyVersionRepository::class);
        $versions->method('findByHash')->willReturn(null);
        $versions->expects($this->once())->method('insert')
            ->willThrowException($this->pdoException('40001', 1213, 'Deadlock found when trying to get lock'));

        $this->expectException(\PDOException::class);
        (new PolicyArchive($versions))->archive('<p>Texte</p>', 42);
    }

    public function testAMissingAuthorIsRetriedWithoutOne(): void
    {
        $authors = [];
        $versions = $this->createMock(PrivacyPolicyVersionRepository::class);
        $versions->method('findByHash')->willReturn(null);
        $versions->expects($this->exactly(2))->method('insert')
            ->willReturnCallback(function (PrivacyPolicyVersion $version) use (&$authors): bool {
                $authors[] = $version->createdByUserAccountId;
                if (count($authors) === 1) {
                    throw $this->pdoException('23000', 1452, 'Cannot add or update a child row');
                }

                return true;
            });

        $archived = (new PolicyArchive($versions))->archive('<p>Texte</p>', 42);

        $this->assertSame([42, null], $authors);
        $this->assertTrue($archived['created']);
        $this->assertNull($archived['version']->createdByUserAccountId);
    }

    private function pdoException(string $sqlstate, int $driverCode, string $message): \PDOException
    {
        $exception = new \PDOException($message);
        $exception->errorInfo = [$sqlstate, $driverCode, $message];

        return $exception;
    }
}
