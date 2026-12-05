<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Modules\Finance\Privacy\FinancePersonalDataProvider;
use Modules\Finance\Privacy\FinanceProcessingDeclarations;
use Modules\Finance\Repository\CampaignRowRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The finance module's answer to the RGPD contract (chantier #1672, IT-03):
 * `finance_campaign_rows.member_id` was NOT NULL without a cascade, so a
 * member on a campaign could not be erased at all. The column is nullable
 * now, and the line keeps its amount once the person is gone.
 */
#[Group('database')]
final class FinancePrivacyTest extends ModulePrivacyTestCase
{
    private int $accountId;
    private int $campaignId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type) VALUES ('Compte courant', 'bank')");
        $this->accountId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO finance_campaigns (label, scout_year_id, account_id) VALUES ('Cotisation 2026', ?, ?)")
            ->execute([$this->yearId, $this->accountId]);
        $this->campaignId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'finance',
            new FinanceProcessingDeclarations(),
            new FinancePersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsCampaignLinesAndReceivablesAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->onCampaign($lea, 4500, ['Nom' => 'Dupont', 'Section' => 'Louveteaux'], 'Paiera en deux fois');
        $this->onCampaign($tom, 9000, ['Nom' => 'Martin'], null);

        $export = (new FinancePersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));

        $rows = self::block($export, 'Demandes de paiement d\'une campagne')->records;
        $this->assertCount(1, $rows);
        $this->assertSame('45,00', $rows[0]['Montant demandé (€)']);
        $this->assertSame("Nom : Dupont\nSection : Louveteaux", $rows[0]['Colonnes du fichier de campagne']);
        // The treasurers' note is said to exist, never copied.
        $this->assertSame('oui', $rows[0]['Note du trésorier']);
        $this->assertStringNotContainsString('Paiera en deux fois', (string) json_encode($export->blocks, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['Cotisation Léa'], array_column(self::block($export, 'Sommes attendues')->records, 'Libellé'));
    }

    public function testThePreviewCountsAndTheCoreCanThenDeleteTheMemberWhileTheAmountsStay(): void
    {
        $lea = $this->member('DESK-1');
        $absorbed = $this->member('DESK-1B');
        $this->merge($absorbed, $lea);
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $leaRow = $this->onCampaign($lea, 4500, ['Nom' => 'Dupont'], 'Paiera en deux fois');
        $this->onCampaign($absorbed, 1000, [], null);
        $this->onCampaign($tom, 9000, ['Nom' => 'Martin'], null);
        $subject = new PrivacySubject([$lea, $absorbed]);
        $provider = new FinancePersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'campaign_rows'));
        $this->assertSame(2, self::lineCount($preview, 'receivables'));
        $this->assertSame(ErasureAction::Keep, self::previewLine($preview, 'accounting_records')->action);
        $this->assertNull(self::lineCount($preview, 'accounting_records'), 'Not searchable by person.');

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([0, 4], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('members', 'id IN (?, ?)', [$lea, $absorbed]));
        $this->assertSame(
            1,
            $this->countWhere('finance_campaign_rows', 'id = ? AND member_id IS NULL AND merge_data IS NULL AND note IS NULL AND amount_cents = 4500', [$leaRow])
        );
        $this->assertSame(3, $this->countWhere('finance_expected_receivables', 'account_id = ?', [$this->accountId]));
        $this->assertSame(2, $this->countWhere('finance_expected_receivables', 'member_id IS NULL AND label_encrypted IS NULL'));
        $this->assertSame(1, $this->countWhere('finance_campaign_rows', 'member_id = ?', [$tom]));

        $kept = (new CampaignRowRepository($this->pdo, $this->encryption))->findById($leaRow);
        $this->assertNotNull($kept);
        $this->assertNull($kept->memberId, 'The model reads a line nobody is behind.');
    }

    /** @param array<string, string> $columns */
    private function onCampaign(int $memberId, int $cents, array $columns, ?string $note): int
    {
        $rows = new CampaignRowRepository($this->pdo, $this->encryption);
        $rowId = $rows->create($this->campaignId, $memberId, $cents, 2, $columns);
        if ($note !== null) {
            $rows->setNote($rowId, $note, null);
        }
        $this->pdo->prepare(
            "INSERT INTO finance_expected_receivables (source_module, source_reference_id, account_id, amount_due_cents, communication, label_encrypted, member_id)
             VALUES ('finance', ?, ?, ?, ?, ?, ?)"
        )->execute([
            $rowId,
            $this->accountId,
            $cents,
            sprintf('+++000/0000/%05d+++', $rowId),
            $this->encryption->encrypt('Cotisation Léa', 'finance_expected_receivables.label'),
            $memberId,
        ]);

        return $rowId;
    }
}
