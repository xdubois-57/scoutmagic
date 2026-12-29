<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Dmarc;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Mail\Feedback\Dmarc\ObservedSenders;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Where the site's own messages were seen leaving from (issue #2016): the
 * one evidence that places the local send.
 */
#[Group('database')]
final class ObservedSendersTest extends TestCase
{
    private SettingService $settings;

    protected function setUp(): void
    {
        $this->settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        ObservedSenders::declareSetting($this->settings);
        $this->settings->register('mail_from_address', 'info@unite.be', 'email', 'Expédition', '');
    }

    private static function headers(string $address, string $verdict = 'Pass', string $from = 'info@unite.be'): string
    {
        return "Return-Path: <{$from}>\r\nReceived-SPF: {$verdict} (mx.test: domain of {$from}) receiver=mx.test;\r\n"
            . " client-ip={$address}; helo=mail.test;\r\nSubject: Le camp\r\n";
    }

    private function observe(string $headers, ?int $relay, string $at = '2026-12-01 08:00:00'): void
    {
        ObservedSenders::observe($this->settings, $headers, $relay, new \DateTimeImmutable($at));
    }

    private function relayFor(string $address, string $at = '2026-12-02 08:00:00'): ?int
    {
        return ObservedSenders::remembered($this->settings)->relayFor($address, new \DateTimeImmutable($at));
    }

    public function testTheLocalSendIsPlacedByItsOwnMessage(): void
    {
        $this->observe(self::headers('198.51.100.7'), 0);

        $this->assertSame(0, $this->relayFor('198.51.100.7'));
        $this->assertNull($this->relayFor('198.51.100.8'), 'And no neighbour of it.');
    }

    /** An IPv4 whose hex digits are all decimal, and an IPv6 in another spelling. */
    public function testAddressesAreComparedAsBytes(): void
    {
        $this->observe(self::headers('51.68.1.1'), 3);
        $this->observe(self::headers('2a01:111:f40::7'), 4);

        $this->assertSame(3, $this->relayFor('51.68.1.1'));
        $this->assertSame(4, $this->relayFor('2a01:0111:0f40:0::0007'));
    }

    public function testWithoutEnoughEvidenceNothingIsRecorded(): void
    {
        $this->observe(self::headers('198.51.100.7'), null);
        $this->observe(self::headers('198.51.100.7', 'SoftFail'), 0);
        $this->observe(self::headers('198.51.100.7', 'Pass', 'x@redirection.example'), 0);
        $this->observe(self::headers('10.0.0.4'), 0);
        $this->observe('', 0);

        $this->assertSame('', (string) $this->settings->get(ObservedSenders::SETTING_KEY));
    }

    /** Issue #2164: the reverse DNS check reads the address the local send last left from. */
    public function testTheLatestPublicAddressOfARelayIsGivenAndNoOther(): void
    {
        $this->observe(self::headers('198.51.100.7'), 0, '2026-11-01 08:00:00');
        $this->observe(self::headers('2001:db8::25'), 0, '2026-12-01 08:00:00');
        $this->observe(self::headers('203.0.113.9'), 3, '2026-12-01 09:00:00');
        $latest = fn(int $relay, string $at): ?string => ObservedSenders::remembered($this->settings)
            ->latestPublicAddressFor($relay, new \DateTimeImmutable($at));

        $this->assertSame('2001:db8::25', $latest(0, '2026-12-02 08:00:00'));
        $this->assertSame('203.0.113.9', $latest(3, '2026-12-02 08:00:00'));
        $this->assertNull($latest(5, '2026-12-02 08:00:00'), 'A relay never seen has none.');
        $this->assertNull($latest(0, '2027-06-01 08:00:00'), 'An old sighting says nothing.');
    }

    /** A relay leaving from the web server's own address must not hide the local send. */
    public function testTwoRelaysSharingAnAddressAreBothRemembered(): void
    {
        $this->observe(self::headers('198.51.100.7'), 0, '2026-12-01 08:00:00');
        $this->observe(self::headers('198.51.100.7'), 3, '2026-12-01 09:00:00');

        $seen = ObservedSenders::remembered($this->settings);
        $at = new \DateTimeImmutable('2026-12-02 08:00:00');
        $this->assertSame('198.51.100.7', $seen->latestPublicAddressFor(0, $at));
        $this->assertSame('198.51.100.7', $seen->latestPublicAddressFor(3, $at));
        $this->assertSame(3, $seen->relayFor('198.51.100.7', $at), 'The source is still the last one seen.');

        $this->observe(self::headers('198.51.100.7'), 0, '2026-12-01 10:00:00');
        $this->assertSame(0, $this->relayFor('198.51.100.7'));
    }

