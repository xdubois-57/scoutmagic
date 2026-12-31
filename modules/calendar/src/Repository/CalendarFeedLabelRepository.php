<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Repository;

/**
 * `calendar_feed_labels` — the one row holding the calendar names the last
 * feed was served with, and how many times one of them changed (#2264).
 */
class CalendarFeedLabelRepository
{
    private const ROW_ID = 1;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return array{labels: array<int, string>, revision: int, changed_at: string}|null
     */
    public function find(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT labels, revision, changed_at FROM calendar_feed_labels WHERE id = ?');
        $stmt->execute([self::ROW_ID]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $labels = [];
        $decoded = json_decode((string) $row['labels'], true);
        foreach (is_array($decoded) ? $decoded : [] as $calendarId => $label) {
            $labels[(int) $calendarId] = (string) $label;
        }

        return [
            'labels' => $labels,
            'revision' => (int) $row['revision'],
            'changed_at' => (string) $row['changed_at'],
        ];
    }

    /**
     * Creates the row at revision 1. Another request may have created it in
     * between: its row stays, and the caller reads it.
     *
     * @param array<int, string> $labels
     */
    public function insertFirst(array $labels, \DateTimeImmutable $changedAt): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO calendar_feed_labels (id, labels, revision, changed_at) VALUES (?, ?, 1, ?)'
            )->execute([self::ROW_ID, $this->encode($labels), $changedAt->format('Y-m-d H:i:s')]);
        } catch (\PDOException $e) {
            if ($this->find() === null) {
                throw $e;
            }
        }
    }

    /**
     * Records these names, with a new revision when $changedAt is given.
     * Only over the revision the caller read, so two feeds served at once
     * count one renaming once.
     *
     * @param array<int, string> $labels
     */
    public function replace(int $readRevision, array $labels, ?\DateTimeImmutable $changedAt): void
    {
        if ($changedAt === null) {
            $this->pdo->prepare('UPDATE calendar_feed_labels SET labels = ? WHERE id = ? AND revision = ?')
                ->execute([$this->encode($labels), self::ROW_ID, $readRevision]);

            return;
        }

        $this->pdo->prepare(
            'UPDATE calendar_feed_labels SET labels = ?, revision = revision + 1, changed_at = ?
              WHERE id = ? AND revision = ?'
        )->execute([
            $this->encode($labels),
            $changedAt->format('Y-m-d H:i:s'),
            self::ROW_ID,
            $readRevision,
        ]);
    }

    /** @param array<int, string> $labels */
    private function encode(array $labels): string
    {
        return json_encode((object) $labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
