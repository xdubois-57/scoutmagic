<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Mail\NoticeImage;
use Modules\Finance\Api\SepaQrCodeInterface;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Service\IbanNormalizer;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\ReceivableCampaigns;
use Modules\Finance\Service\ReceivableQrTokenService;
use Twig\Environment;

/**
 * The PNG of one receivable's QR, served to a mail client.
 *
 * **`role_min: public`, and the token is the whole authorization.** A
 * mail client has no session: an image in an e-mail is fetched by a
 * program that has never logged in and never will. The token is an HMAC
 * of the receivable's id under the installation's own key
 * (Service\ReceivableQrTokenService) and is compared in constant time —
 * unguessable, derived rather than stored, and identical every time,
 * which is what makes the archived copy of a sent mail render exactly
 * what went out.
 *
 * What a valid link exposes is one receivable's amount and communication
 * — which is what the mail says in text right underneath. It exposes
 * nothing else: no name, no account holder beyond the beneficiary the
 * payer has to type anyway, and no other receivable.
 *
 * The image is generated on the fly and never persisted: a QR is entirely
 * determined by beneficiary, IBAN, amount and communication, exactly like
 * a photo's thumbnail. It encodes what is STILL DUE, so a reminder sent
 * after a partial payment asks for the balance and not for the whole
 * amount again.
 *
 * **A closed campaign's receivable has no code** (issue #1436): closing
 * stops the campaign asking, and this image is the same one the member
 * page shows, so the two can only agree if both read
 * Service\ReceivableCampaigns. A mail already sent keeps the IBAN, amount
 * and communication in text under the image, so a family who still wants
 * to pay can; reopening the campaign brings the code back.
 */
