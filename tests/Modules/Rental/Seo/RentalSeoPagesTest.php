<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Seo;

use Core\Security\EncryptionService;
use Core\Seo\SeoPage;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Seo\RentalSeoPages;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The rentals offered to search engines (#2191): what the public site shows, nothing else.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RentalSeoPagesTest extends TestCase
{
    public function testTheListAndEveryAssetThePublicSiteShows(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        RentalTestHelper::createTables($pdo);
        $assets = new RentalAssetRepository($pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $create = static fn (string $slug, bool $isPublic): int
            => $assets->create('Local', 'Local ' . $slug, $slug, 60, 1, '17:00', '11:00', null, $isPublic);

        $create('chalet-des-bois', true);
        $create('reserve-interne', false);
        $assets->setArchived($create('ancien-local', true), true);

        $paths = array_map(
            static fn (SeoPage $page): string => $page->path,
            (new RentalSeoPages($assets))->seoPages()
        );

        $this->assertSame(['/locations', '/locations/chalet-des-bois'], $paths);
    }
}
