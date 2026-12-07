<?php

declare(strict_types=1);

namespace Tests\Core\Support\Ticket;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Support\Ticket\ReceiverFailure;
use Core\Security\SecretManager;
use Core\Statistics\InstallationIdentityService;
use Core\Statistics\StatisticsTransportInterface;
use Core\Statistics\StatisticsTransportResponse;
use Core\Support\Ticket\SupportTicketSender;
use Core\Support\Ticket\TicketCategories;
use Core\Support\Ticket\TicketIdentityService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * What leaves the installation when somebody opens a ticket, and what is
 * kept when they do (roadmap IT-25).
 *
 * The properties worth pinning are all about restraint: the secret travels
 * in a header and never in the body, the description never reaches the
 * journal, and nothing is recorded as « Envoyé » unless the receiver said
 * so.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SupportTicketSenderTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;
    private SecretManager $secretManager;
    private string $projectRoot;

    private const SECRET_LENGTH = 64;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));

        $this->projectRoot = sys_get_temp_dir() . '/scoutmagic-ticket-sender-' . bin2hex(random_bytes(6));
        mkdir($this->projectRoot . '/storage/keys', 0700, true);
        mkdir($this->projectRoot . '/storage/config', 0700, true);

        $this->secretManager = new SecretManager(
            $this->projectRoot . '/storage/keys/master.key',
            $this->projectRoot . '/storage/config/secrets.enc'
        );
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([]);

        foreach ([
            InstallationIdentityService::INSTALLATION_ID_SETTING,
            SupportTicketSender::LAST_REFERENCE_SETTING,
            SupportTicketSender::LAST_SENT_AT_SETTING,
            SupportTicketSender::CATEGORIES_SETTING,
            SupportTicketSender::RECENT_SETTING,
        ] as $key) {
            $this->settings->register($key, '', 'text', 'L', 'D', null, null, null, false);
        }
        $this->settings->register('statistics_enabled', '0', 'boolean', 'L', 'D');
        $this->settings->register('statistics_destination', 'https://www.scoutmagic.be', 'url', 'L', 'D');
    }

    protected function tearDown(): void
    {
        foreach (['/storage/config/secrets.enc', '/storage/keys/master.key'] as $file) {
            @unlink($this->projectRoot . $file);
        }
        foreach (['/storage/config', '/storage/keys', '/storage', ''] as $dir) {
            @rmdir($this->projectRoot . $dir);
        }
    }

    /**
     * The closed list of what a ticket body carries.
     *
     * `statistics` joined it deliberately: a report sent as its own call
     * arrived as its own event, and the receiver could not tie it to the
     * ticket it explained. Anything else appearing here is a change to
     * what leaves a unit's server, which is exactly the kind of change
     * that should not pass unnoticed — hence the exact-match assertion.
     *
     * The sender under test is built WITHOUT a payload builder, so the
     * key is present and null; `Tests\Core\Support\Ticket\
     * TicketCarriesStatisticsTest` covers the report itself.
     */
    public function testWhatLeavesIsTheTicketAndTheIdentityAndNothingElse(): void
    {
        $transport = $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']);

        $result = $this->sender($transport)->send('desk_import', 'Mon import ne passe plus.', 'chef@unite.be');

        $this->assertTrue($result->sent);
        $this->assertSame('SUP-7KQ4F2', $result->reference);

        $call = $transport->calls[0];
        $this->assertSame('https://www.scoutmagic.be/api/support/tickets', $call['url']);

        $body = json_decode($call['body'], true);
        $this->assertSame(
            [
                'installation_id',
                'category',
                'description',
                'contact_email',
                'site_version',
                'php_version',
                'archive_consent',
                'statistics',
            ],
            array_keys($body)
        );
        $this->assertSame('desk_import', $body['category']);
        $this->assertSame('1.0.33', $body['site_version']);
        // The scope of the archive box's sentence on this version: what
        // the receiver compares against before serving a triage extract
        // (ARCHITECTURE.md §8.49sexies).
        $this->assertSame(SupportTicketSender::ARCHIVE_CONSENT_SCOPE, $body['archive_consent']);
        $this->assertSame('triage-extract-v1', $body['archive_consent']);

        // The secret authenticates the call and never travels in the body.
        $this->assertNotSame('', $call['token']);
        $this->assertStringNotContainsString($call['token'], $call['body']);
    }

    public function testTheReferenceAndTheDateAreKeptForTheOnlyLocalStatusThereIs(): void
    {
        $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertSame('SUP-7KQ4F2', (string) $this->settings->get(SupportTicketSender::LAST_REFERENCE_SETTING));
        $this->assertNotSame('', (string) $this->settings->get(SupportTicketSender::LAST_SENT_AT_SETTING));

        $sender = $this->sender($this->transport(200, []));
        $last = $sender->lastSent();
        $this->assertNotNull($last);
        $this->assertSame('SUP-7KQ4F2', $last['reference']);
    }

    // ── The last five references ────────────────────────────────────────

    /**
     * A reference exists to be copied into a GitHub issue, and nobody
     * reports within the minute: they send the evidence, look at the
     * problem some more, and write the issue that evening. Keeping only
     * the latest made the reference of two days ago unrecoverable —
     * exactly the one somebody comes back to the page for.
     */
    public function testTheLastFewReferencesAreKeptNewestFirst(): void
    {
        foreach (['SUP-AAAAAA', 'SUP-BBBBBB', 'SUP-CCCCCC'] as $reference) {
            $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => $reference]))
                ->send('other', 'Bonjour', 'chef@unite.be');
        }

        $recent = $this->sender($this->transport(200, []))->recentlySent();

        $this->assertSame(
            ['SUP-CCCCCC', 'SUP-BBBBBB', 'SUP-AAAAAA'],
            array_column($recent, 'reference')
        );
        $this->assertNotSame('', $recent[0]['sent_at']);
    }

    public function testTheListNeverGrowsPastWhatThePageShows(): void
    {
        for ($i = 0; $i < SupportTicketSender::RECENT_KEPT + 3; $i++) {
            $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-' . $i]))
                ->send('other', 'Bonjour', 'chef@unite.be');
        }

        $this->assertCount(SupportTicketSender::RECENT_KEPT, $this->sender($this->transport(200, []))->recentlySent());
    }

    /**
     * The category is stored as its VALUE and turned into a label only at
     * display time: a label is the receiver's wording of the moment, and a
     * frozen copy would print last year's vocabulary beside a reference
     * for as long as the row survives.
     */
    public function testTheCategoryIsShownAsALabelAndStoredAsAValue(): void
    {
        $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $stored = (string) $this->settings->get(SupportTicketSender::RECENT_SETTING);
        $this->assertStringContainsString('"category":"other"', $stored);

        $recent = $this->sender($this->transport(200, []))->recentlySent();
        $this->assertNotNull($recent[0]['category_label']);
        $this->assertNotSame('other', $recent[0]['category_label']);
    }

    /**
     * An installation that has been sending for a year must not read as
     * one that never sent anything, just because this list is newer than
     * its own history.
     */
    public function testAnInstallationOlderThanTheListStillShowsItsLastReference(): void
    {
        $this->settings->setInternal(SupportTicketSender::LAST_REFERENCE_SETTING, 'SUP-OLD123');
        $this->settings->setInternal(SupportTicketSender::LAST_SENT_AT_SETTING, '2026-01-02 03:04:05');

        $recent = $this->sender($this->transport(200, []))->recentlySent();

        $this->assertSame(['SUP-OLD123'], array_column($recent, 'reference'));
        $this->assertSame('2026-01-02 03:04:05', $recent[0]['sent_at']);
    }

    public function testAnInstallationThatNeverSentAnythingShowsNothing(): void
    {
        $this->assertSame([], $this->sender($this->transport(200, []))->recentlySent());
    }

    /**
     * Bookkeeping is never allowed to make a ticket that WAS accepted read
     * as one that was not — the same posture every other write on this
     * path takes.
     */
    public function testAStoredListThatIsNotOneIsNotFatal(): void
    {
        $this->settings->setInternal(SupportTicketSender::RECENT_SETTING, 'pas du json');

        $result = $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertTrue($result->sent);
        $this->assertSame(['SUP-7KQ4F2'], array_column($this->sender($this->transport(200, []))->recentlySent(), 'reference'));
    }

    /**
     * Valid JSON of the wrong SHAPE is the case a plain `is_array()` walks
     * straight past: a JSON object decodes to an array, the loop finds no
     * entry in it, and an installation with a year of history reads as one
     * that never sent anything.
     */
    public function testAStoredObjectIsTreatedAsNoHistoryAtAll(): void
    {
        $this->settings->setInternal(SupportTicketSender::RECENT_SETTING, '{"reference":"SUP-BADSHP"}');
        $this->settings->setInternal(SupportTicketSender::LAST_REFERENCE_SETTING, 'SUP-OLD123');
        $this->settings->setInternal(SupportTicketSender::LAST_SENT_AT_SETTING, '2026-01-02 03:04:05');

        $recent = $this->sender($this->transport(200, []))->recentlySent();

        $this->assertSame(['SUP-OLD123'], array_column($recent, 'reference'));
    }

    /** And the next accepted send replaces it rather than prepending onto it. */
    public function testASendAfterAStoredObjectWritesAListAgain(): void
    {
        $this->settings->setInternal(SupportTicketSender::RECENT_SETTING, '{"reference":"SUP-BADSHP"}');

        $result = $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertTrue($result->sent);
        $this->assertSame(['SUP-7KQ4F2'], array_column($this->sender($this->transport(200, []))->recentlySent(), 'reference'));
    }

    /**
     * @return array<string, array{int, array<string, mixed>|string, string}>
     */
    public static function failureProvider(): array
    {
        return [
            'the receiver answered with an error of its own' => [503, 'oops', ReceiverFailure::SERVER_ERROR],
            'the receiver refused the secret' => [403, ['status' => 'rejected'], ReceiverFailure::ACCESS_DENIED],
            'nothing listens at that address' => [404, 'introuvable', ReceiverFailure::NOT_FOUND],
            'it answered something unreadable' => [200, 'pas du json', SupportTicketSender::FAILURE_MALFORMED_ANSWER],
            'it refused' => [200, ['status' => 'refused', 'reason' => 'unknown_category'], SupportTicketSender::FAILURE_REFUSED],
            'it accepted without saying which ticket' => [200, ['status' => 'accepted'], SupportTicketSender::FAILURE_MALFORMED_ANSWER],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failureProvider')]
    public function testNothingIsRecordedAsSentUnlessTheReceiverSaidSo(
        int $status,
        array|string $body,
        string $expectedReason
    ): void {
        $transport = is_string($body)
            ? new RecordingTicketTransport(StatisticsTransportResponse::response($status, $body))
            : $this->transport($status, $body);

        $result = $this->sender($transport)->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertFalse($result->sent);
        $this->assertSame($expectedReason, $result->failureReason);
        $this->assertSame('', (string) $this->settings->get(SupportTicketSender::LAST_REFERENCE_SETTING));
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'support_ticket_sent'")->fetchColumn()
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function receiverReasonProvider(): array
    {
        return array_merge(
            array_combine(
                ReceiverFailure::RECEIVER_REASONS,
                array_map(static fn (string $reason): array => [$reason, $reason], ReceiverFailure::RECEIVER_REASONS)
            ),
            ['a reason this version has never heard of' => ['une phrase libre du receveur', ReceiverFailure::REASON_OTHER]]
        );
    }

    /**
     * Issue #1493: the receiver refuses with a reason, and the sender used
     * to keep only « refused ». The reason — held to a closed list, never
     * the receiver's own words — travels to the result and to the journal.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('receiverReasonProvider')]
    public function testTheReasonTheReceiverNamesReachesTheResultAndTheJournal(string $named, string $expected): void
    {
        $result = $this->sender($this->transport(200, ['status' => 'refused', 'reason' => $named]))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertSame(SupportTicketSender::FAILURE_REFUSED, $result->failureReason);
        $this->assertSame($expected, $result->receiverReason);
        $this->assertSame(200, $result->httpStatus);

        $context = (string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'support_ticket_not_sent'"
        )->fetchColumn();
        $this->assertStringContainsString('"receiver_reason":"' . $expected . '"', $context);
        $this->assertStringContainsString('"http_status":200', $context);
        $this->assertStringNotContainsString('phrase libre', $context);
    }

    /**
     * « Injoignable » is for no answer at all: a 403 or a 404 is an answer
     * and a retry cannot change it, so the status is recorded instead.
     */
    public function testAnAccessRefusalAndAMissingReceiverAreNotCalledUnreachable(): void
    {
        foreach ([403 => ReceiverFailure::ACCESS_DENIED, 404 => ReceiverFailure::NOT_FOUND] as $status => $reason) {
            $result = $this->sender($this->transport($status, []))->send('other', 'Bonjour', 'chef@unite.be');

            $this->assertSame($reason, $result->failureReason);
            $this->assertSame($status, $result->httpStatus);
            $this->assertTrue($result->isDefinitive());
        }

        $contexts = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'support_ticket_not_sent' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertStringContainsString('"http_status":403', (string) $contexts[0]);
        $this->assertStringContainsString('"http_status":404', (string) $contexts[1]);
    }

    public function testNoAnswerAtAllIsUnreachableAndCarriesNoStatus(): void
    {
        $result = $this->sender(new RecordingTicketTransport(StatisticsTransportResponse::transportError('timeout')))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertSame(ReceiverFailure::UNREACHABLE, $result->failureReason);
        $this->assertNull($result->httpStatus);
        $this->assertFalse($result->isDefinitive(), 'a server that did not answer may answer later');
    }

    public function testABadContactAddressIsRefusedBeforeAnythingLeaves(): void
    {
        $transport = $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']);

        $result = $this->sender($transport)->send('other', 'Bonjour', 'pas une adresse');

        $this->assertSame(SupportTicketSender::FAILURE_INVALID_CONTACT, $result->failureReason);
        $this->assertSame([], $transport->calls);
        $context = (string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'support_ticket_not_sent'"
        )->fetchColumn();
        $this->assertStringContainsString('invalid_contact', $context);
        $this->assertStringNotContainsString('pas une adresse', $context);
    }

    /**
     * A refusal still teaches the instance the vocabulary it should have
     * used — which is the whole point of publishing the list on every
     * answer.
     */
    public function testARefusalStillTeachesTheCategoryList(): void
    {
        $this->sender($this->transport(200, [
            'status' => 'refused',
            'reason' => 'unknown_category',
            'categories' => [['value' => 'nouvelle', 'label' => 'Nouvelle']],
        ]))->send('inexistante', 'Bonjour', 'chef@unite.be');

        $this->assertSame(
            [['value' => 'nouvelle', 'label' => 'Nouvelle']],
            $this->sender($this->transport(200, []))->categories()
        );
    }

    public function testTheShippedListIsWhatAnInstallationOffersBeforeItHasHeardOne(): void
    {
        $this->assertSame(TicketCategories::shipped(), $this->sender($this->transport(200, []))->categories());
    }

    /**
     * One malformed entry discredits the stored list: a picker half-built
     * from a corrupted setting is worse than the shipped one.
     */
    public function testAStoredListThatIsNotOneFallsBackToWhatWasShipped(): void
    {
        $this->settings->setInternal(SupportTicketSender::CATEGORIES_SETTING, '[{"value":"x"},{"nope":1}]');

        $this->assertSame(TicketCategories::shipped(), $this->sender($this->transport(200, []))->categories());
    }

    /**
     * « De quel module s'agit-il » is a question the receiver cannot ask
     * for every unit at once: two units run different sets, and
     * publishing the receiver's own modules would offer a unit
     * « Locations » for a feature it does not have while losing « Camps »
     * for one it does. So the module half is minted here, from what THIS
     * installation has enabled, and named the way each module's own menu
     * entry names it.
     */
    public function testOneCategoryPerEnabledModuleNamedTheWayItsMenuNamesIt(): void
    {
        $categories = $this->sender($this->transport(200, []), [
            'inbound_mail' => 'Courrier entrant',
            'camps' => 'Camps',
        ])->categories();

        $values = array_column($categories, 'value');
        $this->assertContains('module_camps', $values);
        $this->assertContains('module_inbound_mail', $values);
        $this->assertSame(
            'Courrier entrant',
            $categories[array_search('module_inbound_mail', $values, true)]['label']
        );
    }

    /**
     * « Autre » is the escape hatch, and an escape hatch that is not last
     * is the only answer anybody picks.
     */
    public function testTheEscapeHatchStaysLastWhateverElseIsOffered(): void
    {
        $categories = $this->sender($this->transport(200, []), ['camps' => 'Camps'])->categories();

        $this->assertSame('other', $categories[array_key_last($categories)]['value']);
    }

    /**
     * The modules are added to whatever fixed list is in force, the
     * receiver's own included — the two halves have different owners and
     * neither replaces the other.
     */
    public function testTheModulesAreAddedToTheListTheReceiverPublished(): void
    {
        $this->settings->setInternal(
            SupportTicketSender::CATEGORIES_SETTING,
            '[{"value":"nouvelle","label":"Nouvelle"},{"value":"other","label":"Autre"}]'
        );

        $values = array_column($this->sender($this->transport(200, []), ['camps' => 'Camps'])->categories(), 'value');

        $this->assertSame(['nouvelle', 'module_camps', 'other'], $values);
    }

    /**
     * An installation problem is one somebody has before they have a site
     * to report it from, so the tickets filed under « Installation » were
     * about everything else. « Vie privée » took its place, which is a
     * question units really do ask.
     */
    public function testTheShippedListRetiresInstallationAndOffersPrivacy(): void
    {
        $values = array_column(TicketCategories::shipped(), 'value');

        $this->assertNotContains('installation', $values);
        $this->assertContains('privacy', $values);
    }

    public function testTheJournalEntryCarriesTheReferenceAndNotAWordOfTheDescription(): void
    {
        $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']))
            ->send('desk_import', 'Une phrase que personne ne doit relire ici.', 'chef@unite.be');

        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'support_ticket_sent'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertSame('info', $row['level']);
        $this->assertStringContainsString('SUP-7KQ4F2', (string) $row['context']);
        $this->assertStringNotContainsString('personne ne doit relire', (string) $row['context']);
        $this->assertStringNotContainsString('personne ne doit relire', (string) $row['description']);
        $this->assertStringNotContainsString('chef@unite.be', (string) $row['context']);
    }

    /**
     * A ticket that did NOT leave is written down too.
     *
     * Only the success was journaled, and that is the worse half to have:
     * an administrator presses « Envoyer le ticket », nothing gets
     * through, and the event journal — which is also what the diagnostic
     * archive carries — says nothing at all. That is how a real « je crois
     * avoir envoyé un ticket » became unanswerable from either end: no
     * entry on the sender, no entry on the receiver, and no way to tell
     * whether it had ever been attempted.
     */
    public function testATicketThatDoesNotLeaveIsJournaledWithItsReason(): void
    {
        $result = $this->sender($this->transport(502, []))
            ->send('desk_import', 'Une phrase que personne ne doit relire ici.', 'chef@unite.be');

        $this->assertFalse($result->sent);

        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'support_ticket_not_sent'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row, 'a failed send must leave a trace');
        // A failed attempt is not a broken site.
        $this->assertSame('warning', $row['level']);
        $this->assertStringContainsString(ReceiverFailure::SERVER_ERROR, (string) $row['context']);
        $this->assertStringContainsString('"http_status":502', (string) $row['context']);
        $this->assertStringContainsString('desk_import', (string) $row['context']);
        // Same rule as the success entry beside it.
        $this->assertStringNotContainsString('personne ne doit relire', (string) $row['context']);
        $this->assertStringNotContainsString('chef@unite.be', (string) $row['context']);
    }

    /**
     * Every refusal, including the ones that never open a socket.
     */
    public function testAGuardRefusalIsJournaledJustTheSame(): void
    {
        $this->settings->setInternal('statistics_destination', 'http://scoutmagic.be');

        $this->sender($this->transport(200, []))->send('other', 'Bonjour', 'chef@unite.be');

        $context = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'support_ticket_not_sent'"
        )->fetchColumn();

        $this->assertIsString($context);
        $this->assertStringContainsString(TicketIdentityService::GUARD_INSECURE_DESTINATION, $context);
    }

    /**
     * The guards belong to the report and are called, not copied: a
     * destination that is not HTTPS stops the send before a socket is
     * opened.
     */
    public function testAGuardStopsTheSendBeforeAnythingLeaves(): void
    {
        $this->settings->setInternal('statistics_destination', 'http://scoutmagic.be');
        $transport = $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-1']);

        $result = $this->sender($transport)->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertFalse($result->sent);
        $this->assertSame(TicketIdentityService::GUARD_INSECURE_DESTINATION, $result->failureReason);
        $this->assertSame([], $transport->calls);
    }

    /**
     * Sending a ticket provisions the identity and leaves the daily report
     * exactly as it found it (roadmap IT-24).
     */
    public function testSendingATicketNeverEnablesTheDailyReport(): void
    {
        $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']))
            ->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertSame('0', (string) $this->settings->get('statistics_enabled'));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{32}$/',
            (string) $this->settings->get(InstallationIdentityService::INSTALLATION_ID_SETTING)
        );
    }

    /**
     * @param array<string, mixed> $answer
     */
    /**
     * Two accepted sends interleaved: the second lands entirely between
     * the first's read and its write (issue #199).
     *
     * That is the race, reproduced without threads. Before the
     * compare-and-swap, the first sender wrote back the list it had read
     * — a list that no longer existed — and the second's reference went
     * with it. The database now refuses that write, and the loser re-reads
     * and prepends onto the winner's list instead.
     */
    public function testAnInterleavedSendDoesNotEraseTheOneThatLandedMeanwhile(): void
    {
        $landedMeanwhile = false;

        // A settings instance of its own, like a second PHP process: two
        // requests do not share a cache, and sharing one here would test
        // something that cannot happen.
        $interleaving = new InterleavingSettingService(
            new SettingRepository($this->pdo),
            SupportTicketSender::RECENT_SETTING,
            function () use (&$landedMeanwhile): void {
                $landedMeanwhile = true;
                $other = $this->senderWith(
                    new SettingService(new SettingRepository($this->pdo)),
                    $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-SECOND'])
                );
                $this->assertTrue($other->send('other', 'Le deuxième envoi.', 'chef@unite.be')->sent);
            }
        );

        $first = $this->senderWith(
            $interleaving,
            $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-FIRST0'])
        );

        $this->assertTrue($first->send('other', 'Le premier envoi.', 'chef@unite.be')->sent);
        $this->assertTrue($landedMeanwhile, 'the interleaving hook never fired — the test proves nothing');

        // Read through a settings instance of its own, the way the page
        // that displays this list does on a later request. `$this->settings`
        // loaded its cache in setUp and nothing since has gone through it,
        // so it would answer with the state before either send.
        $reader = $this->senderWith(
            new SettingService(new SettingRepository($this->pdo)),
            $this->transport(200, [])
        );

        $recent = array_column($reader->recentlySent(), 'reference');

        $this->assertContains('SUP-FIRST0', $recent);
        $this->assertContains('SUP-SECOND', $recent, 'the interleaved send was erased by the one that read before it');
    }

    /**
     * Contention that never lets up: the list keeps what the winners
     * wrote, and this send simply does not get a row.
     *
     * There used to be a fallback here — the plain write of every version
     * before the compare-and-swap — and it would have overwritten the
     * whole list with this sender's own stale copy, which is the bug the
     * retry exists to prevent, reintroduced at the bottom of the retry.
     */
    public function testASenderThatLosesEveryAttemptErasesNothing(): void
    {
        $interleaving = new InterleavingSettingService(
            new SettingRepository($this->pdo),
            SupportTicketSender::RECENT_SETTING,
            // Fires before EVERY read of the key, not once: whatever this
            // sender is about to write is stale by the time it writes it,
            // for as many attempts as it makes.
            function (): void {
                $this->settings->setInternal(
                    SupportTicketSender::RECENT_SETTING,
                    (string) json_encode([[
                        'reference' => 'SUP-WINNER' . random_int(100000, 999999),
                        'sent_at' => '2026-09-07 07:00:00',
                        'category' => 'other',
                    ]])
                );
            },
            once: false
        );

        $sender = $this->senderWith(
            $interleaving,
            $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-LOSER0'])
        );

        // The ticket was accepted, and says so. Bookkeeping never decides
        // that — the same posture every other write on this path takes.
        $this->assertTrue($sender->send('other', 'Un envoi malchanceux.', 'chef@unite.be')->sent);

        $recent = array_column(
            $this->senderWith(
                new SettingService(new SettingRepository($this->pdo)),
                $this->transport(200, [])
            )->recentlySent(),
            'reference'
        );

        $this->assertCount(1, $recent, 'the loser must not have replaced the list with its own copy');
        $this->assertStringStartsWith('SUP-WINNER', $recent[0]);
    }

    /**
     * The receiver cannot be reached at all — the transport gives up with
     * an exception, and that exception quotes the request it was carrying.
     * The ticket is refused as unreachable, nothing is recorded as sent,
     * and the journal gets the reason and never the exception's text.
     */
    public function testATransportThatThrowsIsUnreachableAndItsMessageStaysOut(): void
    {
        $sender = $this->sender(new UnreachableTicketTransport());

        $result = $sender->send('desk_import', 'Une phrase que personne ne doit relire ici.', 'chef@unite.be');

        $this->assertFalse($result->sent);
        $this->assertSame(SupportTicketSender::FAILURE_UNREACHABLE, $result->failureReason);
        $this->assertNull($sender->lastSent());

        $context = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'support_ticket_not_sent'"
        )->fetchColumn();
        $this->assertIsString($context);
        $this->assertSame(
            ['reason' => SupportTicketSender::FAILURE_UNREACHABLE, 'category' => 'desk_import'],
            json_decode($context, true)
        );
    }

    /**
     * The receiver accepted the ticket and the last reference's setting
     * row is gone, so it cannot be written. The ticket still reads as
     * sent, is still journaled, and still joins the list of recent
     * references, whose own row is there.
     */
    public function testALastReferenceThatCannotBeWrittenDoesNotUndoTheTicket(): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([SupportTicketSender::LAST_REFERENCE_SETTING]);
        $this->settings->clearCache();
        $sender = $this->sender($this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2']));

        $result = $sender->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertTrue($result->sent);
        $this->assertSame('SUP-7KQ4F2', $result->reference);
        $this->assertNull($sender->lastSent(), 'Nothing recreated the row.');
        $this->assertSame(['SUP-7KQ4F2'], array_column($sender->recentlySent(), 'reference'));
        $this->assertSame(1, $this->sentCount());
    }

    /**
     * The database refuses every write to the list of recent references.
     * Each compare-and-swap attempt fails as « somebody else won », so the
     * sender re-reads and tries again, every attempt it has; then the
     * ticket — accepted by the receiver — still reads as sent, with its
     * last reference kept and the list left as it was.
     */
    public function testAListTheDatabaseRefusesToWriteDoesNotUndoTheTicket(): void
    {
        // A trigger takes no bound value: the key is written out, and held
        // to the constant so the two cannot drift apart.
        $this->assertSame('support_recent_tickets', SupportTicketSender::RECENT_SETTING);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_recent_tickets BEFORE UPDATE ON settings
             WHEN NEW.setting_key = 'support_recent_tickets'
             BEGIN SELECT RAISE(ABORT, 'écriture refusée'); END"
        );
        $reads = 0;
        $counting = new InterleavingSettingService(
            new SettingRepository($this->pdo),
            SupportTicketSender::RECENT_SETTING,
            function () use (&$reads): void {
                $reads++;
            },
            once: false
        );
        $sender = $this->senderWith(
            $counting,
            $this->transport(200, ['status' => 'accepted', 'ticket_reference' => 'SUP-7KQ4F2'])
        );

        $result = $sender->send('other', 'Bonjour', 'chef@unite.be');

        $this->assertTrue($result->sent);
        $this->assertSame(SupportTicketSender::RECENT_WRITE_ATTEMPTS, $reads, 'One read per attempt, all of them.');
        $this->assertSame('SUP-7KQ4F2', $result->reference);
        $this->assertSame('SUP-7KQ4F2', $sender->lastSent()['reference'] ?? null);
        $recent = $this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $recent->execute([SupportTicketSender::RECENT_SETTING]);
        $this->assertSame('', (string) $recent->fetchColumn());
        $this->assertSame(1, $this->sentCount());
    }

    private function sentCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'support_ticket_sent'"
        )->fetchColumn();
    }

    private function transport(int $status, array $answer): RecordingTicketTransport
    {
        return new RecordingTicketTransport(
            StatisticsTransportResponse::response($status, (string) json_encode($answer))
        );
    }

    /**
     * @param array<string, string> $moduleNames the modules this
     *        installation has enabled, as the composition root passes
     *        them; empty for the fixed list alone
     */
    private function sender(StatisticsTransportInterface $transport, array $moduleNames = []): SupportTicketSender
    {
        return $this->senderWith($this->settings, $transport, $moduleNames);
    }

    /**
     * The same sender on a settings instance the caller chooses — one per
     * contender, so a test can have two of them the way two requests do.
     *
     * @param array<string, string> $moduleNames
     */
    private function senderWith(
        SettingService $settings,
        StatisticsTransportInterface $transport,
        array $moduleNames = []
    ): SupportTicketSender {
        $journal = new JournalService(new JournalRepository($this->pdo));

        return new SupportTicketSender(
            $settings,
            new TicketIdentityService(
                $settings,
                new InstallationIdentityService($settings, $this->secretManager),
                $journal
            ),
            $transport,
            $journal,
            '1.0.33',
            null,
            $moduleNames
        );
    }
}

