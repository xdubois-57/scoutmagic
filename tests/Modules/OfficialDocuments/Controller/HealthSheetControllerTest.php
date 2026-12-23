<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\OfficialDocuments\Controller;

use Core\Http\Request;
use Core\Journal\JournalService;
use Core\Member\MemberFunctionInfo;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Modules\OfficialDocuments\Controller\HealthSheetController;
use Modules\OfficialDocuments\Repository\HealthSheetRepository;
use Modules\OfficialDocuments\Security\OwnMemberOnly;
use Modules\OfficialDocuments\Pdf\TemplateLibrary;
use Modules\OfficialDocuments\Service\HealthSheetPdfService;
use Modules\OfficialDocuments\Service\HealthSheetService;
use Modules\OfficialDocuments\Value\HealthSheet;
use PHPUnit\Framework\TestCase;
use Twig\Environment;

/**
 * The boundary the router cannot see, on the four routes carrying a
 * child's health data.
 *
 * `role_min: identified` only says somebody is signed in;
 * `OfficialDocumentsRbacTest` proves that floor. What is left — and what
 * this file is for — is that an identified account which is NOT this
 * member's is refused, on every one of the four, including the one that
 * destroys data and the one that hands back a printable document.
 */
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class HealthSheetControllerTest extends TestCase
{
    /** What a parent reads when the site has lost its official form. */
    private const FORM_MISSING = 'Le formulaire officiel est introuvable sur ce site. Prévenez votre chef d\'unité.';

    private Environment&\PHPUnit\Framework\MockObject\Stub $twig;
    private MemberService&\PHPUnit\Framework\MockObject\MockObject $memberService;
    private HealthSheetRepository&\PHPUnit\Framework\MockObject\MockObject $repository;
    private HealthSheetController $controller;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        // A mock rather than a stub: what the screen is HANDED is the
        // assertion in `testTheOverflowWarningIsFrenchAndNeverAFieldName`.
        $this->twig = $this->createStub(Environment::class);
        $this->twig->method('render')->willReturn('<html></html>');

        $this->memberService = $this->createMock(MemberService::class);
        $this->repository = $this->createMock(HealthSheetRepository::class);

        $this->controller = new HealthSheetController(
            $this->twig,
            new OwnMemberOnly($this->memberService),
            new HealthSheetService($this->repository),
            // The real renderer over the real template: the screen calls it
            // on every visit to know what will not fit, so a stub here
            // would hide a generation that throws on the page it is meant
            // to warn on.
            new HealthSheetPdfService(TemplateLibrary::shipped())
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function signIn(string $email = 'parent@example.be'): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        AuthSession::login(1, $email, 'identified');

        return $token;
    }

    private static function profile(): MemberProfile
    {
        return new MemberProfile(
            memberYearId: 7,
            memberId: 42,
            deskId: 'D42',
            firstName: 'Loup',
            lastName: 'Dubois',
            totem: null,
            quali: null,
            gender: null,
            birthDate: null,
            phone: null,
            mobile: null,
            email: null,
            patrol: null,
            formationLevel: null,
            federationMailConsent: false,
            unitMailConsent: false,
            addresses: [],
            functions: [new MemberFunctionInfo('Animé', 'identified', 'Louveteaux', 'Meute', 'MEU', true, null, null)],
            scoutYearLabel: '2026-2027'
        );
    }

    // --- the boundary ---

    /**
     * The case `role_min` cannot express, on all three routes: an
     * identified account that is simply not this child's. Nothing is shown,
     * nothing is saved, and — the one that would be worst — nothing is
     * deleted.
     */
    public function testAnIdentifiedAccountThatIsNotThisMembersIsRefusedEverywhere(): void
    {
        $token = $this->signIn('quelquun@example.be');
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(false);
        $this->memberService->expects($this->never())->method('getMemberProfile');
        $this->repository->expects($this->never())->method('save');
        $this->repository->expects($this->never())->method('delete');

        $shown = $this->controller->show(
            new Request('GET', '/members/7/fiche-sante', [], [], [], []),
            ['id' => '7']
        );
        $saved = $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );
        $cleared = $this->controller->clear(
            new Request('POST', '/members/7/fiche-sante/effacer', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );
        $downloaded = $this->controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame(403, $shown->getStatusCode());
        $this->assertSame(403, $saved->getStatusCode());
        $this->assertSame(403, $cleared->getStatusCode());
        $this->assertSame(403, $downloaded->getStatusCode());
    }

    /**
     * The question is the strict one — "is this address one of this
     * member's own" — and it carries no role at all. A chief signed in as
     * a chief, an admin acting as a temporary member (§8.42), anybody: all
     * are asked the same thing, and `canAccess()`, whose chief/admin branch
     * and temporary-member rule would each let somebody else's child
     * through, is never consulted (issue #1932).
     */
    public function testTheAccessQuestionIsTheStrictOwnAddressOneWhateverTheCallersRole(): void
    {
        $this->signIn();
        AuthSession::setRole('admin');

        $this->memberService->expects($this->once())
            ->method('isOwnAddressOfMemberYear')
            ->with('parent@example.be', 7)
            ->willReturn(false);
        $this->memberService->expects($this->never())->method('canAccess');

        $response = $this->controller->show(
            new Request('GET', '/members/7/fiche-sante', [], [], [], []),
            ['id' => '7']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testTheMembersOwnHouseholdReachesTheScreen(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());

        $response = $this->controller->show(
            new Request('GET', '/members/7/fiche-sante', [], [], [], []),
            ['id' => '7']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    // --- the CSRF wall, on both writing routes ---

    public function testAPostWithoutAValidTokenSavesNothing(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->expects($this->never())->method('save');

        $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], ['_csrf_token' => 'mauvais'], [], []),
            ['id' => '7']
        );
    }

    public function testAPostWithoutAValidTokenDeletesNothing(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->expects($this->never())->method('delete');

        $this->controller->clear(
            new Request('POST', '/members/7/fiche-sante/effacer', [], ['_csrf_token' => 'mauvais'], [], []),
            ['id' => '7']
        );
    }

    // --- saving ---

    /**
     * The sheet is stored against the member's PERSISTENT id, not the
     * member-year the URL carries. Getting this backwards would file a
     * child's health data under a number that changes every September —
     * and would look perfectly fine for one season.
     */
    public function testTheSheetIsStoredAgainstThePersistentMemberId(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());

        $this->repository->expects($this->once())
            ->method('save')
            ->with(
                42, // memberId, not memberYearId (7)
                $this->callback(static fn(HealthSheet $s): bool => $s->allergies === 'Arachides'),
                $this->anything(),
                true,
                $this->anything()
            );

        $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], [
                '_csrf_token' => $token,
                'allergies' => 'Arachides',
                'consent' => '1',
            ], [], []),
            ['id' => '7']
        );
    }

    /**
     * An empty form saves an empty sheet rather than being refused: every
     * field is optional, and a family clearing one field at a time must be
     * able to end up with nothing.
     */
    public function testAnEmptyFormIsSavedRatherThanRefused(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());

        // A sheet that exists is replaced without the box: the consent was
        // given when it was created (issue #1671).
        $this->repository->expects($this->never())->method('save');
        $this->repository->expects($this->once())
            ->method('replace')
            ->with(42, $this->callback(static fn(HealthSheet $s): bool => $s->isEmpty()), $this->anything())
            ->willReturn(true);

        $response = $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    // --- clearing ---

    public function testClearingRemovesTheSheetAndComesBackToTheScreen(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());

        $this->repository->expects($this->once())->method('delete')->with(42)->willReturn(true);

        $response = $this->controller->clear(
            new Request('POST', '/members/7/fiche-sante/effacer', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/members/7/fiche-sante', $response->getHeaders()['Location'] ?? null);
    }

    /**
     * Clearing a sheet that was not there answers exactly as clearing one
     * that was. « Il n'y avait rien à effacer » would be the site telling
     * whoever is at the keyboard something about this child's record.
     */
    public function testClearingSaysTheSameThingWhetherThereWasASheetOrNot(): void
    {
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());

        $token = $this->signIn();
        $this->repository->method('delete')->willReturn(false);
        $onNothing = $this->controller->clear(
            new Request('POST', '/members/7/fiche-sante/effacer', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame(302, $onNothing->getStatusCode());
        $this->assertSame('/members/7/fiche-sante', $onNothing->getHeaders()['Location'] ?? null);
    }

    // --- the document ---

    /**
     * The whole point of the iteration: a parent gets the federation's form
     * back, as an attachment, with nothing cacheable about it.
     */
    public function testTheMembersOwnHouseholdGetsTheDocument(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::fromArray(['allergies' => 'Arachides']));

        $response = $this->controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $headers = $response->getHeaders();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $headers['Content-Type'] ?? null);
        $this->assertStringContainsString('attachment;', (string) ($headers['Content-Disposition'] ?? ''));
        $this->assertStringStartsWith('%PDF-', $response->getBody());
        // A document carrying a child's health data has no business in a
        // shared cache, a proxy, or the back button.
        $this->assertSame('private, no-store', $headers['Cache-Control'] ?? null);
    }

    /**
     * A POST and not a GET, which the CSRF wall enforces here as it does on
     * the two writing routes: a bare request must not hand the document
     * out.
     */
    public function testAPostWithoutAValidTokenProducesNoDocument(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());

        $response = $this->controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => 'mauvais'], [], []),
            ['id' => '7']
        );

        $this->assertNotSame('application/pdf', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertStringNotContainsString('%PDF-', $response->getBody());
    }

    /**
     * Printing IS using the sheet, so the retention clock restarts against
     * the PERSISTENT member id — the same date IT-05's purge will read. A
     * family that downloads their form every September has not abandoned
     * it, and a purge that deleted it would be deleting data still in use.
     */
    public function testDownloadingPostponesTheRetentionClock(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::empty());

        $this->repository->expects($this->once())->method('touch')->with(42, $this->anything());

        $this->controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );
    }

    /**
     * Issue #2021: each opening and each PDF leaves a line naming the member
     * and the account, and nothing of what the sheet says.
     */
    public function testOpeningAndPrintingTheSheetAreJournaledWithoutItsContent(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::fromArray(['allergies' => 'Arachides']));
        $lines = [];
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(
            function (
                string $category,
                string $event,
                string $level,
                string $text,
                array $context,
                ?int $account
            ) use (&$lines): void {
                $lines[] = [$category, $event, $level, $context, $account];
            }
        );
        $controller = new HealthSheetController(
            $this->twig,
            new OwnMemberOnly($this->memberService),
            new HealthSheetService($this->repository, $journal),
            new HealthSheetPdfService(TemplateLibrary::shipped())
        );

        $controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);
        $controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame([
            ['official_documents', 'health_sheet_opened', 'security', ['member_id' => 42], 1],
            ['official_documents', 'health_sheet_printed', 'security', ['member_id' => 42], 1],
        ], $lines);
    }

    /**
     * And nothing is SAVED by a download. The document is drawn from what
     * is on file, so a generation that wrote the sheet back would be a
     * write on a read path — and the one path a family never expects to
     * change anything.
     */
    public function testDownloadingSavesNothing(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::empty());

        $this->repository->expects($this->never())->method('save');
        $this->repository->expects($this->never())->method('delete');

        $this->controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );
    }

    /**
     * A member with no sheet at all still gets the blank form with their
     * identity on it: every field is optional, and « rien à imprimer »
     * would be a refusal the module's own design says cannot happen.
     */
    public function testAMemberWithNoSheetStillGetsTheBlankForm(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(null);

        $response = $this->controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF-', $response->getBody());
    }

    /**
     * **Nothing internal reaches a parent.** The overflow warning names the
     * boxes to shorten, and it names them in French: the template is handed
     * finished sentences, never the field names the layout works in.
     *
     * A bullet reading literally `contact1_note` is what this catches, and
     * it is the shape the page had before — `CLAUDE.md`: « an English UI
     * label is a bug, never a detail ».
     */
    public function testTheOverflowWarningIsFrenchAndNeverAFieldName(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::fromArray([
            'contact1_note' => 'Joignable uniquement en journée, de préférence après quatorze heures, '
                . 'sinon appeler le grand-père qui habite à côté',
        ]));

        $context = null;
        $this->twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use (&$context): string {
                $context = $given;

                return '<html></html>';
            }
        );

        $this->controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);

        $this->assertIsArray($context);
        $this->assertSame(
            [HealthSheet::LABELS['contact1_note']],
            $context['overflowing'],
            'the page must name the box to shorten in the words the parent has in front of them'
        );
    }

    /**
     * A site whose official form went missing: the screen still opens, and
     * says why no document can be drawn, in the sentence written for a
     * parent.
     */
    public function testTheScreenSaysSoWhenTheOfficialFormIsMissing(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::empty());
        [$controller, $context] = $this->controllerWithoutTheForm();

        $response = $controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::FORM_MISSING, $context->given['document_error'] ?? null);
        $this->assertSame([], $context->given['overflowing'] ?? null);
    }

    /**
     * And the download comes back to that screen with the same sentence:
     * no document, and no retention clock restarted for a print that never
     * happened.
     */
    public function testADownloadWithoutTheOfficialFormComesBackToTheScreen(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::empty());
        $this->repository->expects($this->never())->method('touch');
        [$controller, $context] = $this->controllerWithoutTheForm();

        $response = $controller->download(
            new Request('POST', '/members/7/fiche-sante/pdf', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertNotSame('application/pdf', $response->getHeaders()['Content-Type'] ?? null);
        $this->assertStringNotContainsString('%PDF-', $response->getBody());
        $this->assertSame(self::FORM_MISSING, $context->given['document_error'] ?? null);
    }

    /**
     * The real renderer over a template directory that holds nothing, and
     * a view that records what the screen was handed.
     *
     * @return array{HealthSheetController, \stdClass}
     */
    private function controllerWithoutTheForm(): array
    {
        $context = new \stdClass();
        $context->given = null;
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use ($context): string {
                $context->given = $given;

                return '<html></html>';
            }
        );

        return [
            new HealthSheetController(
                $twig,
                new OwnMemberOnly($this->memberService),
                new HealthSheetService($this->repository),
                new HealthSheetPdfService(new TemplateLibrary('/nowhere/at/all'))
            ),
            $context,
        ];
    }

    /**
     * And a sheet that fits says nothing at all: a warning on every visit
     * is a warning nobody reads.
     */
    public function testAShortAnswerRaisesNoWarning(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(HealthSheet::fromArray([
            'contact1_note' => 'Après 17h',
        ]));

        $context = null;
        $this->twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use (&$context): string {
                $context = $given;

                return '<html></html>';
            }
        );

        $this->controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);

        $this->assertSame([], $context['overflowing']);
    }

    /**
     * Issue #1346: the screen is handed the identity as the document will
     * print it — from `HealthSheetFilling`, the PDF's own source — so the
     * recap and the paper cannot disagree.
     */
    public function testTheScreenIsHandedTheIdentityTheDocumentPrints(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $profile = self::profile();
        $this->memberService->method('getMemberProfile')->willReturn($profile);
        $this->repository->method('findForMember')->willReturn(HealthSheet::empty());

        $context = null;
        $this->twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use (&$context): string {
                $context = $given;

                return '<html></html>';
            }
        );

        $this->controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);

        $this->assertIsArray($context);
        $this->assertSame(
            \Modules\OfficialDocuments\Service\HealthSheetFilling::identity($profile, HealthSheet::empty()),
            $context['identity']
        );
        $this->assertSame('Dubois', $context['identity'][0]['value']);
    }

    /** What the form posts for the three choices is what gets saved, text kept behind a NON. */
    public function testTheThreeChoicesAreSavedWithTheirTexts(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->expects($this->once())->method('replace')->with(
            42,
            $this->callback(static fn(HealthSheet $s): bool => $s->allergic === 'no'
                && $s->allergies === 'Arachides'
                && $s->followsDiet === 'yes'
                && $s->takesTreatment === ''),
            $this->anything()
        )->willReturn(true);

        $this->controller->save(new Request('POST', '/members/7/fiche-sante', [], [
            '_csrf_token' => $token,
            'allergic' => 'no', 'allergies' => 'Arachides', 'follows_diet' => 'yes', 'diet' => 'Sans porc',
        ], [], []), ['id' => '7']);
    }

    // --- the consent to keep the sheet (GDPR art. 9.2.a, issue #1671) ---

    /**
     * No sheet yet and no box ticked: the repository is asked to replace a
     * row that is not there, finds none, and nothing is created. The family
     * gets the screen again — with the answers they typed, and the box
     * flagged — not a redirect that would throw a long sheet away over one
     * missing tick.
     */
    public function testAFirstSaveWithoutTheBoxIsRefusedAndWritesNothing(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('replace')->willReturn(false);
        $this->repository->method('exists')->willReturn(false);
        $this->repository->expects($this->never())->method('save');

        $context = null;
        $this->twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use (&$context): string {
                $context = $given;

                return '<html></html>';
            }
        );

        $response = $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], [
                '_csrf_token' => $token,
                'allergies' => 'Arachides',
            ], [], []),
            ['id' => '7']
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayNotHasKey('Location', $response->getHeaders(), 'no redirect: the form is shown again');
        $this->assertIsArray($context);
        $this->assertTrue($context['consent_missing']);
        $this->assertTrue($context['needs_consent']);
        $this->assertSame('Arachides', $context['sheet']['allergies'], 'what was typed is not lost');
    }

    /**
     * Another request created the sheet between the refused save and the
     * screen: the box stays, because it carries the reason for the 422.
     */
    public function testTheBoxStaysWhenARefusedSaveRacesASheetCreatedMeanwhile(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('replace')->willReturn(false);
        $this->repository->method('exists')->willReturn(true);

        $context = null;
        $this->twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use (&$context): string {
                $context = $given;

                return '<html></html>';
            }
        );

        $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], ['_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertTrue($context['needs_consent']);
        $this->assertTrue($context['consent_missing']);
    }

    /** Any other value than the box's own is not a consent: it is `1` or nothing. */
    public function testOnlyTheBoxItselfCountsAsTheConsent(): void
    {
        $token = $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('replace')->willReturn(false);
        $this->repository->expects($this->never())->method('save');

        foreach (['', '0', 'on', 'true'] as $value) {
            $response = $this->controller->save(
                new Request('POST', '/members/7/fiche-sante', [], [
                    '_csrf_token' => $token,
                    'consent' => $value,
                ], [], []),
                ['id' => '7']
            );

            $this->assertSame(422, $response->getStatusCode(), 'consent=' . $value);
        }
    }

    /** The consent goes with the account that saved, not with the member the sheet is about. */
    public function testTheConsentIsRecordedForTheAccountThatSaved(): void
    {
        $token = $this->signIn();
        $accountId = AuthSession::getUserAccountId();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->expects($this->once())
            ->method('save')
            ->with(42, $this->anything(), $this->anything(), true, $accountId)
            ->willReturn(true);

        $response = $this->controller->save(
            new Request('POST', '/members/7/fiche-sante', [], ['_csrf_token' => $token, 'consent' => '1'], [], []),
            ['id' => '7']
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    /** The box is asked for while there is no sheet, and only then. */
    public function testTheBoxIsAskedForOnlyWhileThereIsNoSheet(): void
    {
        $this->signIn();
        $this->memberService->method('isOwnAddressOfMemberYear')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn(self::profile());
        $this->repository->method('findForMember')->willReturn(null);
        $exists = false;
        $this->repository->method('exists')->willReturnCallback(static function () use (&$exists): bool {
            return $exists;
        });

        $context = null;
        $this->twig->method('render')->willReturnCallback(
            static function (string $template, array $given) use (&$context): string {
                $context = $given;

                return '<html></html>';
            }
        );

        $this->controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);
        $this->assertTrue($context['needs_consent']);
        $this->assertFalse($context['consent_missing'], 'a plain visit is not a refusal');

        $exists = true;
        $this->controller->show(new Request('GET', '/members/7/fiche-sante', [], [], [], []), ['id' => '7']);
        $this->assertFalse($context['needs_consent']);
    }
}
