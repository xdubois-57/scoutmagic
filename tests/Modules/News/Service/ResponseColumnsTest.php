<?php

declare(strict_types=1);

namespace Tests\Modules\News\Service;

use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\Finance\Api\ReceivableStanding;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormResponse;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ResponseColumn;
use Modules\News\Service\ResponseColumns;
use PHPUnit\Framework\TestCase;

/**
 * The one definition of a form's response columns, read by the XLSX
 * export and by the mail-merge variables alike.
 *
 * These used to be two lists that a docblock claimed could not disagree
 * while they already did. What this file pins is the shape of the single
 * list and, above all, what every value READS LIKE — because a column
 * that used to be a treasurer's spreadsheet cell now travels in a mail to
 * a family.
 */
class ResponseColumnsTest extends TestCase
{
    public function testAPlainFormIsTheContactAddressAndItsInputFields(): void
    {
        $columns = (new ResponseColumns())->forForm(
            [$this->field(1, FormField::TYPE_SHORT_TEXT, 'Nom'), $this->field(2, FormField::TYPE_SWITCH, 'Végétarien')],
            $this->form(false)
        );

        $this->assertSame(['Contact', 'Nom', 'Végétarien'], $this->labels($columns));
    }

    /**
     * A block of explanatory text carries no answer, so it is no column
     * — the same `isNonInput()` rule both surfaces applied separately.
     */
    public function testANonInputFieldIsNotAColumn(): void
    {
        $columns = (new ResponseColumns())->forForm(
            [$this->field(1, FormField::TYPE_TEXT, 'Informations pratiques'), $this->field(2, FormField::TYPE_SHORT_TEXT, 'Nom')],
            $this->form(false)
        );

        $this->assertSame(['Contact', 'Nom'], $this->labels($columns));
    }

    public function testTheFourPaymentColumnsAreColumnsLikeAnyOther(): void
    {
        $columns = $this->withFinance()->forForm([$this->priced(1, 'Repas adulte')], $this->form(false));

        $this->assertSame(
            [
                'Contact', 'Repas adulte', 'Montant attendu', 'Montant reçu', 'Communication structurée',
                'Statut paiement', 'Reste à payer', 'Bénéficiaire', 'IBAN', 'QR de paiement', 'Lien de paiement',
            ],
            $this->labels($columns)
        );
    }

    /**
     * The payment block belongs to the FORM, not to the module: without
     * finance there is no receivable to report, so no column on either
     * surface rather than four empty ones.
     */
    public function testThereIsNoPaymentBlockWithoutTheFinanceModule(): void
    {
        $columns = (new ResponseColumns())->forForm([$this->priced(1, 'Repas adulte')], $this->form(false));

        $this->assertSame(['Contact', 'Repas adulte'], $this->labels($columns));
    }

    public function testATicketFormAddsItsFourTicketColumnsAfterTheMoney(): void
    {
        $columns = $this->withFinance()->forForm([$this->priced(1, 'Repas adulte')], $this->form(true));

        $this->assertSame(
            [
                'Contact', 'Repas adulte',
                'Montant attendu', 'Montant reçu', 'Communication structurée', 'Statut paiement',
                'Reste à payer', 'Bénéficiaire', 'IBAN', 'QR de paiement', 'Lien de paiement',
                'Référence du billet', 'État du billet', "Heure d'entrée", 'QR du billet',
            ],
            $this->labels($columns)
        );
    }

    /**
     * The export needs two cells that are not text — a live formula and a
     * real number — and nothing else. Every other column is a string,
     * because a value starting with '=' would otherwise become a formula
     * in a staff member's spreadsheet.
     */
    public function testOnlyTheTwoAmountsAreAnythingButText(): void
    {
        $columns = $this->withFinance()->forForm([$this->priced(1, 'Repas adulte')], $this->form(true));

        $kinds = [];
        foreach ($columns as $column) {
            $kinds[$column->label] = $column->kind;
        }

        $this->assertSame(ResponseColumn::KIND_AMOUNT_DUE, $kinds['Montant attendu']);
        $this->assertSame(ResponseColumn::KIND_AMOUNT_RECEIVED, $kinds['Montant reçu']);
        unset($kinds['Montant attendu'], $kinds['Montant reçu']);
        $this->assertSame([ResponseColumn::KIND_TEXT], array_values(array_unique($kinds)));
    }

