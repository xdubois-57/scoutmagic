<?php

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailException;
use Core\Mail\MailPurpose;
use Core\Mail\MailService;
use Core\Mail\MailSendingSuspendedException;
use Core\Mail\SuspendedMailTransport;
use Core\Mail\MailTransportInterface;
use Core\Mail\Transport\DeferredMailQueue;
use Core\Mail\Transport\DeferredMailRepository;
use Core\Mail\Transport\DomainPreferences;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\LaneExhaustedException;
use Core\Mail\Transport\ProviderHealth;
use Core\Mail\Transport\MailReserve;
use Core\Mail\Transport\ProviderHealthRepository;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\MailTransportChain;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\SendCounterRepository;
use Core\Mail\Transport\TransportConfigurator;
use Core\Security\EncryptionService;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The chain that removes the site's single point of failure
 * (ARCHITECTURE.md §8.106).
 *
 * The failure it exists for is not hypothetical and it is not about
 * mail: one relay carried everything, so a relay that stopped answering
 * — or spent its free daily quota on a mailing to four hundred parents —
 * took the sign-in links down with it, and nobody could log in to repair
 * anything. Every case below is one half of that.
 *
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MailTransportChainTest extends TestCase
{
    /**
     * Google's daily sending limit as PHPMailer reports a refusal at RCPT
     * TO (Google Workspace, « Gmail SMTP errors and codes »): « recipients
     * failed » in front, the enhanced code appended at the end.
     */
    private const GMAIL_QUOTA = 'SMTP Error: The following recipients failed: [adresse]: Daily user sending limit'
        . ' exceeded. SMTP server error: RCPT TO command failed Detail: Daily user sending limit exceeded.'
        . ' SMTP code: 550 Additional SMTP info: 5.4.5';

    private \PDO $pdo;
    private MailProviderRepository $providers;
    private LaneChainRepository $chains;
    private SendCounterRepository $counters;
    private SettingService $settings;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->providers = new MailProviderRepository($this->pdo);
        $this->chains = new LaneChainRepository($this->pdo);
        $this->counters = new SendCounterRepository($this->pdo);
        $this->settings = new SettingService(new SettingRepository($this->pdo));
    }

    // ── falling back ──────────────────────────────────────────────────

    public function testItFallsBackToTheNextProviderWhenTheFirstOneRefuses(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);

        $delivery = $this->recordingTransport(refuseHosts: ['smtp.premier.test']);
        $this->chain($delivery)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.premier.test', 'smtp.second.test'],
            $delivery->attemptedHosts,
            'The first relay is tried, refuses, and the second carries the message.'
        );
        $this->assertSame(0, $this->counters->totalForProvider($first), 'A refusal counts nothing.');
        $this->assertSame(1, $this->counters->totalForProvider($second));
    }

    /**
     * **Which relay accepted the message, once** (#1831, C4): what a seed
     * copy records so a measurement says which relay it measured. The relay
     * that refused is not the answer, and a second read finds nothing.
     */
    public function testItTellsTheSenderWhichRelayAcceptedTheMessageOnce(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);
        $mail = $this->message();

        $this->chain($this->recordingTransport(refuseHosts: ['smtp.premier.test']))
            ->deliver($mail, MailPurpose::Bulk);

        $this->assertSame($second, MailTransportChain::takeAcceptingRelay($mail));
        $this->assertNull(MailTransportChain::takeAcceptingRelay($mail), 'Read once.');
    }

    /** No chain laid down: the configured transport carried it, and no relay is claimed. */
    public function testItNamesNoRelayWhenNoChainCarriedTheMessage(): void
    {
        $mail = $this->message();

        $this->chain($this->recordingTransport())->deliver($mail, MailPurpose::Bulk);

        $this->assertNull(MailTransportChain::takeAcceptingRelay($mail));
    }

    public function testItStepsOverAProviderThatHasSpentItsDailyQuota(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test', dailyQuota: 2);
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $this->counters->increment($first, MailLane::Bulk);
        $this->counters->increment($first, MailLane::Bulk);

        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::Bulk);

        $this->assertSame(
            ['smtp.second.test'],
            $delivery->attemptedHosts,
            'A spent quota is not a failure — the exhausted relay is never even tried.'
        );
    }

    /**
     * A quota counts the provider's whole day, not one lane of it.
     *
     * The mailing is exactly what spends a free relay's allowance, and
     * the sign-in links share that allowance. Counting per lane would
     * make the authentication lane believe a relay was fresh the moment a
     * publipostage had emptied it.
     */
    public function testAQuotaCountsEveryLaneOfThatProvider(): void
    {
        $relay = $this->addRelay('Unique', 'smtp.unique.test', dailyQuota: 1);
        $this->enable(MailLane::Bulk, [$relay, MailProvider::LOCAL_ID]);
        $this->enable(MailLane::Authentication, [$relay, MailProvider::LOCAL_ID]);

        $this->counters->increment($relay, MailLane::Bulk);

        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame([''], $delivery->attemptedHosts, 'The local send took over — the relay is spent.');
    }

    public function testEveryProviderRefusingIsAnError(): void
    {
        $only = $this->addRelay('Unique', 'smtp.unique.test');
        $this->enable(MailLane::Transactional, [$only]);

        $this->expectException(\RuntimeException::class);
        $this->chain($this->recordingTransport(refuseHosts: ['smtp.unique.test']))
            ->deliver($this->message(), MailPurpose::Ordinary);
    }

    // ── the lanes are separate ────────────────────────────────────────

    /**
     * The whole point of three chains: what the mailing lane does cannot
     * reach the authentication one.
     */
    public function testAMailingDoesNotTouchTheAuthenticationChain(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Authentication, [$relay]);
        $this->enable(MailLane::Bulk, [MailProvider::LOCAL_ID]);

        $delivery = $this->recordingTransport();
        $chain = $this->chain($delivery);
        $chain->deliver($this->message(), MailPurpose::Bulk);
        $chain->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(['', 'smtp.relais.test'], $delivery->attemptedHosts);
    }

    /**
     * The cadence is a property of the mailing lane and of nothing else
     * (D6): an authentication or transactional message leaves
     * immediately, whatever a provider's batch size says.
     *
     * Three sign-in links in a row through a provider whose batch size is
     * 1 — all three go out, in the same call sequence, with nothing held
     * back.
     */
    public function testCadenceIsIgnoredOutsideTheMailingLane(): void
    {
        $relay = $this->addRelay('Lent', 'smtp.lent.test', batchSize: 1, batchIntervalMinutes: 60);
        $this->enable(MailLane::Authentication, [$relay]);
        $this->enable(MailLane::Transactional, [$relay]);

        $delivery = $this->recordingTransport();
        $chain = $this->chain($delivery);
        $chain->deliver($this->message(), MailPurpose::MagicLink);
        $chain->deliver($this->message(), MailPurpose::MagicLink);
        $chain->deliver($this->message(), MailPurpose::Ordinary);

        $this->assertCount(3, $delivery->attemptedHosts);
        $this->assertSame(3, $this->counters->totalForProvider($relay));
    }

    // ── degradation ───────────────────────────────────────────────────

    /**
     * A chain that cannot be read is not an empty chain.
     *
     * On an installation whose tables do not exist yet — a setup wizard
     * mid-flight — refusing to send would be the wrong answer: the
     * message goes out through whatever MailService had already
     * configured, exactly as before any of this existed.
     */
    public function testAnInstallationWithNoChainAtAllStillSends(): void
    {
        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::Ordinary);

        $this->assertCount(1, $delivery->attemptedHosts, 'No chain means "send as before", never "refuse".');
    }

    /**
     * The same three states of the chain, reached the other way: not « no
     * chain laid down » but « the chain cannot be read at all ».
     *
     * A table a migration has not created yet, an account whose SELECT
     * grant was never applied: `candidates()` answers null for that just
     * as it does for an empty chain, so an unreadable chain is « send as
     * before » and not the configured-and-unusable error above. That is
     * the right choice — a sign-in link must not wait for a migration —
     * but it IS a choice, and a test asserting only that the message went
     * out would be equally true of the empty chain covered above.
     *
     * Hence the two halves. The first delivery establishes that this
     * installation has a chain and is routed by it; the second, after the
     * table is gone, records `localhost` — PHPMailer's untouched default,
     * never anything the chain chose — which is the observable signature
     * of the fallback: `TransportConfigurator::apply()` was not reached,
     * so the message left through the transport `MailService` had already
     * configured.
     */
    public function testAChainThatCannotBeReadSendsTheMessageTheWayItWentBeforeTheChainExisted(): void
    {
        $relay = $this->addRelay('Premier', 'smtp.premier.test');
        $this->enable(MailLane::Authentication, [$relay]);

        $delivery = $this->recordingTransport();
        $chain = $this->chain($delivery);
        $chain->deliver($this->message(), MailPurpose::MagicLink);

        // The first statement `candidates()` runs is this lane's own read,
        // so the failure lands there rather than on the directory or the
        // counters. Reusing the chain is safe for that precise reason and
        // no other: `LaneChainRepository` caches nothing, while the
        // directory memoises and the settings cache survives — which is
        // what makes `preferred()`'s own branch reachable further down.
        $this->pdo->prepare('DROP TABLE mail_lane_entries')->execute();
        $chain->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.premier.test', 'localhost'],
            $delivery->attemptedHosts,
            'Routed by the chain while it was readable; sent with no relay applied once it was not.'
        );
    }

    /**
     * The third state of the chain, and the one the other two are easy to
     * confuse it with: the lane IS configured, and nothing in it can
     * carry a message. That is an administrator's mistake rather than an
     * installation mid-flight, so it is an error — never a quiet
     * delegation to the relay the chain was built to stop using.
     */
    public function testALaneWhoseEveryEntryIsDisabledIsAnErrorRatherThanADelegation(): void
    {
        $relay = $this->addRelay('Désactivé partout', 'smtp.off.test');
        $this->chains->append(MailLane::Transactional, $relay, false);
        $this->chains->append(MailLane::Transactional, MailProvider::LOCAL_ID, false);

        $delivery = $this->recordingTransport();

        try {
            $this->chain($delivery)->deliver($this->message(), MailPurpose::Ordinary);
            $this->fail('A lane with no usable entry must refuse rather than send.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Transactionnel', $e->getMessage());
        }

        $this->assertSame([], $delivery->attemptedHosts, 'Nothing was attempted.');
    }

    public function testADisabledEntryIsNeverTried(): void
    {
        $first = $this->addRelay('Désactivé', 'smtp.off.test');
        $second = $this->addRelay('Actif', 'smtp.on.test');
        $this->chains->append(MailLane::Transactional, $first, false);
        $this->chains->append(MailLane::Transactional, $second, true);

        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::Ordinary);

        $this->assertSame(['smtp.on.test'], $delivery->attemptedHosts);
    }

    /**
     * A relay somebody added and never finished configuring is skipped
     * rather than tried: PHPMailer with an empty Host fails slowly, and
     * the lane behind it would pay for it on every message.
     */
    public function testARelayWithNoHostIsSkipped(): void
    {
        $unconfigured = $this->providers->create('Jamais fini', null, 50, 10);
        $this->chains->append(MailLane::Transactional, $unconfigured, true);
        $this->chains->append(MailLane::Transactional, MailProvider::LOCAL_ID, true);

        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::Ordinary);

        $this->assertSame([''], $delivery->attemptedHosts);
    }

    // ── helpers ───────────────────────────────────────────────────────

    /** @var array<string, string> */
    private array $secrets = [];

    // ── routing by recipient domain (roadmap IT-07, D13) ──────────────

    /**
     * A decision taken on the « Boîtes témoins » page reaches the send
     * path, and reaches it on the mailing lane.
     */
    public function testTheMailingLaneTriesThisDomainsPreferredRelayFirst(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second))
            ->deliver($this->message('famille@gmail.com'), MailPurpose::Bulk);

        $this->assertSame(['smtp.second.test'], $delivery->attemptedHosts);
    }

    /**
     * **The seed boxes only route mailings.** They measure nothing else, so
     * a proposal of theirs never reaches a sign-in link.
     */
    public function testASeedProposalNeverReachesAMagicLink(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);

        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second))
            ->deliver($this->message('famille@gmail.com'), MailPurpose::MagicLink);

        $this->assertSame(['smtp.premier.test'], $delivery->attemptedHosts);
    }

    /**
     * **A manual exception reaches the authentication lane** (issue #1831,
     * decision D1, which rewrites D13), and the journal says which relay
     * and which rule the message took — never the address nor the domain.
     */
    public function testAManualExceptionRoutesAnAccountAccessMessageAndJournalsTheRoad(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $rules = $this->rules();
        $id = $rules->createManual(
            \Core\Mail\Transport\MailRoutingTarget::family(\Core\Mail\Transport\MailFamily::Microsoft),
            ['authentication' => $second],
            7,
            new \DateTimeImmutable()
        );

        foreach ([MailPurpose::MagicLink, MailPurpose::AccountAccess] as $purpose) {
            $delivery = $this->recordingTransport();
            $this->chain($delivery, preferences: new DomainPreferences($rules))
                ->deliver($this->message('famille@hotmail.com'), $purpose);
            $this->assertSame(['smtp.second.test'], $delivery->attemptedHosts, $purpose->value);
        }

        $statement = $this->pdo->prepare(
            "SELECT level, context FROM event_log WHERE event_type = 'mail_account_access_routed'"
        );
        $statement->execute();
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows, 'One line per account-access message.');
        $context = json_decode((string) $rows[0]['context'], true);
        $this->assertSame('info', $rows[0]['level']);
        $this->assertSame('Second', $context['relay']);
        $this->assertSame($id, $context['rule_id']);
        $this->assertFalse($context['fallback']);
        $this->assertStringContainsString('famille Microsoft', $context['rule']);
        $this->assertStringNotContainsString('hotmail', (string) $rows[0]['context']);
    }

    /** A fallback is said as such: the rule wanted one relay, another carried the link. */
    public function testTheJournalOfAnAccountAccessMessageSaysWhenAFallbackCarriedIt(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $rules = $this->rules();
        $rules->createManual(
            \Core\Mail\Transport\MailRoutingTarget::domain('famille.be'),
            ['authentication' => $second],
            7,
            new \DateTimeImmutable()
        );

        $delivery = $this->recordingTransport(['smtp.second.test']);
        $this->chain($delivery, preferences: new DomainPreferences($rules))
            ->deliver($this->message('prenom@famille.be'), MailPurpose::MagicLink);

        $this->assertSame(['smtp.second.test', 'smtp.premier.test'], $delivery->attemptedHosts);
        $statement = $this->pdo->prepare(
            "SELECT context FROM event_log WHERE event_type = 'mail_account_access_routed'"
        );
        $statement->execute();
        $raw = (string) $statement->fetchColumn();
        $context = json_decode($raw, true);
        $this->assertSame('Premier', $context['relay']);
        $this->assertSame('Second', $context['planned'], 'The relay the rule put first, as it was at send time.');
        $this->assertTrue($context['fallback']);
        $this->assertStringContainsString('domaine exact', $context['rule']);
        $this->assertStringNotContainsString('famille.be', $raw);
    }

    /**
     * No chain configured: the message leaves through the direct
     * transport, and the account-access line is still written — every
     * such send leaves its road in the journal.
     */
    public function testAnAccountAccessMessageSentDirectlyStillJournalsItsRoad(): void
    {
        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: new DomainPreferences($this->rules()))
            ->deliver($this->message('prenom@famille.be'), MailPurpose::AccountAccess);

        $statement = $this->pdo->prepare(
            "SELECT context FROM event_log WHERE event_type = 'mail_account_access_routed'"
        );
        $statement->execute();
        $raw = (string) $statement->fetchColumn();
        $context = json_decode($raw, true);
        $this->assertIsArray($context, 'One line, for a send no chain decided.');
        $this->assertSame('configuration directe', $context['relay']);
        $this->assertNull($context['rule_id']);
        $this->assertFalse($context['fallback']);
        $this->assertStringNotContainsString('famille.be', $raw);
    }

    /** No account-access line for any other lane: a mailing is not journalled per recipient. */
    public function testOnlyTheAuthenticationLaneJournalsItsRoad(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $this->enable(MailLane::Bulk, [$first]);
        $this->enable(MailLane::Transactional, [$first]);

        $this->chain($this->recordingTransport(), preferences: new DomainPreferences($this->rules()))
            ->deliver($this->message('famille@hotmail.com'), MailPurpose::Bulk);
        $this->chain($this->recordingTransport(), preferences: new DomainPreferences($this->rules()))
            ->deliver($this->message('famille@hotmail.com'), MailPurpose::Ordinary);

        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'mail_account_access_routed'"
        );
        $statement->execute();
        $this->assertSame(0, (int) $statement->fetchColumn());
    }

    /**
     * **A preference costs no fallback.** The preferred relay refuses,
     * and the message still leaves through the one the lane would have
     * used — otherwise routing a domain would quietly spend its second
     * chance.
     */
    public function testAPreferredRelayThatRefusesFallsBackToTheRestOfTheChain(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $delivery = $this->recordingTransport(refuseHosts: ['smtp.second.test']);
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second))
            ->deliver($this->message('famille@gmail.com'), MailPurpose::Bulk);

        $this->assertSame(['smtp.second.test', 'smtp.premier.test'], $delivery->attemptedHosts);
    }

    /**
     * **A preference never outranks a spent quota.** The lane dropped
     * that relay for a reason no routing decision knows better than.
     */
    public function testAPreferenceCannotBringBackARelayTheLaneDropped(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test', dailyQuota: 1);
        $this->enable(MailLane::Bulk, [$first, $second]);
        $this->counters->increment($second, MailLane::Bulk);

        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second))
            ->deliver($this->message('famille@gmail.com'), MailPurpose::Bulk);

        $this->assertSame(['smtp.premier.test'], $delivery->attemptedHosts);
    }

    /** A domain nobody decided on keeps the lane's own order. */
    public function testAnUndecidedDomainIsNotRouted(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second))
            ->deliver($this->message('famille@laposte.net'), MailPurpose::Bulk);

        $this->assertSame(['smtp.premier.test'], $delivery->attemptedHosts);
    }

    /**
     * **A message with several recipients is not one this reading has an
     * opinion about.** A mailing sends one message per member; routing a
     * batch by the first address in it would send the rest through a
     * relay chosen for somebody else's provider.
     */
    public function testAMessageWithSeveralRecipientsIsNotRouted(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $mail = $this->message('famille@gmail.com');
        $mail->addAddress('autre@laposte.net');

        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second))
            ->deliver($mail, MailPurpose::Bulk);

        $this->assertSame(['smtp.premier.test'], $delivery->attemptedHosts);
    }

    /**
     * **A family on its own domain, hosted by Google, follows gmail.com's
     * decision** (issue #422) — read from the MX cache, which the send
     * path consults and never fills itself.
     */
    public function testAPersonalDomainFollowsTheDecisionTakenForItsProvider(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $cache->note('famille-dupont.be', new \DateTimeImmutable());
        $cache->recordResolved('famille-dupont.be', 'gmail.com', new \DateTimeImmutable());

        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second, $cache))
            ->deliver($this->message('prenom@famille-dupont.be'), MailPurpose::Bulk);

        $this->assertSame(['smtp.second.test'], $delivery->attemptedHosts);
    }

    /**
     * **An unknown domain is noted, not resolved.** The message leaves on
     * the lane's own order at once, and the row it leaves behind has no
     * provider and no resolution date: the scheduled task asks later.
     */
    public function testAnUnknownDomainIsOnlyNotedOnTheSendPath(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $delivery = $this->recordingTransport();
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second, $cache))
            ->deliver($this->message('prenom@nouveau-domaine.be'), MailPurpose::Bulk);

        $this->assertSame(['smtp.premier.test'], $delivery->attemptedHosts);
        $statement = $this->pdo->prepare('SELECT domain_encrypted, provider, resolved_at FROM mail_domain_providers');
        $statement->execute();
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        // Noted encrypted (SECURITY.md §5): a personal domain can name a family.
        $this->assertStringNotContainsString('nouveau-domaine.be', (string) $row['domain_encrypted']);
        $row['domain_encrypted'] = (new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)))
            ->decrypt((string) $row['domain_encrypted'], 'mail_domain_providers.domain');
        $this->assertSame(
            ['domain_encrypted' => 'nouveau-domaine.be', 'provider' => null, 'resolved_at' => null],
            $row
        );
    }

    /**
     * **Every lane notes its domain** (issue #1831): a personal domain that
     * only ever receives sign-in links needs its family read too, or a
     * Microsoft rule could never reach it.
     */
    public function testAMagicLinkNotesItsDomainToo(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $this->enable(MailLane::Authentication, [$first]);

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->chain($this->recordingTransport(), preferences: $this->preferring('gmail.com', $first, $cache))
            ->deliver($this->message('prenom@nouveau-domaine.be'), MailPurpose::MagicLink);

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM mail_domain_providers');
        $statement->execute();
        $this->assertSame(1, (int) $statement->fetchColumn());
    }

    /**
     * **A cache that cannot be read costs nothing.** The table gone — a
     * deploy that has not migrated yet — and the mailing still leaves.
     */
    public function testAnUnreadableCacheNeverCostsTheMessage(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);
        $this->pdo->prepare('DROP TABLE mail_domain_providers')->execute();

        $delivery = $this->recordingTransport();
        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->chain($delivery, preferences: $this->preferring('gmail.com', $second, $cache))
            ->deliver($this->message('famille@gmail.com'), MailPurpose::Bulk);

        $this->assertSame(['smtp.second.test'], $delivery->attemptedHosts);
    }

    /**
     * **A preference is never allowed to cost a message**, and this is the
     * branch that holds that rule when `mail_routing_rules` stops answering
     * in the middle of a mailing (#449, #1831).
     *
     * The rules are kept for a minute per process, so the failure is met
     * the first time they are read again; `refresh()` stands for that
     * minute passing. By then `candidates()` has read `mail_lane_entries`
     * and `mail_send_counters`, so the rules table alone is gone — which is
     * the case `preferred()` absorbs. Both halves: reordered while the rules
     * could be read, carried by the lane's own order once they could not.
     */
    public function testAPreferenceThatCannotBeReadMidMailingLeavesTheOrderUntouched(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Bulk, [$first, $second]);

        $delivery = $this->recordingTransport();
        $preferences = $this->preferring('gmail.com', $second);
        $chain = $this->chain($delivery, preferences: $preferences);
        $chain->deliver($this->message('famille@gmail.com'), MailPurpose::Bulk);

        // The rules table alone stops answering, and the minute is over.
        $this->pdo->prepare('DROP TABLE mail_routing_rules')->execute();
        $preferences->refresh();
        $chain->deliver($this->message('famille@gmail.com'), MailPurpose::Bulk);

        $this->assertSame(
            ['smtp.second.test', 'smtp.premier.test'],
            $delivery->attemptedHosts,
            'Reordered while the preference could be read; sent in the lane\'s own order once it could not.'
        );
    }

    /** The seed boxes' proposal for $key, as the resolver the chain is given. */
    private function preferring(
        string $key,
        int $providerId,
        ?\Core\Mail\Transport\MailboxProviderRepository $cache = null
    ): DomainPreferences {
        $preferences = new DomainPreferences($this->rules(), $cache);
        $preferences->prefer($key, $providerId);

        return $preferences;
    }

    private function rules(): \Core\Mail\Transport\MailRoutingRuleRepository
    {
        return new \Core\Mail\Transport\MailRoutingRuleRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    private function addRelay(
        string $name,
        string $host,
        ?int $dailyQuota = null,
        int $batchSize = 50,
        int $batchIntervalMinutes = 10
    ): int {
        $id = $this->providers->create($name, $dailyQuota, $batchSize, $batchIntervalMinutes);
        $prefix = ProviderConnections::prefixFor($id);
        $this->secrets[$prefix . '_host'] = $host;
        $this->secrets[$prefix . '_port'] = '587';
        $this->secrets[$prefix . '_user'] = 'user@' . $host;
        $this->secrets[$prefix . '_password'] = 'secret';

        return $id;
    }

    /**
     * @param array<int, int> $providerIds
     */
    private function enable(MailLane $lane, array $providerIds): void
    {
        foreach ($providerIds as $providerId) {
            $this->chains->append($lane, $providerId, true);
        }
    }

    /**
     * A send the site itself suspended (a mail capture armed and no longer
     * acting, issue #1469) is nobody's refusal: the chain lets it out at
     * once, tries no other relay, and charges no breaker — otherwise every
     * working relay of the installation would read as failing.
     */
    public function testASuspendedSendIsNotARelayFailure(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Transactional, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        $suspended = new class implements MailTransportInterface {
            public int $calls = 0;

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $this->calls++;
                (new SuspendedMailTransport())->deliver($mail, $purpose);
            }
        };

        try {
            $this->chain($suspended, $health)->deliver($this->message(), MailPurpose::Ordinary);
            $this->fail('A suspended send must not be reported as delivered.');
        } catch (MailSendingSuspendedException) {
            // expected: the very exception, not a LaneExhaustedException
        }

        $this->assertSame(1, $suspended->calls, 'No second relay is tried for a send nobody refused.');
        $this->assertSame(0, $health->forProvider($first)->consecutiveFailures, 'No breaker is charged.');
        $this->assertSame(0, $health->forProvider($second)->consecutiveFailures);
    }

    /**
     * A suspended send is refused before the lane is read (issue #1469,
     * review of #1549). A lane with nothing usable ends in a
     * LaneExhaustedException, which `MailService` answers by queueing the
     * message; the queue's retry could then run after the block was lifted
     * and deliver for real a message refused while the capture was lost.
     */
    public function testASuspendedSendThroughAnUnusableLaneIsRefusedRatherThanDeferred(): void
    {
        $relay = $this->addRelay('Désactivé partout', 'smtp.off.test');
        $this->chains->append(MailLane::Transactional, $relay, false);
        $this->chains->append(MailLane::Transactional, MailProvider::LOCAL_ID, false);

        $this->settings->register(
            DeferredMailQueue::SETTING_LIFETIME_HOURS,
            (string) DeferredMailQueue::DEFAULT_LIFETIME_HOURS,
            'number',
            'Durée de vie',
            'Test',
            null,
            '^[1-9][0-9]*$'
        );
        $deferred = new DeferredMailRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $dkimDir = sys_get_temp_dir() . '/chain_suspended_' . bin2hex(random_bytes(4));
        $service = new MailService(
            mode: 'local',
            fromAddress: 'noreply@exemple.test',
            fromName: 'Unité Exemple',
            shortName: '25SV',
            dkimManager: new DkimManager($dkimDir),
            dkimSelector: 'mail',
            transport: $this->chain(new SuspendedMailTransport()),
            deferred: new DeferredMailQueue($deferred, $this->settings)
        );

        try {
            $service->send('parent@exemple.test', 'Reçu de paiement', '<p>Bonjour</p>', 'Bonjour');
            $this->fail('A suspended send must neither leave nor be reported as queued.');
        } catch (MailException $e) {
            $this->assertStringContainsString('suspendu', $e->getMessage());
            // Passed on as itself, so a screen can show the person what to do
            // (review of #1549) rather than a generic failure.
            $this->assertInstanceOf(MailSendingSuspendedException::class, $e);
            $this->assertStringContainsString(
                'Configuration › Capture suspendue',
                \Core\Exception\UserFacingMessage::from($e, 'Échec générique.')
            );
        } finally {
            @rmdir($dkimDir);
        }

        $this->assertSame([], $deferred->pendingCountByLane(), 'Nothing waits to be sent later.');

        // The chain itself throws the suspension, not the lane's exhaustion.
        $this->expectException(MailSendingSuspendedException::class);
        $this->chain(new SuspendedMailTransport())->deliver($this->message(), MailPurpose::Ordinary);
    }

    /**
     * The sign-in link the capture was letting through is not refused up
     * front: with its lane unusable it is the lane's ordinary error.
     */
    public function testAnExemptSignInLinkStillMeetsItsLaneAsUsual(): void
    {
        $this->chains->append(MailLane::Authentication, MailProvider::LOCAL_ID, false);
        $delivery = $this->recordingTransport();

        $this->expectException(LaneExhaustedException::class);
        $this->chain(new SuspendedMailTransport($delivery))->deliver($this->message(), MailPurpose::MagicLink);
    }

    // ── the circuit breaker (D15) ─────────────────────────────────────

    /**
     * Three failures in a row that are the provider's own, and the lane
     * stops trying it — which is the point: one publipostage of four
     * hundred would otherwise retry a dead relay four hundred times.
     */
    public function testAProviderThatKeepsFailingIsSteppedOver(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        $delivery = $this->recordingTransport(refuseHosts: ['smtp.premier.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        $delivery->attemptedHosts = [];
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.second.test'],
            $delivery->attemptedHosts,
            'The shut-out relay is not even attempted.'
        );
    }

    /**
     * A `550` is the relay working correctly, about one address. Counting
     * it would shut a provider out because somebody mistyped an e-mail —
     * and on the mailing lane, where dead addresses collect, nearly every
     * run would do it.
     */
    public function testARejectedRecipientNeverOpensTheCircuit(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        $delivery = $this->recordingTransport(
            refuseHosts: ['smtp.premier.test'],
            refusalReason: 'SMTP Error: 550 5.1.1 Recipient address rejected'
        );
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN + 2; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        $this->assertFalse($health->forProvider($first)->isOpen());

        $delivery->attemptedHosts = [];
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        $this->assertSame(['smtp.premier.test', 'smtp.second.test'], $delivery->attemptedHosts);
    }

    /**
     * The same refusal, long enough that the code sits past the 400
     * characters the chain keeps: it still counts as a strike against the
     * relay rather than as a refused address (#1571 review).
     */
    public function testALongQuotaRefusalStillOpensTheCircuit(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        $delivery = $this->recordingTransport(
            refuseHosts: ['smtp.premier.test'],
            refusalReason: 'SMTP Error: The following recipients failed: [adresse]: '
                . str_repeat('Daily user sending limit exceeded. ', 20)
                . 'SMTP code: 550 Additional SMTP info: 5.4.5'
        );
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        $this->assertTrue($health->forProvider($first)->isOpen());
    }

    /**
     * **A 550 that is the relay's own quota is a strike** (issue #1488).
     * « 550 5.4.5 Daily user sending limit exceeded » is Google refusing
     * everything until tomorrow, whoever the recipient; read as a bad
     * address, the breaker never opened and every message of a mailing
     * was tried against it first.
     */
    public function testAQuotaRefusalUnderA550OpensTheCircuit(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        $delivery = $this->recordingTransport(
            refuseHosts: ['smtp.premier.test'],
            refusalReason: self::GMAIL_QUOTA
        );
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        $this->assertTrue($health->forProvider($first)->isOpen());

        $delivery->attemptedHosts = [];
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        $this->assertSame(['smtp.second.test'], $delivery->attemptedHosts, 'The relay out of quota is stepped over.');
    }

    /**
     * The other half of #1488, through `MailService` and the real chain:
     * a lane emptied by a quota refusal is a shut road, so the message
     * waits in the queue — and the refusal still counted as a strike on
     * the way.
     */
    public function testAQuotaRefusalThatEmptiesTheLaneIsQueuedAndCounted(): void
    {
        $relay = $this->addRelay('Unique', 'smtp.unique.test');
        $this->enable(MailLane::Transactional, [$relay]);
        $health = new ProviderHealthRepository($this->pdo);

        $this->settings->register(
            DeferredMailQueue::SETTING_LIFETIME_HOURS,
            (string) DeferredMailQueue::DEFAULT_LIFETIME_HOURS,
            'number',
            'Durée de vie',
            'Test',
            null,
            '^[1-9][0-9]*$'
        );
        $deferred = new DeferredMailRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $dkimDir = sys_get_temp_dir() . '/chain_quota_' . bin2hex(random_bytes(4));
        $service = new MailService(
            mode: 'local',
            fromAddress: 'noreply@exemple.test',
            fromName: 'Unité Exemple',
            shortName: '25SV',
            dkimManager: new DkimManager($dkimDir),
            dkimSelector: 'mail',
            transport: $this->chain(
                $this->recordingTransport(refuseHosts: ['smtp.unique.test'], refusalReason: self::GMAIL_QUOTA),
                $health
            ),
            deferred: new DeferredMailQueue($deferred, $this->settings)
        );

        try {
            // Returns rather than throwing: the message is on its way.
            $service->send('parent@exemple.test', 'Reçu de paiement', '<p>Bonjour</p>', 'Bonjour');
        } finally {
            @rmdir($dkimDir);
        }

        $this->assertSame(['transactional' => 1], $deferred->pendingCountByLane());
        $this->assertSame(1, $health->forProvider($relay)->consecutiveFailures, 'The refusal was a strike.');
    }

    /**
     * **The imperative rule of D15.** A breaker still armed after the
     * outage was repaired, applied without this exception, locks every
     * member out of the site — including the super-admin who would have
     * come to fix it. That is the exact failure the chain exists to end.
     */
    public function testACircuitOpenOnEveryEntryStillTriesTheLastOne(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        // Shut both of them out.
        $refusing = $this->recordingTransport(refuseHosts: ['smtp.premier.test', 'smtp.second.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            try {
                $this->chain($refusing, $health)->deliver($this->message(), MailPurpose::MagicLink);
            } catch (LaneExhaustedException) {
                // Expected: nothing was taking messages at that point.
            }
        }
        $this->assertTrue($health->forProvider($first)->isOpen());
        $this->assertTrue($health->forProvider($second)->isOpen());

        // The relays are repaired. The lane must not stay locked.
        $working = $this->recordingTransport();
        $this->chain($working, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.second.test'],
            $working->attemptedHosts,
            'The last entry is tried anyway — and the last is where the local send sits in a real chain.'
        );
    }

    /**
     * The local send can stand first (issue #2117). With every circuit
     * open, D15 keeps the local send wherever it is — not the last entry,
     * which in this lane is the relay that has been refusing.
     */
    public function testACircuitOpenOnEveryEntryStillTriesTheLocalSendWhereverItStands(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Authentication, [MailProvider::LOCAL_ID, $relay]);
        $health = new ProviderHealthRepository($this->pdo);

        $refusing = $this->recordingTransport(refuseHosts: ['', 'smtp.relais.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            try {
                $this->chain($refusing, $health)->deliver($this->message(), MailPurpose::MagicLink);
            } catch (LaneExhaustedException) {
                // Expected: nothing was taking messages at that point.
            }
        }
        $this->assertTrue($health->forProvider(MailProvider::LOCAL_ID)->isOpen());
        $this->assertTrue($health->forProvider($relay)->isOpen());

        $working = $this->recordingTransport();
        $availability = $this->chain($working, $health)->availability(MailLane::Authentication);
        $this->assertSame(
            [MailProvider::LOCAL_ID],
            array_map(static fn(MailProvider $p): int => $p->id, $availability['candidates'] ?? []),
            '« Tester une adresse » says the same as the send path.'
        );
        $this->chain($working, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame([''], $working->attemptedHosts, 'The local send, never moved to the end for it.');
    }

    /** A local send put first is tried first, and no relay is touched when it delivers. */
    public function testALocalSendPutFirstIsTriedFirst(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Authentication, [MailProvider::LOCAL_ID, $relay]);
        $transport = $this->recordingTransport();

        $this->chain($transport)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame([''], $transport->attemptedHosts);
        $this->assertSame(1, $this->counters->totalForProvider(MailProvider::LOCAL_ID));
    }

    /** A local send put first that fails falls back to the relays behind it, in order. */
    public function testALocalSendPutFirstThatFailsFallsBackToTheRelays(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Transactional, [MailProvider::LOCAL_ID, $relay]);
        $transport = $this->recordingTransport(refuseHosts: ['']);

        $this->chain($transport)->deliver($this->message(), MailPurpose::Ordinary);

        $this->assertSame(['', 'smtp.relais.test'], $transport->attemptedHosts);
    }

    /** A relay that answers is a relay that works, whatever it did before. */
    public function testASuccessClosesTheCircuit(): void
    {
        $only = $this->addRelay('Premier', 'smtp.premier.test');
        $this->enable(MailLane::Authentication, [$only]);
        $health = new ProviderHealthRepository($this->pdo);

        $refusing = $this->recordingTransport(refuseHosts: ['smtp.premier.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            try {
                $this->chain($refusing, $health)->deliver($this->message(), MailPurpose::MagicLink);
            } catch (LaneExhaustedException) {
                // Expected.
            }
        }

        $this->chain($this->recordingTransport(), $health)->deliver($this->message(), MailPurpose::MagicLink);

        $reopened = $health->forProvider($only);
        $this->assertFalse($reopened->isOpen());
        $this->assertSame(0, $reopened->consecutiveFailures);
    }

    /**
     * **The breaker must never be the reason a message stops**, its own
     * table included.
     *
     * Unreadable, and every candidate is kept: where the optimisation
     * cannot be consulted, trying and failing is still correct. The
     * assertion that carries this is a comparison rather than a state, so
     * both halves are in one test — the shut-out relay is skipped while
     * the table answers, and tried again the moment it does not. Either
     * half alone would be true of a chain that never applied the breaker
     * at all.
     *
     * The second delivery also enters `recordSuccess()`'s catch, since
     * with the table gone every outcome of a send goes through one of the
     * two `record*` calls. That branch has its own test below, where it
     * is the observable rather than a side effect.
     */
    public function testAnUnreadableBreakerIsNeverTheReasonAMessageStops(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);

        $refusing = $this->recordingTransport(refuseHosts: ['smtp.premier.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->chain($refusing, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }
        $this->assertTrue($health->forProvider($first)->isOpen(), 'The breaker is armed.');

        $working = $this->recordingTransport();
        $this->chain($working, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->pdo->prepare('DROP TABLE mail_provider_health')->execute();
        $this->chain($working, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.second.test', 'smtp.premier.test'],
            $working->attemptedHosts,
            'Skipped while the breaker could be read; tried again as soon as it could not.'
        );
    }

    /**
     * The breaker's own bookkeeping refused, and the lane still moves on.
     *
     * Reads keep working while writes are refused — the shape a
     * half-applied grant takes, and the shape that matters here because
     * `recordFailure()` reads before it writes, to tell « the circuit
     * opened » from « it was already open ». It returns before its journal
     * line, so nothing accumulates and the refusing relay is tried again
     * on every single message.
     *
     * Two things distinguish « swallowed » from « never written at all ».
     * The journal DOES hold the attempt failure, so it was writable and
     * the refusal was recorded; and the second half, whose only
     * difference is that the trigger is gone, opens the circuit and says
     * so — the invariant pinned in both directions rather than holding
     * vacuously over a class that never writes that line.
     */
    public function testABreakerThatCannotBeWrittenNeverStopsTheLane(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);
        $this->refuseHealthWrites();

        // One message MORE than the threshold, and the extra one is the
        // whole point: the circuit opens at the END of the third failure,
        // so three messages all try the refusing relay whether or not the
        // writes are refused. Only the fourth tells the two worlds apart
        // — with the writes allowed it would skip the relay, as the second
        // half below demonstrates.
        $messages = ProviderHealth::FAILURES_BEFORE_OPEN + 1;
        $delivery = $this->recordingTransport(refuseHosts: ['smtp.premier.test']);
        for ($i = 0; $i < $messages; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        // The WHOLE ordered sequence, and one assertion rather than two
        // counts, because a count can be right for the wrong reason. Here
        // the fallback relay is used four times either way — the breaker
        // opening only stops the FIRST relay being tried — so a count on it
        // would pass in both worlds. Measured: with the writes allowed the
        // sequence is P,S,P,S,P,S,S (seven), against P,S,P,S,P,S,P,S here.
        // An `assertSame` on the sequence cannot pass half-way.
        $expected = [];
        for ($i = 0; $i < $messages; $i++) {
            $expected[] = 'smtp.premier.test';
            $expected[] = 'smtp.second.test';
        }

        $this->assertSame(
            $expected,
            $delivery->attemptedHosts,
            'Nothing accumulated: every message tries the refusing relay, and every message still goes out.'
        );
        $this->assertContains(
            'mail_provider_attempt_failed',
            $this->journalledTypes(),
            'The journal was writable and the refusal is in it: the silence below is the breaker\'s, not the journal\'s.'
        );
        $this->assertNotContains(
            'mail_provider_circuit_opened',
            $this->journalledTypes(),
            'Nothing was written, so there is no exclusion to announce.'
        );

        // The other direction, and the trigger is the only difference.
        $this->pdo->prepare('DROP TRIGGER refuse_health_writes')->execute();
        $delivery->attemptedHosts = [];
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        $this->assertContains(
            'mail_provider_circuit_opened',
            $this->journalledTypes(),
            'The same failures, written this time, do open the circuit and do say so.'
        );
        // The circuit opens at the END of the third failure, so all three
        // of those messages still try the relay; it is the fourth that
        // shows the exclusion being applied — which is exactly what the
        // refused writes above prevented for good.
        $delivery->attemptedHosts = [];
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.second.test'],
            $delivery->attemptedHosts,
            'And the next message skips the relay those failures shut out.'
        );
    }

    /**
     * **A second copy in somebody's inbox, one statement earlier than the
     * branch #449's own body cites as its example.**
     *
     * `deliver()` calls `recordSuccess()` after the transport returned and
     * outside any `try` of its own, so this catch is the only thing
     * between a health write that fails and an exception leaving
     * `deliver()`. The consequence is the one the counter's comment ten
     * lines below spells out in as many words: `MailService` would report
     * a send that did happen as failed, `mass_mail` would retry it, and
     * somebody would get the message twice. That counter's branch was
     * already covered — this one, a statement earlier and with the same
     * consequence, was covered by nothing.
     *
     * The observable is therefore not that a message left but that no
     * exception did, AND that the statement after it still ran: the
     * counter is incremented, which is what tells « the catch returned
     * from `recordSuccess()` » from « it returned from `deliver()` ».
     */
    public function testAHealthWriteThatFailsAfterASuccessfulSendNeverReportsItAsFailed(): void
    {
        $relay = $this->addRelay('Unique', 'smtp.unique.test');
        $this->enable(MailLane::Authentication, [$relay]);
        $health = new ProviderHealthRepository($this->pdo);

        // An open circuit, so the success below has something to close and
        // the journal line is really at stake. One relay is enough because
        // a lane's last entry is tried even when shut out (D15).
        $refusing = $this->recordingTransport(refuseHosts: ['smtp.unique.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            try {
                $this->chain($refusing, $health)->deliver($this->message(), MailPurpose::MagicLink);
            } catch (LaneExhaustedException) {
                // Expected: the only relay was refusing.
            }
        }
        $this->assertTrue($health->forProvider($relay)->isOpen());

        $this->refuseHealthWrites();
        $delivery = $this->recordingTransport();
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.unique.test'],
            $delivery->attemptedHosts,
            'The relay took the message, so the send must be reported as the success it was.'
        );
        $this->assertSame(
            [$relay => 1],
            $this->counters->totalsForDay(),
            'The statement AFTER recordSuccess() ran: the catch returned from it, not from deliver().'
        );
        $this->assertNotContains(
            'mail_provider_circuit_closed',
            $this->journalledTypes(),
            'Nothing was written, so there is no return to availability to announce.'
        );

        // The other direction, and the trigger is the only difference.
        $this->pdo->prepare('DROP TRIGGER refuse_health_writes')->execute();
        $this->chain($this->recordingTransport(), $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertFalse($health->forProvider($relay)->isOpen());
        $this->assertContains(
            'mail_provider_circuit_closed',
            $this->journalledTypes(),
            'The same success, written this time, does close the circuit and does say so.'
        );
    }

    /**
     * Writes to the breaker's table refused, reads left working.
     *
     * A trigger rather than a dropped table, and the difference is the
     * whole point: `recordFailure()` reads before writing, so a missing
     * table would fail on the read and prove nothing about the write —
     * and `ProviderHealthRepository` is final, so a double is not
     * available even if it were the right instrument, which
     * `docs/chantiers/CHANTIER-revue-des-tests.md` §3 argues it is not.
     *
     * `BEFORE INSERT` covers the update too: `store()` is an upsert, so
     * every write it makes is attempted as an insert first.
     */
    private function refuseHealthWrites(): void
    {
        $this->pdo->prepare(
            'CREATE TRIGGER refuse_health_writes BEFORE INSERT ON mail_provider_health
             BEGIN SELECT RAISE(FAIL, \'disjoncteur indisponible\'); END'
        )->execute();
    }

    /**
     * Every event type the journal holds, for the assertions whose subject
     * is that one of them is NOT among them.
     *
     * @return array<int, string>
     */
    private function journalledTypes(): array
    {
        $statement = $this->pdo->prepare('SELECT event_type FROM event_log WHERE category = ?');
        $statement->execute(['core']);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    // ── the reserve on the mailing lane (D8) ──────────────────────────

    /**
     * The mailing lane may spend the quota MINUS the reserve; the lanes
     * the reserve protects still see the whole quota.
     */
    public function testTheMailingLaneStopsAtTheReserveWhileTheOthersDoNot(): void
    {
        $shared = $this->addRelay('Partagé', 'smtp.partage.test', dailyQuota: 100);
        $fallback = $this->addRelay('Secours', 'smtp.secours.test');
        $this->enable(MailLane::Bulk, [$shared, $fallback]);
        $this->enable(MailLane::Authentication, [$shared, $fallback]);

        // 60 already sent, a reserve of 50 (the floor is 30, but this site
        // has no history, so the floor applies and is under the cap).
        for ($i = 0; $i < 80; $i++) {
            $this->counters->increment($shared, MailLane::Bulk);
        }

        $reserve = new MailReserve($this->counters, $this->chains);
        $delivery = $this->recordingTransport();
        $this->chain($delivery, null, $reserve)->deliver($this->message(), MailPurpose::Bulk);

        $this->assertSame(
            ['smtp.secours.test'],
            $delivery->attemptedHosts,
            '80 sent against a ceiling of 100 - 30 reserved: the mailing steps over it.'
        );

        $delivery->attemptedHosts = [];
        $this->chain($delivery, null, $reserve)->deliver($this->message(), MailPurpose::MagicLink);
        $this->assertSame(
            ['smtp.partage.test'],
            $delivery->attemptedHosts,
            'The authentication lane sees the whole quota — the reserve is FOR it.'
        );
    }

    /**
     * A lane running out is a different event from one relay refusing,
     * and on the authentication lane it is a different KIND of event:
     * `security`, because nobody can enter the site — including whoever
     * would come and repair it.
     */
    public function testAnExhaustedAuthenticationLaneIsJournaledAsSecurity(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Authentication, [$relay]);

        try {
            $this->chain($this->recordingTransport(refuseHosts: ['smtp.relais.test']))
                ->deliver($this->message(), MailPurpose::MagicLink);
            $this->fail('The lane had nothing left to try.');
        } catch (LaneExhaustedException) {
            // expected
        }

        $entry = $this->lastJournalEntry('mail_lane_exhausted');
        $this->assertSame('security', $entry['level']);
        $this->assertSame('authentication', json_decode((string) $entry['context'], true)['lane']);
    }

    /** The mailing lane running out is a bad day, not an incident. */
    public function testAnExhaustedBulkLaneIsJournaledAsInfo(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Bulk, [$relay]);

        try {
            $this->chain($this->recordingTransport(refuseHosts: ['smtp.relais.test']))
                ->deliver($this->message(), MailPurpose::Bulk);
            $this->fail('The lane had nothing left to try.');
        } catch (LaneExhaustedException) {
            // expected
        }

        $this->assertSame('info', $this->lastJournalEntry('mail_lane_exhausted')['level']);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastJournalEntry(string $type): array
    {
        $statement = $this->pdo->prepare(
            'SELECT level, context FROM event_log WHERE event_type = ? ORDER BY id DESC LIMIT 1'
        );
        $statement->execute([$type]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row, 'No journal entry of type ' . $type . '.');

        return $row;
    }

    /**
     * A counter that cannot be written does not turn a delivered message
     * into a failed one.
     *
     * The rule is written where it is enforced, and its reason is a
     * second copy in somebody's inbox: « letting a counter write
     * propagate would have `MailService` report a send that did happen as
     * failed, and the caller — `mass_mail` above all — retry it ». The
     * branch that holds it had never been executed: removing its
     * `try`/`catch` entirely left 1 149 mail tests green.
     *
     * The failure is real rather than simulated — a trigger on the table
     * the counter writes to refuses the insert while leaving reads
     * working, so the repository throws the PDOException it would throw
     * in production. `SendCounterRepository` is final, and a double here
     * would be the thing this chantier spends its §3 on: a stand-in that
     * no longer resembles the subject.
     *
     * **Not by dropping the table**, which was the first attempt and is
     * the reason the trigger is there: the quota is read BEFORE the send,
     * so a missing table makes the lane get skipped and the test proves
     * nothing about the counter at all.
     */
    public function testACounterThatCannotBeWrittenDoesNotFailTheDeliveredMessage(): void
    {
        $relay = $this->addRelay('Unique', 'smtp.unique.test');
        $this->enable(MailLane::Authentication, [$relay]);
        // Writes fail, reads keep working: the quota check happens before
        // the send and must still answer, or the lane would be skipped and
        // the test would prove nothing about the counter at all.
        $this->pdo->prepare(
            'CREATE TRIGGER refuse_counter_writes BEFORE INSERT ON mail_send_counters
             BEGIN SELECT RAISE(FAIL, \'compteur indisponible\'); END'
        )->execute();

        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.unique.test'],
            $delivery->attemptedHosts,
            'The message was handed to the relay, so the send must be reported as the success it was.'
        );

        $this->assertContains(
            'mail_send_counter_failed',
            $this->journalledTypes(),
            'The bookkeeping failure is swallowed for the caller, not for the operator: it belongs in the journal.'
        );
    }

    // ── a journal that cannot be written (#449) ───────────────────────

    /**
     * **The journal is the note about the message, never a condition of
     * it**, and every journal call on the send path says so in its own
     * `catch`. None of the four had ever run: every test of this class
     * builds the chain over a writable `event_log`.
     *
     * The table is dropped rather than doubled — `JournalService` then
     * throws the `PDOException` it would throw on a real database that
     * refused the insert, and nothing else this class reads lives there.
     */
    private function dropTheJournal(): void
    {
        $this->pdo->prepare('DROP TABLE event_log')->execute();
    }

    /**
     * One relay refusing is an ordinary event, and its journal line
     * failing must not turn the fallback into a failure.
     *
     * What tells « the catch returned from `journalAttemptFailure()` »
     * from « it returned from `deliver()` » is what runs AFTER it: the
     * breaker counts the failure, the next relay carries the message and
     * its counter moves. And the third refusal opens the circuit —
     * `journalCircuit()` is then the call whose insert fails, after the
     * opening was written, so the fourth message steps over the relay
     * exactly as it would with a journal that worked.
     */
    public function testAJournalThatCannotBeWrittenNeverStopsTheFallback(): void
    {
        $first = $this->addRelay('Premier', 'smtp.premier.test');
        $second = $this->addRelay('Second', 'smtp.second.test');
        $this->enable(MailLane::Authentication, [$first, $second]);
        $health = new ProviderHealthRepository($this->pdo);
        $this->dropTheJournal();

        $delivery = $this->recordingTransport(refuseHosts: ['smtp.premier.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);
        }

        $this->assertSame(
            [
                'smtp.premier.test', 'smtp.second.test',
                'smtp.premier.test', 'smtp.second.test',
                'smtp.premier.test', 'smtp.second.test',
            ],
            $delivery->attemptedHosts,
            'Every refusal fell through to the next relay, which carried the message.'
        );
        $this->assertSame(
            [$second => ProviderHealth::FAILURES_BEFORE_OPEN],
            $this->counters->totalsForDay(),
            'Each message was counted where it left: the statements after the failed journal line ran.'
        );
        $this->assertTrue(
            $health->forProvider($first)->isOpen(),
            'The breaker opened: only its announcement was lost, not the decision.'
        );

        $delivery->attemptedHosts = [];
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.second.test'],
            $delivery->attemptedHosts,
            'And the circuit it opened is applied to the next message.'
        );
    }

    /**
     * A circuit closing is news worth a line, and the line failing must
     * not report the successful send that closed it as a failure — the
     * duplicate-copy consequence `recordSuccess()`'s own test spells out.
     *
     * The journal is dropped only once the circuit is open, so the
     * refusals before it are journalled normally and the only insert that
     * fails is the `mail_provider_circuit_closed` one.
     */
    public function testACircuitThatClosesWithoutItsJournalLineStillClosesAndStillCounts(): void
    {
        $relay = $this->addRelay('Unique', 'smtp.unique.test');
        $this->enable(MailLane::Authentication, [$relay]);
        $health = new ProviderHealthRepository($this->pdo);

        $refusing = $this->recordingTransport(refuseHosts: ['smtp.unique.test']);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            try {
                $this->chain($refusing, $health)->deliver($this->message(), MailPurpose::MagicLink);
            } catch (LaneExhaustedException) {
                // Expected: the only relay was refusing.
            }
        }
        $this->assertTrue($health->forProvider($relay)->isOpen(), 'The circuit is open before the success.');

        $this->dropTheJournal();
        $delivery = $this->recordingTransport();
        $this->chain($delivery, $health)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(['smtp.unique.test'], $delivery->attemptedHosts, 'The relay took the message.');
        $this->assertFalse($health->forProvider($relay)->isOpen(), 'The success closed the circuit.');
        $this->assertSame(
            [$relay => 1],
            $this->counters->totalsForDay(),
            'The statement after recordSuccess() ran: the catch returned from journalCircuit(), not deliver().'
        );
    }

    /**
     * A lane that ran out is reported as a lane that ran out.
     *
     * `MailService` reads `LaneExhaustedException` to decide whether the
     * message waits in the deferral queue (D9); a `PDOException` from the
     * journal line in its place would fail a message that should have
     * been queued, and carry a SQL statement where the relay's reason
     * belongs.
     */
    public function testAnExhaustedLaneIsStillReportedAsSuchWhenItsJournalLineFails(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Bulk, [$relay]);
        $this->dropTheJournal();

        try {
            $this->chain($this->recordingTransport(refuseHosts: ['smtp.relais.test']))
                ->deliver($this->message(), MailPurpose::Bulk);
            $this->fail('The lane had nothing left to try.');
        } catch (LaneExhaustedException $e) {
            $this->assertSame(MailLane::Bulk, $e->lane, 'The lane that ran out is the one named.');
            $this->assertSame(
                'SMTP connect() failed.',
                $e->reason,
                'The relay\'s own reason reaches the caller, not the journal\'s failure.'
            );
        }
    }

    /**
     * The counter AND the journal line about the counter both refused,
     * on a message that left: still a success.
     *
     * The second half of the posture `journalCounterFailure()` states —
     * « the message left, and nothing that happens here may change
     * that » — and the half the counter's own test above cannot reach,
     * since there the journal is writable.
     */
    public function testACounterFailureWhoseJournalLineAlsoFailsIsStillADeliveredMessage(): void
    {
        $relay = $this->addRelay('Unique', 'smtp.unique.test');
        $this->enable(MailLane::Authentication, [$relay]);
        $this->pdo->prepare(
            'CREATE TRIGGER refuse_counter_writes BEFORE INSERT ON mail_send_counters
             BEGIN SELECT RAISE(FAIL, \'compteur indisponible\'); END'
        )->execute();
        $this->dropTheJournal();

        $delivery = $this->recordingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::MagicLink);

        $this->assertSame(
            ['smtp.unique.test'],
            $delivery->attemptedHosts,
            'The message was handed to the relay, so the send must be reported as the success it was.'
        );
        $this->assertSame([], $this->counters->totalsForDay(), 'And the counter really was refused.');
    }

    private function chain(
        MailTransportInterface $delivery,
        ?ProviderHealthRepository $health = null,
        ?MailReserve $reserve = null,
        ?DomainPreferences $preferences = null
    ): MailTransportChain {
        $connections = new ProviderConnections($this->secrets);

        return new MailTransportChain(
            new MailProviderDirectory($this->providers, $connections, $this->settings),
            $this->chains,
            $this->counters,
            new TransportConfigurator($connections),
            $delivery,
            new JournalService(new JournalRepository($this->pdo)),
            $health,
            $reserve,
            $preferences
        );
    }

    private function message(string $to = ''): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = 'Sujet';
        if ($to !== '') {
            $mail->addAddress($to);
        }

        return $mail;
    }

    /**
     * A transport that records the host it was pointed at and refuses the
     * ones it was told to — the only observable the chain has, since
     * "which provider carried this" is exactly what it decides.
     *
     * @param array<int, string> $refuseHosts
     */
    private function recordingTransport(
        array $refuseHosts = [],
        string $refusalReason = 'SMTP connect() failed.'
    ): MailTransportInterface {
        return new class ($refuseHosts, $refusalReason) implements MailTransportInterface {
            /** @var array<int, string> */
            public array $attemptedHosts = [];

            /** @param array<int, string> $refuseHosts */
            public function __construct(private array $refuseHosts, private string $refusalReason)
            {
            }

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $this->attemptedHosts[] = $mail->Host;

                if (in_array($mail->Host, $this->refuseHosts, true)) {
                    throw new \RuntimeException($this->refusalReason);
                }
            }
        };
    }
}