    public function testASightingLapsesAndASecondOneRenewsIt(): void
    {
        $this->observe(self::headers('198.51.100.7'), 0);
        $this->assertSame(0, $this->relayFor('198.51.100.7', '2027-03-01 07:59:00'));
        $this->assertNull($this->relayFor('198.51.100.7', '2027-03-01 08:01:00'));

        $this->observe(self::headers('198.51.100.7'), 5, '2027-02-01 08:00:00');
        $this->assertSame(5, $this->relayFor('198.51.100.7', '2027-03-01 08:01:00'));

        $this->observe(self::headers('198.51.100.9'), 0, '2027-08-01 08:00:00');
        $stored = (string) $this->settings->get(ObservedSenders::SETTING_KEY);
        $this->assertStringNotContainsString('198.51.100.7', $stored);
    }

    /** Ninety days hold even when no message ever comes back again. */
    public function testThePurgeDeletesWhatHasLapsedAndNothingElse(): void
    {
        $this->observe(self::headers('198.51.100.7'), 0);
        $this->observe(self::headers('198.51.100.8'), 0, '2027-01-15 08:00:00');

        ObservedSenders::purge($this->settings, new \DateTimeImmutable('2027-03-02 08:00:00'));
        $stored = (string) $this->settings->get(ObservedSenders::SETTING_KEY);
        $this->assertStringNotContainsString('198.51.100.7', $stored);
        $this->assertStringContainsString('198.51.100.8', $stored);

        ObservedSenders::purge($this->settings, new \DateTimeImmutable('2027-06-01 08:00:00'));
        $this->assertSame('', (string) $this->settings->get(ObservedSenders::SETTING_KEY));
    }

    public function testAnotherSendingDomainStartsFromNothing(): void
    {
        $this->observe(self::headers('198.51.100.7'), 0);
        $this->settings->setInternal('mail_from_address', 'info@autre.be');

        $this->assertNull($this->relayFor('198.51.100.7'));
    }

    /** Two passes at once: the second must not write back the list it read before the first. */
    public function testAnAddressWrittenMeanwhileIsNotLost(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $ours = new SettingService(new SettingRepository($pdo));
        $theirs = new SettingService(new SettingRepository($pdo));
        $ours->register('mail_from_address', 'info@unite.be', 'email', 'Expédition', '');
        ObservedSenders::declareSetting($ours);
        $ours->get(ObservedSenders::SETTING_KEY);
        $at = new \DateTimeImmutable('2026-12-01 08:00:00');

        ObservedSenders::observe($theirs, self::headers('198.51.100.7'), 0, $at);
        ObservedSenders::observe($ours, self::headers('198.51.100.8'), 3, $at);

        $seen = ObservedSenders::remembered($ours);
        $this->assertSame(0, $seen->relayFor('198.51.100.7', $at));
        $this->assertSame(3, $seen->relayFor('198.51.100.8', $at));
    }

    /** After an update the scheduler may run before any page declares the setting. */
    public function testASettingNobodyDeclaredYetIsStillWritten(): void
    {
        $settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        $settings->register('mail_from_address', 'info@unite.be', 'email', 'Expédition', '');
        $at = new \DateTimeImmutable('2026-12-01 08:00:00');

        ObservedSenders::observe($settings, self::headers('198.51.100.7'), 0, $at);

        $this->assertSame(0, ObservedSenders::remembered($settings)->relayFor('198.51.100.7', $at));
    }

    public function testTheListIsBoundedAndKeepsTheLatest(): void
    {
        $rows = [];
        for ($i = 0; $i < ObservedSenders::MAX_ADDRESSES; $i++) {
            $rows[] = ['a' => '198.51.' . intdiv($i, 250) . '.' . $i % 250, 'r' => 1, 'd' => 'unite.be',
                'at' => '2026-11-30 08:00:00'];
        }
        $rows[0]['at'] = '2026-11-01 08:00:00';
        $this->settings->setInternal(ObservedSenders::SETTING_KEY, (string) json_encode($rows));

        $this->observe(self::headers('203.0.113.5'), 0);

        $stored = json_decode((string) $this->settings->get(ObservedSenders::SETTING_KEY), true);
        $this->assertCount(ObservedSenders::MAX_ADDRESSES, $stored);
        $this->assertSame(0, $this->relayFor('203.0.113.5'));
        $this->assertNull($this->relayFor('198.51.0.0'), 'The oldest gives way.');
    }

    public function testAnUnreadableReadingPlacesNobody(): void
    {
        $noAddress = '[{"a":"x","r":0,"d":"unite.be","at":"2026-12-01 08:00:00"}]';
        $noDate = '[{"a":"198.51.100.7","r":0,"d":"unite.be"}]';
        foreach (['pas du JSON', '[1]', $noAddress, $noDate] as $raw) {
            $this->settings->setInternal(ObservedSenders::SETTING_KEY, $raw);
            $this->assertNull($this->relayFor('198.51.100.7'));
        }
    }

    /** What the consumer measures matters more than this by-product of it. */
    public function testAReadingThatCannotBeStoredDoesNotReachTheCaller(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register('mail_from_address', 'info@unite.be', 'email', 'Expédition', '');
        $pdo->exec('DROP TABLE settings');

        ObservedSenders::observe($settings, self::headers('198.51.100.7'), 0);

        $this->expectNotToPerformAssertions();
    }
}