class ReceivableQrController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private ExpectedReceivableRepository $receivables,
        private AccountRepository $accounts,
        private ReceivableAllocationService $allocations,
        private ReceivableQrTokenService $tokens,
        private ReceivableCampaigns $receivableCampaigns,
        private ?SepaQrCodeInterface $sepaQrCode = null
    ) {
    }

    /**
     * GET /finance/qr/{id}/{token}
     *
     * The image saved mail-merge drafts and reminders already sent point
     * at. It stays an image — a draft's `<img src>` cannot follow a page —
     * and once nothing is owed it says so in words rather than failing
     * (issue #1765): a parent who paid between the sending and the reading
     * sees « Paiement reçu — merci », not a broken square.
     *
     * @param array<string, string> $params
     */
    public function png(Request $request, array $params): Response
    {
        $state = $this->resolve($params);
        if ($state === null) {
            return new Response('Not Found', 404);
        }

        if ($state['closed']) {
            return self::notice(['Paiement clôturé', 'Plus aucun virement n\'est demandé.']);
        }
        if ($state['remaining'] <= 0) {
            // Serving a QR for 0 € would produce a payment request a bank
            // refuses, which reads as a broken site rather than as a
            // settled receivable.
            return self::notice(['Paiement reçu', 'Merci !']);
        }
        if ($state['png'] === null) {
            return new Response('Not Found', 404);
        }

        return (new Response($state['png']))
            ->setHeader('Content-Type', 'image/png')
            ->setHeader('Content-Length', (string) strlen($state['png']))
            // Never a shared cache: the image is one family's payment
            // request, and it changes the moment they pay part of it.
            ->setHeader('Cache-Control', 'private, max-age=300');
    }

    /**
     * GET /finance/paiement/{id}/{token}
     *
     * **The page a payment e-mail links to** (issue #1765): no payment QR
     * travels inside an e-mail any more — it is the strongest « quishing »
     * signal a filter knows, and it cannot be scanned on the phone the
     * e-mail is read on anyway. The e-mail says what the payment is for
     * and gives the transfer details in text; this page adds the QR, two
     * copy buttons and the live state.
     *
     * Same token, same rules as the image: what is still due at the moment
     * of opening, « Paiement reçu — merci » once settled, nothing for a
     * closed campaign. It shows nothing the e-mail does not already say:
     * no name, no other receivable. `noindex` and never a shared cache.
     *
     * @param array<string, string> $params
     */
    public function page(Request $request, array $params): Response
    {
        $state = $this->resolve($params);
        if ($state === null) {
            return $this->notFound();
        }

        return $this->render('@finance/payment_page.html.twig', [
            'closed' => $state['closed'],
            'remaining_cents' => $state['remaining'],
            // Only what is still due, as the e-mail says it: what was
            // already paid and the original total are payment history the
            // reminder never states, and this page answers a token already
            // mailed out (review of PR #1791). The shared partial prints
            // nothing more when received_cents is 0.
            'received_cents' => 0,
            'due_cents' => $state['remaining'],
            'qr_data_uri' => $state['png'] !== null ? 'data:image/png;base64,' . base64_encode($state['png']) : null,
            'beneficiary' => $state['beneficiary'],
            // Grouped for READING only — IbanNormalizer::format() must
            // never travel further (ARCHITECTURE.md §8.72).
            'iban_display' => IbanNormalizer::format($state['iban']),
            'communication' => $state['communication'],
        ])
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Everything both answers read, or null when the link is not one the
     * site issued for a receivable that exists — the same answer either
     * way, so a wrong token does not tell a prober which ids are real.
     *
     * @param array<string, string> $params
     * @return array{
     *     closed: bool, remaining: int, received: int, due: int, png: ?string,
     *     beneficiary: string, iban: string, communication: string
     * }|null
     */
    private function resolve(array $params): ?array
    {
        $receivableId = (int) ($params['id'] ?? 0);
        if (!$this->tokens->isValid($receivableId, (string) ($params['token'] ?? ''))) {
            return null;
        }

        $receivable = $this->receivables->findById($receivableId);
        if ($receivable === null) {
            return null;
        }

        // No account or no IBAN: not a link this site can honour, and the
        // same opaque 404 as a wrong token. The no-IBAN text of the shared
        // payment_details partial is a treasurer's remedy, never a page
        // for an anonymous parent.
        $account = $this->accounts->findById($receivable->accountId);
        if ($account === null || $account->iban === null || $account->iban === '') {
            return null;
        }
        $iban = IbanNormalizer::normalize($account->iban);
        $beneficiary = $account->holderName ?? $account->name;

        // From the family's side, a closed campaign is a demand that is no
        // longer made (issue #1436): no code, no amount — and, as in
        // FamilyPaymentService, filtered out BEFORE the refresh, so an
        // anonymous visit to a closed receivable writes nothing.
        if ($this->receivableCampaigns->withoutClosedCampaigns([$receivable]) === []) {
            return [
                'closed' => true,
                'remaining' => 0,
                'received' => 0,
                'due' => 0,
                'png' => null,
                'beneficiary' => $beneficiary,
                'iban' => $iban,
                'communication' => $receivable->communication,
            ];
        }

        // refreshAndSettle() rather than a plain read: the amount asked
        // for is the one thing here that must never be stale. A parent
        // who paid half yesterday and opens the mail today would
        // otherwise be shown the full amount again, and pay it.
        $settlement = $this->allocations->refreshAndSettle([$receivable])[$receivable->id];
        $remaining = $settlement->amountRemainingCents();

        $png = null;
        if ($remaining > 0 && $this->sepaQrCode !== null) {
            $png = $this->sepaQrCode->generatePng($beneficiary, $iban, null, $remaining, $receivable->communication);
        }

        return [
            'closed' => false,
            'remaining' => $remaining,
            'received' => $settlement->amountAllocatedCents,
            'due' => $settlement->amountDueCents,
            'png' => $png,
            'beneficiary' => $beneficiary,
            'iban' => $iban,
            'communication' => $receivable->communication,
        ];
    }

    /**
     * A picture that says the request is over, in place of the QR an
     * e-mail already sent points at. Never cached: should the receivable
     * be reopened, the code has to come back.
     *
     * @param list<string> $lines
     */
    private static function notice(array $lines): Response
    {
        $png = NoticeImage::png($lines);

        return (new Response($png))
            ->setHeader('Content-Type', 'image/png')
            ->setHeader('Content-Length', (string) strlen($png))
            ->setHeader('Cache-Control', 'no-store');
    }
}
