<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Help;

use Core\Member\TemporaryMemberSession;
use PHPUnit\Framework\TestCase;

/**
 * « Voir le site à sa place » stops after an hour since #2021; the member
 * sheet's help said « le temps de votre session » until #2076. The help
 * names the duration the code applies, so a change of one fails here until
 * the other follows.
 */
final class MemberSheetImpersonationHelpTest extends TestCase
{
    public function testTheHelpAnnouncesTheDurationTheSiteApplies(): void
    {
        $help = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/help/fiche-membre-admin.md');

        self::assertSame(3600, TemporaryMemberSession::MAX_DURATION_SECONDS);
        self::assertStringContainsString("pendant une heure au plus", $help);
        self::assertStringContainsString("le mode s'arrête seul", $help);
        self::assertStringNotContainsString('le temps de votre session', $help);
    }
}
