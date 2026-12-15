<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Help\Discovery;

use Core\Help\Discovery\HelpAudienceProvider;
use Core\Help\Discovery\HelpAudienceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Who answers for `<module>.<name>`, and the « nobody answers, so no »
 * rule (ARCHITECTURE.md §8.95, #1813).
 */
class HelpAudienceRegistryTest extends TestCase
{
    /**
     * A provider that records each question and answers yes for $yes.
     *
     * @param \ArrayObject<int, string> $asked
     * @param string[] $yes
     */
    private function provider(\ArrayObject $asked, array $yes): HelpAudienceProvider
    {
        return new class ($asked, $yes) implements HelpAudienceProvider {
            /**
             * @param \ArrayObject<int, string> $asked
             * @param string[] $yes
             */
            public function __construct(private \ArrayObject $asked, private array $yes)
            {
            }

            public function includes(string $audience, int $accountId): bool
            {
                $this->asked->append($audience . '|' . $accountId);

                return in_array($audience, $this->yes, true);
            }
        };
    }

    public function testTheModuleNamedBeforeTheDotAnswersForTheNameAfterIt(): void
    {
        $asked = new \ArrayObject();
        $registry = new HelpAudienceRegistry();
        $registry->register('rental', $this->provider($asked, ['asset_manager']));
        $registry->register('camps', $this->provider(new \ArrayObject(), []));

        $this->assertTrue($registry->includes('rental.asset_manager', 5));
        $this->assertFalse($registry->includes('camps.asset_manager', 5));
        $this->assertSame(['asset_manager|5'], $asked->getArrayCopy());
    }

    public function testAnAudienceNobodyAnswersForIsANo(): void
    {
        $registry = new HelpAudienceRegistry();

        $this->assertFalse($registry->includes('rental.asset_manager', 5));
        $this->assertFalse($registry->includes('sans_point', 5));
    }

    public function testEachAudienceIsAskedOncePerAccountAndRequest(): void
    {
        $asked = new \ArrayObject();
        $registry = new HelpAudienceRegistry();
        $registry->register('rental', $this->provider($asked, ['asset_manager']));

        $registry->includes('rental.asset_manager', 5);
        $registry->includes('rental.asset_manager', 5);
        $registry->includes('rental.asset_manager', 6);

        $this->assertSame(['asset_manager|5', 'asset_manager|6'], $asked->getArrayCopy());
    }
}
