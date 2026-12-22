<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Repository;

use Core\Security\CapabilityToken;
use Core\Security\EncryptionService;

/**
 * The board token is a long-lived bearer credential the chief re-displays
 * (share link, QR), so it is encrypted at rest with a blind index for
 * lookup — same pattern as user_accounts.email — never plaintext.
 *
 * The closing address is personal data and is encrypted too, through
 * NotifyAddressCarryOver, which also carries over the plaintext column an
 * upgraded installation still has: every method reading boards runs it
 * first. The AI summary of a closed board is free text drawn from the
 * participants' comments, and it is encrypted the same way, through
 * FreeTextCarryOver (`ai_summary_encrypted`, context
 * `retro_boards.ai_summary`).
 */
class BoardRepository
{
    private const TOKEN_ENCRYPTION_CONTEXT = 'retro_boards.token';
    private const TOKEN_BLIND_INDEX_PURPOSE = 'retro_board_token';

    private NotifyAddressCarryOver $notifyAddress;

    private FreeTextCarryOver $summary;

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
        $this->notifyAddress = new NotifyAddressCarryOver($pdo, $encryption);
        $this->summary = FreeTextCarryOver::boardSummary($pdo, $encryption);
    }

    /** Both carry-overs a read of `retro_boards` relies on. */
    private function carryOver(): void
    {
        $this->notifyAddress->carryOver();
        $this->summary->carryOver();
    }

    public function create(
        string $title,
        string $boardDate,
        ?int $calendarEventId,
        string $token,
        ?string $shortCode,
        string $accessMode,
        string $voteMode,
        int $voteBudget,
        bool $votesVisible,
        int $maxCommentLength,
        string $autoCloseDelay,
        ?string $autoCloseAt,
        ?int $createdBy,
        bool $closeNotifyEnabled = true,
        ?string $closeNotifyEmail = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO retro_boards (
                title, board_date, calendar_event_id, token_encrypted, token_blind_index, short_code, access_mode, '
                . 'vote_mode, vote_budget,
                votes_visible, max_comment_length, auto_close_delay, auto_close_at, created_by,
                close_notify_enabled, close_notify_email_encrypted, close_notify_email_blind_index
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        [$notifyEncrypted, $notifyIndex] = $this->notifyAddress->seal($closeNotifyEmail);
        $stmt->execute([
            $title, $boardDate, $calendarEventId,
            $this->encryption->encrypt($token, self::TOKEN_ENCRYPTION_CONTEXT),
            $this->encryption->blindIndex($token, self::TOKEN_BLIND_INDEX_PURPOSE),
            $shortCode, $accessMode, $voteMode, $voteBudget,
            $votesVisible ? 1 : 0, $maxCommentLength, $autoCloseDelay, $autoCloseAt, $createdBy,
            $closeNotifyEnabled ? 1 : 0, $notifyEncrypted, $notifyIndex,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findById(int $id): ?Board
    {
        $this->carryOver();
        $stmt = $this->pdo->prepare('SELECT * FROM retro_boards WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function findByToken(string $token): ?Board
    {
        $this->carryOver();
        $stmt = $this->pdo->prepare('SELECT * FROM retro_boards WHERE token_blind_index = ?');
        $stmt->execute([$this->encryption->blindIndex($token, self::TOKEN_BLIND_INDEX_PURPOSE)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        // Verify exact match (blind index collisions are theoretically possible).
        $board = $this->hydrate($row);

        return CapabilityToken::equalsConstantTime($board->token, $token) ? $board : null;
    }

    /**
     * Api\RetroEventLinkLookupInterface's backing lookup — at most one
     * board per calendar event by convention (nothing in the schema
     * enforces it, but every creation path checks hasLinkedBoard() first).
     */
    public function findByCalendarEventId(int $calendarEventId): ?Board
    {
        $this->carryOver();
        $stmt = $this->pdo->prepare('SELECT * FROM retro_boards WHERE calendar_event_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$calendarEventId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @return Board[]
     */
    public function findAllOrderedByCreated(): array
    {
        $this->carryOver();
        $stmt = $this->pdo->query('SELECT * FROM retro_boards ORDER BY created_at DESC, id DESC');

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every board that is NOT archived, newest first — the naturally
     * bounded half of the chief list (boards auto-close and get archived;
     * with auto-create per calendar event the ARCHIVED half grows
     * forever, which is why it is read separately, capped).
     *
     * @return Board[]
     */
    public function findUnarchivedOrderedByCreated(): array
    {
        $this->carryOver();
        $stmt = $this->pdo->prepare("SELECT * FROM retro_boards WHERE status <> 'archived' ORDER BY created_at DESC, "
            . "id DESC");
        $stmt->execute();

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The most recent archived boards — the chief list shows at most
     * $limit of a set that grows by one per auto-created retro forever.
     *
     * @return Board[]
     */
    public function findRecentArchived(int $limit): array
    {
        $this->carryOver();
        $stmt = $this->pdo->prepare("SELECT * FROM retro_boards WHERE status = 'archived' ORDER BY created_at DESC, "
            . "id DESC LIMIT ?");
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function countArchived(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM retro_boards WHERE status = 'archived'");

        return (int) $stmt->fetchColumn();
    }

    /**
     * Every currently-open board — used by Task\AutoCloseHandler's
     * reschedule bootstrap and generally useful for any "what's live right
     * now" listing.
     *
     * @return Board[]
     */
    public function findOpen(): array
    {
        $this->carryOver();
        $stmt = $this->pdo->query("SELECT * FROM retro_boards WHERE status = 'open' ORDER BY created_at DESC");

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function update(
        int $id,
        string $title,
        string $boardDate,
        ?int $calendarEventId,
        string $accessMode,
        string $voteMode,
        int $voteBudget,
        bool $votesVisible,
        int $maxCommentLength,
        string $autoCloseDelay,
        ?string $autoCloseAt,
        bool $closeNotifyEnabled = true,
        ?string $closeNotifyEmail = null
    ): void {
        [$notifyEncrypted, $notifyIndex] = $this->notifyAddress->seal($closeNotifyEmail);
        $values = [
            $title, $boardDate, $calendarEventId, $accessMode, $voteMode, $voteBudget,
            $votesVisible ? 1 : 0, $maxCommentLength, $autoCloseDelay, $autoCloseAt,
            $closeNotifyEnabled ? 1 : 0, $notifyEncrypted, $notifyIndex, $id,
        ];

        // The retired plaintext column is emptied in the same statement
        // while it exists (NotifyAddressCarryOver::write()).
        $this->notifyAddress->write(function (bool $emptyTheRetiredColumn) use ($values): void {
            $this->pdo->prepare(
                'UPDATE retro_boards SET
                    title = ?, board_date = ?, calendar_event_id = ?, access_mode = ?, vote_mode = ?, vote_budget = ?,
                    votes_visible = ?, max_comment_length = ?, auto_close_delay = ?, '
                    . 'auto_close_at = ?,
                    close_notify_enabled = ?, close_notify_email_encrypted = ?, close_notify_email_blind_index = ?'
                . ($emptyTheRetiredColumn ? ', close_notify_email = NULL' : '')
                . ' WHERE id = ?'
            )->execute($values);
        });
    }

    /**
     * Whether anybody has voted on this board yet — what freezes its
     * access mode (issue #833): a vote keyed by account and one keyed by
     * the anonymous cookie can never be recognised as the same person's.
     */
    public function hasVotes(int $boardId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM retro_votes WHERE board_id = ? LIMIT 1');
        $stmt->execute([$boardId]);

        return $stmt->fetchColumn() !== false;
    }

    public function close(int $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE retro_boards SET status = 'closed', closed_at = CURRENT_TIMESTAMP WHERE "
            . "id = ?");
        $stmt->execute([$id]);
    }

    /** The claim scope of a closure's notification e-mail, see claimCloseNotification(). */
    private const CLOSE_NOTIFICATION_CLAIM_SCOPE = 'retro.board_close_notification';

    /**
     * Takes the right to send the close notification of the board for the
     * DAY it was closed: true once, whoever asks first — the chief's button
     * (Service\BoardService::close()) or the scheduled auto-close
     * (Task\AutoCloseHandler), which can both reach the same closed board
     * (a task row already running when the chief closed it is not cancelled,
     * and is taken up again later). The key is the day of the closure,
     * `closed_at` — cleared by a reopening, set again by the next close — so
     * a reopened board notifies again when it is closed another day, and
     * reopening and closing in a loop writes to nobody (issue #1934).
     *
     * Call it BEFORE the transport, like every claim of
     * Core\Mail\SentEmailClaimRepository.
     */
    public function claimCloseNotification(Board $board): bool
    {
        return (new \Core\Mail\SentEmailClaimRepository($this->pdo))->claim(
            self::CLOSE_NOTIFICATION_CLAIM_SCOPE,
            $board->id . '@' . substr($board->closedAt ?? '', 0, 10)
        );
    }

    /**
     * Reopens a closed board, clearing closed_at and setting a freshly
     * recomputed auto_close_at (the countdown restarts from now, same
     * principle as update()'s handling of an edited delay).
     */
    public function reopen(int $id, ?string $autoCloseAt): void
    {
        $stmt = $this->pdo->prepare("UPDATE retro_boards SET status = 'open', closed_at = NULL, auto_close_at = ? "
            . "WHERE id = ?");
        $stmt->execute([$autoCloseAt, $id]);
    }

    public function archive(int $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE retro_boards SET status = 'archived' WHERE id = ?");
        $stmt->execute([$id]);
    }

    public function unarchive(int $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE retro_boards SET status = 'closed' WHERE id = ?");
        $stmt->execute([$id]);
    }

    public function regenerateLink(int $id, string $token, ?string $shortCode): void
    {
        $stmt = $this->pdo->prepare('UPDATE retro_boards SET token_encrypted = ?, token_blind_index = ?, short_code = '
            . '? WHERE id = ?');
        $stmt->execute([
            $this->encryption->encrypt($token, self::TOKEN_ENCRYPTION_CONTEXT),
            $this->encryption->blindIndex($token, self::TOKEN_BLIND_INDEX_PURPOSE),
            $shortCode,
            $id,
        ]);
    }

    /**
     * A fingerprint of the comments a summary is made from, kept with it so
     * that closing the board again does not ask the AI the same question
     * (issue #1934). Keyed: the comments are encrypted at rest, and a plain
     * hash of a short one could be guessed back.
     *
     * @param Comment[] $comments
     */
    public function summarySourceKey(array $comments): string
    {
        $source = array_map(static fn(Comment $c): array => [$c->columnKey, $c->body], $comments);
        sort($source);

        return $this->encryption->blindIndex(
            json_encode($source, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'retro_board_summary_source'
        );
    }

    /**
     * The retired plaintext `ai_summary` is emptied in the same statement
     * while it exists (FreeTextCarryOver::write()).
     */
    public function setAiSummary(int $id, string $summary, ?string $sourceKey = null): void
    {
        $values = [$this->summary->seal($summary), $sourceKey, $id];
        $this->summary->write(function (bool $emptyTheRetiredColumn) use ($values): void {
            $this->pdo->prepare(
                'UPDATE retro_boards SET ai_summary_encrypted = ?, ai_summary_source_key = ?'
                . ($emptyTheRetiredColumn ? ', ai_summary = NULL' : '')
                . ' WHERE id = ?'
            )->execute($values);
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Board
    {
        return new Board(
            id: (int) $row['id'],
            title: (string) $row['title'],
            boardDate: (string) $row['board_date'],
            calendarEventId: $row['calendar_event_id'] !== null ? (int) $row['calendar_event_id'] : null,
            token: $this->encryption->decrypt((string) $row['token_encrypted'], self::TOKEN_ENCRYPTION_CONTEXT),
            shortCode: $row['short_code'] !== null ? (string) $row['short_code'] : null,
            status: (string) $row['status'],
            accessMode: (string) $row['access_mode'],
            voteMode: (string) $row['vote_mode'],
            voteBudget: (int) $row['vote_budget'],
            votesVisible: (bool) $row['votes_visible'],
            maxCommentLength: (int) $row['max_comment_length'],
            autoCloseDelay: (string) $row['auto_close_delay'],
            autoCloseAt: $row['auto_close_at'] !== null ? (string) $row['auto_close_at'] : null,
            aiSummary: $this->summary->valueOf($row),
            createdBy: $row['created_by'] !== null ? (int) $row['created_by'] : null,
            aiSummarySourceKey: isset($row['ai_summary_source_key']) ? (string) $row['ai_summary_source_key'] : null,
            closeNotifyEnabled: (bool) $row['close_notify_enabled'],
            closeNotifyEmail: $this->notifyAddress->addressOf($row),
            createdAt: (string) $row['created_at'],
            closedAt: $row['closed_at'] !== null ? (string) $row['closed_at'] : null
        );
    }
}
