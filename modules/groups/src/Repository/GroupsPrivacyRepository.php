<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the discussion groups hold on one person, for the module's RGPD
 * provider. A post or a reply carries two authors — the account that
 * typed and the member whose membership it was posted under — and either
 * one makes it the person's.
 */
class GroupsPrivacyRepository
{
    /**
     * The person's activity rows keyed on the member — reactions, reports,
     * reads, memberships, rate-limit traces — as counted, then deleted.
     * Full literal statements, so no table name is ever assembled.
     */
    private const COUNT_ACTIVITY = [
        'SELECT COUNT(*) FROM discussion_group_post_reactions WHERE member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_reply_reactions WHERE member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_post_reports WHERE reporter_member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_reply_reports WHERE reporter_member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_reads WHERE member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_members WHERE member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_rate_limits WHERE member_id IN ({in})',
        'SELECT COUNT(*) FROM discussion_group_link_fetch_log WHERE member_id IN ({in})',
    ];

    private const DELETE_ACTIVITY = [
        'DELETE FROM discussion_group_post_reactions WHERE member_id IN ({in})',
        'DELETE FROM discussion_group_reply_reactions WHERE member_id IN ({in})',
        'DELETE FROM discussion_group_post_reports WHERE reporter_member_id IN ({in})',
        'DELETE FROM discussion_group_reply_reports WHERE reporter_member_id IN ({in})',
        'DELETE FROM discussion_group_reads WHERE member_id IN ({in})',
        'DELETE FROM discussion_group_members WHERE member_id IN ({in})',
        'DELETE FROM discussion_group_rate_limits WHERE member_id IN ({in})',
        'DELETE FROM discussion_group_link_fetch_log WHERE member_id IN ({in})',
    ];

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     * @return list<int>
     */
    public function postIdsOf(array $memberIds, array $accountIds): array
    {
        return array_values(array_unique([
            ...$this->rows->ids('SELECT id FROM discussion_group_posts WHERE author_member_id IN ({in})', $memberIds),
            ...$this->rows->ids(
                'SELECT id FROM discussion_group_posts WHERE author_user_account_id IN ({in})',
                $accountIds
            ),
        ]));
    }

    /**
     * The person's replies to OTHER people's posts — the replies under
     * their own posts go with those posts.
     *
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     * @param list<int> $ownPostIds
     * @return list<int>
     */
    public function replyIdsOf(array $memberIds, array $accountIds, array $ownPostIds): array
    {
        return array_values(array_unique([
            ...$this->rows->ids(
                'SELECT id FROM discussion_group_replies WHERE author_member_id IN ({in})'
                    . self::notIn('post_id', $ownPostIds),
                $memberIds
            ),
            ...$this->rows->ids(
                'SELECT id FROM discussion_group_replies WHERE author_user_account_id IN ({in})'
                    . self::notIn('post_id', $ownPostIds),
                $accountIds
            ),
        ]));
    }

    /**
     * @param list<int> $postIds
     * @return list<array<string, mixed>>
     */
    public function postsByIds(array $postIds): array
    {
        return $this->rows->fetchAll(
            'SELECT g.name AS group_name, p.body, p.created_at FROM discussion_group_posts p
             JOIN discussion_groups g ON g.id = p.group_id WHERE p.id IN ({in}) ORDER BY p.created_at, p.id',
            $postIds
        );
    }

    /**
     * @param list<int> $replyIds
     * @return list<array<string, mixed>>
     */
    public function repliesByIds(array $replyIds): array
    {
        return $this->rows->fetchAll(
            'SELECT g.name AS group_name, r.body, r.created_at FROM discussion_group_replies r
             JOIN discussion_group_posts p ON p.id = r.post_id JOIN discussion_groups g ON g.id = p.group_id
             WHERE r.id IN ({in}) ORDER BY r.created_at, r.id',
            $replyIds
        );
    }

