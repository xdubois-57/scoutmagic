<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Fees\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Modules\Fees\Privacy\FeesPersonalDataProvider;
use Modules\Fees\Privacy\FeesProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The fees module's answer to the RGPD contract (chantier #1672, IT-03):
 * `fees_invoice_people.member_id` has no cascade, so the member could not
 * be deleted until the module lets go of them — and the invoice line must
 * survive it.
 */
#[Group('database')]
final class FeesPrivacyTest extends ModulePrivacyTestCase
{
    private int $lineId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->prepare(
            "INSERT INTO fees_invoices (scout_year_id, document_number, issue_date, total_cents)
             VALUES (?, 'F-2026-1', '2026-10-15', 9000)"
        )->execute([$this->yearId]);
        $this->pdo->prepare(
            "INSERT INTO fees_invoice_lines (invoice_id, reference, descriptor, unit_price_cents, quantity, amount_cents, nature)
             VALUES (?, 'R1', 'Cotisation membre', 4500, 2, 9000, 'fee')"
        )->execute([(int) $this->pdo->lastInsertId()]);
        $this->lineId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'fees',
            new FeesProcessingDeclarations(),
            new FeesPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsInvoiceLinesAndHouseholdsAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->billed($lea);
        $this->billed($tom);
        $this->livesAt($lea, 'household-a');
        $this->livesAt($tom, 'household-b');
        $this->ignored('household-a', 'Parents séparés');
        $this->ignored('household-b', 'Tarif social');

        $export = (new FeesPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));

        $this->assertCount(1, self::block($export, 'Lignes de la facture de cotisations')->records);
        $households = self::block($export, 'Foyers mis de côté dans la vérification des tarifs')->records;
        $this->assertCount(1, $households);
        // The chief's reason, about a family situation, is never copied.
        $copy = (string) json_encode($export->blocks, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Parents séparés', $copy);
        $this->assertStringNotContainsString('Tarif social', $copy);
    }

    public function testThePreviewCountsAndTheErasureLetsTheCoreDeleteTheMemberWhileTheLineStays(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->billed($lea);
        $this->billed($tom);
        $this->livesAt($lea, 'household-a');
        $this->livesAt($tom, 'household-b');
        $this->ignored('household-a', 'Parents séparés');
        $this->ignored('household-b', 'Tarif social');
        $subject = new PrivacySubject([$lea]);
        $provider = new FeesPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'invoice_people'));
        $this->assertSame(1, self::lineCount($preview, 'ignored_households'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([1, 1], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(2, $this->countWhere('fees_invoice_people', 'invoice_line_id = ?', [$this->lineId]), 'The bill still counts two people.');
        $this->assertSame(1, $this->countWhere('fees_invoice_people', 'member_id = ?', [$tom]));
        $this->assertSame(1, $this->countWhere('fees_ignored_households', "address_blind_index = 'household-b'"));
    }

    /**
     * Maintainer decision of 5 December 2026: a household a sister also
     * lives in is the family's. It is listed to be checked by hand and stays.
     */
    public function testAHouseholdSharedWithASiblingIsListedToCheckAndStays(): void
    {
        $lea = $this->member('DESK-1');
        $hugo = $this->member('DESK-3', 'Dupont', 'Hugo');
        $this->livesAt($lea, 'household-a');
        $this->livesAt($hugo, 'household-a');
        $this->ignored('household-a', 'Parents séparés');
        $subject = new PrivacySubject([$lea]);
        $provider = new FeesPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(0, self::lineCount($preview, 'ignored_households'));
        $shared = self::previewLine($preview, 'ignored_households_shared');
        $this->assertSame(1, $shared->count);
        $this->assertTrue($shared->isToCheckByHand());

        $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame(1, $this->countWhere('fees_ignored_households', "address_blind_index = 'household-a'"));
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$hugo]));
    }

    private function billed(int $memberId): void
    {
        $this->pdo->prepare('INSERT INTO fees_invoice_people (invoice_line_id, member_id) VALUES (?, ?)')
            ->execute([$this->lineId, $memberId]);
    }

    private function livesAt(int $memberId, string $household): void
    {
        $this->pdo->prepare(
            "INSERT INTO member_addresses (member_year_id, address_type, address_normalized_blind_index) VALUES (?, 'main', ?)"
        )->execute([$this->memberYear($memberId), $household]);
    }

    private function ignored(string $household, string $reason): void
    {
        $this->pdo->prepare(
            "INSERT INTO fees_ignored_households (scout_year_id, address_blind_index, composition_hash, reason_encrypted)
             VALUES (?, ?, 'x', ?)"
        )->execute([$this->yearId, $household, $this->encryption->encrypt($reason, 'fees_ignored_households.reason')]);
    }
}