    public function testEveryValueIsSomethingAFamilyCanRead(): void
    {
        $service = $this->withFinance();
        $columns = $service->forForm(
            [$this->priced(1, 'Repas adulte'), $this->field(2, FormField::TYPE_SWITCH, 'Végétarien')],
            $this->form(false)
        );
        $response = $this->response();

        $values = [];
        foreach ($columns as $column) {
            $values[$column->label] = $service->valueFor($column, $response, [1 => '2', 2 => '1']);
        }

        $this->assertSame([
            'Contact' => 'famille@test.be',
            'Repas adulte' => '2',
            // Never « 1 »: a merge variable rendering a boolean as a digit
            // in a mail would be nonsense.
            'Végétarien' => 'Oui',
            'Montant attendu' => '30,00 €',
            'Montant reçu' => '12,50 €',
            'Communication structurée' => '+++100/0000/00011+++',
            // Never « partial »: the finance module's stored word is
            // English, and this column is read by the respondent.
            'Statut paiement' => 'Partiel',
            // What is still owed, not the original amount (issue #1630).
            'Reste à payer' => '17,50 €',
            // The receivable's own account, and its IBAN as it is read.
            'Bénéficiaire' => 'Unité Saint-Jean',
            'IBAN' => 'BE68 5390 0754 7034',
            'QR de paiement' => 'https://example.be/finance/qr/11/token',
            // The page with the QR (issue #1765), what a mail links to.
            'Lien de paiement' => 'https://example.be/finance/paiement/11/token',
        ], $values);
    }

    /**
     * A payment reminder to somebody who paid half asks for the other
     * half: « Reste à payer » nets the refunds the plain status does not.
     */
    public function testWhatIsStillOwedNetsRefundsAndNothingOwedHasNoQr(): void
    {
        $service = $this->withFinance(new ReceivableStanding(3000, 3500, 500, 0, 0, 'paid', 7));
        $columns = $service->forForm([$this->priced(1, 'Repas adulte')], $this->form(false));

        $values = [];
        foreach ($columns as $column) {
            $values[$column->label] = $service->valueFor($column, $this->response(), [1 => '2']);
        }

        $this->assertSame('0,00 €', $values['Reste à payer']);
        // A QR that would only answer 404 is no QR at all.
        $this->assertSame('', $values['QR de paiement']);
        // The page stays: once paid it says « Paiement reçu — merci ».
        $this->assertSame('https://example.be/finance/paiement/11/token', $values['Lien de paiement']);
        $this->assertSame('Unité Saint-Jean', $values['Bénéficiaire']);
    }

    /**
     * The beneficiary is the account the receivable is paid to — what its
     * QR pays — and nothing when that account is no longer an active one.
     */
    public function testTheBeneficiaryIsTheReceivablesOwnAccountOrNothing(): void
    {
        $service = $this->withFinance(new ReceivableStanding(3000, 0, 0, 0, 3000, 'unpaid', 99));
        $columns = $service->forForm([$this->priced(1, 'Repas adulte')], $this->form(false));

        $values = [];
        foreach ($columns as $column) {
            $values[$column->label] = $service->valueFor($column, $this->response(), [1 => '2']);
        }

        $this->assertSame('', $values['Bénéficiaire']);
        $this->assertSame('', $values['IBAN']);
        $this->assertSame('30,00 €', $values['Reste à payer']);
    }

    /** Four columns read the standing; finance is asked once per receivable. */
    public function testTheStandingIsReadOncePerReceivable(): void
    {
        $receivables = $this->createMock(ExpectedReceivableInterface::class);
        $receivables->method('getReceivableStatus')->willReturn(
            ['amount_due' => 3000, 'amount_received' => 0, 'status' => 'unpaid']
        );
        $receivables->expects($this->once())->method('getReceivableStanding')
            ->willReturn(new ReceivableStanding(3000, 0, 0, 0, 3000, 'unpaid', 7));
        $service = new ResponseColumns($receivables, null, 'https://example.be', $this->accounts());

        foreach ($service->forForm([$this->priced(1, 'Repas adulte')], $this->form(false)) as $column) {
            $service->valueFor($column, $this->response(), [1 => '2']);
        }
    }

