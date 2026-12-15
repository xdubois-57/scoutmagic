<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Mail\Transport\DomainPreferences;
use Core\Mail\Transport\MailboxProviderRepository;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Mail\Transport\RoutingDecision;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Which relay a recipient tries first, on each lane — the one resolver of
 * the send path (roadmap IT-07, issue #1831).
 *
 * **Most of this file is about what a preference may NOT do.** It sits on
 * the path every message takes, so the interesting failures are not « the
 * wrong relay was preferred » — they are « a message did not leave » and
 * « a rule reached a recipient it was not written for ».
 */
#[Group('database')]
class DomainPreferencesTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private MailRoutingRuleRepository $rules;
    private MailboxProviderRepository $cache;
    private DomainPreferences $preferences;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->rules = new MailRoutingRuleRepository($this->pdo, $this->encryption);
        $this->cache = new MailboxProviderRepository($this->pdo, $this->encryption);
        $this->preferences = $this->fresh();
    }

    private function fresh(): DomainPreferences
    {
        return new DomainPreferences($this->rules, $this->cache);
    }

    private function provider(int $id, string $name): MailProvider
    {
        return new MailProvider(
            id: $id,
            name: $name,
            host: 'smtp.' . strtolower($name) . '.test',
            port: 587,
            username: 'unite',
            dailyQuota: null,
            batchSize: 50,
            batchIntervalMinutes: 10
        );
    }

    /** @return array<int, MailProvider> */
    private function chain(): array
    {
        return [$this->provider(1, 'Brevo'), $this->provider(2, 'Mailjet'), $this->provider(0, 'Envoi local')];
    }

    /** @param array<int, MailProvider> $candidates @return list<string> */
    private function names(array $candidates): array
    {
        return array_map(static fn(MailProvider $p): string => $p->name, $candidates);
    }

    /** @return list<string> */
    private function order(MailLane $lane, string $recipient, ?DomainPreferences $preferences = null): array
    {
        return $this->names(($preferences ?? $this->fresh())->reorder($this->chain(), $lane, $recipient));
    }

    /** @param array<string, ?int> $providers */
    private function manual(MailRoutingTarget $target, array $providers): int
    {
        return $this->rules->createManual($target, $providers, 7, new \DateTimeImmutable());
    }

    private function allLanes(int $providerId): array
    {
        return ['authentication' => $providerId, 'transactional' => $providerId, 'bulk' => $providerId];
    }

    // ── No rule ──────────────────────────────────────────────────────────

    public function testWithoutAnyRuleEveryLaneKeepsItsOrder(): void
    {
        foreach (MailLane::ordered() as $lane) {
            $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order($lane, 'parent@hotmail.com'));
        }
    }

    // ── A family rule, on all three lanes (D1) ───────────────────────────

    /**
     * **The Microsoft rule reaches Hotmail from the very first message**,
     * through the public aliases — before the MX task has ever read
     * « hotmail.com » (finding C1).
     */
    public function testAFamilyRuleReachesItsPublicAliasesOnEveryLane(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));

        foreach (MailLane::ordered() as $lane) {
            foreach (['parent@hotmail.com', 'parent@outlook.be', 'parent@live.fr', 'parent@msn.com'] as $address) {
                $this->assertSame(
                    ['Mailjet', 'Brevo', 'Envoi local'],
                    $this->order($lane, $address),
                    $address . ' on ' . $lane->value
                );
            }
        }
    }

    public function testAFamilyRuleReachesAPersonalDomainTheMxCacheAttributesToIt(): void
    {
        $this->cache->note('famille.be', new \DateTimeImmutable());
        $this->cache->recordResolved('famille.be', 'outlook.com', new \DateTimeImmutable());
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), ['bulk' => 2]);

        $decision = $this->fresh()->decide(MailLane::Bulk, 'parent@famille.be');

        $this->assertSame(RoutingDecision::SOURCE_MANUAL_FAMILY, $decision->source);
        $this->assertSame(RoutingDecision::FAMILY_VIA_MX, $decision->familyVia);
        $this->assertSame(['Mailjet', 'Brevo', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@famille.be'));
    }

    public function testAnotherFamilyKeepsItsRoute(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));

        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@gmail.com'));
        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@famille.be'));
    }

    /** Never a suffix nor a substring: « hotmail.com.example » is nobody's Hotmail. */
    public function testAFamilyIsMatchedExactlyNeverBySuffix(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));

        foreach (['parent@hotmail.com.example', 'parent@myhotmail.com', 'parent@sub.hotmail.com'] as $address) {
            $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, $address), $address);
        }
    }

    // ── Order of resolution (D2, D7) ─────────────────────────────────────

    public function testAnExactDomainOutranksItsFamily(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));
        $this->manual(MailRoutingTarget::domain('hotmail.be'), $this->allLanes(0));

        $this->assertSame(['Envoi local', 'Brevo', 'Mailjet'], $this->order(MailLane::Bulk, 'parent@hotmail.be'));
        $this->assertSame(['Mailjet', 'Brevo', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@hotmail.com'));
    }

    /**
     * **« Ordre par défaut » has one meaning: the lane's usual order** (D2).
     * An exception on the exact domain whose bulk column is empty stops the
     * family rule AND the seed proposal for that recipient.
     */
    public function testAnExceptionLaneLeftEmptyIsTheUsualOrderNotTheFamilyNorTheSeeds(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Microsoft), 0, new \DateTimeImmutable());
        $this->manual(MailRoutingTarget::domain('hotmail.be'), ['transactional' => 0]);

        $decision = $this->fresh()->decide(MailLane::Bulk, 'parent@hotmail.be');
        $this->assertSame(RoutingDecision::SOURCE_MANUAL_DOMAIN, $decision->source);
        $this->assertNull($decision->providerId);
        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@hotmail.be'));
        $this->assertSame(
            ['Envoi local', 'Brevo', 'Mailjet'],
            $this->order(MailLane::Transactional, 'parent@hotmail.be')
        );
    }

    public function testAManualFamilyRuleOutranksTheSeedsEvenWithItsBulkColumnEmpty(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Microsoft), 0, new \DateTimeImmutable());
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), ['authentication' => 2]);

        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@hotmail.com'));
    }

    public function testWithoutAManualRuleTheSeedsDecideOnTheMailingLane(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Microsoft), 2, new \DateTimeImmutable());

        $decision = $this->fresh()->decide(MailLane::Bulk, 'parent@hotmail.com');
        $this->assertSame(RoutingDecision::SOURCE_SEED, $decision->source);
        $this->assertSame(['Mailjet', 'Brevo', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@hotmail.com'));
    }

    /** The seed boxes only measure mailings, so they only route mailings. */
    public function testTheSeedsNeverReachTheAuthenticationOrTransactionalLanes(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Microsoft), 2, new \DateTimeImmutable());

        foreach ([MailLane::Authentication, MailLane::Transactional] as $lane) {
            $decision = $this->fresh()->decide($lane, 'parent@hotmail.com');
            $this->assertSame(RoutingDecision::SOURCE_NONE, $decision->source);
            $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order($lane, 'parent@hotmail.com'));
        }
    }

    public function testASeedProposalOnTheExactDomainOutranksOneOnTheFamily(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Microsoft), 2, new \DateTimeImmutable());
        $this->rules->putSeed(MailRoutingTarget::domain('hotmail.be'), 0, new \DateTimeImmutable());

        $this->assertSame(['Envoi local', 'Brevo', 'Mailjet'], $this->order(MailLane::Bulk, 'parent@hotmail.be'));
    }

    // ── What a preference may not do ─────────────────────────────────────

    /** A relay the lane did not offer (disabled, out of quota, breaker open) is never conjured back. */
    public function testAPreferenceForARelayTheLaneDidNotOfferChangesNothing(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(9));

        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@hotmail.com'));
    }

    /** One candidate is never reordered — the breaker's last-candidate rule stays whole. */
    public function testALaneOfOneIsLeftAlone(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));
        $only = [$this->provider(1, 'Brevo')];

        $this->assertSame($only, $this->fresh()->reorder($only, MailLane::Bulk, 'parent@hotmail.com'));
    }

    public function testReorderingNeverLosesACandidate(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(0));

        $reordered = $this->fresh()->reorder($this->chain(), MailLane::Authentication, 'parent@hotmail.com');
        $this->assertSame(['Envoi local', 'Brevo', 'Mailjet'], $this->names($reordered));
        $this->assertCount(3, $reordered);
    }

    public function testAnAddressWithoutADomainMatchesNoRule(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));

        $this->assertSame(RoutingDecision::SOURCE_NONE, $this->fresh()->decide(MailLane::Bulk, 'nobody')->source);
        $this->assertSame(['Brevo', 'Mailjet', 'Envoi local'], $this->order(MailLane::Bulk, 'nobody'));
    }

    public function testCaseSpacingAndAFinalDotAreOneDomain(): void
    {
        $this->manual(MailRoutingTarget::domain(' Famille.BE. '), $this->allLanes(2));

        $this->assertSame(['Mailjet', 'Brevo', 'Envoi local'], $this->order(MailLane::Bulk, 'Parent@FAMILLE.be'));
    }

    public function testAnInternationalisedDomainMatchesItsAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            $this->markTestSkipped('intl is not installed: the screen asks for the xn-- form.');
        }

        $this->manual(MailRoutingTarget::domain('société.be'), $this->allLanes(2));

        $this->assertSame(
            ['Mailjet', 'Brevo', 'Envoi local'],
            $this->order(MailLane::Bulk, 'parent@xn--socit-esab.be')
        );
        $this->assertSame(['Mailjet', 'Brevo', 'Envoi local'], $this->order(MailLane::Bulk, 'parent@société.be'));
    }

    // ── Reading the rules ─────────────────────────────────────────────────

    /**
     * **A mailing of four hundred makes one read, not four hundred**: the
     * rules are kept for a minute per process — and read again after it.
     */
    public function testTheRulesAreReadOncePerMinute(): void
    {
        $now = 1_000_000;
        $preferences = new DomainPreferences($this->rules, $this->cache, static function () use (&$now): int {
            return $now;
        });
        $this->assertSame([], $preferences->rules());

        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));
        $now += DomainPreferences::CACHE_SECONDS - 1;
        $this->assertSame([], $preferences->rules(), 'Still the copy read a moment ago.');

        $now += 1;
        $this->assertCount(1, $preferences->rules(), 'Read again once the minute is over.');
    }

    /**
     * **An unreadable rules table is the caller's to absorb**, and the MX
     * cache gone is « no family » — never an exception from the cache.
     */
    public function testAnUnreadableMxCacheIsNoFamilyAndThePublicAliasesStillApply(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->allLanes(2));
        $this->cache->note('famille.be', new \DateTimeImmutable());
        $this->cache->recordResolved('famille.be', 'outlook.com', new \DateTimeImmutable());
        $this->pdo->prepare('DROP TABLE mail_domain_providers')->execute();

        $preferences = new DomainPreferences(
            $this->rules,
            new MailboxProviderRepository($this->pdo, $this->encryption)
        );

        $this->assertSame('famille.be', $preferences->providerOf(' Famille.BE '));
        $this->assertSame(
            ['Brevo', 'Mailjet', 'Envoi local'],
            $this->order(MailLane::Bulk, 'parent@famille.be', $preferences)
        );
        $this->assertSame(
            ['Mailjet', 'Brevo', 'Envoi local'],
            $this->order(MailLane::Bulk, 'parent@hotmail.com', $preferences)
        );
    }

    /** Every lane notes its domains, so a personal domain that only receives sign-in links gets its family. */
    public function testEveryLaneNotesTheRecipientDomain(): void
    {
        $this->fresh()->reorder($this->chain(), MailLane::Authentication, 'parent@famille.be');

        $due = (new MailboxProviderRepository($this->pdo, $this->encryption))->due(
            new \DateTimeImmutable(),
            new \DateTimeImmutable(),
            10
        );
        $this->assertSame(['famille.be'], array_column($due, 'domain'));
    }

    // ── The seed boxes' side ──────────────────────────────────────────────

    public function testTheSeedSideSpeaksInSeedKeys(): void
    {
        $preferences = $this->fresh();
        $this->assertTrue($preferences->prefer('outlook.com', 2));
        $this->assertTrue($preferences->prefer('skynet.be', 0));

        $this->assertSame(['outlook.com' => 2, 'skynet.be' => 0], $preferences->all());
        $this->assertSame(2, $preferences->forDomain('outlook.com'));
        $this->assertFalse($preferences->prefer('outlook.com', 2), 'The same proposal twice changes nothing.');
        $this->assertTrue($preferences->forget('outlook.com'));
        $this->assertFalse($preferences->forget('outlook.com'));
        $this->assertNull($preferences->forDomain('outlook.com'));
    }

    /** The seed boxes never write over a person's choice (D2, roadmap lot A). */
    public function testTheSeedsAbstainInFrontOfAManualRule(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), ['authentication' => 2]);
        $preferences = $this->fresh();

        $this->assertTrue($preferences->hasManualRule('outlook.com'));
        $this->assertFalse($preferences->prefer('outlook.com', 2));
        $this->assertSame([], $preferences->all());
        $this->assertFalse($preferences->hasManualRule('gmail.com'));
    }

    public function testSomethingThatIsNotADomainIsNeverAProposal(): void
    {
        $preferences = $this->fresh();

        foreach (['', '-bad.com', 'no spaces.com', 'localhost', str_repeat('a', 64) . '.com'] as $key) {
            $this->assertFalse($preferences->prefer($key, 2), var_export($key, true));
        }
        $this->assertSame([], $preferences->all());
    }
}
