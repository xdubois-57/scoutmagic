<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\MemberNotFoundException;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Modules\MassMail\Api\MassMailQueryInterface;
use Twig\Environment;

/**
 * The member page's "view as sent" detail page for one received email
 * (member page §4, ARCHITECTURE.md §8.22) — lives in this module rather
 * than core\Http\Controller\MemberController because the content itself
 * (subject/body) is entirely mass_mail's own data; core\Member\
 * MemberPageService only ever links to it (via the target id it
 * already returns from getRecentEmailsForMember()) and never renders it
 * directly. Only registered when mass_mail is enabled — the "Communications
 * récentes" list that links here is likewise hidden when it's disabled.
 */
class MemberEmailController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private MemberService $memberService,
        private MassMailQueryInterface $massMailQuery
    ) {
    }

    /**
     * GET /members/{id}/emails/{target_id} — `{id}` is a `member_years` id,
     * never a `members` one; `{target_id}` is the entry (one target of a
     * communication, issue #999). role_min: identified, additionally scoped
     * server-side (role_min alone is not the real boundary, same principle
     * as MemberController::show()) to the members linked to the account via
     * MemberService::canOpenFamilyPage(), whatever its role. On top of that,
     * findEmailDetailForMember() re-verifies server-side that the target
     * really belongs to this member, so a target id from one member's page
     * can never be reused to read another member's mail.
     *
     * The page says nothing of the other members the same communication was
     * meant for, nor how many they are (issue #2207), even when the account
     * is linked to them too: each has the entry on their own page.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $targetId = (int) $params['target_id'];
        $userEmail = AuthSession::getEmail() ?? '';

        // Same rule as the family page this entry hangs from (issue #2207):
        // the family alone. The staff read the communication from the
        // mass-mail module, not through a member's page.
        if (!$this->memberService->canOpenFamilyPage($userEmail, $memberYearId)) {
            return $this->forbidden(
                "Ce courrier n'est consultable que par la famille de la personne concernée.",
                $request
            );
        }

        try {
            $profile = $this->memberService->getMemberProfile($memberYearId);
        } catch (MemberNotFoundException $e) {
            // @catch-unreachable canOpenFamilyPage(), just above, answers true only after reading this
            // member_years row; getMemberProfile() reads the same row next, in this request, so only a
            // delete landing between the two reads ends here.
            return new Response('Member not found', 404);
        }

        $detail = $this->massMailQuery->findEmailDetailForMember($profile->memberId, $targetId);
        if ($detail === null) {
            return new Response('Not found', 404);
        }

        return $this->render('members/email_detail.html.twig', [
            'member' => $profile,
            'email' => $detail,
            // Real ancestor page: the member's own page this email was
            // listed on — a breadcrumb_trail, not a `parents` menu label
            // (design.md §7.3).
            'breadcrumb_trail' => [
                ['label' => $profile->getDisplayName(), 'url' => '/members/' . $profile->memberYearId],
            ],
        ]);
    }
}
