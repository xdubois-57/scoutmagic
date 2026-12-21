<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Modules\Rental\Document\DocumentType;
use Modules\Rental\Document\RentalDocument;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * The dashboard's « Contrat contresigné » step (#1532, #1947), through the
 * real Twig environment: « Ouvrir la copie reçue » opens the copy as it
 * will be countersigned; a PDF whose review copy is not made yet brings
 * the area where the browser prepares it (_review_copy.html.twig); and
 * when the manager chose to countersign the pages without their
 * annotations, the step says so and the signature dialog asks them to
 * confirm it — a required box the server checks again.
 */
final class CountersignStepTemplateTest extends TestCase
{
    /**
     * @param array{pdf: bool, reviewFileId: ?int, flattened: bool} $review
     * @param ?string $confirmation RentalSignedContractService::reviewConfirmation()
     */
    private function render(array $review, ?string $confirmation = null): string
    {
        $twig = TestTwig::create(['rental'], ['csrf_field' => static fn(): string => '']);
        $copy = new RentalDocument(
            id: 41,
            bookingId: 9,
            fileId: 140,
            type: DocumentType::SIGNED_COPY,
            version: 1,
            isForRenter: false,
            originalName: 'copie.pdf',
            sizeBytes: 1000,
            sentAt: null,
            createdByMemberId: null,
            createdAt: new \DateTimeImmutable('2027-01-04 10:00:00')
        );

        return (string) preg_replace('/\s+/', ' ', $twig->render('@rental/management/_countersign_step.html.twig', [
            'asset' => ['id' => 3],
            'booking' => ['id' => 9],
            'booking_url' => '/mes-locations/local/reservations/9',
            'contract_step' => [
                'pending_copy' => $copy,
                'refused_copy' => null,
                'has_signature' => false,
                'review_confirmation' => $confirmation,
                'review' => $review,
                'max_refusal_length' => 300,
            ],
        ]));
    }

    public function testAPhotoOpensAsItWillBeCountersignedAndAsksForNothingMore(): void
    {
        $html = $this->render(['pdf' => false, 'reviewFileId' => null, 'flattened' => false]);

        $this->assertStringContainsString(
            '<a href="/mes-locations/local/reservations/9/copie-signee/41" target="_blank" rel="noopener"'
                . ' data-review-copy-open data-document-id="41">Ouvrir la copie reçue</a>',
            $html
        );
        $this->assertStringNotContainsString('/files/140', $html);
        $this->assertStringNotContainsString('review_confirmed', $html);
        $this->assertStringNotContainsString('data-review-copy ', $html);
        $this->assertStringNotContainsString('data-review-without-annotations', $html);
    }

    public function testAPdfNotPreparedYetBringsTheAreaWhereTheBrowserPreparesIt(): void
    {
        $html = $this->render(['pdf' => true, 'reviewFileId' => null, 'flattened' => false]);

        $this->assertStringContainsString('data-review-copy data-document-id="41"', $html);
        $this->assertStringContainsString('data-prepare-url="/mes-locations/copie-preparer"', $html);
        $this->assertStringContainsString('data-flatten-url="/mes-locations/copie-aplatie"', $html);
        // The worker comes with its own policy, from its route (#1955), and
        // the page no longer names MuPDF.js: the worker does.
        $this->assertStringNotContainsString('data-mupdf-url', $html);
        $this->assertMatchesRegularExpression('#data-worker-url="/mes-locations/aplatissement-pdf\.js\?v=[^"]+"#', $html);
        $this->assertStringContainsString('data-dialog="countersign-41"', $html);
        $this->assertStringContainsString('Réessayer', $html);
        $this->assertStringContainsString('Contresigner sans les annotations', $html);
        $this->assertStringContainsString('<input type="hidden" name="review_file_id" value="">', $html);
        // The stronger confirmation is there for the script to show, posted by nothing until then.
        $this->assertMatchesRegularExpression(
            '#<div class="form-check mb-3" data-signature-confirmation hidden> <input class="form-check-input"'
                . ' type="checkbox" name="review_confirmed" value="1" id="countersign-41-confirmation" required'
                . ' disabled>#',
            $html
        );
        $this->assertStringNotContainsString('data-review-without-annotations', $html);
        // Both sentences, for the script to put in the box's label.
        $decoded = html_entity_decode($html, ENT_QUOTES);
        $this->assertStringContainsString(
            "data-confirm-pages=\"J'ai ouvert la copie à contresigner et je la contresigne telle qu'elle",
            $decoded
        );
        $this->assertStringContainsString(
            "data-confirm-browser=\"J'ai ouvert la copie à contresigner, préparée par un navigateur, et je l'ai"
                . ' comparée à la copie reçue',
            $decoded
        );
    }

    public function testAPreparedPdfOpensThroughTheLinkAloneAndPostsTheCopyOpened(): void
    {
        $html = $this->render(['pdf' => true, 'reviewFileId' => 200, 'flattened' => true]);

        $this->assertStringNotContainsString('data-review-copy ', $html);
        $this->assertStringContainsString('<input type="hidden" name="review_file_id" value="200">', $html);
        $this->assertStringContainsString('data-signature-confirmation hidden', $html);
    }

    public function testThePagesWithoutTheirAnnotationsAreCountersignedOnlyOnceConfirmed(): void
    {
        $html = $this->render(['pdf' => true, 'reviewFileId' => 200, 'flattened' => false], 'pages');

        $this->assertStringContainsString('data-review-without-annotations', $html);
        $this->assertStringContainsString("Cette copie s'ouvre sans ses annotations ni ses champs remplis", $html);
        $this->assertStringContainsString('ni le serveur ni votre navigateur', html_entity_decode($html, ENT_QUOTES));
        $this->assertMatchesRegularExpression(
            '#<div class="form-check mb-3" data-signature-confirmation> <input class="form-check-input"'
                . ' type="checkbox" name="review_confirmed" value="1" id="countersign-41-confirmation" required>#',
            $html
        );
        $this->assertStringContainsString(
            "J'ai ouvert la copie à contresigner et je la contresigne telle qu'elle s'affiche : ni le serveur ni"
                . ' mon navigateur',
            html_entity_decode($html, ENT_QUOTES)
        );
    }

    public function testPagesABrowserDrewAreCountersignedOnlyOnceComparedWithTheCopyReceived(): void
    {
        $html = $this->render(['pdf' => true, 'reviewFileId' => 200, 'flattened' => true], 'browser');

        $this->assertStringNotContainsString('data-review-without-annotations', $html);
        $this->assertStringContainsString('<input type="hidden" name="review_file_id" value="200">', $html);
        $this->assertMatchesRegularExpression(
            '#<div class="form-check mb-3" data-signature-confirmation> <input class="form-check-input"'
                . ' type="checkbox" name="review_confirmed" value="1" id="countersign-41-confirmation" required>#',
            $html
        );
        $decoded = html_entity_decode($html, ENT_QUOTES);
        $this->assertStringContainsString(
            "J'ai ouvert la copie à contresigner, préparée par un navigateur, et je l'ai comparée à la copie"
                . ' reçue',
            $decoded
        );
        $this->assertStringNotContainsString('ni le serveur ni mon navigateur', $decoded);
    }
}
