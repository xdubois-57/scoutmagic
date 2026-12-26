<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\HostileMail;

/**
 * Raw messages written to stop a collection (issue #2102), and the ordinary
 * ones that must still come through. Each was measured to kill, or to hold
 * for minutes, a pass that handed it to the mail library unchecked.
 */
final class HostileMail
{
    private const HEAD = "From: Inconnu <inconnu@example.org>\r\nSubject: Forme hostile\r\n"
        . "Message-ID: <hostile@example.org>\r\nDate: Mon, 12 Jul 2027 09:30:00 +0200\r\n";

    private const MIXED = "Content-Type: multipart/mixed; boundary=\"frontiere\"\r\n";

    /** @return array<string, string> shape => what a pass must make of it: « refused » or « kept » */
    public static function shapes(): array
    {
        return [
            'nesting' => 'refused',
            'continuations' => 'refused',
            'parameters' => 'refused',
            'headers' => 'refused',
            'recipients' => 'refused',
            'boundaries' => 'refused',
            'no_blank_line' => 'refused',
            'too_large' => 'refused',
            'boundary_with_backslash' => 'refused',
            'endless_name' => 'refused',
            'endless_date' => 'refused',
            'many_attachments' => 'refused',
            'angle_brackets' => 'kept',
            'null_bytes' => 'kept',
            'slashes_in_a_tag' => 'kept',
            'backticks_in_a_value' => 'kept',
            'closing_brackets' => 'kept',
            'invalid_text' => 'kept',
            'many_images' => 'kept',
            'ordinary_large' => 'kept',
            'ordinary_large_nested' => 'kept',
        ];
    }

    public static function raw(string $shape): string
    {
        return match ($shape) {
            'nesting' => self::nested(1500),
            // The library drops a backslash and its letter from a boundary.
            'boundary_with_backslash' => self::nested(1500, 'boundary="n\\s00000"'),
            'endless_name' => self::HEAD . 'Reply-To: x' . str_repeat(' ', 125_000) . "y <a@b.be>\r\n\r\nBonjour",
            'endless_date' => (string) preg_replace('/Date: .*/', 'Date: ' . str_repeat('+', 125_000), self::HEAD)
                . "\r\nBonjour",
            'continuations' => self::HEAD . 'Content-Type: text/plain'
                . self::numbered(100_000, static fn(int $i): string => ";\r\n name*{$i}=b") . "\r\n\r\nBonjour",
            'parameters' => self::HEAD . 'Content-Type: text/plain'
                . self::numbered(1_000_000, static fn(int $i): string => ";a{$i}=") . "\r\n\r\nBonjour",
            'headers' => self::HEAD
                . self::numbered(400_000, static fn(int $i): string => "X-{$i}: b\r\n") . "\r\nBonjour",
            'recipients' => self::HEAD . 'To: ' . str_repeat('a@b.be, ', 50_000) . "a@b.be\r\n\r\nBonjour",
            'boundaries' => self::HEAD . self::MIXED . "\r\n"
                . str_repeat("--frontiere\r\n\r\nx\r\n", 400_000) . "--frontiere--\r\n",
            'no_blank_line' => self::HEAD . self::MIXED . "\r\n--frontiere\r\n"
                . str_repeat('X-Entete: ' . str_repeat('b', 60) . "\r\n", 42_000) . "--frontiere--\r\n",
            'too_large' => self::withPdf(15.0),
            'many_attachments' => self::HEAD . self::MIXED . "\r\n"
                . self::numbered(20_000, static fn(int $i): string => "--frontiere\r\n"
                    . "Content-Disposition: attachment; filename=a{$i}.pdf\r\n\r\nx\r\n") . "--frontiere--\r\n",
            'angle_brackets' => self::HEAD . "Content-Type: text/html\r\n\r\n" . str_repeat("\x3c", 1_000_000),
            'null_bytes' => self::HEAD . "Content-Type: text/html\r\n\r\n" . str_repeat("\0", 1_000_000) . 'fin',
            'slashes_in_a_tag' => self::HEAD . "Content-Type: text/html\r\n\r\n<a "
                . str_repeat('/', 600_000) . '>x</a>',
            'backticks_in_a_value' => self::HEAD . "Content-Type: text/html\r\n\r\n<a href=x"
                . str_repeat('`', 600_000) . '>x</a>',
            'closing_brackets' => self::HEAD . "Content-Type: text/html\r\n\r\n" . str_repeat('>', 8_000_000),
            'invalid_text' => self::HEAD . "Content-Type: text/html\r\n\r\n" . str_repeat("\xff", 8_000_000),
            'many_images' => self::manyImages(240),
            'ordinary_large' => self::withPdf(7.9),
            'ordinary_large_nested' => self::nestedWithPdf(7.9),
            default => throw new \InvalidArgumentException($shape),
        };
    }

