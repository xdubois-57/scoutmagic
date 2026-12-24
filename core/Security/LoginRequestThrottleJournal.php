<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Journal\JournalService;

/**
 * The journal line of a sign-in e-mail refused by its hourly per-address
 * limit (issue #1458): AuthService::requestMagicLink() and
 * PasswordResetService::requestReset() each refuse past five requests an
 * hour, and used to do so without a word — support saw five requests and
 * never the sixth, which is the one the person was waiting for.
 *
 * **One line per address and per hour, never one per attempt**: a script
 * hammering one address writes a line an hour, not a line a request. The
 * aggregation is on the address's blind index, kept in
 * `login_request_throttle_notices` and never in the line, which carries the
 * mechanism and nothing that names anybody — no address, no account (looking
 * the account up would cost a known address more than an unknown one).
 *
 * Nothing here changes what the visitor is answered: the refusal is the
 * same for an address with an account and one without, as it always was.
 */
final class LoginRequestThrottleJournal
{
    public const EVENT = 'login_request_throttled';
    public const MECHANISM_MAGIC_LINK = 'magic_link';
    public const MECHANISM_PASSWORD_RESET = 'password_reset';
    /** `POST /login/passkey/verify`, per source rather than per address (issue #1610). */
    public const MECHANISM_PASSKEY = 'passkey';
    /**
     * `GET /login/passkey/options`, per source (issue #2043). Its own name:
     * under the one above, requests that verify nothing would take the
     * hour's only line from a flood of verifications.
     */
    public const MECHANISM_PASSKEY_OPTIONS = 'passkey_options';
    /** Unknown codes tried at `GET /s/{code}`, per source (issue #1586, Core\Url\ShortUrlFailureThrottle). */
    public const MECHANISM_SHORT_URL = 'short_url';

    /** The window a line covers, the same hour the limits count over. */
    public const WINDOW_SECONDS = 3600;

    public function __construct(private LoginRequestThrottleRepository $notices)
    {
    }

    /**
     * Report a refused request, unless this address was already reported
     * for this mechanism within the hour. With no journal there is nothing
     * to write, and nothing is claimed either. A line that cannot be written
     * gives its notice back and throws; the request forms swallow it.
     *
     * @param self::MECHANISM_* $mechanism
     */
    public function record(?JournalService $journal, string $mechanism, string $emailBlindIndex): void
    {
        if ($journal === null) {
            return;
        }

        if (!$this->notices->claimNotice($mechanism, $emailBlindIndex, self::WINDOW_SECONDS)) {
            return;
        }

        try {
            $journal->log(
                'core',
                self::EVENT,
                'security',
                match ($mechanism) {
                    self::MECHANISM_MAGIC_LINK
                        => 'Demandes de lien magique refusées pour une adresse : limite horaire atteinte',
                    self::MECHANISM_PASSKEY
                        => 'Vérifications de passkey refusées pour une source : limite horaire atteinte',
                    self::MECHANISM_PASSKEY_OPTIONS
                        => 'Demandes de connexion par passkey refusées pour une source : limite horaire atteinte',
                    self::MECHANISM_SHORT_URL
                        => 'Liens courts refusés pour une source : trop de codes inconnus essayés en une heure',
                    default
                        => 'Demandes de réinitialisation de mot de passe refusées pour une adresse : '
                            . 'limite horaire atteinte',
                },
                ['mechanism' => $mechanism],
                null
            );
        } catch (\Throwable $e) {
            // The line was not written, so the hour is not spent: the next
            // refusal tries again. The caller decides what the failure costs
            // the answer (nothing, on the request forms).
            // A release that fails too must not hide why the line was not
            // written: the claim then simply waits out its hour.
            try {
                $this->notices->release($mechanism, $emailBlindIndex);
            } catch (\Throwable) {
            }

            throw $e;
        }
    }
}
