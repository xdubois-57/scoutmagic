<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Journal;

class JournalService
{
    /** The widths of event_log's columns (schema/core.sql), in characters. */
    public const DESCRIPTION_MAX = 500;
    public const CATEGORY_MAX = 50;
    public const TYPE_MAX = 100;

    /** Written in place of a context that cannot be encoded at all. */
    private const UNENCODABLE_CONTEXT = '{"context_unencodable":true}';

    public function __construct(private JournalRepository $repository)
    {
    }

    /**
     * Log an event.
     *
     * @param string      $category    'core' or module_id
     * @param string      $type        e.g. 'login_success', 'import_desk'
     * @param string      $level       One of the four values of
     *                                 event_log.level (schema/core.sql):
     *                                 'info' — something happened as
     *                                 intended; 'warning' — something went
     *                                 wrong and recovers by itself (a retry,
     *                                 a fallback, the next run); 'error' —
     *                                 something went wrong and somebody has
     *                                 to act, which is also what
     *                                 Core\Http\ErrorHandler writes for an
     *                                 uncaught throwable; 'security' — an
     *                                 act on rights or access an audit reads.
     *                                 A failure is never 'info': the reader
     *                                 who filters /admin/journal on
     *                                 « Erreur » would not see it (#1450).
     * @param string      $description Human-readable short description (no personal data!).
     *                                 Stored in a VARCHAR(500): this method cuts
     *                                 it to fit, by characters (issue #1438),
     *                                 after JournalTextRedaction::redact().
     * @param array<string, mixed> $context Optional JSON context. A value
     *                                 under a free-text key (`error`,
     *                                 `reason`, `detail`, `message`, …:
     *                                 JournalTextRedaction::isFreeTextKey())
     *                                 is redacted and bounded the same way;
     *                                 put an exception's message under one.
     * @param int|null    $userId      User account ID, null for system actions
     */
    public function log(
        string $category,
        string $type,
        string $level,
        string $description,
        array $context = [],
        ?int $userId = null
    ): void {
        $this->write($category, $type, $level, $description, $context, $userId, self::currentIp());
    }

    /**
     * log() for a line that must not carry the client's address, nor an
     * account: one written for every visitor, such as a measurement
     * window's timeline, would otherwise be a trace of who looked at which
     * page (#1580). Everything else — redaction, fitting, the failure
     * contract — is log()'s.
     *
     * @param array<string, mixed> $context
     */
    public function logWithoutClient(
        string $category,
        string $type,
        string $level,
        string $description,
        array $context = []
    ): void {
        $this->write($category, $type, $level, $description, $context, null, null);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(
        string $category,
        string $type,
        string $level,
        string $description,
        array $context,
        ?int $userId,
        ?string $ipAddress
    ): void {
        // The one door every journal line goes through, so it is the one
        // place that makes a line fit (issue #1438). A description longer
        // than its VARCHAR(500) is refused by MySQL/MariaDB in strict mode
        // — SQLite, which the suite runs on, stores anything — and a byte
        // that is not UTF-8 makes json_encode() fail on every engine. Cut
        // by characters, never bytes: half an « é » is refused too.
        // Free text is redacted here, at the sink, rather than at the
        // call sites (SECURITY.md §11): an exception's message or a
        // provider's answer quotes addresses, values and tokens, and a call
        // site written later would arrive without the check.
        $description = self::fit(JournalTextRedaction::redact($description, 0), self::DESCRIPTION_MAX);
        $category = self::fit($category, self::CATEGORY_MAX);
        $type = self::fit($type, self::TYPE_MAX);

        $contextJson = null;
        if (!empty($context)) {
            // A JsonSerializable whose jsonSerialize() throws escapes
            // json_encode() whatever its flags: the line is still written,
            // with a marker in place of the context.
            try {
                $contextJson = self::encodeContext(JournalTextRedaction::redactContext($context));
            } catch (\Throwable) {
                $contextJson = self::UNENCODABLE_CONTEXT;
            }
        }

        // What is left to fail is the database itself — an outage, a
        // missing table — and that still reaches the caller, on purpose:
        // whether an action may stand without its journal line is the
        // caller's decision, and some say no (a reactivated address rolls
        // back when its audit cannot be written). A caller that must carry
        // on regardless catches it, as SchedulerRunner does.
        $this->repository->insert($category, $type, $level, $description, $contextJson, $userId, $ipAddress);
    }

    /**
     * $text made valid UTF-8 and at most $max characters long, an ellipsis
     * marking a cut.
     */
    /**
     * The context as JSON, its invalid bytes replaced; the marker when it
     * cannot be encoded at all. A JsonSerializable value whose
     * jsonSerialize() throws makes this throw too, which PHPStan cannot see
     * in json_encode()'s signature: the caller catches it.
     *
     * @param array<string, mixed> $context
     */
    private static function encodeContext(array $context): string
    {
        $encoded = json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded !== false ? $encoded : self::UNENCODABLE_CONTEXT;
    }

    public static function fit(string $text, int $max): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max - 1, 'UTF-8') . '…';
    }

    /**
     * The newest entry of one event type, or null.
     *
     * @return array<string, mixed>|null
     */
    public function latest(string $category, string $type): ?array
    {
        return $this->repository->findLatestEvent($category, $type);
    }

    /**
     * Whether an event of this type was already journaled with exactly this
     * description — see JournalRepository::existsEventWithDescription().
     * The description is compared as stored, which is redacted and cut to
     * fit (`DESCRIPTION_MAX`): the caller's text goes the same way first.
     */
    public function hasEventWithDescription(string $category, string $type, string $description): bool
    {
        return $this->repository->existsEventWithDescription(
            self::fit($category, self::CATEGORY_MAX),
            self::fit($type, self::TYPE_MAX),
            self::fit(JournalTextRedaction::redact($description, 0), self::DESCRIPTION_MAX)
        );
    }

    /**
     * How many $type entries were journaled for $userAccountId since
     * $since ('Y-m-d H:i:s'), optionally at one $level.
     */
    public function countForAccountSince(
        string $category,
        string $type,
        int $userAccountId,
        string $since,
        ?string $level = null
    ): int {
        return $this->repository->countAccountEventsSince($category, $type, $userAccountId, $since, $level);
    }

    /**
     * Best-effort client IP for the current request. Null on CLI / when unavailable.
     */
    private static function currentIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    /**
     * Clean up old entries based on retention setting.
     */
    public function cleanup(int $retentionDays): int
    {
        return $this->repository->deleteOlderThan($retentionDays);
    }
}
