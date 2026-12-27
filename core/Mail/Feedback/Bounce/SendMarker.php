<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Bounce;

use Core\Security\EncryptionService;

/**
 * What a message of this site carries so that a bounce can prove which
 * message it answers (issue #1920).
 *
 * A delivery-status report returns the headers of the message it refused
 * (RFC 3464, third part of the `multipart/report`), so a header the site
 * signed comes back with every genuine bounce — and nobody who did not
 * receive the message can write one. The marker is `time-nonce-tag`; the tag
 * is keyed by this installation's secret and covers the RECIPIENT, so a
 * marker read in one's own mail is worth nothing against anybody else.
 *
 * **A header of its own, neither the envelope sender nor the
 * `Message-ID`.** Several relays replace both. And a `Message-ID` is quoted
 * in the `In-Reply-To` of every reply, which would hand a parent's marker to
 * everybody they answer.
 *
 * Nothing is stored: the tag is recomputed, and the address stays out of it.
 */
final class SendMarker
{
    public const HEADER = 'X-ScoutMagic-Send';

    /**
     * How many markers one report may cite. A real one cites the message it
     * returns; the ceiling only stops a hostile body from turning every
     * recipient it names into thousands of signature checks.
     */
    public const MAX_CITED = 10;

    /** Never compared with an address index, so never under its purpose. */
    private const PURPOSE = 'mail_send_marker';

    private const PATTERN = '(\d{10})-([0-9a-f]{12})-([0-9a-f]{32})';

    public static function mint(EncryptionService $encryption, string $recipient, \DateTimeImmutable $now): string
    {
        $issued = $now->getTimestamp() . '-' . bin2hex(random_bytes(6));

        return $issued . '-' . self::tag($encryption, $recipient, $issued);
    }

    /**
     * Every marker a report quotes. Read wherever it is, whatever stands in
     * front of it: the header comes back folded, indented or re-cased
     * depending on the server, and the signature is what makes it genuine.
     *
     * @return list<string>
     */
    public static function citedIn(string $text): array
    {
        // Read as written, then with folded lines joined: a relay may break
        // the marker itself across two lines (#2141).
        $unfolded = (string) preg_replace('/\r?\n[ \t]+/', '', $text);

        $cited = [];
        foreach ([$text, $unfolded] as $candidate) {
            if (preg_match_all('/(?<![0-9a-f-])' . self::PATTERN . '(?![0-9a-f-])/', $candidate, $found) > 0) {
                array_push($cited, ...$found[0]);
            }
        }

        return array_slice(array_values(array_unique($cited)), 0, self::MAX_CITED);
    }

    /**
     * When the site sent the message carrying this marker to this address,
     * or null when it never did.
     */
    public static function sentAt(
        EncryptionService $encryption,
        string $marker,
        string $recipient
    ): ?\DateTimeImmutable {
        if (preg_match('/^' . self::PATTERN . '\z/', $marker, $parts) !== 1) {
            return null;
        }

        if (!hash_equals(self::tag($encryption, $recipient, $parts[1] . '-' . $parts[2]), $parts[3])) {
            return null;
        }

        // The site's own timezone: compared with, and stored beside, naive
        // DATETIME columns written on that clock.
        return (new \DateTimeImmutable('@' . $parts[1]))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function tag(EncryptionService $encryption, string $recipient, string $issued): string
    {
        return substr(
            $encryption->blindIndex(
                $issued . "\x00" . EncryptionService::normalizeEmailForIndex($recipient),
                self::PURPOSE
            ),
            0,
            32
        );
    }
}