    public function testAResponseWithNoReceivableReadsAsUnpaidRatherThanEmpty(): void
    {
        $service = $this->withFinance();
        $columns = $service->forForm([$this->priced(1, 'Repas adulte')], $this->form(false));
        $response = $this->response(receivableId: null);

        $values = [];
        foreach ($columns as $column) {
            $values[$column->label] = $service->valueFor($column, $response, [1 => '2']);
        }

        $this->assertSame('Non payé', $values['Statut paiement']);
        $this->assertSame('0,00 €', $values['Montant reçu']);
        $this->assertSame('', $values['Montant attendu']);
    }

    public function testAnUnusedTicketSaysSoRatherThanLeavingTheCellEmpty(): void
    {
        $service = new ResponseColumns();
        $columns = $service->forForm([], $this->form(true));

        $values = [];
        foreach ($columns as $column) {
            $values[$column->label] = $service->valueFor($column, $this->response(), []);
        }

        $this->assertSame('Non venu', $values['État du billet']);
        $this->assertSame('', $values["Heure d'entrée"]);
        // No ticket issued, so no reference and no QR — never a broken
        // link in a message.
        $this->assertSame('', $values['Référence du billet']);
        $this->assertSame('', $values['QR du billet']);
    }

    public function testAnAmountReadsTheWayTheSiteWritesOneEverywhereElse(): void
    {
        $this->assertSame('45,00 €', ResponseColumns::money(4500));
        $this->assertSame('1 234,56 €', ResponseColumns::money(123456));
        $this->assertSame('0,00 €', ResponseColumns::money(0));
    }

    // -----------------------------------------------------------------

    private function withFinance(?ReceivableStanding $standing = null): ResponseColumns
    {
        $receivables = $this->createStub(ExpectedReceivableInterface::class);
        $receivables->method('getReceivableStatus')->willReturn(
            ['amount_due' => 3000, 'amount_received' => 1250, 'status' => 'partial']
        );
        $receivables->method('getReceivableStanding')->willReturnCallback(
            static fn(string $source, int $id): ?ReceivableStanding => $source === 'news' && $id === 11
                ? ($standing ?? new ReceivableStanding(3000, 1250, 0, 0, 1750, 'partial', 7))
                : null
        );
        $receivables->method('paymentQrUrl')->willReturnCallback(
            static fn(string $source, int $id, string $base): string => $base . '/finance/qr/' . $id . '/token'
        );
        $receivables->method('paymentPageUrl')->willReturnCallback(
            static fn(string $source, int $id, string $base): string => $base . '/finance/paiement/' . $id . '/token'
        );

        return new ResponseColumns($receivables, null, 'https://example.be', $this->accounts());
    }

    private function accounts(): FinanceAccountInterface
    {
        $accounts = $this->createStub(FinanceAccountInterface::class);
        $accounts->method('getConfiguredAccounts')->willReturn([
            ['id' => 7, 'name' => 'Compte courant', 'iban' => 'be68539007547034', 'holder_name' => 'Unité Saint-Jean',
                'section_id' => null],
        ]);

        return $accounts;
    }

    /**
     * @param ResponseColumn[] $columns
     * @return string[]
     */
    private function labels(array $columns): array
    {
        return array_map(static fn (ResponseColumn $column): string => $column->label, $columns);
    }

    private function field(int $id, string $type, string $label): FormField
    {
        return new FormField($id, 1, 0, $type, $label, false, null, null, null, null, null);
    }

    private function priced(int $id, string $label): FormField
    {
        return new FormField($id, 1, 0, FormField::TYPE_NUMBER, $label, false, null, null, 100, 15.0, null);
    }

    private function form(bool $issuesTicket): NewsForm
    {
        return new NewsForm(
            1, 1, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED,
            null, null, false, 'chief', null, $issuesTicket,
            null, null, null, null, '2026-01-01 09:00:00'
        );
    }

    private function response(?int $receivableId = 11): FormResponse
    {
        return new FormResponse(
            1, 1, null, null, 'famille@test.be', '+++100/0000/00011+++', $receivableId,
            '2026-03-01 10:00:00', null
        );
    }
}
