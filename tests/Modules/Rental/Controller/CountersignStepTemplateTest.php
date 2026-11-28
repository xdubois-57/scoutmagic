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
 * The dashboard's « Contrat contresigné » step (#1532), through the real
 * Twig environment: « Ouvrir la copie reçue » opens the copy as it will be
 * countersigned, and, when its review copy is unflattened (no Ghostscript,
 * or Ghostscript failed on the file), the step says the copy
 * opens without its annotations and the signature dialog asks the manager
 * to confirm it — a required box the server checks again.
 */
final class CountersignStepTemplateTest extends TestCase
{
    private function render(bool $needsConfirmation): string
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
                'needs_review_confirmation' => $needsConfirmation,
                'max_refusal_length' => 300,
            ],
        ]));
    }

    public function testTheCopyOpensAsItWillBeCountersignedNeverAsTheFileItCameAs(): void
    {
        $html = $this->render(false);

        $this->assertStringContainsString(
            '<a href="/mes-locations/local/reservations/9/copie-signee/41" target="_blank" rel="noopener">'
                . 'Ouvrir la copie reçue</a>',
            $html
        );
        $this->assertStringNotContainsString('/files/140', $html);
        $this->assertStringNotContainsString('review_confirmed', $html);
        $this->assertStringNotContainsString('data-review-without-ghostscript', $html);
    }

    public function testWithoutGhostscriptTheDialogAsksTheManagerToConfirmTheCopyAsOpened(): void
    {
        $html = $this->render(true);

        $this->assertStringContainsString('data-review-without-ghostscript', $html);
        $this->assertStringContainsString("Cette copie s'ouvre sans ses annotations ni ses champs remplis", $html);
        $this->assertStringContainsString('en échec sur ce fichier', $html);
        $this->assertMatchesRegularExpression(
            '#<input class="form-check-input" type="checkbox" name="review_confirmed" value="1"'
                . ' id="countersign-41-confirmation" required>#',
            $html
        );
        $this->assertStringContainsString(
            "J'ai ouvert la copie reçue et je la contresigne telle qu'elle s'affiche",
            html_entity_decode($html, ENT_QUOTES)
        );
    }
}
