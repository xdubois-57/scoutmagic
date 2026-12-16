<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\GettingStarted;

use Core\GettingStarted\GettingStartedCard;
use Core\GettingStarted\GettingStartedRepository;
use Core\GettingStarted\GettingStartedService;
use Core\GettingStarted\GettingStartedStep;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Member\TemporaryMemberProviderInterface;
use Core\Module\GettingStartedCalendarProvider;
use Core\Module\HookRegistry;
use Core\Notification\PushInvitationRepository;
use Core\Security\PasskeyInvitationRepository;
use Core\Security\WebAuthnCredentialRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Which lines of the « Bien démarrer dans votre unité » card an account
 * still needs (ARCHITECTURE.md §8.131, #1812), and when there is no card
 * at all.
 *
 * Every "no" here looks like a perfectly working home page, which is why
 * each one is pinned separately: a card that never shows and a card that
 * offers a refused proposal both pass every test that only renders it.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GettingStartedServiceTest extends TestCase
{
    private const EMAIL = 'parent@test.be';
    private const YEAR = 7;
    private const KEY = 'BFakeVapidPublicKey';

    private \PDO $pdo;
    private GettingStartedRepository $repository;
    private int $accountId;
    /** @var list<MemberProfile> */
    private array $linked = [];
    private ?int $temporaryMemberYearId = null;
    /** @var list<int> member_year ids whose current address is no longer the visitor's */
    private array $formerAddressOf = [];
    private ?string $calendarUrl = '/calendar#calendar-subscribe';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repository = new GettingStartedRepository($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([self::EMAIL, hash('sha256', self::EMAIL)]);
        $this->accountId = (int) $this->pdo->lastInsertId();
    }

    private function service(string $vapidPublicKey = self::KEY, bool $calendarModule = true): GettingStartedService
    {
        $members = $this->createStub(MemberService::class);
        $members->method('getLinkedMembers')->willReturnCallback(
            fn (string $email, int $year): array => $email === self::EMAIL && $year === self::YEAR ? $this->linked : []
        );
        $members->method('canAccess')->willReturnCallback(
            fn (string $email, int $memberYearId, string $role): bool => $email === self::EMAIL
                && $role === 'identified'
                && !in_array($memberYearId, $this->formerAddressOf, true)
        );

        $hooks = new HookRegistry();
        if ($calendarModule) {
            $calendarUrl = $this->calendarUrl;
            $hooks->register(GettingStartedCalendarProvider::class, new class ($calendarUrl) implements GettingStartedCalendarProvider {
                public function __construct(private readonly ?string $url)
                {
                }

                public function subscriptionPageUrl(): ?string
                {
                    return $this->url;
                }
            });
        }

        $temporaryMemberYearId = $this->temporaryMemberYearId;
        $temporary = new class ($temporaryMemberYearId) implements TemporaryMemberProviderInterface {
            public function __construct(private readonly ?int $memberYearId)
            {
            }

            public function resolveMemberYearId(string $email): ?int
            {
                return $this->memberYearId;
            }
        };

        return new GettingStartedService(
            $this->repository,
            new PushInvitationRepository($this->pdo),
            new PasskeyInvitationRepository($this->pdo),
            new WebAuthnCredentialRepository($this->pdo),
            $members,
            $vapidPublicKey,
            $hooks,
            $temporary
        );
    }

    private function card(bool $cookies = true, bool $profile = true, ?GettingStartedService $service = null): ?GettingStartedCard
    {
        return ($service ?? $this->service())->cardFor($this->accountId, self::EMAIL, self::YEAR, $cookies, $profile);
    }

    private function member(int $memberYearId, string $firstName): MemberProfile
    {
        return new MemberProfile(
            $memberYearId,
            $memberYearId + 100,
            'D' . $memberYearId,
            $firstName,
            'Dupont',
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            false,
            false,
            [],
            [],
            '2026-2027'
        );
    }

    public function testASignedInAccountGetsTheCard(): void
    {
        $this->assertInstanceOf(GettingStartedCard::class, $this->card());
    }

    public function testTheCardWaitsForTheCookieBanner(): void
    {
        $this->assertNull($this->card(cookies: false));
    }

    public function testTheCardWaitsForACompleteProfile(): void
    {
        $this->assertNull($this->card(profile: false));
    }

    public function testNePlusAfficherRemovesTheCardForGood(): void
    {
        $this->repository->hide($this->accountId);

        $this->assertNull($this->card());
    }

    public function testAnAccountWithNoKeyAndNoRefusalIsOfferedOne(): void
    {
        $this->assertTrue($this->card()?->passkey);
    }

    public function testAnAccountThatHasAKeyIsNotOfferedOne(): void
    {
        $this->pdo->prepare(
            "INSERT INTO webauthn_credentials (user_account_id, credential_id, public_key, sign_count, device_label)
             VALUES (?, 'cred', 'pk', 0, 'Téléphone')"
        )->execute([$this->accountId]);

        $this->assertFalse($this->card()?->passkey);
    }

    public function testTheWelcomeDialogsPlusTardSettlesTheKeyStepHereToo(): void
    {
        (new PasskeyInvitationRepository($this->pdo))->dismiss($this->accountId);

        $this->assertFalse($this->card()?->passkey);
    }

    public function testNotificationsAreOfferedWhenTheSiteHasAKeyPairAndNothingWasRefused(): void
    {
        $card = $this->card();

        $this->assertTrue($card?->push);
        $this->assertSame(self::KEY, $card?->vapidPublicKey);
    }

    public function testTheWelcomeDialogsPlusTardSettlesTheNotificationsStepHereToo(): void
    {
        (new PushInvitationRepository($this->pdo))->dismiss($this->accountId);

        $this->assertFalse($this->card()?->push);
    }

    public function testNotificationsAreNotOfferedWithoutAKeyPair(): void
    {
        $this->assertFalse($this->card(service: $this->service(vapidPublicKey: ''))?->push);
    }

    public function testTheCalendarLineComesFromTheModule(): void
    {
        $this->assertSame('/calendar#calendar-subscribe', $this->card()?->calendarUrl);
    }

    public function testNoCalendarModuleNoCalendarLine(): void
    {
        $this->assertNull($this->card(service: $this->service(calendarModule: false))?->calendarUrl);
    }

    public function testTheModuleMayHaveNoSubscriptionForThisVisitor(): void
    {
        $this->calendarUrl = null;

        $this->assertNull($this->card()?->calendarUrl);
    }

    /**
     * #1867: the module's presumption — an agenda fetching the account's
     * link — is derived on every read, never written as a settled step, so
     * « Revoir les astuces » cannot bring the line back while it holds.
     */
    public function testAPresumedSubscriptionSurvivesRevoirLesAstuces(): void
    {
        $this->calendarUrl = null;
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $this->repository->reset($this->accountId);

        $this->assertNull($this->card()?->calendarUrl);
        $this->assertSame([], $this->repository->settledSteps($this->accountId));
    }

    public function testAPresumedSubscriptionAsTheLastAccountLineLeavesNoCardToShow(): void
    {
        $this->calendarUrl = null;

        $this->assertFalse($this->card()?->hasAccountSteps());
    }

    public function testASettledCalendarLineIsGone(): void
    {
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $this->assertNull($this->card()?->calendarUrl);
    }

    public function testAnAccountLinkedToNoMemberHasNoFamilyLine(): void
    {
        $this->assertSame([], $this->card()?->familyMembers);
    }

    public function testEveryLinkedMemberIsOfferedByFirstName(): void
    {
        $this->linked = [$this->member(11, 'Léa'), $this->member(12, 'Tom')];

        $this->assertSame(
            [['member_year_id' => 11, 'first_name' => 'Léa'], ['member_year_id' => 12, 'first_name' => 'Tom']],
            $this->card()?->familyMembers
        );
    }

    public function testTheVisitorsOwnTemporaryMemberIsLeftOut(): void
    {
        $this->linked = [$this->member(11, 'Léa'), $this->member(30, 'Provisoire')];
        $this->temporaryMemberYearId = 30;

        $this->assertSame([['member_year_id' => 11, 'first_name' => 'Léa']], $this->card()?->familyMembers);
    }

    public function testAMemberLinkedOnlyThroughAFormerAddressIsLeftOut(): void
    {
        // The member page renders its « Adresses email » card on the same
        // test (`is_self`): a link to a page without it would lead nowhere.
        $this->linked = [$this->member(11, 'Léa'), $this->member(12, 'Tom')];
        $this->formerAddressOf = [12];

        $this->assertSame([['member_year_id' => 11, 'first_name' => 'Léa']], $this->card()?->familyMembers);
    }

    public function testASettledFamilyLineIsGone(): void
    {
        $this->linked = [$this->member(11, 'Léa')];
        $this->repository->settle($this->accountId, GettingStartedStep::FamilyEmail);

        $this->assertSame([], $this->card()?->familyMembers);
    }

    public function testOneSettledStepLeavesTheOtherOne(): void
    {
        $this->linked = [$this->member(11, 'Léa')];
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $card = $this->card();
        $this->assertNull($card?->calendarUrl);
        $this->assertCount(1, $card?->familyMembers ?? []);
    }

    public function testTheCardShipsHiddenWhenOnlyDeviceLinesAreLeft(): void
    {
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $this->assertFalse($this->card()?->hasAccountSteps());
    }

    public function testAnAccountLineMakesTheCardShowWithoutWaitingForTheDevice(): void
    {
        $this->assertTrue($this->card()?->hasAccountSteps());
    }

    public function testWithNoSessionThereIsNoCard(): void
    {
        $_SESSION = [];

        $this->assertNull($this->service()->cardForCurrentUser());
    }
}
