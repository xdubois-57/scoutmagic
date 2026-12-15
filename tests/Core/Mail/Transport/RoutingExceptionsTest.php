<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\MailRoutingRule;
use Core\Mail\Transport\MailRoutingRuleException;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\RoutingExceptions;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The table and the writes of « Acheminement » (issue #1831, D6–D8).
 */
#[Group('database')]
class RoutingExceptionsTest extends TestCase
{
    private \PDO $pdo;
    private MailProviderRepository $providers;
    private LaneChainRepository $chains;
    private MailRoutingRuleRepository $rules;
    private EncryptionService $encryption;
    private int $brevo;
    private int $mailjet;
    /** @var array<string, string> the relays' connection settings, a host each */
    private array $secrets = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->providers = new MailProviderRepository($this->pdo);
        $this->chains = new LaneChainRepository($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->rules = new MailRoutingRuleRepository($this->pdo, $this->encryption);

        $this->brevo = $this->providers->create('Brevo', 300, 50, 10);
        $this->mailjet = $this->providers->create('Mailjet', 200, 50, 10);
        foreach ([$this->brevo => 'smtp-relay.brevo.test', $this->mailjet => 'in-v3.mailjet.test'] as $id => $host) {
            $this->secrets[ProviderConnections::prefixFor($id) . '_host'] = $host;
        }
        foreach (MailLane::ordered() as $lane) {
            $this->chains->append($lane, $this->brevo, true);
            $this->chains->append($lane, $this->mailjet, true);
            $this->chains->append($lane, MailProvider::LOCAL_ID, $lane !== MailLane::Bulk);
        }
    }

    // ── The table ─────────────────────────────────────────────────────────

    /** D7: exact domains, then families, then the boxes' proposals. */
    public function testTheRowsFollowTheResolversOrder(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Google), $this->mailjet, $this->at());
        $this->rules->createManual(MailRoutingTarget::family(MailFamily::Microsoft), [], 7, $this->at());
        $this->rules->createManual(MailRoutingTarget::domain('zeta-exemple.be'), [], 7, $this->at());
        $this->rules->createManual(MailRoutingTarget::domain('alpha-exemple.be'), [], 7, $this->at());

        $groups = $this->service()->overview()['groups'];

        $this->assertSame(
            ['Domaines exacts', 'Familles', 'Proposé par les boîtes témoins'],
            array_column($groups, 'label')
        );
        $this->assertSame(['alpha-exemple.be', 'zeta-exemple.be'], array_column($groups[0]['rows'], 'label'));
        $this->assertSame(['Microsoft'], array_column($groups[1]['rows'], 'label'));
        $this->assertSame(['Google'], array_column($groups[2]['rows'], 'label'));
    }

    /**
     * Among the boxes' proposals too, an exact domain's comes first: the
     * resolver takes it over the family's, and a family's capitalised label
     * would otherwise sort above every domain.
     */
    public function testAnExactDomainsProposalComesBeforeAFamilysProposal(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Microsoft), $this->mailjet, $this->at());
        $this->rules->putSeed(MailRoutingTarget::domain('hotmail.com'), $this->mailjet, $this->at());

        $groups = array_column($this->service()->overview()['groups'], 'rows', 'label');

        $this->assertSame(
            ['hotmail.com', 'Microsoft'],
            array_column($groups['Proposé par les boîtes témoins'] ?? [], 'label')
        );
    }

    /**
     * D8: every cell shows the complete order — the chosen relay first and
     * marked as changed, an untouched lane on the usual order.
     */
    public function testACellShowsTheWholeOrderWithTheChosenRelayFirst(): void
    {
        $this->rules->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['transactional' => $this->mailjet],
            7,
            $this->at()
        );

        $row = $this->onlyRow();

        $this->assertSame(['Mailjet', 'Brevo', 'Envoi local'], $row['cells']['transactional']['order']);
        $this->assertTrue($row['cells']['transactional']['changed']);
        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $row['cells']['authentication']['order']);
        $this->assertFalse($row['cells']['authentication']['changed']);
        $this->assertSame(['Brevo', 'Mailjet'], $row['cells']['bulk']['order'], 'Local is off on Bulk.');
        $this->assertSame('Outlook, Hotmail, Live, MSN et domaines hébergés reconnus', $row['brands']);
    }

    /** A proposal touches the mailing lane only: it has no measure elsewhere. */
    public function testAProposalOnlyChangesTheMailingLane(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Google), $this->mailjet, $this->at());

        $row = $this->onlyRow();

        $this->assertTrue($row['cells']['bulk']['changed']);
        $this->assertFalse($row['cells']['authentication']['changed']);
        $this->assertFalse($row['cells']['transactional']['changed']);
        $this->assertSame('Mailjet', $row['proposal']);
        $this->assertFalse($row['manual']);
    }

    /**
     * D6: a relay switched off in its lane leaves the exception in place,
     * on the usual order, with a warning — and counted for the page and
     * the dashboard.
     */
    public function testAnExceptionNamingADisabledRelayIsKeptAndFlagged(): void
    {
        $this->rules->createManual(
            MailRoutingTarget::domain('ecole-exemple.be'),
            ['bulk' => MailProvider::LOCAL_ID],
            7,
            $this->at()
        );

        $row = $this->onlyRow();

        $this->assertTrue($row['inapplicable']);
        $this->assertFalse($row['cells']['bulk']['changed']);
        $this->assertSame(['Brevo', 'Mailjet'], $row['cells']['bulk']['order']);
        $this->assertStringContainsString(
            'Envoi local est désactivé dans cette voie',
            (string) $row['cells']['bulk']['warning']
        );
        $this->assertSame(
            ['id' => MailProvider::LOCAL_ID, 'name' => 'Envoi local', 'reason' => 'désactivé dans cette voie'],
            $row['stale']['bulk']
        );
        $this->assertSame(1, $this->service()->inapplicableCount());

        // The relay comes back: the exception works again, untouched.
        $this->chains->setEnabled(MailLane::Bulk, MailProvider::LOCAL_ID, true);
        $this->assertSame(0, $this->service()->inapplicableCount());
        $this->assertTrue($this->onlyRow()['cells']['bulk']['changed']);
    }

    public function testAnExceptionNamingADeletedRelayIsFlaggedToo(): void
    {
        $this->rules->createManual(
            MailRoutingTarget::family(MailFamily::Apple),
            ['authentication' => 999],
            7,
            $this->at()
        );

        $row = $this->onlyRow();

        $this->assertTrue($row['inapplicable']);
        $this->assertSame(
            'Le relais choisi a été supprimé : ordre habituel',
            $row['cells']['authentication']['warning']
        );
    }

    /**
     * A relay with no SMTP server is skipped by the send path, so an
     * exception naming it is inapplicable too (analysis §3.7), and the
     * usual order does not show it.
     */
    public function testAnExceptionNamingARelayWithNoSmtpServerIsFlagged(): void
    {
        $bare = $this->providers->create('Sendgrid', 100, 50, 10);
        $this->chains->append(MailLane::Transactional, $bare, true);
        $this->rules->createManual(
            MailRoutingTarget::family(MailFamily::Google),
            ['transactional' => $bare],
            7,
            $this->at()
        );

        $row = $this->onlyRow();

        $this->assertTrue($row['inapplicable']);
        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $row['cells']['transactional']['order']);
        $this->assertSame(
            "Sendgrid n'a pas de serveur SMTP : ordre habituel",
            $row['cells']['transactional']['warning']
        );
        $this->assertSame('sans serveur SMTP', $row['stale']['transactional']['reason']);
        $this->assertSame(1, $this->service()->inapplicableCount());
    }

    /**
     * A relay deleted, or taken out of the lane, cannot come back there: the
     * cell still warns, but the dialog does not offer it back — its select
     * is on « Ordre habituel », so a re-save clears the choice instead of
     * being refused forever.
     */
    public function testARelayGoneFromTheLaneIsNotOfferedBackInTheDialog(): void
    {
        $this->rules->createManual(
            MailRoutingTarget::family(MailFamily::Apple),
            ['authentication' => 999],
            7,
            $this->at()
        );

        $row = $this->onlyRow();

        $this->assertTrue($row['inapplicable']);
        $this->assertArrayNotHasKey('authentication', $row['stale']);
        $this->assertNull($row['values']['authentication']);
        $this->assertTrue($this->service()->update($row['id'], ['authentication' => ''], 7));
    }

    /**
     * An exact-domain exception on `gmail.com` is not the Google family:
     * the family's proposal still applies to googlemail.com and the rest,
     * so it stays a row of its own.
     */
    public function testAnExactDomainExceptionDoesNotHideTheFamilysProposal(): void
    {
        $this->rules->createManual(MailRoutingTarget::domain('gmail.com'), [], 7, $this->at());
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Google), $this->mailjet, $this->at());

        $groups = array_column($this->service()->overview()['groups'], 'rows', 'label');

        $this->assertCount(1, $groups['Proposé par les boîtes témoins'] ?? []);
    }

    /** A proposal under a person's exception never applies, so it is not a row. */
    public function testAProposalHiddenByAManualExceptionIsNotARow(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Google);
        $this->rules->createManual($target, [], 7, $this->at());
        $this->rules->putSeed($target, $this->mailjet, $this->at());

        $groups = $this->service()->overview()['groups'];

        $this->assertSame(['Familles'], array_column($groups, 'label'));
    }

    public function testTheDialogKnowsWhoChangedARuleAndWhichFamiliesAreTaken(): void
    {
        $accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $account = $accounts->create('responsable@exemple.be');
        $accounts->updateProfile($account->id, 'Camille', 'Martin');
        $this->rules->createManual(MailRoutingTarget::family(MailFamily::Yahoo), [], $account->id, $this->at());

        $overview = $this->service($accounts)->overview();

        $this->assertSame('Camille Martin', $overview['groups'][0]['rows'][0]['author']);
        $taken = array_column($overview['families'], 'taken', 'key');
        $this->assertTrue($taken['yahoo']);
        $this->assertFalse($taken['google']);
        $this->assertSame('Brevo, Mailjet', $overview['usual']['bulk']);
    }

    // ── Writing ───────────────────────────────────────────────────────────

    public function testADomainIsNormalisedAndStoredAsAnExactDomain(): void
    {
        $id = $this->service()->create('domain', '', ' Ecole-Exemple.BE. ', ['bulk' => (string) $this->mailjet], 7);

        $rule = $this->rules->find($id);
        $this->assertSame('ecole-exemple.be', $rule?->target->domain);
        $this->assertSame($this->mailjet, $rule?->providerFor(MailLane::Bulk));
        $this->assertNull($rule?->providerFor(MailLane::Authentication));
    }

    public function testAnAddressOrAnImplausibleDomainIsRefusedWithTheExample(): void
    {
        foreach (['parent@ecole-exemple.be', 'pas un domaine', '', 'sansextension'] as $typed) {
            try {
                $this->service()->create('domain', '', $typed, [], 7);
                $this->fail('« ' . $typed . ' » must be refused.');
            } catch (MailRoutingRuleException $refused) {
                $this->assertStringContainsString('ecole-exemple.be', $refused->getMessage());
            }
        }

        $this->assertSame(0, $this->rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL));
    }

    public function testAnUnknownFamilyOrKindIsRefused(): void
    {
        $this->expectException(MailRoutingRuleException::class);
        $this->service()->create('family', 'hotmail', '', [], 7);
    }

    /** The form only offers the lane's own relays; anything else is tampering. */
    public function testARelayOutsideItsLaneIsRefused(): void
    {
        $other = $this->providers->create('Hors voie', 100, 50, 10);
        $this->chains->append(MailLane::Bulk, $other, true);

        try {
            $this->service()->create('family', 'google', '', ['authentication' => (string) $other], 7);
            $this->fail('A relay that is not in the authentication lane must be refused.');
        } catch (MailRoutingRuleException $refused) {
            $this->assertStringContainsString('Authentification', $refused->getMessage());
        }

        $this->expectException(MailRoutingRuleException::class);
        $this->service()->create('family', 'google', '', ['bulk' => '12abc'], 7);
    }

    /** Re-saving an exception whose relay is off keeps the choice (D6). */
    public function testADisabledRelayOfTheLaneIsAccepted(): void
    {
        $id = $this->service()->create('family', 'google', '', ['bulk' => (string) MailProvider::LOCAL_ID], 7);

        $this->assertSame(MailProvider::LOCAL_ID, $this->rules->find($id)?->providerFor(MailLane::Bulk));
    }

    public function testASecondExceptionOnTheSameTargetIsRefused(): void
    {
        $this->service()->create('family', 'microsoft', '', [], 7);

        $this->expectException(MailRoutingRuleException::class);
        $this->service()->create('family', 'microsoft', '', [], 7);
    }

    /** « Enregistrer remplace leur proposition » — the mock-up's own words. */
    public function testSavingAnExceptionReplacesTheBoxesProposal(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Google);
        $this->rules->putSeed($target, $this->mailjet, $this->at());

        $this->service()->create('family', 'google', '', [], 7);

        $this->assertNull($this->rules->findFor($target, MailRoutingRule::ORIGIN_SEED));
    }

    public function testUpdatingAndDeletingAnException(): void
    {
        $service = $this->service();
        $id = $service->create('domain', '', 'ecole-exemple.be', ['bulk' => (string) $this->mailjet], 7);

        $this->assertTrue($service->update($id, ['transactional' => (string) $this->mailjet], 8));
        $rule = $this->rules->find($id);
        $this->assertNull($rule?->providerFor(MailLane::Bulk));
        $this->assertSame($this->mailjet, $rule?->providerFor(MailLane::Transactional));
        $this->assertSame(8, $rule?->updatedBy);

        $this->assertTrue($service->delete($id, 8));
        $this->assertFalse($service->delete($id, 8));
        $this->assertFalse($service->update($id, [], 8));
    }

    /** A proposal is withdrawn on « Boîtes témoins », never through these routes. */
    public function testAProposalCannotBeEditedOrDeletedAsAnException(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Google);
        $this->rules->putSeed($target, $this->mailjet, $this->at());
        $seedId = (int) $this->rules->findFor($target, MailRoutingRule::ORIGIN_SEED)?->id;

        $this->assertFalse($this->service()->update($seedId, [], 7));
        $this->assertFalse($this->service()->delete($seedId, 7));
        $this->assertNotNull($this->rules->findFor($target, MailRoutingRule::ORIGIN_SEED));
    }

    /**
     * A change the journal cannot record is not made: the rule, the
     * proposal it replaces and the line are one transaction.
     */
    public function testAChangeTheJournalCannotRecordIsRolledBack(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Google), $this->mailjet, $this->at());
        $kept = $this->rules->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['bulk' => $this->brevo],
            7,
            $this->at()
        );
        $failing = new class (new JournalRepository($this->pdo)) extends JournalService {
            public function log(
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ): void {
                throw new \RuntimeException('journal unavailable');
            }
        };
        $service = $this->service(null, $failing);

        foreach (
            [
                fn() => $service->create('family', MailFamily::Google->value, '', ['bulk' => (string) $this->brevo], 7),
                fn() => $service->update($kept, ['bulk' => (string) $this->mailjet], 7),
                fn() => $service->delete($kept, 7),
            ] as $change
        ) {
            try {
                $change();
                $this->fail('The journal failure must reach the caller.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('journal unavailable', $failure->getMessage());
            }
        }

        $rules = $this->rules->all();
        $this->assertCount(2, $rules);
        $kept = $this->rules->find($kept);
        $this->assertNotNull($kept);
        $this->assertSame($this->brevo, $kept->providerFor(MailLane::Bulk));
        $this->assertNotNull(
            $this->rules->findFor(MailRoutingTarget::family(MailFamily::Google), MailRoutingRule::ORIGIN_SEED)
        );
    }

    /**
     * One journal line per change, with the rule's number and its public
     * label — **never the domain**, which can name a family.
     */
    public function testEveryChangeIsJournalledWithoutTheDomain(): void
    {
        $service = $this->service();
        $id = $service->create('domain', '', 'dupont-famille.be', ['bulk' => (string) $this->mailjet], 7);
        $service->update($id, [], 7);
        $service->delete($id, 7);

        $statement = $this->pdo->prepare(
            'SELECT event_type, level, description, context FROM event_log WHERE event_type LIKE ? ORDER BY id'
        );
        $statement->execute(['mail_routing_rule_%']);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame(
            [RoutingExceptions::EVENT_CREATED, RoutingExceptions::EVENT_UPDATED, RoutingExceptions::EVENT_DELETED],
            array_column($rows, 'event_type')
        );
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('dupont', implode(' ', $row));
            $context = json_decode((string) $row['context'], true);
            $this->assertSame($id, $context['rule_id']);
            $this->assertSame('domaine exact', $context['target']);
        }
        $this->assertSame(['authentication' => null, 'transactional' => null, 'bulk' => 'Mailjet'], json_decode(
            (string) $rows[0]['context'],
            true
        )['relays']);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function service(
        ?UserAccountRepository $accounts = null,
        ?JournalService $journal = null
    ): RoutingExceptions {
        $settings = new SettingService(new SettingRepository($this->pdo));

        return new RoutingExceptions(
            $this->rules,
            $this->chains,
            new MailProviderDirectory($this->providers, new ProviderConnections($this->secrets), $settings),
            $journal ?? new JournalService(new JournalRepository($this->pdo)),
            $accounts,
            fn(): \DateTimeImmutable => $this->at()
        );
    }

    /** @return array<string, mixed> */
    private function onlyRow(): array
    {
        $groups = $this->service()->overview()['groups'];
        $this->assertCount(1, $groups);
        $this->assertCount(1, $groups[0]['rows']);

        return $groups[0]['rows'][0];
    }

    private function at(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-15 10:00:00');
    }
}