    public static function ordinary(): string
    {
        return "From: Jeanne Martin <jeanne@example.be>\r\nSubject: Demande de location\r\n"
            . "Message-ID: <demande@example.be>\r\nDate: Mon, 12 Jul 2027 09:30:00 +0200\r\n"
            . "\r\nBonjour, est-ce libre ?\r\n";
    }

    /** @param \Closure(int): string $line */
    private static function numbered(int $count, \Closure $line): string
    {
        $out = '';
        for ($i = 0; $i < $count; $i++) {
            $out .= $line($i);
        }

        return $out;
    }

    private static function nested(int $levels, ?string $first = null): string
    {
        // Same length for every name, so none is the prefix of another.
        $name = static fn(int $i): string => sprintf('n%05d', $i);
        $open = '';
        $close = '';
        for ($i = 1; $i < $levels; $i++) {
            $open .= '--' . $name($i - 1) . "\r\nContent-Type: multipart/mixed; boundary={$name($i)}\r\n\r\n";
            $close = '--' . $name($i) . "--\r\n" . $close;
        }

        return self::HEAD . 'Content-Type: multipart/mixed; ' . ($first ?? "boundary={$name(0)}") . "\r\n\r\n"
            . "Un pr\u{E9}ambule.\r\n\r\n" . $open
            . '--' . $name($levels - 1) . "\r\n\r\nfond\r\n" . $close . '--' . $name(0) . "--\r\n";
    }

    /** A PDF whose message weighs $megabytes once encoded. */
    private static function pdfPart(float $megabytes): string
    {
        $bytes = "%PDF-1.4\n" . random_bytes((int) ($megabytes * 1024 * 1024 * 57 / 78));

        return "Content-Type: application/pdf; name=\"contrat.pdf\"\r\nContent-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"contrat.pdf\"\r\n\r\n"
            . chunk_split(base64_encode($bytes), 76, "\r\n");
    }

    private static function withPdf(float $megabytes): string
    {
        return self::HEAD . self::MIXED . "\r\n--frontiere\r\nContent-Type: text/plain\r\n\r\nVoici.\r\n"
            . "--frontiere\r\n" . self::pdfPart($megabytes) . "--frontiere--\r\n";
    }

    /** What an ordinary mail client writes: related and alternative inside mixed. */
    private static function nestedWithPdf(float $megabytes): string
    {
        return self::HEAD . self::MIXED . "\r\n--frontiere\r\n"
            . "Content-Type: multipart/related; boundary=\"lies\"\r\n\r\n--lies\r\n"
            . "Content-Type: multipart/alternative; boundary=\"choix\"\r\n\r\n"
            . "--choix\r\nContent-Type: text/plain\r\n\r\nVoici.\r\n"
            . "--choix\r\nContent-Type: text/html\r\n\r\n<p>Voici.</p>\r\n--choix--\r\n"
            . "--lies\r\n" . self::pdfPart($megabytes) . "--lies--\r\n--frontiere--\r\n";
    }

    /** Lossless WebP files of 2 KB, 7 071 × 7 071 pixels each, all different. */
    private static function manyImages(int $count): string
    {
        $image = imagecreate(7071, 7071);
        imagecolorallocate($image, 200, 30, 30);
        imagepalettetotruecolor($image);
        ob_start();
        imagewebp($image, null, IMG_WEBP_LOSSLESS);
        $webp = (string) ob_get_clean();
        unset($image);

        return self::HEAD . self::MIXED . "\r\n"
            . self::numbered($count, static function (int $i) use ($webp): string {
                // A trailing RIFF chunk makes each file its own, unread by the decoder.
                $file = $webp . 'XTRA' . pack('V', 4) . pack('V', $i);
                $file = substr_replace($file, pack('V', strlen($file) - 8), 4, 4);

                return "--frontiere\r\nContent-Type: image/webp; name=\"p{$i}.webp\"\r\n"
                    . "Content-Transfer-Encoding: base64\r\n"
                    . "Content-Disposition: attachment; filename=\"p{$i}.webp\"\r\n\r\n"
                    . chunk_split(base64_encode($file), 76, "\r\n");
            }) . "--frontiere--\r\n";
    }
}