    /**
     * Other people's replies under these posts, which the posts' deletion
     * takes along (`ON DELETE CASCADE`).
     *
     * @param list<int> $postIds
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     */
    public function countOthersRepliesUnder(array $postIds, array $memberIds, array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM discussion_group_replies WHERE post_id IN ({in})'
                . self::notIn('author_member_id', $memberIds)
                . self::notIn('author_user_account_id', $accountIds),
            $postIds
        );
    }

    /**
     * Gallery media attached to these posts and replies: rows of the group's
     * album, which the gallery owns.
     *
     * @param list<int> $postIds
     * @param list<int> $replyIds
     */
    public function countMediaOf(array $postIds, array $replyIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM discussion_group_post_media WHERE post_id IN ({in})', $postIds)
            + $this->rows->count(
                'SELECT COUNT(*) FROM discussion_group_replies WHERE gallery_media_id IS NOT NULL AND id IN ({in})',
                $replyIds
            );
    }

    /**
     * The stored preview images of the links in these posts.
     *
     * @param list<int> $postIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function linkImagesOf(array $postIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            'SELECT f.id, f.relative_path, f.encrypted, f.mime_type
             FROM discussion_group_post_links l JOIN files f ON f.id = l.image_file_id
             WHERE l.post_id IN ({in}) ORDER BY f.id',
            $postIds
        ));
    }

    /** @param list<int> $fileIds */
    public function deleteFileRows(array $fileIds): int
    {
        return $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $fileIds);
    }

    /** @param list<int> $postIds */
    public function deletePosts(array $postIds): int
    {
        return $this->rows->execute('DELETE FROM discussion_group_posts WHERE id IN ({in})', $postIds);
    }

    /** @param list<int> $replyIds */
    public function deleteReplies(array $replyIds): int
    {
        return $this->rows->execute('DELETE FROM discussion_group_replies WHERE id IN ({in})', $replyIds);
    }

    /**
     * Reactions, reports, reads, memberships, rate-limit traces and votes.
     *
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     */
    public function countActivityOf(array $memberIds, array $accountIds): int
    {
        $count = 0;
        foreach (self::COUNT_ACTIVITY as $sql) {
            $count += $this->rows->count($sql, $memberIds);
        }

        return $count + count($this->ballotIdsOf($memberIds, $accountIds));
    }

    /**
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     */
    public function deleteActivityOf(array $memberIds, array $accountIds): int
    {
        $deleted = $this->rows->execute(
            'DELETE FROM discussion_group_poll_ballots WHERE id IN ({in})',
            $this->ballotIdsOf($memberIds, $accountIds)
        );
        foreach (self::DELETE_ACTIVITY as $sql) {
            $deleted += $this->rows->execute($sql, $memberIds);
        }

        return $deleted;
    }

    /**
     * The groups the person created or was invited into by someone: the
     * group is everyone's and stays — `created_by_member_id` CASCADES, so
     * left alone the core's delete of the member would take the whole
     * group and everybody's messages with it.
     *
     * @param list<int> $memberIds
     */
    public function countAttributionsOf(array $memberIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM discussion_groups WHERE created_by_member_id IN ({in})',
            $memberIds
        ) + $this->rows->count(
            'SELECT COUNT(*) FROM discussion_group_members WHERE invited_by_member_id IN ({in})',
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function clearAttributionsOf(array $memberIds): int
    {
        return $this->rows->execute(
            'UPDATE discussion_groups SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
            $memberIds
        ) + $this->rows->execute(
            'UPDATE discussion_group_members SET invited_by_member_id = NULL WHERE invited_by_member_id IN ({in})',
            $memberIds
        );
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function membershipsOf(array $memberIds): array
    {
        return $this->rows->fetchAll(
            'SELECT g.name AS group_name, m.created_at FROM discussion_group_members m
             JOIN discussion_groups g ON g.id = m.group_id WHERE m.member_id IN ({in}) ORDER BY g.name',
            $memberIds
        );
    }

    /**
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     * @return list<int>
     */
    private function ballotIdsOf(array $memberIds, array $accountIds): array
    {
        return array_values(array_unique([
            ...$this->rows->ids(
                'SELECT id FROM discussion_group_poll_ballots WHERE voter_member_id IN ({in})',
                $memberIds
            ),
            ...$this->rows->ids(
                'SELECT id FROM discussion_group_poll_ballots WHERE user_account_id IN ({in})',
                $accountIds
            ),
        ]));
    }

    /**
     * A literal `NOT IN` on ids already read from the database: integers
     * only, inlined rather than bound next to `{in}`.
     *
     * @param list<int> $ids
     */
    private static function notIn(string $column, array $ids): string
    {
        return $ids === [] ? '' : ' AND ' . $column . ' NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
}
