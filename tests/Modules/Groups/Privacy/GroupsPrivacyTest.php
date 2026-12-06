<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Groups\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Modules\Groups\Privacy\GroupsPersonalDataProvider;
use Modules\Groups\Privacy\GroupsProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The discussion groups' answer to the RGPD contract (chantier #1672,
 * IT-03) — and the inventory's trap: `created_by_member_id` cascades, so
 * erasing a group's creator without this provider would delete the whole
 * group and everybody's messages in it.
 */
#[Group('database')]
final class GroupsPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'groups',
            new GroupsProcessingDeclarations(),
            new GroupsPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsMessagesAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $leaAccount = $this->account('lea@example.org');
        $tomAccount = $this->account('tom@example.org');
        $group = $this->group($tom);
        $this->join($group, $lea);
        $this->reply($this->post($group, $tom, $tomAccount, 'Rendez-vous samedi'), $lea, $leaAccount, 'Je serai là');
        $this->post($group, $lea, $leaAccount, 'Qui a vu ma gourde ?');

        $export = (new GroupsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea], [$leaAccount]));

        $this->assertSame(['Qui a vu ma gourde ?'], array_column(self::block($export, 'Messages dans les groupes')->records, 'Texte'));
        $this->assertSame(['Je serai là'], array_column(self::block($export, 'Réponses dans les groupes')->records, 'Texte'));
        $this->assertCount(1, self::block($export, 'Groupes dont vous êtes membre')->records);
    }

    public function testTheCopyHoldsAReplyWrittenUnderThePersonsOwnMessage(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $leaAccount = $this->account('lea@example.org');
        $tomAccount = $this->account('tom@example.org');
        $group = $this->group($tom);
        $this->join($group, $lea);
        $leasPost = $this->post($group, $lea, $leaAccount, 'Qui a vu ma gourde ?');
        $this->reply($leasPost, $tom, $tomAccount, 'Elle est au local');
        $this->reply($leasPost, $lea, $leaAccount, 'Merci, je passe la prendre');

        $export = (new GroupsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea], [$leaAccount]));

        $this->assertSame(
            ['Merci, je passe la prendre'],
            array_column(self::block($export, 'Réponses dans les groupes')->records, 'Texte')
        );
    }

    public function testErasingTheCreatorKeepsTheGroupAndCountsTheRepliesThatGoWithTheirPosts(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $leaAccount = $this->account('lea@example.org');
        $tomAccount = $this->account('tom@example.org');
        $group = $this->group($lea);
        $this->join($group, $lea);
        $this->join($group, $tom);
        $tomsPost = $this->post($group, $tom, $tomAccount, 'Rendez-vous samedi');
        $this->reply($tomsPost, $lea, $leaAccount, 'Je serai là');
        $leasPost = $this->post($group, $lea, $leaAccount, 'Qui a vu ma gourde ?');
        $this->reply($leasPost, $tom, $tomAccount, 'Elle est au local');
        $this->pdo->prepare("INSERT INTO discussion_group_post_reactions (post_id, member_id, reaction_key) VALUES (?, ?, 'like')")
            ->execute([$tomsPost, $lea]);
        $subject = new PrivacySubject([$lea], [$leaAccount]);
        $provider = new GroupsPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'group_attributions'));
        $this->assertSame(2, self::lineCount($preview, 'posts_and_replies'));
        $this->assertSame(1, self::lineCount($preview, 'replies_of_others'));
        $this->assertSame(2, self::lineCount($preview, 'group_activity'), 'Her reaction and her membership.');
        $this->assertSame(ErasureAction::Keep, self::previewLine($preview, 'gallery_media')->action);

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([5, 1], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('discussion_groups', 'id = ? AND created_by_member_id IS NULL', [$group]), 'The group survives its creator.');
        $this->assertSame(1, $this->countWhere('discussion_group_posts', 'id = ?', [$tomsPost]));
        $this->assertSame(0, $this->countWhere('discussion_group_replies', 'post_id = ?', [$tomsPost]));
        $this->assertSame(0, $this->countWhere('discussion_group_posts', 'id = ?', [$leasPost]));
        $this->assertSame(1, $this->countWhere('discussion_group_members', 'member_id = ?', [$tom]));
    }

    private function group(int $creator): int
    {
        $this->pdo->prepare("INSERT INTO discussion_groups (name, scout_year_id, created_by_member_id) VALUES ('Patrouille des Castors', ?, ?)")
            ->execute([$this->yearId, $creator]);

        return (int) $this->pdo->lastInsertId();
    }

    private function join(int $groupId, int $memberId): void
    {
        $this->pdo->prepare('INSERT INTO discussion_group_members (group_id, member_id) VALUES (?, ?)')->execute([$groupId, $memberId]);
    }

    private function post(int $groupId, int $memberId, int $accountId, string $body): int
    {
        $this->pdo->prepare("INSERT INTO discussion_group_posts (group_id, author_user_account_id, author_member_id, body, last_activity_at, created_at)
             VALUES (?, ?, ?, ?, '2026-11-01 10:00:00', '2026-11-01 10:00:00')")
            ->execute([$groupId, $accountId, $memberId, $body]);

        return (int) $this->pdo->lastInsertId();
    }

    private function reply(int $postId, int $memberId, int $accountId, string $body): void
    {
        $this->pdo->prepare("INSERT INTO discussion_group_replies (post_id, author_user_account_id, author_member_id, body, created_at)
             VALUES (?, ?, ?, ?, '2026-11-02 10:00:00')")
            ->execute([$postId, $accountId, $memberId, $body]);
    }
}
