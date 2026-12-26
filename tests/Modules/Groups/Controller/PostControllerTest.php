<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Controller;

use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Http\FlashMessage;
use Core\Http\LinkPreviewFetcher;
use Core\Http\Request;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Member\SectionMembershipRepository;
use Core\ScoutYear\EffectiveScoutYear;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Modules\Gallery\Api\DelegatedAlbum;
use Modules\Gallery\Api\DelegatedAlbumManager;
use Modules\Gallery\Api\DelegatedMedia;
use Modules\Gallery\Api\GalleryException;
use Modules\Groups\Controller\PostController;
use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\GroupSectionRepository;
use Modules\Groups\Repository\LinkFetchLogRepository;
use Modules\Groups\Repository\PostLinkRepository;
use Modules\Groups\Repository\PostMediaRepository;
use Modules\Groups\Repository\PostRepository;
use Modules\Groups\Service\GroupAccessService;
use Modules\Groups\Service\GroupActivityService;
use Modules\Groups\Service\GroupFeedService;
use Modules\Groups\Service\GroupService;
use Modules\Groups\Service\GroupSessionContextFactory;
use Modules\Groups\Service\LinkFetchThrottleService;
use Modules\Groups\Service\PostAuthorResolver;
use Modules\Groups\Service\PostLinkService;
use Modules\Groups\Service\PostMediaService;
use Modules\Groups\Service\PostService;
use Modules\Groups\Support\Timestamps;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Groups\GroupsTestHelper;
use Tests\TestTwig;

/**
 * CSRF and the authorisation boundary of every post action, in both
 * directions, plus the 404-not-403 rule on every post route.
 *
 * @group database
 */
#[Group('database')]
class PostControllerTest extends TestCase
{
    private \PDO $pdo;
    private GroupRepository $groupRepo;
    private PostRepository $postRepo;
    private GroupService $groupService;
    private int $currentYearId;
    private int $sectionId;
    private int $groupId;
    private int $moderatorMemberId;
    private int $memberId;
    private int $otherMemberId;

    private const AUTHOR_ACCOUNT = 7;
    private const OTHER_ACCOUNT = 8;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GroupsTestHelper::createTables($this->pdo);

        $this->currentYearId = GroupsTestHelper::createScoutYear($this->pdo, '2025-2026', true);
        $this->sectionId = GroupsTestHelper::createSection($this->pdo, 'LOU', 'Louveteaux');

        $this->groupRepo = new GroupRepository($this->pdo);
        $this->postRepo = new PostRepository($this->pdo);
        $this->groupService = new GroupService(
            $this->groupRepo,
            new GroupSectionRepository($this->pdo),
            new GroupMemberRepository($this->pdo),
            $this->createStub(\Core\Journal\JournalService::class)
        );

