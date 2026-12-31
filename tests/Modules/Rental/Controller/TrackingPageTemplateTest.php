<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageDirection;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RenterNextStep;
use Modules\Rental\Booking\TrackingPage;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Document\RentalDocument;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\Rental\Mail\RenterMessage;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\ThreadSources;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Service\RentalSignedContractService;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * The renter's tracking page as the mockup of #1966 draws it
 * (docs/chantiers/maquettes/locations-parcours-exception.html, lot F):
 * « Vos échanges avec nous » and « Envoyer un message », and the four
 * cases of the mockup — copy received, final contract not received by
 * e-mail, replacement not received, cancelled.
 *
 * Rendered from the template alone, each state handed in as the
 * controller builds it, so every case is exact; the controller's own
 * tests drive the same page through the database.
 */
final class TrackingPageTemplateTest extends TestCase
{
    private const RENTER = 'claire.vandamme@example.be';
    private const TOKEN = 'jeton-de-test';
    private const MEMBER = 'xavier@25sv.be';

    protected function setUp(): void
    {
        // The unlucky draw, every time (issue #2233).
        $_SESSION['_csrf_token'] = str_repeat('4321', 16);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    // ── The thread (D4, D10) ─────────────────────────────────────────────

    public function testTheThreadShowsBothSidesInTheMockupsWords(): void
    {
        $page = $this->renderFlat(BookingStatus::CONTRACT_SENT, [
            'renter_thread' => BookingMailTimeline::forRenter(new ThreadSources(
                [$this->received(21, self::RENTER, '2026-12-09 10:00', "Bonjour, est-ce qu'on peut faire un feu ?")],
                [
                    $this->sent(10, 'rental.contract', 'Votre contrat de location', '2026-12-03 08:00'),
                    $this->sent(12, SentEmail::KIND_WRITTEN, 'Un message', '2026-12-10 08:00', 'Oui, dans le brasero.'),
                ],
                [],
                [new RenterMessage(3, 1, 'Nous serons 14. Merci !', new \DateTimeImmutable('2026-12-11 09:00'))],
                [self::RENTER],
                [],
                [12 => 'Xavier']
            )),
        ]);

        $this->assertStringContainsString('<h2 class="h5 mb-3">Vos échanges avec nous</h2>', $page);
        $this->assertMatchesRegularExpression('/>Votre contrat de location · <button[^>]*>Voir<\/button><\/span>.*?25 SV · e-mail automatique · <time[^>]*>03\/12\/2026<\/time>/', $page);
        $this->assertMatchesRegularExpression('/Vous · e-mail · <time[^>]*>09\/12\/2026/', $page);
        $this->assertMatchesRegularExpression('/Xavier, 25 SV · <time[^>]*>10\/12\/2026/', $page);
        $this->assertMatchesRegularExpression('/Vous · page de suivi · <time[^>]*>11\/12\/2026/', $page);
        // Oldest first, as a conversation reads.
        $this->assertLessThan(strpos($page, 'Nous serons 14'), (int) strpos($page, 'dans le brasero'));
        $this->assertSame(2, substr_count($page, 'data-thread-message="renter"'));
        $this->assertSame(2, substr_count($page, 'data-thread-message="unit"'));
        // The reader's own side on the right, what they received on the left (#1998).
        $this->assertSame(2, substr_count($page, 'class="rental-thread-msg is-ours" data-thread-message="renter"'));
        $this->assertSame(2, substr_count($page, 'class="rental-thread-msg is-theirs" data-thread-message="unit"'));
    }

    /**
     * D10, rendered: a message of the unit's box to somebody else, or a
     * stranger's message quoting the reference, never reaches the page —
     * nor does any address, the unit's or a member's.
     */
    public function testAMessageOfTheUnitsBoxToSomebodyElseNeverReachesThePage(): void
    {
        $page = $this->renderFlat(BookingStatus::CONFIRMED, [
            'renter_thread' => BookingMailTimeline::forRenter(new ThreadSources(
                [
                    $this->sentFromBox(23, [self::RENTER], '2026-12-10 09:00', 'Le brasero est prêt.', 'Xavier'),
                    $this->sentFromBox(24, ['paul@25sv.be'], '2026-12-10 10:00', 'Paul, vérifie le brasero.', 'Xavier'),
                    $this->sentFromBox(25, [self::RENTER], '2026-12-10 11:00', 'Signé par une adresse.', self::MEMBER),
                    $this->received(26, 'inconnu@ailleurs.be', '2026-12-10 12:00', 'Un inconnu écrit.'),
                ],
                renterAddresses: [self::RENTER]
            )),
        ]);

        $this->assertStringContainsString('Le brasero est prêt.', $page);
        $this->assertStringNotContainsString('vérifie le brasero', $page);
        $this->assertStringNotContainsString('Un inconnu', $page);
        $this->assertStringContainsString('Signé par une adresse.', $page);
        $this->assertStringNotContainsString('@25sv.be', $page);
        $this->assertStringNotContainsString(self::RENTER, $page);
        // A message of the box is signed by the unit alone, whatever name
        // the mail client put in its From header.
        $this->assertStringNotContainsString('Xavier, 25 SV', $page);
        $this->assertMatchesRegularExpression('/<div class="rental-thread-meta"> 25 SV · <time/', $page);
    }

    /**
     * #1998: what a manager chose to show says whose words it is — never
     * « Vous », no name, no address — and a failed e-mail says it failed.
     */
    public function testWhatAManagerSharesIsNeverSignedAsTheRenters(): void
    {
        $sources = static fn(array $decisions): ThreadSources => new ThreadSources(
            [
                self::received(26, 'inconnu@ailleurs.be', '2026-12-10 12:00', 'Le chemin est barré.'),
                self::sentFromBox(24, ['paul@25sv.be'], '2026-12-10 10:00', 'Paul, vérifie le brasero.', 'Xavier'),
            ],
            [self::sent(10, 'rental.contract', 'Votre contrat', '2026-12-03 08:00', status: SentEmail::STATUS_FAILED)],
            renterAddresses: [self::RENTER],
            visibilityDecisions: $decisions
        );
        $hidden = $this->renderFlat(BookingStatus::CONFIRMED, [
            'renter_thread' => BookingMailTimeline::forRenter($sources([])),
        ]);
        foreach (['Le chemin est barré', 'vérifie le brasero', 'Votre contrat'] as $words) {
            $this->assertStringNotContainsString($words, $hidden, 'not even in the hidden markup');
        }

        $page = $this->renderFlat(BookingStatus::CONFIRMED, [
            'renter_thread' => BookingMailTimeline::forRenter(
                $sources(['inbound:26' => true, 'inbound:24' => true, 'sent:10' => true])
            ),
        ]);

        $this->assertStringContainsString("E-mail d'une autre personne, partagé par 25 SV · <time", $page);
        $this->assertStringContainsString('25 SV · e-mail à une autre personne · <time', $page);
        $this->assertStringContainsString('cet e-mail ne vous est pas parvenu', $page);
        $this->assertStringNotContainsString('Vous ·', $page);
        $this->assertStringNotContainsString('is-ours', $page);
        $this->assertStringNotContainsString('inconnu@ailleurs.be', $page);
        $this->assertStringNotContainsString('paul@25sv.be', $page);
        $this->assertStringNotContainsString('/mes-locations', $page);
    }

    /** « Voir » opens the text, escaped; no internal id tells where it comes from. */
    public function testAnEmailOpensItsTextEscapedWithNoInternalId(): void
    {
        $page = $this->renderFlat(BookingStatus::CONFIRMED, [
            'renter_thread' => BookingMailTimeline::forRenter(new ThreadSources(
                [self::received(4321, self::RENTER, '2026-12-10 12:00', '<img src=x onerror=alert(1)>')],
                renterAddresses: [self::RENTER]
            )),
        ]);

        $this->assertStringContainsString('data-mail-message-open="renter-thread-body-1"', $page);
        $this->assertStringContainsString('id="renter-thread-body-1"', $page);
        $this->assertStringContainsString('id="mail-message-modal"', $page);
        $this->assertStringNotContainsString('<img src=x', $page);
        $this->assertStringNotContainsString('4321', $this->withoutCsrfToken($page));
    }

    /** What an e-mail reply quotes of the earlier exchange stays folded. */
    public function testTheQuotedHistoryOfAReplyIsFoldedByDefault(): void
    {
        $reply = "Merci, à samedi !\n\nLe 10/12/2026 à 08:00, 25 SV a écrit :\n> Oui, dans le brasero.";
        $page = $this->render(BookingStatus::CONFIRMED, [
            'renter_thread' => BookingMailTimeline::forRenter(new ThreadSources(
                [$this->received(21, self::RENTER, '2026-12-11 10:00', $reply)],
                renterAddresses: [self::RENTER]
            )),
        ]);

        $this->assertMatchesRegularExpression(
            '/<div class="rental-thread-text">Merci, à samedi !<\/div>\s*<details class="rental-thread-quote"'
            . ' data-thread-quote>\s*<summary>Le 10\/12\/2026 à 08:00, 25 SV a écrit : … /u',
            $page
        );
        $this->assertStringNotContainsString('<details class="rental-thread-quote" data-thread-quote open', $page);
    }

    public function testWhatTheRenterWroteIsEscaped(): void
    {
        $page = $this->render(BookingStatus::RECEIVED, [
            'renter_thread' => BookingMailTimeline::forRenter(new ThreadSources(
                renterMessages: [
                    new RenterMessage(
                        3,
                        1,
                        '<script>alert(1)</script><b>gras</b>',
                        new \DateTimeImmutable('2026-12-11')
                    ),
                ]
            )),
        ]);

        $this->assertStringNotContainsString('<script>alert(1)', $page);
        $this->assertStringNotContainsString('<b>gras</b>', $page);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;&lt;b&gt;gras&lt;/b&gt;', $page);
    }

    // ── « Envoyer un message » (D4, D5) ──────────────────────────────────

    public function testTheFormPostsTextAloneWithItsTokenAndCsrf(): void
    {
        $page = $this->render(BookingStatus::RECEIVED);

        $this->assertMatchesRegularExpression(
            '#<form method="post" action="/locations/suivi/1/' . self::TOKEN . '/message"'
            . '\s+data-renter-message-form data-thread-message-form\s+data-retry-message="[^"]+">\s*'
            . '<input type="hidden" name="_csrf_token"[^>]*>\s*<input type="hidden" name="message_key" value="a{32}">#',
            $page
        );
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="body"[^>]*maxlength="2000" required/', $page);
        $this->assertStringContainsString(
            '<label class="form-label" for="renter-message">Envoyer un message</label>',
            $page
        );
        $this->assertStringNotContainsString('type="file"', $this->section($page, 'id="echanges"'));
        // One form, and no other address than it and the navigation's.
        $this->assertSame(1, substr_count($page, '/' . self::TOKEN . '/message"'));
    }

    /** Available for as long as the link works, the booking final or not. */
    public function testTheFormStaysOnACancelledRefusedExpiredOrClosedBooking(): void
    {
        foreach ([BookingStatus::CANCELLED, BookingStatus::REFUSED, BookingStatus::EXPIRED, BookingStatus::CLOSED]
            as $status) {
            $this->assertStringContainsString('data-renter-message-form', $this->render($status), $status->value);
        }
    }

    /** D5: an e-mail reply is named only when it reaches the thread. */
    public function testTheFormSaysHowToAnswerAsTheEmailsDo(): void
    {
        $without = $this->flat($this->render(BookingStatus::RECEIVED, ['replies_reach_the_thread' => false]));
        $with = $this->flat($this->render(BookingStatus::RECEIVED, ['replies_reach_the_thread' => true]));

        $this->assertStringContainsString('2 000 caractères au plus. Répondez depuis cette page.', $without);
        $this->assertStringNotContainsString('répondre à nos e-mails', $without);
        $this->assertStringNotContainsString("répondez simplement à l'un des e-mails", $without);
        $this->assertStringContainsString('Pour toute question sur votre demande, écrivez-nous dans', $without);
        $this->assertStringContainsString('2 000 caractères au plus. Vous pouvez aussi répondre à nos e-mails.', $with);
    }

    /** Without the thread service the page keeps the e-mail as the way to ask. */
    public function testWithoutTheThreadThereIsNoFormAndTheEmailsStayTheWay(): void
    {
        $page = $this->flat($this->render(BookingStatus::RECEIVED, ['renter_messages_offered' => false]));

        $this->assertStringNotContainsString('Vos échanges avec nous', $page);
        $this->assertStringContainsString("répondez simplement à l'un des e-mails", $page);
    }

    /** D6: a thread full of messages leaves the next step exactly as it was. */
    public function testMessagesNeverChangeTheNextStep(): void
    {
        $step = new RenterNextStep("Rien à faire de votre côté pour l'instant : nous vérifions votre copie signée.");
        $thread = BookingMailTimeline::forRenter(new ThreadSources(
            renterMessages: [new RenterMessage(3, 1, 'Une question ?', new \DateTimeImmutable('2026-12-11'))]
        ));

        $quiet = $this->section(
            $this->render(BookingStatus::CONTRACT_SENT, ['next_step' => $step]),
            'data-renter-next-step'
        );
        $busy = $this->section(
            $this->render(BookingStatus::CONTRACT_SENT, ['next_step' => $step, 'renter_thread' => $thread]),
            'data-renter-next-step'
        );

        $this->assertSame($quiet, $busy);
    }

    // ── The mockup's cases ───────────────────────────────────────────────

    /** « Copie reçue »: no deadline, whatever `hold_until` still says. */
    public function testACopyReceivedAnnouncesNoDeadline(): void
    {
        $page = $this->flat($this->render(BookingStatus::CONTRACT_SENT, [
            'next_step' => new RenterNextStep(
                "Rien à faire de votre côté pour l'instant : nous vérifions votre copie signée."
            ),
            'contract' => $this->contract([
                'sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03'),
                'pending' => $this->document(6, DocumentType::SIGNED_COPY, null, '2026-12-16'),
            ]),
        ], holdUntil: '2027-02-15'));

        $this->assertStringContainsString(
            "Rien à faire de votre côté pour l'instant : nous vérifions votre copie signée.",
            $page
        );
        $this->assertStringContainsString(
            'Votre copie signée est bien reçue, le 16/12/2026. Nous la vérifions, puis vous renvoyons le contrat'
            . ' signé par les deux parties.',
            $page
        );
        $this->assertStringNotContainsString("jusqu'au", $page);
        $this->assertStringNotContainsString('Envoyer ma copie signée', $page);
    }

