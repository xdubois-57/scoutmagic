<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Base64Url\Base64Url;
use Core\Notification\PushSubscriptionKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\PushKeys;

/**
 * What a browser hands out when a device subscribes, and what is not that
 * (issue #1313): `auth` is 16 octets and `p256dh` an uncompressed P-256
 * point of 65 octets from `0x04`, both unpadded base64url. Anything else
 * would fail the whole batch it is sent in, so it is refused up front.
 */
final class PushSubscriptionKeysTest extends TestCase
{
    private static function auth(int $length = 16): string
    {
        return Base64Url::encode(str_repeat("\x01", $length));
    }

    private static function point(int $length = 65, string $marker = "\x04"): string
    {
        $point = $marker . substr(PushKeys::p256dhBytes(), 1);

        return Base64Url::encode(substr(str_pad($point, $length, "\x02"), 0, $length));
    }

    /** 65 octets from `0x04` that satisfy no curve equation. */
    private static function offCurvePoint(): string
    {
        return Base64Url::encode("\x04" . str_repeat("\x02", 64));
    }

    public function testAKeyPairAsABrowserGivesItIsUsable(): void
    {
        $this->assertTrue(PushSubscriptionKeys::areUsable(self::auth(), self::point()));
    }

    /** @return array<string, array{string, string}> */
    public static function unusable(): array
    {
        return [
            'auth is not base64url' => ['not base64 !!', self::point()],
            'p256dh is not base64url' => [self::auth(), 'not base64 !!'],
            'auth is empty' => ['', self::point()],
            'p256dh is empty' => [self::auth(), ''],
            'auth is one octet short' => [self::auth(15), self::point()],
            'auth is one octet long' => [self::auth(17), self::point()],
            'p256dh is one octet short' => [self::auth(), self::point(64)],
            'p256dh is one octet long' => [self::auth(), self::point(66)],
            'p256dh is a compressed point' => [self::auth(), self::point(65, "\x02")],
            'p256dh is not on the curve (issue #1918)' => [self::auth(), self::offCurvePoint()],
            'p256dh is the zero point' => [self::auth(), Base64Url::encode("\x04" . str_repeat("\x00", 64))],
            'both are the placeholders of old tests' => ['auth', 'p256dh'],
        ];
    }

    #[DataProvider('unusable')]
    public function testAnythingElseIsNot(string $auth, string $p256dh): void
    {
        $this->assertFalse(PushSubscriptionKeys::areUsable($auth, $p256dh));
    }

    /** The decoding is the library's, so padded keys, which it also decodes, are accepted. */
    public function testPaddingIsToleratedAsTheLibraryDoes(): void
    {
        $this->assertTrue(PushSubscriptionKeys::areUsable(
            Base64Url::encode(str_repeat("\x01", 16), true),
            Base64Url::encode(PushKeys::p256dhBytes(), true)
        ));
    }
}
