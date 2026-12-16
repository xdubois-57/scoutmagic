<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\LikePattern;
use PHPUnit\Framework\TestCase;

/** What each LIKE search of the site binds (issue #1586). */
final class LikePatternTest extends TestCase
{
    public function testWildcardsAndTheEscapeCharacterAreNeutralised(): void
    {
        $this->assertSame('100!% prix!_final a!!b', LikePattern::escape('100% prix_final a!b'));
    }

    public function testEachEscapeIsAppliedOnce(): void
    {
        // An escape inserted for `%` is not escaped again as a `!`.
        $this->assertSame('!%!!', LikePattern::escape('%!'));
    }

    public function testThePatternShapes(): void
    {
        $this->assertSame('%a!_b%', LikePattern::contains('a_b'));
        $this->assertSame('a!_b%', LikePattern::startsWith('a_b'));
        $this->assertSame(" ESCAPE '!'", LikePattern::ESCAPE);
    }
}
