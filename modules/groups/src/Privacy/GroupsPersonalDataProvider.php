<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PersonalFile;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Groups\Repository\GroupsPrivacyRepository;

/**
 * What the discussion groups hold on a person, copied and erased
 * (docs/privacy/inventory.md, « groups », and section 5).
 *
 * - **The trap first**: `discussion_groups.created_by_member_id` is
 *   `ON DELETE CASCADE`. The creator is set to NULL here — the group and
 *   everybody's messages in it stay — before the core deletes the member.
 * - **The person's posts and replies** are deleted, by member or by the
 *   account that typed them. The replies OTHER people wrote under the
 *   person's posts go with them (the cascade the schema has): the preview
 *   counts them on a line of their own, so nobody approves that blind.
 * - **Reactions, reports, reads, memberships, votes** are deleted.
 * - **Photos** attached to a post or a reply are rows of the group's
 *   gallery album: kept, and said so.
 */
final class GroupsPersonalDataProvider implements PersonalDataProvider
{
    private const ATTRIBUTIONS = 'group_attributions';
    private const POSTS = 'posts_and_replies';
    private const OTHERS_REPLIES = 'replies_of_others';
    private const ACTIVITY = 'group_activity';
    private const MEDIA = 'gallery_media';

    private GroupsPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new GroupsPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'groups';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $postIds = $this->repository->postIdsOf($members, $accounts);
        $message = static fn(array $row): array => [
            'Groupe' => (string) $row['group_name'],
            'Texte' => (string) $row['body'],
            'Écrit le' => (string) $row['created_at'],
        ];

        return new PersonalDataExport([
            new PersonalDataBlock('Groupes dont vous êtes membre', array_map(static fn(array $row): array => [
                'Groupe' => (string) $row['group_name'],
                'Depuis le' => (string) $row['created_at'],
            ], $this->repository->membershipsOf($members))),
            new PersonalDataBlock(
                'Messages dans les groupes',
                array_map($message, $this->repository->postsByIds($postIds))
            ),
            new PersonalDataBlock('Réponses dans les groupes', array_map(
                $message,
                // Every reply the person wrote, under their own posts too: the
                // exclusion only serves the erasure, where those go with the post.
                $this->repository->repliesByIds($this->repository->replyIdsOf($members, $accounts, []))
            )),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        if ($members === [] && $accounts === []) {
            return ErasurePreview::none();
        }
        $postIds = $this->repository->postIdsOf($members, $accounts);
        $replyIds = $this->repository->replyIdsOf($members, $accounts, $postIds);

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::ATTRIBUTIONS,
                'Groupes que vous avez créés et membres que vous avez invités : votre nom n\'y figure plus '
                    . '(le groupe et ses messages restent)',
                ErasureAction::Anonymise,
                $this->repository->countAttributionsOf($members)
            ),
            new ErasurePreviewLine(
                self::POSTS,
                'Vos messages et vos réponses dans les groupes',
                ErasureAction::Delete,
                count($postIds) + count($replyIds)
            ),
            new ErasurePreviewLine(
                self::OTHERS_REPLIES,
                'Réponses d\'autres personnes à vos messages, qui disparaissent avec eux',
                ErasureAction::Delete,
                $this->repository->countOthersRepliesUnder($postIds, $members, $accounts)
            ),
            new ErasurePreviewLine(
                self::ACTIVITY,
                'Réactions, signalements, lectures, votes et adhésions aux groupes',
                ErasureAction::Delete,
                $this->repository->countActivityOf($members, $accounts)
            ),
            new ErasurePreviewLine(
                self::MEDIA,
                'Photos jointes à vos messages',
                ErasureAction::Keep,
                $this->repository->countMediaOf($postIds, $replyIds),
                'Elles sont rangées dans l\'album du groupe, dans la galerie : c\'est là qu\'elles se suppriment.'
            ),
        ], [], self::files($this->repository->linkImagesOf($postIds)));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $postIds = $this->repository->postIdsOf($members, $accounts);
        $deleted = 0;
        $anonymised = 0;
        $files = [];

        if ($plan->covers(self::ATTRIBUTIONS)) {
            $anonymised += $this->repository->clearAttributionsOf($members);
        }
        // Before the posts, whose cascade would take the person's own
        // reactions to them and leave the count short of the preview's.
        if ($plan->covers(self::ACTIVITY)) {
            $deleted += $this->repository->deleteActivityOf($members, $accounts);
        }
        if ($plan->covers(self::POSTS)) {
            if (!$plan->covers(self::OTHERS_REPLIES)
                && $this->repository->countOthersRepliesUnder($postIds, $members, $accounts) > 0) {
                // The schema cascades: the posts cannot go without them.
                throw new \LogicException('Group posts cannot be erased while the plan keeps the replies under them.');
            }
            $images = $this->repository->linkImagesOf($postIds);
            $deleted += $this->repository->countOthersRepliesUnder($postIds, $members, $accounts);
            $deleted += $this->repository->deleteReplies($this->repository->replyIdsOf($members, $accounts, $postIds));
            $deleted += $this->repository->deletePosts($postIds);
            $this->repository->deleteFileRows(array_column($images, 'id'));
            $files = self::files($images);
        }

        return new ErasureResult($deleted, $anonymised, $files);
    }

    /**
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}> $rows
     * @return list<PersonalFile>
     */
    private static function files(array $rows): array
    {
        return array_map(
            static fn(array $row): PersonalFile => new PersonalFile(
                'Aperçu d\'un lien',
                $row['relative_path'],
                $row['encrypted'],
                $row['mime_type']
            ),
            $rows
        );
    }
}