    /** « Contrat final — e-mail en échec »: downloaded here, never « reçu par e-mail ». */
    public function testAFinalContractNotReceivedByEmailIsOfferedHere(): void
    {
        $page = $this->flat($this->render(BookingStatus::CONFIRMED, [
            'next_step' => new RenterNextStep('Rien à faire de votre côté : tout est en ordre.'),
            'contract' => $this->contract([
                'sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03'),
                'final' => $this->document(7, DocumentType::SIGNED_CONTRACT, null),
            ]),
        ]));

        $this->assertStringContainsString(
            "Votre contrat est signé par les deux parties. Téléchargez-le ici : nous n'avons pas pu vous l'envoyer"
            . ' par e-mail.',
            $page
        );
        $this->assertStringNotContainsString("Vous l'avez reçu par e-mail", $page);
        $this->assertStringContainsString(
            'href="/locations/suivi/1/' . self::TOKEN . '/contrat-signe.pdf"> <i class="bi bi-download me-1"'
            . ' aria-hidden="true"></i>Télécharger le contrat signé',
            $page
        );
    }

    /** « Nouveau contrat non reçu »: the next step and the box say the same, nothing to sign. */
    public function testAReplacementNotReceivedAsksNoSignature(): void
    {
        $page = $this->flat($this->render(BookingStatus::CONFIRMED, [
            'next_step' => new RenterNextStep(
                "Rien à faire de votre côté pour l'instant : un nouveau contrat va vous être envoyé."
            ),
            'contract' => $this->contract([
                'sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03'),
                'final' => $this->document(7, DocumentType::SIGNED_CONTRACT, '2026-12-18'),
                'accepts_copy' => false,
                'why_no_copy' => RentalSignedContractService::REPLACEMENT_NOT_RECEIVED,
                'replacement_not_received' => RentalSignedContractService::REPLACEMENT_NOT_RECEIVED,
            ]),
        ]));

        $this->assertStringContainsString(
            "Le nouveau contrat ne vous est pas encore parvenu : nous vous l'envoyons dès que possible. Rien à signer"
            . " pour l'instant.",
            $page
        );
        $this->assertStringContainsString(
            "Votre contrat actuel, signé par les deux parties, reste valable jusqu'à la signature du nouveau par les"
            . ' deux parties.',
            $page
        );
        $this->assertStringContainsString('Télécharger le contrat signé', $page);
        $this->assertStringNotContainsString('Envoyer ma copie signée', $page);
        $this->assertStringNotContainsString('signez le nouveau contrat', $page);
    }

    /**
     * « Annulée », a copy still pending and Finance still reading an
     * amount: no check promised, no amount, no QR, no communication — and
     * the renter can still write.
     */
    public function testACancelledBookingPromisesNothingAsksNothingAndStillListens(): void
    {
        $page = $this->flat($this->render(BookingStatus::CANCELLED, [
            'next_step' => new RenterNextStep('Rien à faire de votre côté : cette réservation est annulée.'),
            'contract' => $this->contract([
                'sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03'),
                'pending' => $this->document(6, DocumentType::SIGNED_COPY, null, '2026-12-16'),
            ]),
            'renter_payment' => [
                'overpaid_cents' => 0,
                'announced_overpaid_cents' => 0,
                'amount_cents' => 24000,
                'communication' => '+++123/4567/89012+++',
                'qr_data_uri' => 'data:image/png;base64,AAAA',
            ],
        ]));

        $this->assertStringContainsString(
            "Cette réservation est annulée : aucun contrat n'attend votre signature ni notre vérification.",
            $page
        );
        $this->assertStringNotContainsString('Nous la vérifions', $page);
        $this->assertStringContainsString(
            'Rien à payer. Si vous nous avez déjà versé un montant, nous vous le rembourserons.',
            $page
        );
        $this->assertStringNotContainsString('240,00', $page);
        $this->assertStringNotContainsString('data:image/png', $page);
        $this->assertStringNotContainsString('+++123/4567/89012+++', $page);
        $this->assertStringContainsString('data-renter-message-form', $page);
    }

    /** Issue #2018: what rests on an unchecked manual attachment is not promised to the renter. */
    public function testAnUncheckedSurplusIsNotPromisedToTheRenter(): void
    {
        $page = $this->flat($this->render(BookingStatus::CANCELLED, [
            'next_step' => new RenterNextStep('Rien à faire de votre côté : cette réservation est annulée.'),
            'contract' => $this->contract(['sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03')]),
            'renter_payment' => [
                'overpaid_cents' => 24000,
                'announced_overpaid_cents' => 0,
                'amount_cents' => 0,
                'communication' => '+++123/4567/89012+++',
                'qr_data_uri' => null,
            ],
        ]));

        $this->assertStringContainsString("L'unité vérifie les montants reçus", html_entity_decode($page));
        $this->assertStringNotContainsString('240,00', $page);
    }

    /** « Annulée » with no receivable at all: no payment box, the thread still there. */
    public function testACancelledBookingWithNoAmountShowsNoPaymentBox(): void
    {
        $page = $this->flat($this->render(BookingStatus::CANCELLED, [
            'next_step' => new RenterNextStep('Rien à faire de votre côté : cette réservation est annulée.'),
            'contract' => $this->contract(['sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03')]),
        ]));

        $this->assertStringNotContainsString('id="paiement"', $page);
        $this->assertStringNotContainsString('€', $page);
        $this->assertStringContainsString("aucun contrat n'attend votre signature", $page);
        $this->assertStringContainsString('Vos échanges avec nous', $page);
    }

    /** « Un message envoyé »: it shows on the page as the renter's, from the page. */
    public function testAMessageSentShowsAsTheRentersOwn(): void
    {
        $page = $this->flat($this->render(BookingStatus::CONTRACT_SENT, [
            'renter_thread' => BookingMailTimeline::forRenter(new ThreadSources(
                renterMessages: [
                    new RenterMessage(3, 1, 'Peut-on arriver à 17 h ?', new \DateTimeImmutable('2026-12-19')),
                ]
            )),
        ]));

        $this->assertMatchesRegularExpression(
            '/<div class="rental-thread-msg is-ours" data-thread-message="renter"> <div class="rental-thread-bubble">'
            . '<div class="rental-thread-text">Peut-on arriver à 17 h \?<\/div>/u',
            $page
        );
        $this->assertMatchesRegularExpression('/Vous · page de suivi · <time[^>]*>19\/12\/2026/', $page);
    }

    // ── The four pages (#2003) ───────────────────────────────────────────

    /** @return array<string, array{0: TrackingPage, 1: list<string>}> */
    public static function headingsByPage(): array
    {
        return [
            'dashboard' => [TrackingPage::DASHBOARD, ['Où en est votre demande', 'Votre contrat']],
            'messages' => [TrackingPage::MESSAGES, ['Vos échanges avec nous']],
            'information' => [TrackingPage::INFORMATION, ['Votre séjour', 'Incidents et dégâts']],
            'coordinates' => [TrackingPage::COORDINATES, ['Vos contacts']],
        ];
    }

    /** @param list<string> $headings */
    #[\PHPUnit\Framework\Attributes\DataProvider('headingsByPage')]
    public function testEachBoxIsOnItsOwnPageAndNoOther(TrackingPage $page, array $headings): void
    {
        $context = [
            'contract' => $this->contract(['sent' => $this->document(5, DocumentType::CONTRACT, '2026-12-03')]),
            'renter_incidents' => new \Modules\Rental\Stay\RenterIncidents([], true),
            'emergency_phone' => '0470 12 34 56',
            'shows_contacts' => true,
        ];

        foreach (TrackingPage::cases() as $rendered) {
            $html = $this->flat($this->render(BookingStatus::CONFIRMED, $context, only: $rendered));
            foreach ($headings as $heading) {
                $this->assertSame(
                    $rendered === $page,
                    preg_match('~<h2[^>]*>(?:(?!</h2>).)*' . preg_quote($heading, '~') . '~', $html) === 1,
                    $heading . ' on ' . $rendered->value
                );
            }
        }
    }

    /** What waits on another page is said on the one every link opens. */
    public function testTheDashboardSaysWhatWaitsOnTheOtherPages(): void
    {
        $dashboard = fn(array $context): string => $this->render(
            BookingStatus::CONFIRMED,
            $context,
            only: TrackingPage::DASHBOARD
        );
        $base = '/locations/suivi/1/' . self::TOKEN;

        $quiet = $dashboard([]);
        $this->assertStringNotContainsString('data-renter-billing-to-complete', $quiet);
        $this->assertStringNotContainsString('data-renter-has-incidents', $quiet);
        $busy = $dashboard(['billing_to_complete' => true, 'has_incidents' => true]);
        $this->assertStringContainsString('<a href="' . $base . '/coordonnees">', $busy);
        $this->assertStringContainsString('<a href="' . $base . '/informations#incidents">', $busy);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $context */
    private function render(
        BookingStatus $status,
        array $context = [],
        ?string $holdUntil = null,
        ?TrackingPage $only = null
    ): string {
        $twig = TestTwig::create(['rental']);
        $twig->addGlobal('site_name', '25 SV');
        $booking = $this->booking($status, $holdUntil);

        $context += [
            'booking' => $booking,
            'asset' => $this->asset(),
            'quote' => null,
            'held_until' => null,
            'next_step' => null,
            'renter_contacts' => [],
            'emergency_phone' => null,
            'shows_contacts' => false,
            'billing' => array_fill_keys(\Modules\Rental\Booking\BillingIdentity::FIELDS, ''),
            'on_site_contact' => null,
            'renter_payment' => null,
            'renter_incidents' => null,
            'renter_incidents_deposit' => false,
            'tracking_token' => self::TOKEN,
            'renter_thread' => [],
            'renter_message_max_length' => 2000,
            'renter_messages_offered' => true,
            'replies_reach_the_thread' => false,
            'ics_available' => false,
            'csrf_token' => 'csrf',
            'breadcrumb_current' => $booking->reference,
            'contract' => null,
            'message_key' => str_repeat('a', 32),
            'takes_billing' => !$status->isAbandoned(),
            'billing_to_complete' => false,
            'has_incidents' => false,
            'tracking_url' => '/locations/suivi/1/' . self::TOKEN,
        ];
        $offered = array_values(array_filter(
            TrackingPage::cases(),
            static fn(TrackingPage $p): bool => $p !== TrackingPage::MESSAGES || $context['renter_messages_offered']
        ));

        // Every page offered, one after the other, unless one is named: what
        // a test does not find is then on none of them (#2003).
        $html = '';
        foreach ($only === null ? $offered : [$only] as $page) {
            $html .= $twig->render(
                '@rental/public/tracking_' . $page->value . '.html.twig',
                ['tracking_page' => $page, 'tracking_pages' => $offered] + $context
            );
        }

        return $html;
    }

    /** @param array<string, mixed> $context */
    private function renderFlat(BookingStatus $status, array $context = []): string
    {
        return $this->flat($this->render($status, $context));
    }

    /**
     * The page without its CSRF token, in the header's meta tag and in the
     * form: 64 random hexadecimal characters, which now and then hold
     * « 4321 », the very id a test above looks for (issue #2233). setUp()
     * puts it there every time.
     */
    private function withoutCsrfToken(string $page): string
    {
        $stripped = (string) preg_replace(
            '/<(?:meta name="csrf-token"|input type="hidden" name="_csrf_token")[^>]*>/',
            '',
            $page
        );
        $this->assertNotSame($page, $stripped, 'the page carries a CSRF token to strip');

        return $stripped;
    }

    private function flat(string $html): string
    {
        return str_replace('&#039;', "'", (string) preg_replace('/\s+/', ' ', $html));
    }

    /** The page from the first `$marker` to the end of its card. */
    private function section(string $html, string $marker): string
    {
        $start = strpos($html, $marker);
        $this->assertNotFalse($start, $marker);
        $end = strpos($html, '</div>', $start);

        return substr($html, $start, ($end === false ? strlen($html) : $end) - $start);
    }

    /** @param array<string, mixed> $fields */
    private function contract(array $fields): array
    {
        return $fields + [
            'sent' => null,
            'to_sign' => null,
            'accepts_copy' => false,
            'why_no_copy' => null,
            'replacement_not_received' => null,
            'pending' => null,
            'refused' => null,
            'final' => null,
            'replacement' => null,
        ];
    }

    private function document(
        int $id,
        DocumentType $type,
        ?string $sentAt,
        string $createdAt = '2026-12-03'
    ): RentalDocument
    {
        return new RentalDocument(
            $id, 1, $id, $type, 1, true, null, null,
            $sentAt === null ? null : new \DateTimeImmutable($sentAt),
            null,
            new \DateTimeImmutable($createdAt)
        );
    }

    private function booking(BookingStatus $status, ?string $holdUntil): RentalBooking
    {
        return new RentalBooking(
            id: 1,
            assetId: 7,
            reference: 'LOC-2027-014',
            arrivalDate: '2027-03-12',
            departureDate: '2027-03-14',
            units: 1,
            estimatedPersons: 14,
            renterCategoryId: null,
            renterName: 'Claire Vandamme',
            renterEmail: self::RENTER,
            renterPhone: null,
            renterOrganisation: null,
            purpose: null,
            renterComment: null,
            status: $status,
            receivedAt: new \DateTimeImmutable('2026-11-28 10:00:00'),
            finalAt: null,
            holdUntil: $holdUntil === null ? null : new \DateTimeImmutable($holdUntil),
            holdOrigin: $holdUntil === null ? null : HoldOrigin::MANAGER,
            estimatedPrice: null,
            estimatedTotalCents: null,
            agreedPrice: null,
            agreedTotalCents: null,
            conditionsVersion: null,
            conditionsHash: null,
            conditionsAcceptedAt: null,
            privacyVersion: null,
            privacyHash: null,
            privacyAcknowledgedAt: null,
            signedCopyReceivedAt: null
        );
    }

    private function asset(): RentalAsset
    {
        return new RentalAsset(
            7, 'local', 'Local Saint-Vincent', 'local-saint-vincent', 40, 1, null, null, null, false, true
        );
    }

    private static function received(int $id, string $from, string $at, string $body): InboundMessage
    {
        return new InboundMessage(
            id: $id,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-2027-014',
            linkOrigin: LinkOrigin::SENDER,
            subject: 'Question',
            fromEmail: $from,
            fromName: null,
            messageId: '<m' . $id . '@example.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable($at),
            bodyText: $body,
            bodyHtml: '',
            senderVerified: true
        );
    }

    /** @param list<string> $to */
    private static function sentFromBox(int $id, array $to, string $at, string $body, string $fromName): InboundMessage
    {
        return new InboundMessage(
            id: $id,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-2027-014',
            linkOrigin: LinkOrigin::RECIPIENT,
            subject: 'Envoyé',
            fromEmail: 'locations@25sv.be',
            fromName: $fromName,
            messageId: '<s' . $id . '@25sv.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable($at),
            bodyText: $body,
            bodyHtml: '',
            toEmails: $to,
            direction: MessageDirection::SENT
        );
    }

    private static function sent(
        int $id,
        string $kind,
        string $subject,
        string $at,
        ?string $written = null,
        string $status = SentEmail::STATUS_SENT
    ): SentEmail {
        return new SentEmail(
            $id,
            1,
            $kind,
            self::RENTER,
            $subject,
            'Corps automatique',
            '',
            [],
            '<x' . $id . '@25sv.be>',
            $status,
            new \DateTimeImmutable($at),
            $written === null ? null : 5,
            null,
            $written
        );
    }
}
