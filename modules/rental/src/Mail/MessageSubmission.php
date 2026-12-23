<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Core\Security\SessionStore;

/**
 * One submission of a message form, recognised when it comes back (issue
 * #2003): a form sent without leaving the page keeps its text when the
 * answer is lost, so « Envoyer » again must not write a message the first
 * attempt had already kept.
 *
 * The form carries a random key, renewed after each message kept. The key
 * and the words together name the submission: a form gone back to and
 * reworded is another message, whatever its key.
 *
 * Remembered in the session, as a digest and the answer given — never the
 * words. `alreadyAnswered()` opens the session for writing, which re-reads
 * it and holds its lock until the request ends: a second attempt waits for
 * the first one's answer rather than running beside it.
 */
final class MessageSubmission
{
    public const FIELD = 'message_key';

    private const SESSION_KEY = 'rental_message_submissions';
    private const REMEMBERED = 20;

    private function __construct(private readonly ?string $digest)
    {
    }

    public static function of(int $bookingId, mixed $key, string $body): self
    {
        return new self(
            is_string($key) && preg_match('/^[0-9a-f]{32}$/', $key) === 1
                ? hash('sha256', $bookingId . "\0" . $key . "\0" . $body)
                : null
        );
    }

    public static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @return array{type: string, message: string}|null what the first attempt answered, once its message was kept */
    public function alreadyAnswered(): ?array
    {
        if ($this->digest === null) {
            return null;
        }
        SessionStore::ensureWritable();

        return self::remembered()[$this->digest] ?? null;
    }

    /** The message is kept: what to answer if this submission comes back. */
    public function answered(string $type, string $message): void
    {
        if ($this->digest === null) {
            return;
        }
        $all = self::remembered();
        $all[$this->digest] = ['type' => $type, 'message' => $message];
        SessionStore::set(self::SESSION_KEY, array_slice($all, -self::REMEMBERED, null, true));
    }

    /** @return array<string, array{type: string, message: string}> */
    private static function remembered(): array
    {
        $all = SessionStore::get(self::SESSION_KEY);

        return is_array($all) ? $all : [];
    }
}
