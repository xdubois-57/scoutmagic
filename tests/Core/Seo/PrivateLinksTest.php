<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Seo\PrivateLinks;
use PHPUnit\Framework\TestCase;

/** Which routes are private links (#2191, D9). */
final class PrivateLinksTest extends TestCase
{
    public function testASecretParameterMakesAPrivateLinkWhateverThePrefix(): void
    {
        $this->assertTrue(PrivateLinks::isPrivateLink('/r/{token}'));
        $this->assertTrue(PrivateLinks::isPrivateLink('/locations/suivi/{id}/{token}/messages'));
        $this->assertTrue(PrivateLinks::isPrivateLink('/calendar/feed/{token}.ics'));
        $this->assertTrue(PrivateLinks::isPrivateLink('/s/{code}'));
        $this->assertTrue(PrivateLinks::isPrivateLink('/un/module/futur/{token}'));
    }

    public function testALinkWhoseSecretIsElsewhereIsListed(): void
    {
        $this->assertTrue(PrivateLinks::isPrivateLink('/auth/verify'));
        $this->assertTrue(PrivateLinks::isPrivateLink('/mass-mail/unsubscribe/{id}'));
    }

    public function testAPublicAddressIsNot(): void
    {
        foreach (['/', '/news/{id}', '/locations/{slug}', '/pages/camp', '/tokens', '/{tokenized}'] as $path) {
            $this->assertFalse(PrivateLinks::isPrivateLink($path), $path);
        }
    }
}
