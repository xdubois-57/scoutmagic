<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Client;

use Modules\InboundMail\Client\MessageShapeGuard;
use Modules\InboundMail\Client\MessageSizeAdvice;
use PHPUnit\Framework\TestCase;

/**
 * What is kept away from the mail library, and what is not (issue #2102).
 * That each ceiling is low enough for the library is proved by
 * `HostileMail\HostileMailCollectionTest`; here, where it stands.
 */
final class MessageShapeGuardTest extends TestCase
{
    private const MEGABYTE = 1024 * 1024;
    private const MIXED = "Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n";

    public function testAnOrdinaryMessageIsAccepted(): void
    {
        $parts = str_repeat("--b\r\nContent-Type: text/plain\r\n\r\nBonjour\r\n", 40) . "--b--\r\n";

        $this->assertFalse(MessageShapeGuard::refuses("Subject: x\r\n\r\n", "Bonjour\r\n"));
        $this->assertFalse(MessageShapeGuard::refuses(self::MIXED, $parts));
        $this->assertFalse(MessageShapeGuard::refuses('', ''));
    }

    public function testAHeaderIsBoundedInBytesLinesParametersAndAddresses(): void
    {
        $this->assertFalse(MessageShapeGuard::refusesHeader(str_repeat('a', 128 * 1024)));
        $this->assertTrue(MessageShapeGuard::refusesHeader(str_repeat('a', 128 * 1024 + 1)));
        $this->assertFalse(MessageShapeGuard::refusesHeader(str_repeat("a: b\r\n", 10_000)));
        $this->assertTrue(MessageShapeGuard::refusesHeader(str_repeat("a: b\r\n", 10_001)));
        $this->assertFalse(MessageShapeGuard::refusesHeader(str_repeat(';a=b', 5_000)));
        $this->assertTrue(MessageShapeGuard::refusesHeader(str_repeat(';a=b', 5_001)));
        $this->assertFalse(MessageShapeGuard::refusesHeader(str_repeat('a@b.be,', 5_000)));
        $this->assertTrue(MessageShapeGuard::refusesHeader(str_repeat('a@b.be,', 5_001)));
    }

    public function testPartsAndNestingAreBounded(): void
    {
        $parts = static fn(int $count): string => str_repeat("--b\r\n\r\nx\r\n", $count) . '--b--';
        $this->assertFalse(MessageShapeGuard::refuses(self::MIXED, $parts(490)));
        $this->assertTrue(MessageShapeGuard::refuses(self::MIXED, $parts(510)));

        $this->assertFalse(MessageShapeGuard::refuses(...self::nested(9)));
        $this->assertTrue(MessageShapeGuard::refuses(...self::nested(12)));
    }

    /** The headers of the parts count together, whatever each one weighs. */
    public function testTheHeadersOfEveryPartAreAddedUp(): void
    {
        $part = "--b\r\nX-A: " . str_repeat('a', 120_000) . "\r\n\r\nx\r\n";

        $this->assertFalse(MessageShapeGuard::refuses(self::MIXED, str_repeat($part, 7) . '--b--'));
        $this->assertTrue(MessageShapeGuard::refuses(self::MIXED, str_repeat($part, 10) . '--b--'));
    }

    public function testAMessageIsRefusedForTheMemoryItsParsingNeeds(): void
    {
        $body = str_repeat('a', 4 * self::MEGABYTE);
        $this->assertFalse(MessageShapeGuard::refuses("Subject: x\r\n\r\n", $body, 60 * self::MEGABYTE));
        $this->assertTrue(MessageShapeGuard::refuses("Subject: x\r\n\r\n", $body, 30 * self::MEGABYTE));

        [$header, $nested] = self::nested(9, $body);
        $this->assertTrue(MessageShapeGuard::refuses($header, $nested, 60 * self::MEGABYTE), 'nesting costs more');
        $this->assertFalse(MessageShapeGuard::refuses($header, $nested, 160 * self::MEGABYTE));
    }

    /** With next to nothing left, an ordinary message is still tried. */
    public function testASmallMessageIsNeverRefusedForMemory(): void
    {
        $this->assertFalse(MessageShapeGuard::refuses("Subject: x\r\n\r\n", str_repeat('a', 1000), 0));
        $this->assertSame(self::MEGABYTE, MessageShapeGuard::largestReadableBytes(0));
    }

    public function testTheSettingIsQuestionedOnlyAboveWhatMemoryAllows(): void
    {
        $this->assertNull(MessageSizeAdvice::warningFor('8', '128M'), 'the default, on the reference host');
        $this->assertNull(MessageSizeAdvice::warningFor('1000', '-1'));
        $this->assertNull(MessageSizeAdvice::warningFor('25', '512M'));

        $warning = MessageSizeAdvice::warningFor('25', '128M');
        $this->assertNotNull($warning);
        $this->assertStringContainsString('25 Mo', $warning);
        $this->assertStringContainsString('Non lu', $warning);
    }

    /** @return array{string, string} header and body */
    private static function nested(int $levels, string $inner = 'x'): array
    {
        $name = static fn(int $level): string => sprintf('n%03d', $level);
        $header = "Content-Type: multipart/mixed; boundary={$name(1)}\r\n\r\n";
        $body = '';
        for ($level = 2; $level <= $levels; $level++) {
            $body .= "--{$name($level - 1)}\r\nContent-Type: multipart/mixed; boundary={$name($level)}\r\n\r\n";
        }

        return [$header, $body . "--{$name($levels)}\r\n\r\n" . $inner . "\r\n--{$name($levels)}--\r\n"];
    }
}
