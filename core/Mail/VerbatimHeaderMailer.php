<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * A PHPMailer that writes some headers exactly as given (#2141).
 *
 * PHPMailer Q-encodes any header value longer than its line limit, and with
 * `mail()` that limit is 63: `List-Unsubscribe` became unreadable to mail
 * clients and the bounce marker was cut in two. These headers are read by
 * machines, which decode nothing there.
 */
final class VerbatimHeaderMailer extends PHPMailer
{
    /** @var list<string> */
    private array $verbatim = [];

    /**
     * A header written unencoded, when its value is printable ASCII and fits
     * on one line (RFC 5322 §2.1.1). Any other value is encoded as usual; a
     * line break is refused by addCustomHeader() itself.
     */
    public function addVerbatimHeader(string $name, string $value): void
    {
        $this->addCustomHeader($name, $value);

        if (preg_match('/^[\x20-\x7E]{1,900}$/D', trim($value)) === 1) {
            $this->verbatim[] = trim($value);
        }
    }

    /**
     * @param string $str
     * @param string $position
     */
    #[\Override]
    public function encodeHeader($str, $position = 'text')
    {
        if ($position === 'text' && in_array($str, $this->verbatim, true)) {
            return $str;
        }

        return parent::encodeHeader($str, $position);
    }
}
