<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailRoutingRule;
use Core\Mail\Transport\MailRoutingRuleException;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * `mail_routing_rules` (issue #1831): one row per target and per origin,
 * the domain encrypted, two ceilings of which only the seed one evicts.
 */
#[Group('database')]
class MailRoutingRuleRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private MailRoutingRuleRepository $rules;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->rules = new MailRoutingRuleRepository($this->pdo, $this->encryption);
    }

    public function testAManualExceptionKeepsItsTargetItsLanesAndItsAuthor(): void
    {
        $id = $this->rules->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['authentication' => 3, 'bulk' => 4],
            7,
            new \DateTimeImmutable('2026-12-15 10:00:00')
        );

        $rule = $this->rules->find($id);
        $this->assertNotNull($rule);
        $this->assertSame(MailFamily::Microsoft, $rule->target->family);
        $this->assertSame(MailRoutingRule::ORIGIN_MANUAL, $rule->origin);
        $this->assertSame(3, $rule->providerFor(MailLane::Authentication));
        $this->assertNull($rule->providerFor(MailLane::Transactional), 'An empty lane is the usual order.');
        $this->assertSame(4, $rule->providerFor(MailLane::Bulk));
        $this->assertSame(7, $rule->updatedBy);
        $this->assertSame('2026-12-15 10:00:00', $rule->updatedAt->format('Y-m-d H:i:s'));
    }

    /** **The domain is stored encrypted** (SECURITY.md §5): a personal domain can name a family. */
    public function testAnExactDomainIsStoredEncryptedAndReadBack(): void
    {
        $target = MailRoutingTarget::domain('dupont-famille.be');
        $id = $this->rules->createManual($target, [], 7, new \DateTimeImmutable());

        $read = $this->pdo->prepare('SELECT * FROM mail_routing_rules');
        $read->execute();
        $raw = $read->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($raw);
        foreach ($raw as $column => $value) {
            $this->assertStringNotContainsString('dupont', (string) $value, $column . ' must not hold the domain');
        }
        $this->assertSame('dupont-famille.be', $this->rules->find($id)?->target->domain);
        // Its own context: a ciphertext moved from another table does not read here.
        $this->assertSame(
            'dupont-famille.be',
            $this->encryption->decrypt((string) $raw['domain_encrypted'], 'mail_routing_rules.domain')
        );
    }

    public function testOneManualExceptionPerTarget(): void
    {
        $this->rules->createManual(MailRoutingTarget::domain('famille.be'), [], 7, new \DateTimeImmutable());

        $this->expectException(MailRoutingRuleException::class);
        $this->rules->createManual(MailRoutingTarget::domain('Famille.BE'), [], 7, new \DateTimeImmutable());
    }

    /**
     * **A row above the ceilings is still read.** Two writes at once can
     * leave one more rule than the ceilings allow; the resolver must not
     * lose a seed proposal for it.
     */
    public function testARuleAboveTheCeilingsIsStillRead(): void
    {
        $now = new \DateTimeImmutable();
        for ($i = 0; $i < MailRoutingRuleRepository::MANUAL_MAXIMUM; $i++) {
            $this->rules->createManual(MailRoutingTarget::domain('famille-' . $i . '.be'), [], 7, $now);
        }
        // One more manual rule, as a race past the ceiling check would leave it.
        $this->pdo->prepare(
            "INSERT INTO mail_routing_rules (target_key, target_kind, family, origin, updated_at)
             VALUES ('family:google', 'family', 'google', 'manual', '2026-01-01 00:00:00')"
        )->execute();
        for ($i = 0; $i < MailRoutingRuleRepository::SEED_MAXIMUM; $i++) {
            $this->rules->putSeed(MailRoutingTarget::domain('temoin-' . $i . '.be'), 2, $now);
        }

        $all = $this->rules->all();
        $expected = MailRoutingRuleRepository::MANUAL_MAXIMUM + 1 + MailRoutingRuleRepository::SEED_MAXIMUM;
        $this->assertCount($expected, $all);
        $this->assertSame(MailRoutingRule::ORIGIN_SEED, $all[array_key_last($all)]->origin);
    }

    /** Its refusals are written for the page, and `UserFacingMessage` keeps them. */
    public function testTheRefusalsReachThePageAsWritten(): void
    {
        foreach ([MailRoutingRuleException::duplicate(), MailRoutingRuleException::limitReached(), MailRoutingRuleException::busy()] as $refusal) {
            $this->assertSame(
                $refusal->getMessage(),
                \Core\Exception\UserFacingMessage::from($refusal, 'repli générique')
            );
        }
    }

    /** A manual exception and a seed proposal on the same target are two rows. */
    public function testAManualExceptionAndASeedProposalCoexistOnOneTarget(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Google);
        $this->rules->createManual($target, ['authentication' => 1], 7, new \DateTimeImmutable());
        $this->assertTrue($this->rules->putSeed($target, 2, new \DateTimeImmutable()));

        $this->assertCount(2, $this->rules->all());
        $this->assertSame(MailRoutingRule::ORIGIN_MANUAL, $this->rules->all()[0]->origin, 'Manual first.');
    }

    /**
     * **A person's exception is never evicted**: past the ceiling the new
     * one is refused, the existing ones all stay.
     */
    public function testTheManualCeilingRefusesRatherThanEvicts(): void
    {
        for ($i = 0; $i < MailRoutingRuleRepository::MANUAL_MAXIMUM; $i++) {
            $this->rules->createManual(MailRoutingTarget::domain('d' . $i . '.be'), [], 7, new \DateTimeImmutable());
        }

        try {
            $this->rules->createManual(MailRoutingTarget::domain('un-de-trop.be'), [], 7, new \DateTimeImmutable());
            $this->fail('The ceiling must refuse.');
        } catch (MailRoutingRuleException $refused) {
            $this->assertStringContainsString('nombre maximal', $refused->getMessage());
        }
        $this->assertSame(
            MailRoutingRuleRepository::MANUAL_MAXIMUM,
            $this->rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL)
        );
    }

    /** The seed proposals make way for new ones, oldest first. */
    public function testTheSeedCeilingEvictsTheOldestProposal(): void
    {
        $start = new \DateTimeImmutable('2026-01-01 00:00:00');
        for ($i = 0; $i <= MailRoutingRuleRepository::SEED_MAXIMUM; $i++) {
            $at = $start->modify('+' . $i . ' minutes');
            $this->rules->putSeed(MailRoutingTarget::domain('d' . $i . '.be'), 1, $at);
        }

        $this->assertSame(
            MailRoutingRuleRepository::SEED_MAXIMUM,
            $this->rules->countByOrigin(MailRoutingRule::ORIGIN_SEED)
        );
        $this->assertNull($this->rules->findFor(MailRoutingTarget::domain('d0.be'), MailRoutingRule::ORIGIN_SEED));
        $this->assertNotNull($this->rules->findFor(MailRoutingTarget::domain('d1.be'), MailRoutingRule::ORIGIN_SEED));
    }

    public function testASeedProposalIsReplacedNotDuplicated(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Microsoft);
        $this->assertTrue($this->rules->putSeed($target, 1, new \DateTimeImmutable()));
        $this->assertFalse($this->rules->putSeed($target, 1, new \DateTimeImmutable()), 'Same relay: no change.');
        $this->assertTrue($this->rules->putSeed($target, 2, new \DateTimeImmutable()));

        $this->assertSame(1, $this->rules->countByOrigin(MailRoutingRule::ORIGIN_SEED));
        $this->assertSame(
            2,
            $this->rules->findFor($target, MailRoutingRule::ORIGIN_SEED)?->providerFor(MailLane::Bulk)
        );
    }

    public function testUpdatingAndDeletingTouchManualRowsOnly(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Microsoft);
        $id = $this->rules->createManual($target, ['bulk' => 1], 7, new \DateTimeImmutable());
        $this->rules->putSeed($target, 2, new \DateTimeImmutable());
        $seedId = $this->rules->findFor($target, MailRoutingRule::ORIGIN_SEED)?->id;
        $this->assertNotNull($seedId);

        $this->assertTrue($this->rules->updateManual($id, ['transactional' => 3], 8, new \DateTimeImmutable()));
        $this->assertTrue($this->rules->updateManual($id, ['transactional' => 3], 8, new \DateTimeImmutable()));
        $updated = $this->rules->find($id);
        $this->assertNull($updated?->providerFor(MailLane::Bulk));
        $this->assertSame(3, $updated?->providerFor(MailLane::Transactional));
        $this->assertSame(8, $updated?->updatedBy);

        $this->assertFalse($this->rules->updateManual($seedId, ['bulk' => 9], 8, new \DateTimeImmutable()));
        $this->assertFalse($this->rules->deleteManual($seedId));
        $this->assertTrue($this->rules->deleteManual($id));
        $this->assertFalse($this->rules->deleteManual($id));
        $seed = $this->rules->findFor($target, MailRoutingRule::ORIGIN_SEED);
        $this->assertSame(2, $seed?->providerFor(MailLane::Bulk));
    }

    public function testDeletingASeedProposalLeavesTheManualException(): void
    {
        $target = MailRoutingTarget::family(MailFamily::Microsoft);
        $this->rules->createManual($target, [], 7, new \DateTimeImmutable());
        $this->rules->putSeed($target, 2, new \DateTimeImmutable());

        $this->assertTrue($this->rules->deleteSeed($target));
        $this->assertFalse($this->rules->deleteSeed($target));
        $this->assertNotNull($this->rules->findFor($target, MailRoutingRule::ORIGIN_MANUAL));
    }

    /** A row that cannot be read costs its own rule, never the whole list. */
    public function testAnUnreadableRowIsLeftOutRatherThanThrown(): void
    {
        $this->rules->createManual(MailRoutingTarget::family(MailFamily::Google), [], 7, new \DateTimeImmutable());
        $this->pdo->prepare(
            "INSERT INTO mail_routing_rules (target_key, target_kind, family, origin, updated_at)
             VALUES ('family:aol', 'family', 'aol', 'manual', '2026-01-01 00:00:00')"
        )->execute();
        $this->pdo->prepare(
            "INSERT INTO mail_routing_rules (target_key, target_kind, domain_encrypted, origin, updated_at)
             VALUES ('domain:x', 'domain', 'pas-un-chiffre', 'manual', '2026-01-01 00:00:00')"
        )->execute();

        $rules = $this->rules->all();
        $this->assertCount(1, $rules);
        $this->assertSame(MailFamily::Google, $rules[0]->target->family);
    }
}
