<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Bounce;

use Core\Mail\Feedback\Bounce\SendMarker;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;

/** The marker a bounce has to quote back to be believed (issue #1920). */
class SendMarkerTest extends TestCase
{
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    private function mint(string $recipient = 'parent@exemple.be'): string
    {
        return SendMarker::mint($this->encryption, $recipient, new \DateTimeImmutable('2026-12-01 10:00:00'));
    }

    public function testItSaysWhenTheMessageLeftWhateverTheCaseOfTheAddress(): void
    {
        $sentAt = SendMarker::sentAt($this->encryption, $this->mint('Parent@Exemple.be'), ' parent@exemple.be ');

        $this->assertSame('2026-12-01 10:00:00', $sentAt?->format('Y-m-d H:i:s'));
    }

    public function testItIsWorthNothingForAnotherAddressAnotherDateOrAnotherSite(): void
    {
        $marker = $this->mint();
        $later = (string) preg_replace('/^\d{10}/', '1999999999', $marker);
        $elsewhere = new EncryptionService(str_repeat('a', 32), str_repeat('c', 32));

        $this->assertNull(SendMarker::sentAt($this->encryption, $marker, 'autre@exemple.be'));
        $this->assertNull(SendMarker::sentAt($this->encryption, $later, 'parent@exemple.be'));
        $this->assertNull(SendMarker::sentAt($elsewhere, $marker, 'parent@exemple.be'));
        $this->assertNull(SendMarker::sentAt($this->encryption, $marker . "\n", 'parent@exemple.be'));
    }

    /** Folded, quoted, indented or re-cased: the servers return headers every way there is. */
    public function testItIsFoundHoweverTheReportQuotesIt(): void
    {
        [$folded, $quoted, $inline] = [$this->mint(), $this->mint(), $this->mint()];

        $this->assertSame([$folded, $quoted, $inline], SendMarker::citedIn(
            "X-ScoutMagic-Send:\r\n\t{$folded}\r\n> x-scoutmagic-send: {$quoted}\r\n({$inline})\r\n{$folded}"
        ));
        $this->assertSame([], SendMarker::citedIn('Bonjour, la réunion est-elle maintenue ?'));
    }

    public function testAMarkerBrokenAcrossTwoLinesIsReadWhole(): void
    {
        $marker = $this->mint();
        $folded = substr($marker, 0, 30) . "\r\n " . substr($marker, 30);

        $this->assertSame([$marker], SendMarker::citedIn('X-ScoutMagic-Send: ' . $folded));
    }

    public function testAReportCannotMakeTheSiteCheckThousandsOfThem(): void
    {
        $body = implode("\n", array_map(fn(): string => $this->mint(), range(1, SendMarker::MAX_CITED * 3)));

        $this->assertCount(SendMarker::MAX_CITED, SendMarker::citedIn($body));
    }

    /** A header line a server would fold is one more way for it to come back changed. */
    public function testTheHeaderFitsOnOneLine(): void
    {
        $this->assertLessThanOrEqual(78, strlen(SendMarker::HEADER . ': ' . $this->mint()));
    }
}
