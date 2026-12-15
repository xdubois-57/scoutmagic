<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Mail\Feedback\Seed\MxProviderMap;
use Core\Mail\Transport\MailDomainName;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailRoutingTarget;
use PHPUnit\Framework\TestCase;

/**
 * The families a routing exception can name, their public aliases, and the
 * one spelling of a domain both ends agree on (issue #1831).
 */
class MailFamilyTest extends TestCase
{
    /** Exactly the providers the MX map recognises, and no other. */
    public function testEveryFamilyIsAProviderTheMxMapKnows(): void
    {
        $keys = array_values(array_unique(MxProviderMap::SUFFIXES));
        sort($keys);
        $families = array_map(static fn(MailFamily $f): string => $f->providerKey(), MailFamily::cases());
        sort($families);

        $this->assertSame($keys, $families);
    }

    public function testThePublicAliasesAreMatchedExactly(): void
    {
        $this->assertSame(MailFamily::Microsoft, MailFamily::ofAlias('hotmail.com'));
        $this->assertSame(MailFamily::Microsoft, MailFamily::ofAlias('live.be'));
        $this->assertSame(MailFamily::Google, MailFamily::ofAlias('googlemail.com'));
        $this->assertSame(MailFamily::Yahoo, MailFamily::ofAlias('aol.com'));
        $this->assertSame(MailFamily::Proton, MailFamily::ofAlias('pm.me'));
        $this->assertNull(MailFamily::ofAlias('hotmail.com.example'));
        $this->assertNull(MailFamily::ofAlias('mail.hotmail.com'));
        $this->assertNull(MailFamily::ofAlias('famille.be'));
    }

    public function testNoDomainBelongsToTwoFamilies(): void
    {
        $seen = [];
        foreach (MailFamily::cases() as $family) {
            foreach ($family->aliases() as $alias) {
                $this->assertArrayNotHasKey($alias, $seen, $alias . ' is in two families');
                $seen[$alias] = true;
                $this->assertTrue(MailDomainName::isPlausible($alias), $alias);
            }
            // The provider key is one of its own aliases, so a seed reading
            // under « outlook.com » and a recipient at outlook.com agree.
            $this->assertContains($family->providerKey(), $family->aliases());
        }
    }

    public function testADomainIsNormalisedTheSameWayAtBothEnds(): void
    {
        $this->assertSame('famille.be', MailDomainName::normalize(' Famille.BE. '));
        $this->assertSame('famille.be', MailDomainName::ofAddress('Prenom@FAMILLE.be'));
        $this->assertSame('', MailDomainName::ofAddress('pas-une-adresse'));
        $this->assertSame('b.be', MailDomainName::ofAddress('a@x@b.be'), 'The last @ decides.');
    }

    public function testAnInternationalisedDomainTurnsIntoItsAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            $this->assertSame('société.be', MailDomainName::normalize('Société.be'));
            $this->assertFalse(MailDomainName::isPlausible('société.be'), 'Refused rather than never matched.');

            return;
        }

        $this->assertSame('xn--socit-esab.be', MailDomainName::normalize('Société.be'));
    }

    public function testATargetIsAFamilyOrAPlausibleDomain(): void
    {
        $this->assertSame('famille Microsoft', MailRoutingTarget::family(MailFamily::Microsoft)->publicLabel());
        $this->assertSame('domaine exact', MailRoutingTarget::domain('famille.be')->publicLabel());
        $this->assertSame(MailFamily::Microsoft, MailRoutingTarget::fromSeedKey('outlook.com')->family);
        $this->assertSame('skynet.be', MailRoutingTarget::fromSeedKey('skynet.be')->domain);
        $this->assertSame('outlook.com', MailRoutingTarget::fromSeedKey('outlook.com')->seedKey());

        $this->expectException(\InvalidArgumentException::class);
        MailRoutingTarget::domain('pas un domaine');
    }
}