        $this->moderatorMemberId = GroupsTestHelper::createMember($this->pdo, 'MOD');
        // The moderator acts as OTHER_ACCOUNT in this file, and the flag
        // names the login it belongs to (schema.sql) — so that is who it
        // is granted to.
        $this->groupId = $this->groupService->createSectionGroup(
            'Louveteaux',
            $this->sectionId,
            $this->currentYearId,
            $this->moderatorMemberId,
            self::OTHER_ACCOUNT
        );
        $this->memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'MEMBER', $this->sectionId, $this->currentYearId);
        $this->otherMemberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'OTHER', $this->sectionId, $this->currentYearId);
        // Nameable for the same reason the shared fixture's member is —
        // "vu par" lists people, and a member with no member_year and no
        // account has nothing to be named by.
        GroupsTestHelper::giveMemberAnAccount(
            $this->pdo,
            $this->otherMemberId,
            'luc@example.test',
            'Luc',
            'Bernard',
            'Luc',
            'Baloo',
            $this->currentYearId,
            self::OTHER_ACCOUNT
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_POST = [];
        $_FILES = [];
    }

    /**
     * @param int[] $linkedMemberIds
     */
    /** See GroupsControllerTestCase::endTheFixtureYear(). */
    private function endTheFixtureYear(): void
    {
        GroupsTestHelper::setPublicYear(
            $this->pdo,
            GroupsTestHelper::createScoutYear($this->pdo, '2026-2027', false)
        );
    }

    private function controller(
        array $linkedMemberIds,
        int $accountId = self::AUTHOR_ACCOUNT,
        string $role = 'identified',
        bool $completeProfile = true,
        ?DelegatedAlbumManager $delegatedAlbumManager = null,
        ?LinkPreviewFetcher $linkPreviewFetcher = null,
        ?\Modules\Groups\Service\ModerationService $moderationService = null,
        ?\Modules\Groups\Service\GroupNotificationService $notificationService = null
    ): PostController {
        AuthSession::login($accountId, 'parent@test.be', $role);

        $sectionRepo = new GroupSectionRepository($this->pdo);
        $memberRepo = new GroupMemberRepository($this->pdo);
        $access = new GroupAccessService($memberRepo, $sectionRepo, new SectionMembershipRepository($this->pdo), \Tests\Modules\Groups\GroupsTestHelper::archiveRule($this->pdo));

        $memberService = $this->createStub(MemberService::class);
        $memberService->method('getLinkedMembers')->willReturn(array_map(fn(int $id) => $this->profile($id), $linkedMemberIds));
        $memberService->method('findDisplayNamesByMemberIds')->willReturn([$this->memberId => 'Akéla']);

        $accountRepo = $this->createStub(UserAccountRepository::class);
        $accountRepo->method('findById')->willReturn(new UserAccount(
            $accountId,
            'parent@test.be',
            $completeProfile ? 'Marie' : null,
            $completeProfile ? 'Dupont' : null,
            null,
            false,
            null
        ));
        $accountRepo->method('findNamesByIds')->willReturn([$accountId => ['first_name' => 'Marie', 'last_name' => 'Dupont']]);

        $resolver = $this->createStub(ScoutYearResolver::class);
        $resolver->method('getEffectiveYear')->willReturn(new EffectiveScoutYear($this->currentYearId, '2025-2026', null));
        $resolver->method('getAuthorizationYear')->willReturn(new EffectiveScoutYear($this->currentYearId, '2025-2026', null));

        $activityService = new GroupActivityService($this->groupRepo, $this->postRepo);
        $postService = new PostService(
            $this->postRepo,
            $activityService,
            GroupsTestHelper::rateLimitService($this->pdo),
            $moderationService
        );
        $postMediaService = new PostMediaService(
            $delegatedAlbumManager ?? $this->createStub(DelegatedAlbumManager::class),
            new PostMediaRepository($this->pdo), $this->groupRepo, new \Modules\Groups\Repository\ReplyRepository($this->pdo)
        );
        $postLinkRepo = new PostLinkRepository($this->pdo);
        $postLinkService = new PostLinkService(
            $linkPreviewFetcher ?? $this->createStub(LinkPreviewFetcher::class),
            new LinkFetchThrottleService(new LinkFetchLogRepository($this->pdo)),
            $postLinkRepo,
            new UploadHandler(new FileRepository($this->pdo), sys_get_temp_dir()),
            new FileRepository($this->pdo),
            sys_get_temp_dir()
        );
        $authorResolver = new PostAuthorResolver(GroupsTestHelper::identityService($this->pdo));
        $stack = GroupsTestHelper::replyStack($this->pdo, $activityService, $postMediaService, $authorResolver);
        $readStateService = new \Modules\Groups\Service\GroupReadStateService(
            new \Modules\Groups\Repository\GroupReadRepository($this->pdo),
            $access
        );
        $pollService = new \Modules\Groups\Service\PollService(
            new \Modules\Groups\Repository\PollRepository($this->pdo)
        );
        $feedService = new GroupFeedService(
            $this->postRepo, $authorResolver, $postService, $postMediaService, $postLinkRepo,
            $stack['replyRepository'], $stack['replyPresenter'], $stack['reactionService'], $stack['reportService'],
            $access, $readStateService, $pollService
        );

        $twig = TestTwig::create([
            'groups' => dirname(__DIR__, 4) . '/modules/groups/views',
            // show.html.twig includes @gallery/partials/lightbox.html.twig —
            // groups hard-requires gallery, and production registers every
            // enabled module's namespace (public/index.php), so the test
            // environment has to as well or the page cannot render.
            'gallery' => dirname(__DIR__, 4) . '/modules/gallery/views',
        ]);
        foreach (['site_name' => 'Test', 'is_authenticated' => true, 'current_user_email' => 'p@t.be',
                  'current_user_role' => $role, 'config_mode' => false, 'cookie_consent_given' => true,
                  'menus' => null, 'csp_nonce' => 'test'] as $key => $value) {
            $twig->addGlobal($key, $value);
        }

        return new PostController(
            $twig,
            $this->groupRepo,
            $this->postRepo,
            $access,
            $feedService,
            $postService,
            new GroupSessionContextFactory($memberService, $accountRepo, $resolver),
            $postMediaService,
            $postLinkService,
            $stack['replyService'],
            $stack['reportService'],
            $notificationService,
            new \Modules\Groups\Service\SeenByService($readStateService, GroupsTestHelper::identityService($this->pdo)),
            new \Modules\Groups\Service\MentionService(
                $this->recipientResolverFor([$this->memberId, $this->otherMemberId]),
                $memberService
            ),
            $pollService,
            GroupsTestHelper::identityService($this->pdo)
        );
    }

    /**
     * A stubbed recipient resolver answering "these are the group's
     * members" — the real one reaches for blind indexes and encrypted
     * addresses, none of which this file's fixtures set up.
     *
     * @param int[] $memberIds
     */
    private function recipientResolverFor(array $memberIds): \Modules\Groups\Service\GroupRecipientResolver
    {
        $resolver = $this->createStub(\Modules\Groups\Service\GroupRecipientResolver::class);
        $resolver->method('memberIdsFor')->willReturn($memberIds);

        return $resolver;
    }

    private function profile(int $memberId): MemberProfile
    {
        return new MemberProfile(
            $memberId * 100, $memberId, 'DESK' . $memberId, 'Marie', 'Dupont', 'Akéla',
            null, null, null, null, null, null, null, null, false, false, [], [], '2025-2026'
        );
    }

    private function withCsrf(array $body): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $_POST = $body + ['_csrf_token' => $token];
    }

    private function request(): Request
    {
        return new Request('POST', '/groups/' . $this->groupId . '/posts', [], $_POST, [], []);
    }

    /**
     * Same request a plain form POST sends, plus the header groups.js
     * attaches to its fetch() — the composer's own dynamic-posting path
     * (module spec: "no reload to publish a post").
     */
    private function ajaxRequest(): Request
    {
        return new Request(
            'POST',
            '/groups/' . $this->groupId . '/posts',
            [],
            $_POST,
            [],
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );
    }

    /**
     * Populates $_FILES['media'] in PHP's own multi-file shape (one array
     * per property, not one array per file) — same shape a real
     * <input type="file" name="media[]" multiple> submits, which is what
     * Core\Http\Request::getFiles() expects to unpack.
     */
    private function withMediaFiles(int $count): void
    {
        $_FILES['media'] = [
            'name' => array_fill(0, $count, 'photo.jpg'),
            'tmp_name' => array_fill(0, $count, '/tmp/fake'),
            'error' => array_fill(0, $count, 0),
            'size' => array_fill(0, $count, 100),
            'type' => array_fill(0, $count, 'image/jpeg'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function params(?int $postId = null, ?int $groupId = null): array
    {
        $params = ['id' => (string) ($groupId ?? $this->groupId)];
        if ($postId !== null) {
            $params['postId'] = (string) $postId;
        }

        return $params;
    }

    private function seedPost(int $minutesAgo = 1, int $accountId = self::AUTHOR_ACCOUNT, bool $pinned = false): int
    {
        $at = Timestamps::at("-{$minutesAgo} minutes");

        return GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', $at, $accountId, $this->memberId, $pinned);
    }

    // --- create --------------------------------------------------------

    public function testCreateRejectsAMissingCsrfToken(): void
    {
        $_POST = ['body' => 'Bonjour'];

        $response = $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    /**
     * The PWA bug: Staff d'U opens any group (the implicit-moderator
     * bypass), the composer is offered — and every message came back as
     * a bare plain-text 403, "Aucun membre de ce groupe n'est associé à
     * votre compte.", because their own children are in another section.
     * The admin now signs with their own member, which nothing displays
     * anyway (Service\PostAuthorResolver: the signature is the account).
     */
    public function testASiteAdminMayPublishInAGroupNoneOfTheirMembersBelongsTo(): void
    {
        $elsewhere = GroupsTestHelper::createMember($this->pdo, 'ADMINCHILD');
        $this->withCsrf(['body' => 'Message du staff']);

        $response = $this->controller([$elsewhere], self::AUTHOR_ACCOUNT, 'admin')
            ->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame('Message du staff', $posts[0]->body);
        $this->assertSame($elsewhere, $posts[0]->authorMemberId);
    }

    /**
     * The other half of the same bug: a refusal a person can read.
     * Whatever remains refusable must come back as the site's own 403
     * PAGE — stylesheet, theme, a way back — never as a sentence served
     * as the whole document, which in the installed PWA is a bare black
     * line on a white page in the middle of a dark-mode session.
     */
    public function testARefusedPostIsTheSitesOwn403PageNotAPlainTextBody(): void
    {
        $this->withCsrf(['body' => 'Bonjour']);

        // An admin account linked to no member at all: nothing can sign
        // the post, which canParticipate() now refuses up front.
        $response = $this->controller([], self::AUTHOR_ACCOUNT, 'admin')
            ->create($this->request(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('<!DOCTYPE html>', $response->getBody());
        $this->assertStringContainsString('Aucun membre', $response->getBody());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    /**
     * And over fetch(), the same refusal is JSON — which is what stops
     * groups.js falling back to form.submit() (its "not JSON at all"
     * branch) and replacing the whole page with the refusal.
     */
    public function testARefusedPostViaAjaxIsJsonSoTheComposerCanShowItInline(): void
    {
        $this->withCsrf(['body' => 'Bonjour']);

        $response = $this->controller([], self::AUTHOR_ACCOUNT, 'admin')
            ->create($this->ajaxRequest(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaders()['Content-Type']);
        $this->assertStringContainsString('Aucun membre', json_decode($response->getBody(), true)['error']);
    }

    public function testCreateIs404ForANonMember(): void
    {
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT');
        $this->withCsrf(['body' => 'Bonjour']);

        $response = $this->controller([$outsider])->create($this->request(), $this->params());

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    public function testCreateStoresThePostForAMember(): void
    {
        $this->withCsrf(['body' => "Bonjour\nà tous"]);

        $response = $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame("Bonjour\nà tous", $posts[0]->body);
        $this->assertSame(self::AUTHOR_ACCOUNT, $posts[0]->authorUserAccountId);
        $this->assertSame($this->memberId, $posts[0]->authorMemberId);
    }

    /**
     * The dynamic-posting path (groups.js): the same X-Requested-With
     * header a fetch() sends gets JSON back — a rendered post-card
     * fragment, not the redirect a plain form POST gets — so the
     * composer never has to reload the page to publish a post.
     */
    public function testCreatingAPostViaAjaxReturnsAJsonFragmentInsteadOfARedirect(): void
    {
        $this->withCsrf(['body' => 'Bonjour à tous']);

        $response = $this->controller([$this->memberId])->create($this->ajaxRequest(), $this->params());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaders()['Content-Type']);
        $body = json_decode($response->getBody(), true);
        $this->assertStringContainsString('Bonjour à tous', $body['html']);
        $this->assertCount(1, $this->postRepo->findPage($this->groupId, 10));
    }

    public function testCreatingAnEmptyPostViaAjaxIs400WithNoFlashMessage(): void
    {
        $this->withCsrf(['body' => '   ']);

        $response = $this->controller([$this->memberId])->create($this->ajaxRequest(), $this->params());

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
        $this->assertArrayNotHasKey('_flash_message', $_SESSION);
    }

    public function testCreatingAPostViaAjaxOverTheRateLimitReturnsTheRefusalAsJson(): void
    {
        $controller = $this->controller([$this->memberId]);
        for ($i = 0; $i < 15; $i++) {
            $this->withCsrf(['body' => 'Message ' . $i]);
            $controller->create($this->request(), $this->params());
        }

        $this->withCsrf(['body' => 'Un de trop']);
        $response = $controller->create($this->ajaxRequest(), $this->params());

        $this->assertSame(422, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertSame('rate_limited', $body['type']);
        $this->assertCount(15, $this->postRepo->findPage($this->groupId, 20));
    }

    public function testCreatePostsAJavascriptSchemeAsPlainTextRatherThanAttachingItAsALink(): void
    {
        // No manual "Lien" field any more: firstUrlIn() only ever matches
        // starting from an http(s):// prefix, so this is never even a
        // link candidate — it is stored as ordinary body text (Twig's
        // autoescaping keeps it inert on render) instead of failing the
        // post the way an explicitly-entered invalid link used to.
        $this->withCsrf(['body' => 'Regardez ça: javascript:alert(1)']);

        $response = $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame('Regardez ça: javascript:alert(1)', $posts[0]->body);
        $this->assertNull((new PostLinkRepository($this->pdo))->findForPost($posts[0]->id));
    }

    public function testCreateDetectsTheUrlInTheBodyStoresAndRendersThePreviewCardAndStripsItFromTheText(): void
    {
        $fetcher = $this->createStub(LinkPreviewFetcher::class);
        $fetcher->method('fetch')->willReturn(new \Core\Http\LinkPreview('Un super lien', 'Une belle description', null));
        $this->withCsrf(['body' => 'Regarde ça: https://example.com/article trop bien']);

        $createResponse = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, null, $fetcher)
            ->create($this->request(), $this->params());
        $this->assertSame(302, $createResponse->getStatusCode());

        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        // The URL itself never stays in the body once it is going to be
        // represented by the preview card underneath — Facebook-style.
        $this->assertSame('Regarde ça: trop bien', $posts[0]->body);
        $link = (new PostLinkRepository($this->pdo))->findForPost($posts[0]->id);
        $this->assertSame('https://example.com/article', $link->url);
        $this->assertSame('Un super lien', $link->title);

        // And it actually renders through the real templates — not just
        // stored — proving post_link.html.twig has no syntax error and
        // is reachable from the feed.
        $feedResponse = $this->controller([$this->memberId])->feed(
            new Request('GET', '/groups/' . $this->groupId . '/feed', [], [], [], []),
            $this->params()
        );
        $this->assertSame(200, $feedResponse->getStatusCode());
        $this->assertStringContainsString('Un super lien', $feedResponse->getBody());
        $this->assertStringContainsString('Une belle description', $feedResponse->getBody());
        $this->assertStringContainsString('example.com', $feedResponse->getBody());
        $this->assertStringContainsString('https://example.com/article', $feedResponse->getBody());
    }

    public function testCreateWithOnlyAUrlAndNoOtherTextIsStillPostableOnceStripped(): void
    {
        // The body is empty AFTER stripping the URL, but the post is still
        // saved — a link alone counts as content, same as it always has.
        $fetcher = $this->createStub(LinkPreviewFetcher::class);
        $fetcher->method('fetch')->willReturn(null);
        $this->withCsrf(['body' => 'https://example.com/article']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, null, $fetcher)
            ->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame('', $posts[0]->body);
        $this->assertSame('https://example.com/article', (new PostLinkRepository($this->pdo))->findForPost($posts[0]->id)->url);
    }

    public function testCreateIsRefusedOnAClosedGroupServerSide(): void
    {
        $this->groupRepo->setArchived($this->groupId, '2026-02-01 00:00:00');
        $this->withCsrf(['body' => 'Bonjour']);

        $response = $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    /** Archived by its year, no date yet: refused all the same (issue #1350). */
    public function testCreateIsRefusedOnceTheGroupsYearIsOver(): void
    {
        $this->endTheFixtureYear();
        $this->withCsrf(['body' => 'Bonjour']);

        $response = $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    public function testCreateIsRefusedWithAnIncompleteProfile(): void
    {
        $this->withCsrf(['body' => 'Bonjour']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', false)->create($this->request(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    public function testCreateNeverSignsThePostAsALinkedMemberWhoIsNotInThisGroup(): void
    {
        // A parent linked to two children, only one of whom is in the
        // group: asking to post as the other must not work.
        $outsideChild = GroupsTestHelper::createMember($this->pdo, 'CHILD_OUTSIDE');
        $this->withCsrf(['body' => 'Bonjour', 'author_member_id' => (string) $outsideChild]);

        $this->controller([$this->memberId, $outsideChild])->create($this->request(), $this->params());

        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame($this->memberId, $posts[0]->authorMemberId, 'the forged author_member_id must be ignored');
    }

    // --- linkPreview -----------------------------------------------------

    private function linkPreviewRequest(): Request
    {
        return new Request('POST', '/groups/' . $this->groupId . '/link-preview', [], $_POST, [], []);
    }

    public function testLinkPreviewRejectsAMissingCsrfToken(): void
    {
        $_POST = ['body' => 'https://example.com'];

        $response = $this->controller([$this->memberId])->linkPreview($this->linkPreviewRequest(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            $decoded['error'] ?? null
        );
    }

    public function testLinkPreviewIs404ForANonMemberRatherThan403(): void
    {
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUTLP');
        $this->withCsrf(['body' => 'https://example.com']);

        $response = $this->controller([$outsider])->linkPreview($this->linkPreviewRequest(), $this->params());

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testLinkPreviewIsRefusedOnAClosedGroup(): void
    {
        $this->groupRepo->setArchived($this->groupId, '2026-02-01 00:00:00');
        $this->withCsrf(['body' => 'https://example.com']);

        $response = $this->controller([$this->memberId])->linkPreview($this->linkPreviewRequest(), $this->params());

        $this->assertSame(403, $response->getStatusCode());
        // JSON, and asserted rather than assumed: linkPreviewRequest()
        // deliberately sends no X-Requested-With, so a refusal shaped by
        // the caller's headers would hand an HTML page to the composer's
        // own fetch(). Every state canPost() denies here is an ordinary
        // one — a closed group, a past year, an incomplete profile.
        $this->assertSame('application/json', $response->getHeaders()['Content-Type']);
        $this->assertArrayHasKey('error', json_decode($response->getBody(), true));
    }

    public function testLinkPreviewReturnsANullUrlWhenTheDraftHasNoLinkWithoutCallingTheFetcher(): void
    {
        $fetcher = $this->createMock(LinkPreviewFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->withCsrf(['body' => 'Un message tout à fait normal']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, null, $fetcher)
            ->linkPreview($this->linkPreviewRequest(), $this->params());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['url' => null], json_decode($response->getBody(), true));
    }

    public function testLinkPreviewResolvesTheFirstUrlInTheDraftAndReturnsADataUriImageWithoutStoringAnything(): void
    {
        $fetcher = $this->createMock(LinkPreviewFetcher::class);
        $fetcher->expects($this->once())->method('fetch')->with('https://example.com/article')
            ->willReturn(new \Core\Http\LinkPreview('Titre', 'Description', base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
            )));
        $this->withCsrf(['body' => 'Regarde https://example.com/article trop bien']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, null, $fetcher)
            ->linkPreview($this->linkPreviewRequest(), $this->params());

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertSame('https://example.com/article', $body['url']);
        $this->assertSame('Titre', $body['title']);
        $this->assertSame('Description', $body['description']);
        $this->assertStringStartsWith('data:image/png;base64,', $body['image_data_uri']);

        // A preview only — nothing was written, unlike create().
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    // --- media -----------------------------------------------------------

    public function testCreateRejectsAFifthMediaWithoutCreatingThePostAtAll(): void
    {
        $manager = $this->createMock(DelegatedAlbumManager::class);
        $manager->expects($this->never())->method('ensureAlbum');
        $manager->expects($this->never())->method('addMedia');

        $this->withMediaFiles(5);
        $this->withCsrf(['body' => 'Cinq médias']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, $manager)
            ->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10), 'the whole post must be rejected, not truncated to 4');
        $flash = FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type']);
        $this->assertStringContainsString('4', $flash['message']);
    }

    public function testCreateAcceptsExactlyFourMedia(): void
    {
        $manager = $this->createStub(DelegatedAlbumManager::class);
        $manager->method('ensureAlbum')->willReturn(new DelegatedAlbum(1, 'Louveteaux', '2026-01-01'));
        // **Counted, not drawn.** Four `random_int(1000, 9999)` draws
        // collide about once in fifteen hundred runs, and the collision
        // hits a real UNIQUE (post_id, gallery_media_id) — so this test
        // failed on roughly that schedule, in a module that had changed
        // nothing. Distinct by construction costs nothing here: what is
        // under test is that four media are accepted, not which ids they
        // carry.
        $mediaId = 0;
        $manager->method('addMedia')->willReturnCallback(
            function () use (&$mediaId): DelegatedMedia {
                return new DelegatedMedia(++$mediaId, 'photo', 'pending', 0, 'photo.jpg', '2026-01-01 10:00:00');
            }
        );

        $this->withMediaFiles(4);
        $this->withCsrf(['body' => 'Quatre médias']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, $manager)
            ->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $this->postRepo->findPage($this->groupId, 10));
    }

    public function testCreateAcceptsAMediaOnlyPostWithNoBodyText(): void
    {
        $manager = $this->createStub(DelegatedAlbumManager::class);
        $manager->method('ensureAlbum')->willReturn(new DelegatedAlbum(1, 'Louveteaux', '2026-01-01'));
        $manager->method('addMedia')->willReturn(new DelegatedMedia(1, 'photo', 'pending', 0, 'photo.jpg', '2026-01-01 10:00:00'));

        $this->withMediaFiles(1);
        $this->withCsrf(['body' => '']);

        $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, $manager)
            ->create($this->request(), $this->params());

        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame('', $posts[0]->body);
    }

    public function testCreateWithNeitherBodyNorMediaSavesNothing(): void
    {
        $this->withCsrf(['body' => '']);

        $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    public function testCreateRollsBackTheWholePostWhenAVideoIsRefusedServerSide(): void
    {
        // Reproduces the "videos disabled" case: gallery's own addMedia()
        // already refuses server-side (Api\DelegatedAlbumManager::
        // videoUploadAllowed()'s docblock) — this asserts the whole post
        // disappears, not just the media, matching the module spec
        // ("never a silent failure or a stuck upload").
        $manager = $this->createStub(DelegatedAlbumManager::class);
        $manager->method('ensureAlbum')->willReturn(new DelegatedAlbum(1, 'Louveteaux', '2026-01-01'));
        $manager->method('addMedia')->willThrowException(new GalleryException("L'envoi de vidéos est désactivé."));

        $this->withMediaFiles(1);
        $this->withCsrf(['body' => 'Une vidéo']);

        $response = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, $manager)
            ->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10), 'no half-saved post');
        $flash = FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type']);
        $this->assertStringContainsString('vidéo', $flash['message']);
    }

    // --- edit ----------------------------------------------------------

    /**
     * Only the body comes back, never the whole card: groups.js swaps
     * that one <p> so the reply thread expanded underneath survives.
     */
    public function testEditingAPostViaAjaxReturnsOnlyTheReRenderedBody(): void
    {
        $postId = $this->seedPost();
        $this->withCsrf(['body' => 'Texte corrigé']);

        $response = $this->controller([$this->memberId])->edit($this->ajaxRequest(), $this->params($postId));

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertStringContainsString('Texte corrigé', $body['html']);
        $this->assertStringContainsString('post-body-' . $postId, $body['html']);
        $this->assertStringNotContainsString('<article', $body['html'], 'the whole card must not come back');
        $this->assertSame('Texte corrigé', $this->postRepo->findById($postId)->body);
    }

    public function testDeletingAPostViaAjaxAcknowledgesInsteadOfRedirecting(): void
    {
        $postId = $this->seedPost();
        $this->withCsrf([]);

        $response = $this->controller([$this->memberId])->delete($this->ajaxRequest(), $this->params($postId));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['deleted' => true], json_decode($response->getBody(), true));
        $this->assertNull($this->postRepo->findById($postId));
    }

    public function testEditRejectsAMissingCsrfToken(): void
    {
        $postId = $this->seedPost();
        $_POST = ['body' => 'Corrigé'];

        $response = $this->controller([$this->memberId])->edit($this->request(), $this->params($postId));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)->body);
    }

    public function testTheAuthorMayEditInsideTheWindow(): void
    {
        $postId = $this->seedPost(2);
        $this->withCsrf(['body' => 'Corrigé']);

        $response = $this->controller([$this->memberId])->edit($this->request(), $this->params($postId));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Corrigé', $this->postRepo->findById($postId)->body);
    }

    /**
     * An edit runs the same a-priori check as a new post: a correction
     * the AI flags is refused, the published text stays as it was, and
     * the author gets their words back with the suggested rewording.
     */
    public function testAnEditTheModerationFlagsIsRefusedAndHandedBackToItsAuthor(): void
    {
        $postId = $this->seedPost(2);
        $this->withCsrf(['body' => 'Tu es nul']);
        $moderation = GroupsTestHelper::flaggingModeration(
            $this->pdo,
            'Ce message vise une personne plutôt qu\'un fait.',
            'Je ne suis pas d\'accord avec ce choix.'
        );

        $response = $this->controller([$this->memberId], moderationService: $moderation)
            ->edit($this->request(), $this->params($postId));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/groups/' . $this->groupId, $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['type' => 'error', 'message' => 'Ce message vise une personne plutôt qu\'un fait.'],
            FlashMessage::get()
        );
        $this->assertSame(
            ['body' => 'Tu es nul', 'suggestion' => 'Je ne suis pas d\'accord avec ce choix.', 'post_id' => null],
            \Modules\Groups\Support\RejectedDraft::take()
        );
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)->body);
        $this->assertNull($this->postRepo->findById($postId)->editedAt);
    }

    public function testTheAuthorMayNotEditOnceTheWindowHasPassed(): void
    {
        $postId = $this->seedPost(20);
        $this->withCsrf(['body' => 'Corrigé']);

        $response = $this->controller([$this->memberId])->edit($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)->body);
    }

    public function testAForgedClientTimestampDoesNotReopenTheEditWindow(): void
    {
        $postId = $this->seedPost(45);
        $this->withCsrf([
            'body' => 'Corrigé',
            // Everything a client could plausibly try to forge.
            'created_at' => Timestamps::now(),
            'edited_at' => Timestamps::now(),
            'edit_window_minutes' => '600',
        ]);

        $response = $this->controller([$this->memberId])->edit($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)->body);
    }

    public function testAnotherMemberMayNotEditSomeoneElsesPost(): void
    {
        $postId = $this->seedPost(1, self::AUTHOR_ACCOUNT);
        $this->withCsrf(['body' => 'Détourné']);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)->edit($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)->body);
    }

    public function testAModeratorMayNotEditSomeoneElsesPostEither(): void
    {
        // Moderation covers deleting and pinning, never rewriting words.
        $postId = $this->seedPost(1, self::AUTHOR_ACCOUNT);
        $this->withCsrf(['body' => 'Réécrit']);

        $response = $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)->edit($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)->body);
    }

    public function testEditIs404ForANonMember(): void
    {
        $postId = $this->seedPost();
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT2');
        $this->withCsrf(['body' => 'Corrigé']);

        $this->assertSame(404, $this->controller([$outsider])->edit($this->request(), $this->params($postId))->getStatusCode());
    }

    // --- delete --------------------------------------------------------

    public function testDeleteRejectsAMissingCsrfToken(): void
    {
        $postId = $this->seedPost();
        $_POST = [];

        $this->assertSame(302, $this->controller([$this->memberId])->delete($this->request(), $this->params($postId))->getStatusCode());
        \Core\Http\FlashMessage::get();
        $this->assertNotNull($this->postRepo->findById($postId));
    }

    public function testTheAuthorMayDeleteTheirOwnPostEvenAfterTheEditWindow(): void
    {
        $postId = $this->seedPost(120);
        $this->withCsrf([]);

        $this->controller([$this->memberId])->delete($this->request(), $this->params($postId));

        $this->assertNull($this->postRepo->findById($postId));
    }

    public function testAModeratorMayDeleteAnyPost(): void
    {
        $postId = $this->seedPost(1, self::AUTHOR_ACCOUNT);
        $this->withCsrf([]);

        $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)->delete($this->request(), $this->params($postId));

        $this->assertNull($this->postRepo->findById($postId));
    }

    /**
     * A moderator removing someone else's message is a moderation
     * decision and is recorded as one — with ids only, never the
     * message's text (module spec, SECURITY.md §11).
     */
    public function testAModeratorsDeletionIsJournaledWithIdsOnly(): void
    {
        $postId = $this->seedPost(1, self::AUTHOR_ACCOUNT);
        $this->withCsrf([]);

        $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)->delete($this->request(), $this->params($postId));

        $rows = $this->pdo
            ->query("SELECT event_type, description, context FROM event_log WHERE category = 'groups'")
            ->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame(['group_post_moderator_deleted'], array_column($rows, 'event_type'));
        $this->assertSame(
            ['group_id' => $this->groupId, 'post_id' => $postId],
            json_decode((string) $rows[0]['context'], true)
        );
    }

    /**
     * An author tidying up after themselves is not a moderation decision,
     * so it leaves no moderation entry — even when that author happens to
     * be a moderator of the group.
     */
    public function testAnAuthorDeletingTheirOwnPostIsNotJournaledAsModeration(): void
    {
        $postId = $this->seedPost(1, self::AUTHOR_ACCOUNT);
        $this->withCsrf([]);

        $this->controller([$this->memberId], self::AUTHOR_ACCOUNT)->delete($this->request(), $this->params($postId));

        $count = (int) $this->pdo
            ->query("SELECT COUNT(*) FROM event_log WHERE category = 'groups' AND event_type = 'group_post_moderator_deleted'")
            ->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testAnOrdinaryMemberMayNotDeleteSomeoneElsesPost(): void
    {
        $postId = $this->seedPost(1, self::AUTHOR_ACCOUNT);
        $this->withCsrf([]);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)->delete($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotNull($this->postRepo->findById($postId));
    }

    public function testDeleteIs404ForANonMember(): void
    {
        $postId = $this->seedPost();
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT3');
        $this->withCsrf([]);

        $this->assertSame(404, $this->controller([$outsider])->delete($this->request(), $this->params($postId))->getStatusCode());
        $this->assertNotNull($this->postRepo->findById($postId));
    }

    // --- pin / unpin ---------------------------------------------------

    public function testPinRejectsAMissingCsrfToken(): void
    {
        $postId = $this->seedPost();
        $_POST = [];

        $this->assertSame(302, $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)->pin($this->request(), $this->params($postId))->getStatusCode());
        \Core\Http\FlashMessage::get();
        $this->assertFalse($this->postRepo->findById($postId)->isPinned);
    }

    public function testAModeratorPinsAndUnpins(): void
    {
        $postId = $this->seedPost();

        $this->withCsrf([]);
        $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)->pin($this->request(), $this->params($postId));
        $this->assertTrue($this->postRepo->findById($postId)->isPinned);

        $this->withCsrf([]);
        $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)->unpin($this->request(), $this->params($postId));
        $this->assertFalse($this->postRepo->findById($postId)->isPinned);
    }

    public function testAnOrdinaryMemberMayNotPinEvenTheirOwnPost(): void
    {
        $postId = $this->seedPost();
        $this->withCsrf([]);

        $response = $this->controller([$this->memberId])->pin($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->postRepo->findById($postId)->isPinned);
    }

    public function testPinIs404ForANonMember(): void
    {
        $postId = $this->seedPost();
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT4');
        $this->withCsrf([]);

        $this->assertSame(404, $this->controller([$outsider])->pin($this->request(), $this->params($postId))->getStatusCode());
    }

    // --- polls ----------------------------------------------------------

    /**
     * @return array<int, array{id: int, label: string}>
     */
    private function pollOptionsOf(int $postId): array
    {
        $repo = new \Modules\Groups\Repository\PollRepository($this->pdo);
        $poll = $repo->findByPostId($postId);
        $this->assertNotNull($poll, 'expected a poll on post ' . $postId);

        return $repo->optionsForPolls([$poll['id']])[$poll['id']];
    }

    private function seedPostWithPoll(): int
    {
        $this->withCsrf([
            'body' => 'Sondage',
            'poll_question' => 'Qui vient ?',
            'poll_options' => ['Samedi', 'Dimanche'],
        ]);
        $this->controller([$this->memberId])->create($this->request(), $this->params());

        return $this->postRepo->findPage($this->groupId, 10)[0]->id;
    }

    public function testAPostCanCarryAPollAndTheFeedRendersIt(): void
    {
        $postId = $this->seedPostWithPoll();

        $body = $this->controller([$this->memberId])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params())
            ->getBody();

        $this->assertNotNull((new \Modules\Groups\Repository\PollRepository($this->pdo))->findByPostId($postId));
        $this->assertStringContainsString('Qui vient ?', $body);
        $this->assertStringContainsString('Samedi', $body);
    }

    /**
     * A poll is text of its own, so it keeps an otherwise empty post
     * alive — the same way a photo or a link does.
     */
    public function testAPollAloneIsEnoughToPublish(): void
    {
        $this->withCsrf([
            'body' => '',
            'poll_question' => 'Qui vient ?',
            'poll_options' => ['Samedi', 'Dimanche'],
        ]);

        $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertCount(1, $this->postRepo->findPage($this->groupId, 10));
    }

    /**
     * A real notification stack — core's NotificationService writing real
     * rows — whose recipients are the group's other account, so a
     * notification that is never triggered shows as a missing row, not as
     * a payload nobody built (issue #1895).
     */
    private function realNotifications(): \Modules\Groups\Service\GroupNotificationService
    {
        $encryption = new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $notifications = new \Core\Notification\NotificationService(
            new \Core\Notification\NotificationRepository($this->pdo, $encryption),
            new \Core\Notification\PushSubscriptionRepository($this->pdo, $encryption),
            new \Core\Notification\NotificationPreferenceRepository($this->pdo),
            null,
            $settings,
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)),
            new \Core\Scheduler\SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption)
        );
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/groups/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $notifications->registerModuleTypes('groups', $manifest['notifications']);

        $resolver = $this->createStub(\Modules\Groups\Service\GroupRecipientResolver::class);
        $resolver->method('forGroupExcluding')->willReturnCallback(
            static fn($group, int $yearId, array $excluded): array => in_array(self::OTHER_ACCOUNT, $excluded, true)
                ? []
                : [['userAccountId' => self::OTHER_ACCOUNT, 'memberId' => null]]
        );

        return new \Modules\Groups\Service\GroupNotificationService(
            $resolver,
            GroupsTestHelper::reactionNoticeThrottle($this->pdo, $settings),
            $notifications
        );
    }

    /**
     * @return array<int, array{user_account_id: int, type_id: string, body: string, url: string}>
     */
    private function postNotifications(): array
    {
        $encryption = new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $rows = $this->pdo->query(
            "SELECT * FROM notifications WHERE type_id = 'groups.post_published' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn(array $row): array => [
            'user_account_id' => (int) $row['user_account_id'],
            'type_id' => (string) $row['type_id'],
            'body' => $encryption->decrypt($row['body'], 'notifications.body'),
            'url' => (string) $row['url'],
        ], $rows);
    }

    /**
     * Issue #1895, through the real creation path: a poll published with no
     * text stores the poll AND sends exactly one « Nouveau message »
     * notification to the other account, previewed by the poll's question
     * and linked to the post.
     */
    public function testAPollOnlyPostNotifiesTheOtherAccountWithTheQuestion(): void
    {
        $this->withCsrf([
            'body' => '',
            'poll_question' => '  Qui vient   au camp ?  ',
            'poll_options' => ['Samedi', 'Dimanche'],
        ]);

        $this->controller([$this->memberId], notificationService: $this->realNotifications())
            ->create($this->request(), $this->params());

        $postId = $this->postRepo->findPage($this->groupId, 10)[0]->id;
        $this->assertCount(2, $this->pollOptionsOf($postId), 'the poll is stored');
        $rows = $this->postNotifications();
        $this->assertCount(1, $rows, 'one notification, none for the author');
        $this->assertSame(self::OTHER_ACCOUNT, $rows[0]['user_account_id']);
        $this->assertSame('Qui vient au camp ?', $rows[0]['body']);
        $this->assertSame('/groups/' . $this->groupId . '/posts/' . $postId, $rows[0]['url']);
    }

    public function testAPostWithTextAndAPollKeepsTheTextAsItsPreview(): void
    {
        $this->withCsrf([
            'body' => 'On vote pour le camp',
            'poll_question' => 'Qui vient ?',
            'poll_options' => ['Samedi', 'Dimanche'],
        ]);

        $this->controller([$this->memberId], notificationService: $this->realNotifications())
            ->create($this->request(), $this->params());

        $this->assertSame(['On vote pour le camp'], array_column($this->postNotifications(), 'body'));
    }

    /**
     * A retry of a publication whose answer was lost (issue #1896): the
     * same request token comes back with the post already written — the
     * same card, the same id — and nothing is written or sent twice.
     */
    public function testARetryWithTheSameRequestTokenAnswersWithThePostAlreadyPublished(): void
    {
        $answers = [];
        foreach ([1, 2] as $attempt) {
            $this->withCsrf(['body' => 'Rendez-vous samedi', 'request_token' => '0F8E3C4A-1B2D-4E5F-8A9B-0C1D2E3F4A5B']);
            $answers[] = json_decode((string) $this->controller([$this->memberId], notificationService: $this->realNotifications())
                ->create($this->ajaxRequest(), $this->params())->getBody(), true);
        }

        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertCount(1, $posts);
        $this->assertSame($posts[0]->id, $answers[0]['post_id']);
        $this->assertSame($posts[0]->id, $answers[1]['post_id']);
        $this->assertStringContainsString('Rendez-vous samedi', $answers[1]['html']);
        $this->assertCount(1, $this->postNotifications(), 'notified once');
    }

    public function testEachAttemptWithItsOwnTokenIsItsOwnPost(): void
    {
        foreach (['0f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b', '1f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b'] as $token) {
            $this->withCsrf(['body' => 'Encore', 'request_token' => $token]);
            $this->controller([$this->memberId])->create($this->ajaxRequest(), $this->params());
        }

        $this->assertCount(2, $this->postRepo->findPage($this->groupId, 10));
    }

    /** A malformed token is no token: the post is published as usual. */
    public function testAMalformedTokenIsIgnored(): void
    {
        foreach ([1, 2] as $attempt) {
            $this->withCsrf(['body' => 'Encore', 'request_token' => 'pas-un-jeton']);
            $this->controller([$this->memberId])->create($this->request(), $this->params());
        }

        $this->assertCount(2, $this->postRepo->findPage($this->groupId, 10));
    }

    /**
     * A token only ever finds the caller's own message, and only in the
     * group it was written in: reused for another group, it is refused
     * rather than answered with a card from elsewhere.
     */
    public function testATokenAlreadyUsedInAnotherGroupIsRefused(): void
    {
        $token = '0f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b';
        $otherGroup = $this->groupRepo->create('Autre', null, null, 1);
        $elsewhere = $this->postRepo->create($otherGroup, self::AUTHOR_ACCOUNT, $this->memberId, 'Ailleurs', '2026-01-01 10:00:00');
        $this->postRepo->claimRequestToken($elsewhere, $token);
        $this->withCsrf(['body' => 'Ici', 'request_token' => $token]);

        $response = $this->controller([$this->memberId])->create($this->ajaxRequest(), $this->params());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    /**
     * A retry finds a post moderation has hidden since its first attempt:
     * the token confirms that write, it does not hand back what
     * canReachPost() keeps from its own author.
     */
    public function testARecoveredPostHiddenSinceIsNotHandedBack(): void
    {
        $token = '0f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b';
        $this->withCsrf(['body' => 'Rendez-vous samedi', 'request_token' => $token]);
        $first = json_decode((string) $this->controller([$this->memberId])
            ->create($this->ajaxRequest(), $this->params())->getBody(), true);
        $this->postRepo->setHiddenAt($first['post_id'], '2026-01-01 12:00:00');

        $this->withCsrf(['body' => 'Rendez-vous samedi', 'request_token' => $token]);
        $retry = $this->controller([$this->memberId])->create($this->ajaxRequest(), $this->params());

        $this->assertSame(404, $retry->getStatusCode());
        $this->assertStringNotContainsString('Rendez-vous samedi', (string) $retry->getBody());
    }

    /**
     * A retry answers with the post as it stands now — the replies and
     * reactions it gathered since its first attempt included — not as a
     * post nobody has answered yet.
     */
    public function testARecoveredPostCarriesTheRepliesAndReactionsItGatheredSince(): void
    {
        $token = '0f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b';
        $this->withCsrf(['body' => 'Rendez-vous samedi', 'request_token' => $token]);
        $first = json_decode((string) $this->controller([$this->memberId])
            ->create($this->ajaxRequest(), $this->params())->getBody(), true);
        (new \Modules\Groups\Repository\ReplyRepository($this->pdo))
            ->create($first['post_id'], self::AUTHOR_ACCOUNT, $this->memberId, 'Je serai là', null, '2026-01-01 12:00:00');
        \Modules\Groups\Repository\ReactionRepository::forPosts($this->pdo)
            ->set($first['post_id'], $this->otherMemberId, 'thumbs_up');
        $this->assertStringNotContainsString('groups-reaction-count', $first['html'], 'the premise: no reaction at first');

        $this->withCsrf(['body' => 'Rendez-vous samedi', 'request_token' => $token]);
        $retry = json_decode((string) $this->controller([$this->memberId])
            ->create($this->ajaxRequest(), $this->params())->getBody(), true);

        $this->assertSame($first['post_id'], $retry['post_id']);
        $this->assertStringContainsString('Je serai là', $retry['html']);
        $this->assertMatchesRegularExpression('/groups-reaction-count[^>]*>\s*<span aria-hidden="true">👍<\/span>1/', $retry['html']);
    }

    /**
     * Two copies of one attempt both past the lookup — the first still
     * being written when the second arrived. The post takes its token only
     * once finished, so the copy that finishes second finds it taken: it
     * is discarded before anybody is notified, gives its rate-limit slot
     * back, and answers with its twin.
     */
    public function testTheCopyThatFinishesSecondIsDiscardedAndAnswersWithItsTwin(): void
    {
        $token = '0f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b';
        $twin = $this->postRepo->create($this->groupId, self::AUTHOR_ACCOUNT, $this->memberId, 'Rendez-vous samedi', '2026-01-01 10:00:00');
        $this->postRepo->claimRequestToken($twin, $token);
        // The lookup ran before the twin finished: it found nothing.
        $this->postRepo = new class ($this->pdo) extends PostRepository {
            private bool $looked = false;

            public function findByRequestToken(int $authorUserAccountId, string $requestToken): ?\Modules\Groups\Repository\Post
            {
                if (!$this->looked) {
                    $this->looked = true;
                    return null;
                }

                return parent::findByRequestToken($authorUserAccountId, $requestToken);
            }
        };
        $this->withCsrf(['body' => 'Rendez-vous samedi', 'request_token' => $token]);

        $answer = json_decode((string) $this->controller([$this->memberId], notificationService: $this->realNotifications())
            ->create($this->ajaxRequest(), $this->params())->getBody(), true);

        $this->assertSame($twin, $answer['post_id']);
        $this->assertCount(1, $this->postRepo->findPage($this->groupId, 10));
        $this->assertSame([], $this->postNotifications(), 'the discarded copy told nobody');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM discussion_group_rate_limits')->fetchColumn());
    }

    /** A half-filled poll is not a publication: nothing is stored, nobody is told. */
    public function testAnInvalidPollOnlyPostSendsNoNotification(): void
    {
        $this->withCsrf(['body' => '', 'poll_question' => 'Qui vient ?', 'poll_options' => ['Samedi']]);

        $this->controller([$this->memberId], notificationService: $this->realNotifications())
            ->create($this->request(), $this->params());

        $this->assertCount(0, $this->postRepo->findPage($this->groupId, 10));
        $this->assertSame([], $this->postNotifications());
    }

    /**
     * A half-filled poll is not a poll, so it cannot rescue an empty
     * post — Service\PollService::normalise() refuses it before the
     * emptiness check runs.
     */
    public function testAHalfFilledPollDoesNotRescueAnEmptyPost(): void
    {
        $this->withCsrf(['body' => '', 'poll_question' => 'Qui vient ?', 'poll_options' => ['Samedi']]);

        $this->controller([$this->memberId])->create($this->request(), $this->params());

        $this->assertSame([], $this->postRepo->findPage($this->groupId, 10));
    }

    public function testAPostWithNoPollFieldsCarriesNoPoll(): void
    {
        $this->withCsrf(['body' => 'Juste un message']);

        $this->controller([$this->memberId])->create($this->request(), $this->params());

        $postId = $this->postRepo->findPage($this->groupId, 10)[0]->id;
        $this->assertNull((new \Modules\Groups\Repository\PollRepository($this->pdo))->findByPostId($postId));
    }

    public function testAMemberVotesAndGetsTheRefreshedPollBack(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->ajaxRequest(), $this->params($postId));

        $this->assertSame(200, $response->getStatusCode());
        $html = json_decode($response->getBody(), true)['html'];
        $this->assertStringContainsString('1 personne a répondu', $html);
    }

    /**
     * What groups.js recomputes a vote from before the server has answered
     * (issue #1896): the respondents behind the sentence, the noun it uses,
     * and each option's own count — all as the server rendered them.
     */
    public function testThePollCarriesTheNumbersAVoteIsRedrawnFrom(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf(['option_id' => (string) $options[0]['id'], 'state' => 'on']);

        $html = json_decode($this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->ajaxRequest(), $this->params($postId))->getBody(), true)['html'];

        $this->assertStringContainsString(
            '<span class="groups-poll-total" data-total="1" data-noun="personne">1 personne a répondu</span>',
            $html
        );
        $this->assertSame(1, substr_count($html, '<span class="small ms-2 groups-poll-count">1 · 100 %</span>'));
        $this->assertSame(1, substr_count($html, '<span class="small ms-2 groups-poll-count">0 · 0 %</span>'));
    }

    /**
     * The refreshed poll names, on each option, the state its button asks
     * for (issue #1896): "off" on the answer just given, "on" on the other
     * — and a second "on" for the same option changes nothing.
     */
    public function testTheRefreshedPollNamesTheStateEachOptionAsksFor(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);

        foreach ([1, 2] as $attempt) {
            $this->withCsrf(['option_id' => (string) $options[0]['id'], 'state' => 'on']);
            $html = json_decode($this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
                ->vote($this->ajaxRequest(), $this->params($postId))->getBody(), true)['html'];
            $this->assertStringContainsString('1 personne a répondu', $html, 'Attempt ' . $attempt);
        }

        $this->assertSame(1, substr_count($html, 'name="state" value="off"'));
        $this->assertSame(1, substr_count($html, 'name="state" value="on"'));
        $this->assertLessThan(
            strpos($html, 'value="' . $options[1]['id'] . '"'),
            strpos($html, 'name="state" value="off"'),
            'The held option is the first one.'
        );
    }

    public function testAPlainFormVoteRedirectsToTheAnchoredPost(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->request(), $this->params($postId));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/groups/' . $this->groupId . '#post-' . $postId, $response->getHeaders()['Location']);
    }

    public function testVotingRejectsAMissingCsrfToken(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $_POST = ['option_id' => (string) $options[0]['id']];

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->request(), $this->params($postId));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
    }

    public function testVotingIs404ForANonMember(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUTPOLL');
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$outsider], self::OTHER_ACCOUNT)->vote($this->request(), $this->params($postId));

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * Issue #1119: the vote route rendered the poll of a post moderation
     * hid — question, options and tallies — to any member, and recorded
     * the vote. It is a 404 now, before anything is written.
     */
    public function testVotingOnAHiddenPostIs404ForAMemberAndRecordsNothing(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->postRepo->setHiddenAt($postId, Timestamps::now());
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$this->memberId])->vote($this->ajaxRequest(), $this->params($postId));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('Qui vient', $response->getBody());
        $this->assertSame([], $this->allBallotsOf($postId));
    }

    /** A moderator, who has to be able to judge the post, still reaches it. */
    public function testAModeratorStillVotesOnAHiddenPost(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->postRepo->setHiddenAt($postId, Timestamps::now());
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)
            ->vote($this->ajaxRequest(), $this->params($postId));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->allBallotsOf($postId));
    }

    /**
     * Every other post action goes through the same gate: the author of a
     * hidden post does not see it in the feed any more, and cannot edit it
     * back into circulation either.
     */
    public function testEditingAHiddenPostIs404EvenForItsAuthor(): void
    {
        $postId = $this->seedPost();
        $this->postRepo->setHiddenAt($postId, Timestamps::now());
        $this->withCsrf(['body' => 'Version corrigée']);

        $response = $this->controller([$this->memberId])->edit($this->request(), $this->params($postId));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Bonjour', $this->postRepo->findById($postId)?->body);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allBallotsOf(int $postId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.* FROM discussion_group_poll_ballots b
             INNER JOIN discussion_group_polls p ON p.id = b.poll_id
             WHERE p.post_id = ?'
        );
        $stmt->execute([$postId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Voting is writing: a closed group refuses it for the same reason it
     * refuses a reply, which is why a poll needs no "closed" flag of its
     * own.
     */
    public function testAClosedGroupRefusesAVote(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->groupRepo->setArchived($this->groupId, '2026-02-01 00:00:00');
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
    }

    /** The year-end cause refuses a vote too, before any date is written. */
    public function testAVoteIsRefusedOnceTheGroupsYearIsOver(): void
    {
        $postId = $this->seedPostWithPoll();
        $options = $this->pollOptionsOf($postId);
        $this->endTheFixtureYear();
        $this->withCsrf(['option_id' => (string) $options[0]['id']]);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->request(), $this->params($postId));

        $this->assertSame(403, $response->getStatusCode());
    }

    // --- a poll answered per member -------------------------------------

    /**
     * An invitation group draws no section boundary of its own, so its
     * poll asks the whole family: every member this account reaches is
     * offered, the group's own first. Offering only the ones it holds
     * would quietly produce a count that is short.
     */
    public function testAnInvitationGroupsPollOffersEveryLinkedMember(): void
    {
        $groupId = $this->invitationGroup();
        $sibling = $this->siblingInAnotherSection();
        $this->seedPostWithMemberScopedPoll($groupId);

        $body = $this->controller([$sibling, $this->memberId])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params(null, $groupId))
            ->getBody();

        $this->assertStringContainsString('<option value="' . $this->memberId . '"', $body);
        $this->assertStringContainsString('<option value="' . $sibling . '"', $body);
        // The group's own member is the picker's default, whatever order
        // the account carries its members in — that default is what a
        // no-JavaScript submit sends.
        $this->assertStringContainsString('name="voter_member_id" value="' . $this->memberId . '"', $body);
    }

    /**
     * And it says which is which. Four totems in one list tell a parent
     * nothing about which children this group is about; the two headings
     * do, and they are what the dialog groups.js opens reads its own
     * sections off.
     */
    public function testTheVoterPickerSeparatesTheGroupsOwnMembersFromTheRest(): void
    {
        $groupId = $this->invitationGroup();
        $sibling = $this->siblingInAnotherSection();
        $this->seedPostWithMemberScopedPoll($groupId);

        $body = $this->controller([$sibling, $this->memberId])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params(null, $groupId))
            ->getBody();

        $this->assertStringContainsString('<optgroup label="Dans ce groupe">', $body);
        $this->assertStringContainsString('<optgroup label="Hors de ce groupe">', $body);
        $this->assertSame(
            1,
            preg_match(
                '#<optgroup label="Dans ce groupe">.*?value="' . $this->memberId . '".*?'
                . '<optgroup label="Hors de ce groupe">.*?value="' . $sibling . '"#s',
                $body
            ),
            'each member has to sit under the heading that describes them'
        );
    }

    /**
     * And the answer for a child the group does not hold is really
     * recorded as that child's, not silently re-attributed to the one who
     * is in it.
     */
    public function testAParentAnswersForAChildTheInvitationGroupDoesNotHold(): void
    {
        $groupId = $this->invitationGroup();
        $sibling = $this->siblingInAnotherSection();
        $postId = $this->seedPostWithMemberScopedPoll($groupId);
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf([
            'option_id' => (string) $options[0]['id'],
            'voter_member_id' => (string) $sibling,
        ]);

        $response = $this->controller([$this->memberId, $sibling])
            ->vote($this->ajaxRequest(), $this->params($postId, $groupId));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$options[0]['id']], $this->ballotsOf($postId, $sibling));
    }

    /**
     * A section group is ONE section's conversation, so its poll is that
     * section's question: the animé from another section is not offered
     * at all, and there is no second heading to draw.
     */
    public function testASectionGroupsPollOffersOnlyItsOwnSection(): void
    {
        $secondInSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'SAME-SECTION', $this->sectionId, $this->currentYearId);
        $sibling = $this->siblingInAnotherSection();
        $this->seedPostWithMemberScopedPoll();

        $body = $this->controller([$sibling, $this->memberId, $secondInSection])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params())
            ->getBody();

        $this->assertStringContainsString('<option value="' . $this->memberId . '"', $body);
        $this->assertStringContainsString('<option value="' . $secondInSection . '"', $body);
        $this->assertStringNotContainsString('<option value="' . $sibling . '"', $body);
        $this->assertStringNotContainsString('<optgroup', $body);
    }

    /**
     * The form carries a request, never an authority: a hand-made vote
     * naming a child this section's group is not about is not recorded
     * for them. It falls back to the caller's own first allowed member —
     * the same thing a no-JavaScript submit with no picker sends — so the
     * ballot is always somebody this account may really answer for.
     */
    public function testASectionGroupRefusesToRecordAVoteForAChildOutsideIt(): void
    {
        $sibling = $this->siblingInAnotherSection();
        $postId = $this->seedPostWithMemberScopedPoll();
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf([
            'option_id' => (string) $options[0]['id'],
            'voter_member_id' => (string) $sibling,
        ]);

        $response = $this->controller([$this->memberId, $sibling])
            ->vote($this->ajaxRequest(), $this->params($postId));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->ballotsOf($postId, $sibling));
        $this->assertSame([$options[0]['id']], $this->ballotsOf($postId, $this->memberId));
    }

    /**
     * With everybody on the same side there is nothing to distinguish,
     * and a lone heading over the whole list would say nothing at all.
     */
    public function testTheVoterPickerDrawsNoHeadingsWhenEveryMemberIsInTheGroup(): void
    {
        $groupId = $this->invitationGroup();
        $second = GroupsTestHelper::createMember($this->pdo, 'ALSO-INVITED');
        (new GroupMemberRepository($this->pdo))->add($groupId, $second);
        $this->seedPostWithMemberScopedPoll($groupId);

        $body = $this->controller([$this->memberId, $second])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params(null, $groupId))
            ->getBody();

        $this->assertStringContainsString('<option value="' . $second . '"', $body);
        $this->assertStringNotContainsString('<optgroup', $body);
    }

    /**
     * A member-scoped poll renders what each of the viewer's own members
     * holds (issue #1896), and each option's state for the default voter:
     * "off" on the option the first member already picked, "on" on the
     * other — groups.js re-reads it when the dialog picks someone else.
     */
    public function testAMemberScopedPollNamesEachOptionsStateForTheDefaultVoter(): void
    {
        $groupId = $this->invitationGroup();
        $second = GroupsTestHelper::createMember($this->pdo, 'ALSO-INVITED');
        (new GroupMemberRepository($this->pdo))->add($groupId, $second);
        $postId = $this->seedPostWithMemberScopedPoll($groupId);
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf(['option_id' => (string) $options[0]['id'], 'voter_member_id' => (string) $this->memberId, 'state' => 'on']);
        $this->controller([$this->memberId, $second])->vote($this->request(), $this->params($postId, $groupId));

        $body = $this->controller([$this->memberId, $second])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params(null, $groupId))
            ->getBody();

        $this->assertStringContainsString(
            'data-own-by-member="' . htmlspecialchars((string) json_encode([$this->memberId => [$options[0]['id']]]), ENT_QUOTES) . '"',
            $body
        );
        preg_match_all('/name="state" value="(on|off)"\s+class="groups-poll-state-input"/', $body, $states);
        $this->assertSame(['off', 'on'], $states[1]);
    }

    /**
     * One member to answer as: no picker, no voter named — the option that
     * member already holds still asks to be taken back ("off"), so a
     * multiple-answer poll keeps its withdrawal (issue #1896).
     */
    public function testAMemberScopedPollWithASingleVoterNamesTheStateItHolds(): void
    {
        $groupId = $this->invitationGroup();
        $postId = $this->seedPostWithMemberScopedPoll($groupId);
        $options = $this->pollOptionsOf($postId);
        $this->withCsrf(['option_id' => (string) $options[0]['id'], 'state' => 'on']);
        $this->controller([$this->memberId])->vote($this->request(), $this->params($postId, $groupId));

        $body = $this->controller([$this->memberId])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params(null, $groupId))
            ->getBody();

        preg_match_all('/name="state" value="(on|off)"\s+class="groups-poll-state-input"/', $body, $states);
        $this->assertSame(['off', 'on'], $states[1]);
    }

    /**
     * A section group: the account's other child answered before moving to
     * another section, so its ballot is still the account's own — but the
     * one member this account may answer as here holds nothing, and each
     * option must still ask to be put on, never off (issue #1896).
     */
    public function testAMemberScopedPollAsksForTheSoleAllowedVotersOwnState(): void
    {
        $sibling = $this->siblingInAnotherSection();
        $postId = $this->seedPostWithMemberScopedPoll();
        $options = $this->pollOptionsOf($postId);
        $pollId = (new \Modules\Groups\Repository\PollRepository($this->pdo))->findByPostId($postId)['id'];
        $this->pdo->prepare(
            'INSERT INTO discussion_group_poll_ballots (poll_id, option_id, voter_key, voter_member_id, created_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$pollId, $options[0]['id'], 'm:' . $sibling, $sibling, '2026-01-01 10:00:00']);

        $body = $this->controller([$this->memberId, $sibling])
            ->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params())
            ->getBody();

        $this->assertStringNotContainsString('<option value="' . $sibling . '"', $body, 'the premise: no picker');
        preg_match_all('/name="state" value="(on|off)"\s+class="groups-poll-state-input"/', $body, $states);
        $this->assertSame(['on', 'on'], $states[1]);
        $this->assertStringContainsString('name="voter_member_id" value="' . $this->memberId . '"', $body);
    }

    /** @return int[] the option ids this member's ballots hold on the post's poll */
    private function ballotsOf(int $postId, int $memberId): array
    {
        $repo = new \Modules\Groups\Repository\PollRepository($this->pdo);
        $pollId = $repo->findByPostId($postId)['id'];

        return $repo->ownBallots([$pollId], ['m:' . $memberId])[$pollId]['m:' . $memberId] ?? [];
    }

    /**
     * A group belonging to no section, holding the fixture's own member
     * so the account can read and write in it.
     */
    private function invitationGroup(): int
    {
        $groupId = $this->groupService->createInvitationGroup(
            "Camp d'unité",
            $this->currentYearId,
            $this->moderatorMemberId,
            self::OTHER_ACCOUNT
        );
        (new GroupMemberRepository($this->pdo))->add($groupId, $this->memberId);

        return $groupId;
    }

    private function siblingInAnotherSection(): int
    {
        return GroupsTestHelper::createMemberWithPeriod(
            $this->pdo,
            'SIBLING',
            GroupsTestHelper::createSection($this->pdo, 'ECL', 'Éclaireurs'),
            $this->currentYearId
        );
    }

    private function seedPostWithMemberScopedPoll(?int $groupId = null): int
    {
        $groupId ??= $this->groupId;
        $this->withCsrf([
            'body' => 'Sondage',
            'poll_question' => 'Quel enfant vient ?',
            'poll_options' => ['Samedi', 'Dimanche'],
            'poll_vote_scope' => \Modules\Groups\Service\PollService::SCOPE_MEMBER,
        ]);
        $this->controller([$this->memberId])->create($this->request(), $this->params(null, $groupId));

        return $this->postRepo->findPage($groupId, 10)[0]->id;
    }

    public function testAnOptionFromAnotherPostsPollIsRefused(): void
    {
        $postId = $this->seedPostWithPoll();
        $otherPostId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Autre', '2026-01-02 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        (new \Modules\Groups\Service\PollService(new \Modules\Groups\Repository\PollRepository($this->pdo)))
            ->attachTo($otherPostId, [
                'question' => 'Autre ?',
                'options' => ['Oui', 'Non'],
                'vote_scope' => \Modules\Groups\Service\PollService::SCOPE_ACCOUNT,
                'allow_multiple' => false,
            ]);
        $foreign = $this->pollOptionsOf($otherPostId)[0]['id'];
        $this->withCsrf(['option_id' => (string) $foreign]);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->vote($this->request(), $this->params($postId));

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * A post could carry an optional calendar event until issue #711
     * removed the feature. What is pinned here is the absence on the
     * write side: a `calendar_event_id` still arriving from a stale
     * cached page, a bookmarked form or a script must publish an
     * ordinary post and store nothing, rather than reach a column that
     * no longer exists.
     */
    public function testASubmittedCalendarEventIdIsIgnoredAndThePostStillPublishes(): void
    {
        $this->withCsrf(['body' => 'On en parle samedi', 'calendar_event_id' => '9']);
        $controller = $this->controller([$this->memberId]);

        $response = $controller->create($this->request(), $this->params());

        $this->assertSame(302, $response->getStatusCode());
        $posts = $this->postRepo->findPage($this->groupId, 10);
        $this->assertSame('On en parle samedi', $posts[0]->body);
        $this->assertStringNotContainsString(
            'bi-calendar-event',
            $controller->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params())->getBody()
        );
    }

    // --- the card's own layout ------------------------------------------

    /**
     * Photos above the text when a message carries both (issue #710).
     *
     * One assertion on one observable rather than two string offsets
     * compared: `preg_match_all` over the two markers gives the sequence
     * the reader actually sees, so a card that renders the text first,
     * one that renders either marker twice, and one that has stopped
     * rendering a marker at all each produce a different array — and none
     * of them can pass half-way.
     *
     * The order is pinned here rather than on the template file because
     * every context that shows a message renders this same partial: the
     * feed, a group's search results and the moderator's reports page all
     * include partials/post_card.html.twig, which is why issue #710's
     * « vérifier les autres endroits » is answered by one include.
     */
    public function testACardRendersThePhotosAboveTheText(): void
    {
        $photo = new DelegatedMedia(1, 'photo', 'done', 0, 'photo.jpg', '2026-01-01 10:00:00');
        $manager = $this->createStub(DelegatedAlbumManager::class);
        $manager->method('ensureAlbum')->willReturn(new DelegatedAlbum(1, 'Louveteaux', '2026-01-01'));
        $manager->method('addMedia')->willReturn($photo);
        $manager->method('listMedia')->willReturn([$photo]);

        $this->withMediaFiles(1);
        $this->withCsrf(['body' => 'La cordée de samedi']);
        $controller = $this->controller([$this->memberId], self::AUTHOR_ACCOUNT, 'identified', true, $manager);

        $controller->create($this->request(), $this->params());
        $body = $controller
            ->feed(new Request('GET', '/groups/' . $this->groupId . '/feed', [], [], [], []), $this->params())
            ->getBody();

        // `groups-media-grid-1`, not `groups-media-grid`: the grid's
        // class list holds both, and the shorter marker matches twice.
        preg_match_all('/groups-media-grid-\d|groups-post-body/', $body, $matches);

        $this->assertSame(
            ['groups-media-grid-1', 'groups-post-body'],
            $matches[0],
            'a message carrying both a photo and some text no longer renders the photo first — '
            . 'issue #710, which also fails this way if either block stopped rendering at all.'
        );
    }

    // --- mentions -------------------------------------------------------

    private function mentionSearchRequest(string $q): Request
    {
        return new Request('GET', '/groups/' . $this->groupId . '/mention-search', ['q' => $q], [], [], []);
    }

    public function testMentionSearchOffersTheGroupsOwnMembers(): void
    {
        $response = $this->controller([$this->memberId])->mentionSearch($this->mentionSearchRequest('Ak'), $this->params());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            [['id' => $this->memberId, 'label' => 'Akéla', 'mention' => 'Akéla']],
            json_decode($response->getBody(), true)
        );
    }

    /**
     * Unlike the invite box's member-search, this one is open to every
     * member of the group — it returns names they already see on the
     * members page — but it is still 404 for somebody outside it.
     */
    public function testMentionSearchIs404ForANonMember(): void
    {
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUTMENTION');

        $response = $this->controller([$outsider], self::OTHER_ACCOUNT)
            ->mentionSearch($this->mentionSearchRequest('Ak'), $this->params());

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testMentionSearchReturnsNothingForAnEmptyQuery(): void
    {
        $response = $this->controller([$this->memberId])->mentionSearch($this->mentionSearchRequest(''), $this->params());

        $this->assertSame([], json_decode($response->getBody(), true));
    }

    /**
     * The autocomplete is a typing aid, not the mechanism: the field
     * carries the endpoint, and picking a name only ever types plain
     * text into the body.
     */
    public function testTheComposerAndTheReplyBoxBothCarryTheMentionEndpoint(): void
    {
        GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);

        $body = $this->controller([$this->memberId])
            ->feed(new Request('GET', '/groups/' . $this->groupId . '/feed', [], [], [], []), $this->params())
            ->getBody();

        $this->assertStringContainsString('data-mention-url="/groups/' . $this->groupId . '/mention-search"', $body);
    }

    // --- seen by --------------------------------------------------------

    private function markGroupRead(int $memberId, string $at): void
    {
        (new \Modules\Groups\Repository\GroupReadRepository($this->pdo))->markRead($this->groupId, $memberId, $at);
    }

    private function seenByRequest(int $postId): Request
    {
        return new Request('GET', '/groups/' . $this->groupId . '/posts/' . $postId . '/seen-by', [], [], [], []);
    }

    public function testTheAuthorSeesWhoOpenedTheGroupAfterTheirPost(): void
    {
        $postId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        $this->markGroupRead($this->otherMemberId, '2026-01-10 11:00:00');

        $response = $this->controller([$this->memberId])->seenBy($this->seenByRequest($postId), $this->params($postId));

        $this->assertSame(200, $response->getStatusCode());
        // The endpoint answers JSON ({html: …}), so the accented name is
        // \u-escaped in the raw body — decode before asserting on it.
        // The account, then its memberships — the shape every name in this
        // module now takes (Service\MemberIdentityService).
        $this->assertStringContainsString('Luc Bernard (Baloo)', json_decode($response->getBody(), true)['html']);
    }

    /**
     * Somebody who opened the group BEFORE the message was published has
     * not seen it — the whole point of comparing against created_at.
     */
    public function testAVisitOlderThanThePostDoesNotCount(): void
    {
        $postId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        $this->markGroupRead($this->otherMemberId, '2026-01-09 09:00:00');

        $html = json_decode(
            $this->controller([$this->memberId])->seenBy($this->seenByRequest($postId), $this->params($postId))->getBody(),
            true
        )['html'];

        $this->assertStringContainsString('Personne n\'a encore ouvert', $html);
    }

    /**
     * The author's own visit is not a read receipt for their own message.
     */
    public function testTheAuthorsOwnVisitNeverCountsTowardsTheirOwnPost(): void
    {
        $postId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        $this->markGroupRead($this->memberId, '2026-01-10 11:00:00');

        $html = json_decode(
            $this->controller([$this->memberId])->seenBy($this->seenByRequest($postId), $this->params($postId))->getBody(),
            true
        )['html'];

        $this->assertStringContainsString('Personne n\'a encore ouvert', $html);
    }

    /**
     * A read mark says where somebody has been in a conversation. Only
     * the person asking "did my own message reach anyone?" gets that
     * answer — a moderator included, since moderation is about what was
     * said and not about who was reading.
     */
    public function testAnotherMemberGets404OnSomebodyElsesSeenByList(): void
    {
        $postId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);

        $response = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)
            ->seenBy($this->seenByRequest($postId), $this->params($postId));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAModeratorGetsNoPrivilegedViewOfWhoRead(): void
    {
        $postId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);

        $response = $this->controller([$this->moderatorMemberId], self::OTHER_ACCOUNT)
            ->seenBy($this->seenByRequest($postId), $this->params($postId));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testSeenByIs404ForANonMember(): void
    {
        $postId = GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUTSEEN');

        $response = $this->controller([$outsider], self::OTHER_ACCOUNT)
            ->seenBy($this->seenByRequest($postId), $this->params($postId));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testSeenByIs404ForAPostFromAnotherGroup(): void
    {
        // The member reads both groups: the 404 can only come from the
        // post not belonging to the group in the URL.
        $year = $this->currentYearId;
        $eclaireurs = GroupsTestHelper::createSectionAlsoHolding(
            $this->pdo,
            'ECL',
            'Éclaireurs',
            $this->memberId,
            $year
        );
        $otherGroupId = $this->groupService->createSectionGroup('Autre', $eclaireurs, $year, $this->moderatorMemberId);
        $foreignPostId = GroupsTestHelper::createPostAt($this->pdo, $otherGroupId, 'Ailleurs', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);

        $response = $this->controller([$this->memberId])
            ->seenBy($this->seenByRequest($foreignPostId), $this->params($foreignPostId));

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * The count on the card, not the dialog behind it: rendered for the
     * author only, and only in the feed the author is looking at.
     */
    public function testTheFeedShowsTheSeenCountToTheAuthorAndToNobodyElse(): void
    {
        GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'Bonjour', '2026-01-10 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        $this->markGroupRead($this->otherMemberId, '2026-01-10 11:00:00');
        $feedRequest = new Request('GET', '/groups/' . $this->groupId . '/feed', [], [], [], []);

        $authorBody = $this->controller([$this->memberId])->feed($feedRequest, $this->params())->getBody();
        $otherBody = $this->controller([$this->otherMemberId], self::OTHER_ACCOUNT)->feed($feedRequest, $this->params())->getBody();

        $this->assertStringContainsString('Vu par 1 membre', $authorBody);
        $this->assertStringNotContainsString('Vu par', $otherBody);
    }

    // --- feed and cross-group isolation --------------------------------

    public function testFeedIs404ForANonMember(): void
    {
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT5');

        $response = $this->controller([$outsider])->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params());

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testFeedRendersTheNextPageForAMember(): void
    {
        for ($i = 0; $i < GroupFeedService::PAGE_SIZE + 2; $i++) {
            GroupsTestHelper::createPostAt($this->pdo, $this->groupId, 'post ' . $i, '2026-01-01 10:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . ':00', self::AUTHOR_ACCOUNT, $this->memberId);
        }

        $response = $this->controller([$this->memberId])->feed(new Request('GET', '/groups/1/feed', [], [], [], []), $this->params());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Charger plus', $response->getBody());
    }

    public function testAPostFromAnotherGroupIs404EvenForAMemberOfBoth(): void
    {
        // The group in the URL is what was authorised — a post id from
        // elsewhere must not be reachable through it.
        // The member reads both groups: the 404 can only come from the
        // post not belonging to the group in the URL.
        $year = $this->currentYearId;
        $eclaireurs = GroupsTestHelper::createSectionAlsoHolding(
            $this->pdo,
            'ECL',
            'Éclaireurs',
            $this->memberId,
            $year
        );
        $otherGroupId = $this->groupService->createSectionGroup('Autre', $eclaireurs, $year, $this->moderatorMemberId);
        $foreignPostId = GroupsTestHelper::createPostAt($this->pdo, $otherGroupId, 'Ailleurs', '2026-01-01 10:00:00', self::AUTHOR_ACCOUNT, $this->memberId);
        $this->withCsrf([]);

        $response = $this->controller([$this->memberId])->delete($this->request(), $this->params($foreignPostId));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertNotNull($this->postRepo->findById($foreignPostId));
    }
}