/**
 * A settings instance that lets something else happen between one read and
 * the write that follows it.
 *
 * The only way to reproduce a lost update in a single process: the hook
 * fires AFTER the value is read, so the reader is holding a value that is
 * already stale by the time it tries to write it.
 */
final class InterleavingSettingService extends SettingService
{
    /** @var (callable(): void)|null */
    private $interleave;

    public function __construct(
        SettingRepository $repository,
        private string $watchedKey,
        callable $interleave,
        /**
         * True for one interleaving — a single competitor, the ordinary
         * lost-update race. False keeps firing, which is contention that
         * never lets up: what the caller is about to write is stale on
         * every attempt it makes.
         */
        private bool $once = true
    ) {
        parent::__construct($repository);
        $this->interleave = $interleave;
    }

    public function get(string $key, ?string $moduleId = null, mixed $default = null): mixed
    {
        $value = parent::get($key, $moduleId, $default);

        // Only for the key under test: every other read on this instance
        // has to behave exactly as it always does.
        if ($key === $this->watchedKey && $this->interleave !== null) {
            $interleave = $this->interleave;

            if ($this->once) {
                $this->interleave = null;
            }

            $interleave();
        }

        return $value;
    }
}

/**
 * Records what was sent and answers what the test told it to.
 */
final class RecordingTicketTransport implements StatisticsTransportInterface
{
    /** @var array<int, array{url: string, body: string, token: string}> */
    public array $calls = [];

    public function __construct(private StatisticsTransportResponse $response)
    {
    }

    public function post(string $url, string $jsonBody, string $bearerToken, string $userAgent): StatisticsTransportResponse
    {
        $this->calls[] = ['url' => $url, 'body' => $jsonBody, 'token' => $bearerToken];

        return $this->response;
    }
}

/**
 * A receiver that cannot be reached, whose failure quotes the request it
 * was carrying — the case the sender keeps the exception's text out of
 * the journal for.
 */
final class UnreachableTicketTransport implements StatisticsTransportInterface
{
    public function post(
        string $url,
        string $jsonBody,
        string $bearerToken,
        string $userAgent
    ): StatisticsTransportResponse {
        throw new \RuntimeException('Connexion refusée par ' . $url . ' pendant l\'envoi de ' . $jsonBody);
    }
}
