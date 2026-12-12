<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

/**
 * A square PNG that says one short thing in words, served in place of an
 * image an e-mail points at once that image no longer applies (issue
 * #1765): a cancelled ticket's QR, a payment QR once the payment arrived.
 *
 * **An e-mail already sent cannot be changed; the image it fetches can.**
 * A 404 there is a broken square that tells the reader nothing, while a
 * QR that still scans is worse — it invites a payment already made or a
 * ticket no longer valid. So the URL keeps answering, with words.
 *
 * Drawn with GD, which every image path of the site already needs, in the
 * font endroid/qr-code ships (a dependency the QR codes themselves pull
 * in). Without FreeType or without that font it falls back to GD's
 * built-in bitmap font: plainer, unaccented, still readable.
 */
final class NoticeImage
{
    private const FONT = __DIR__ . '/../../vendor/endroid/qr-code/assets/open_sans.ttf';

    /**
     * @param list<string> $lines one to three short lines, the first set larger
     * @return string raw PNG bytes
     */
    public static function png(array $lines, int $size = 400): string
    {
        $image = imagecreatetruecolor($size, $size);
        if ($image === false) {
            throw new \RuntimeException('GD could not allocate the notice image.');
        }

        $background = (int) imagecolorallocate($image, 255, 255, 255);
        $border = (int) imagecolorallocate($image, 160, 160, 160);
        $ink = (int) imagecolorallocate($image, 33, 37, 41);
        imagefilledrectangle($image, 0, 0, $size - 1, $size - 1, $background);
        imagerectangle($image, 4, 4, $size - 5, $size - 5, $border);

        $lines = array_slice($lines, 0, 3);
        if (function_exists('imagettftext') && is_file(self::FONT)) {
            self::drawTrueType($image, $lines, $size, $ink);
        } else {
            self::drawBitmap($image, $lines, $size, $ink);
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return $png;
    }

    /**
     * @param list<string> $lines
     */
    private static function drawTrueType(\GdImage $image, array $lines, int $size, int $ink): void
    {
        $sizes = [];
        foreach ($lines as $index => $line) {
            $sizes[] = self::fitting($line, $index === 0 ? $size / 12 : $size / 20, $size - 40);
        }

        $lineHeights = array_map(static fn (float $points): float => $points * 1.8, $sizes);
        $y = ($size - array_sum($lineHeights)) / 2;

        foreach ($lines as $index => $line) {
            $y += $lineHeights[$index];
            $box = imagettfbbox($sizes[$index], 0, self::FONT, $line);
            $width = $box === false ? 0 : $box[2] - $box[0];
            imagettftext(
                $image,
                $sizes[$index],
                0,
                (int) (($size - $width) / 2),
                (int) ($y - $lineHeights[$index] * 0.3),
                $ink,
                self::FONT,
                $line
            );
        }
    }

    /** The largest size up to $points at which $line fits $maxWidth. */
    private static function fitting(string $line, float $points, int $maxWidth): float
    {
        while ($points > 8) {
            $box = imagettfbbox($points, 0, self::FONT, $line);
            if ($box !== false && $box[2] - $box[0] <= $maxWidth) {
                break;
            }
            $points -= 1;
        }

        return $points;
    }

    /**
     * @param list<string> $lines
     */
    private static function drawBitmap(\GdImage $image, array $lines, int $size, int $ink): void
    {
        $font = 5;
        $height = imagefontheight($font) * 2;
        $y = (int) (($size - $height * count($lines)) / 2);

        foreach ($lines as $line) {
            // The built-in font is Latin-2 at best: drop the accents
            // rather than print mojibake — through the project's own map,
            // never iconv, whose transliteration depends on the C library.
            $plain = self::ascii($line);
            $width = imagefontwidth($font) * strlen($plain);
            imagestring($image, $font, (int) (($size - $width) / 2), $y, $plain, $ink);
            $y += $height;
        }
    }

    /** $line with its accents folded, case kept, anything else non-ASCII dropped. */
    private static function ascii(string $line): string
    {
        $folded = preg_replace_callback('/[^\x00-\x7F]/u', static function (array $match): string {
            $lower = mb_strtolower($match[0], 'UTF-8');
            $plain = \Core\Service\TextNormalizerService::withoutAccents($lower);

            return $lower !== $match[0] ? strtoupper($plain) : $plain;
        }, $line) ?? $line;

        return (string) preg_replace('/[^\x00-\x7F]/', '', $folded);
    }
}
