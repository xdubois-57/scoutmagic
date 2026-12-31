<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\Base32;
use Core\Security\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * RFC 6238 itself (issue #2261): the test vectors of its Appendix B, the
 * one-period tolerance and nothing wider, and the base32 an app reads the
 * secret in. The secrets are the RFC's own.
 */
final class TotpTest extends TestCase
{
    private const SHA1_SECRET = '12345678901234567890';
    private const SHA256_SECRET = '12345678901234567890123456789012';
    private const SHA512_SECRET = '1234567890123456789012345678901234567890123456789012345678901234';

    /**
     * RFC 6238, Appendix B: time, then the eight-digit code for SHA-1,
     * SHA-256 and SHA-512.
     *
     * @return array<string, array{int, string, string, string}>
     */
    public static function rfcVectors(): array
    {
        return [
            '59' => [59, '94287082', '46119246', '90693936'],
            '1111111109' => [1111111109, '07081804', '68084774', '25091201'],
            '1111111111' => [1111111111, '14050471', '67062674', '99943326'],
            '1234567890' => [1234567890, '89005924', '91819424', '93441116'],
            '2000000000' => [2000000000, '69279037', '90698825', '38618901'],
            '20000000000' => [20000000000, '65353130', '77737706', '47863826'],
        ];
    }

    #[DataProvider('rfcVectors')]
    public function testTheRfc6238VectorsAreReproduced(int $time, string $sha1, string $sha256, string $sha512): void
    {
        $period = Totp::periodAt($time);

        $this->assertSame($sha1, Totp::codeAt(self::SHA1_SECRET, $period, 8, 'sha1'));
        $this->assertSame($sha256, Totp::codeAt(self::SHA256_SECRET, $period, 8, 'sha256'));
        $this->assertSame($sha512, Totp::codeAt(self::SHA512_SECRET, $period, 8, 'sha512'));
    }

    /** Six digits are the last six of the eight: the same truncation, a smaller modulo. */
    #[DataProvider('rfcVectors')]
    public function testTheSixDigitCodeIsTheLastSixOfTheVector(int $time, string $sha1, string $sha256, string $sha512): void
    {
        $this->assertSame(8, strlen($sha256 . $sha512) / 2);
        $this->assertSame(substr($sha1, -6), Totp::codeAt(self::SHA1_SECRET, Totp::periodAt($time)));
    }

    public function testTheCodeOfTheCurrentPeriodMatches(): void
    {
        $now = 1111111111;
        $code = Totp::codeAt(self::SHA1_SECRET, Totp::periodAt($now));

        $this->assertSame(Totp::periodAt($now), Totp::matchingPeriod(self::SHA1_SECRET, $code, $now));
    }

    public function testOnePeriodEitherSideIsTolerated(): void
    {
        $now = 1111111111;
        $current = Totp::periodAt($now);

        foreach ([-1, 1] as $delta) {
            $code = Totp::codeAt(self::SHA1_SECRET, $current + $delta);
            $this->assertSame($current + $delta, Totp::matchingPeriod(self::SHA1_SECRET, $code, $now), (string) $delta);
        }
    }

    public function testTwoPeriodsAwayIsNeverTolerated(): void
    {
        $now = 1111111111;
        $current = Totp::periodAt($now);

        foreach ([-2, 2, -3, 3] as $delta) {
            $code = Totp::codeAt(self::SHA1_SECRET, $current + $delta);
            // Unless the code happens to be one of the three accepted ones.
            $accepted = array_map(
                static fn(int $d): string => Totp::codeAt(self::SHA1_SECRET, $current + $d),
                [-1, 0, 1]
            );
            if (in_array($code, $accepted, true)) {
                continue;
            }
            $this->assertNull(Totp::matchingPeriod(self::SHA1_SECRET, $code, $now), (string) $delta);
        }
    }

    public function testSpacesInsideATypedCodeAreIgnored(): void
    {
        $now = 1234567890;
        $code = Totp::codeAt(self::SHA1_SECRET, Totp::periodAt($now));

        $this->assertNotNull(Totp::matchingPeriod(self::SHA1_SECRET, substr($code, 0, 3) . ' ' . substr($code, 3), $now));
    }

    /** @return array<string, array{string}> */
    public static function malformedCodes(): array
    {
        return [
            'empty' => [''],
            'five digits' => ['12345'],
            'seven digits' => ['1234567'],
            'letters' => ['abcdef'],
            'signed' => ['-12345'],
        ];
    }

    #[DataProvider('malformedCodes')]
    public function testAMalformedCodeNeverMatches(string $code): void
    {
        $this->assertNull(Totp::matchingPeriod(self::SHA1_SECRET, $code, 59));
    }

    public function testAnotherSecretsCodeDoesNotMatch(): void
    {
        $now = 2000000000;
        $code = Totp::codeAt(random_bytes(Totp::SECRET_BYTES), Totp::periodAt($now));
        $accepted = array_map(
            static fn(int $d): string => Totp::codeAt(self::SHA1_SECRET, Totp::periodAt($now) + $d),
            [-1, 0, 1]
        );

        $this->assertSame(in_array($code, $accepted, true), Totp::matchingPeriod(self::SHA1_SECRET, $code, $now) !== null);
    }

    /** RFC 4648 § 10, without padding. */
    public function testBase32FollowsRfc4648(): void
    {
        $this->assertSame('', Base32::encode(''));
        $this->assertSame('MY', Base32::encode('f'));
        $this->assertSame('MZXQ', Base32::encode('fo'));
        $this->assertSame('MZXW6', Base32::encode('foo'));
        $this->assertSame('MZXW6YQ', Base32::encode('foob'));
        $this->assertSame('MZXW6YTB', Base32::encode('fooba'));
        $this->assertSame('MZXW6YTBOI', Base32::encode('foobar'));
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Base32::encode(self::SHA1_SECRET));
        $this->assertSame('GEZD GNBV GY3T QOJQ', Base32::grouped('GEZDGNBVGY3TQOJQ'));
    }

    public function testASecretIs160Bits(): void
    {
        $this->assertSame(20, Totp::SECRET_BYTES);
        $this->assertSame(32, strlen(Base32::encode(random_bytes(Totp::SECRET_BYTES))));
    }
}
