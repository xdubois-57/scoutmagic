<?php

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Config\SettingService;
use Core\Mail\MailIdentity;
use Core\Mail\UnitAddresses;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1519: the rule a renter's other addresses follow since #1106 and
 * #1253, shared so a camp's contacts follow the same one. Its rentals
 * cases stay in `OtherRenterEmailRuleTest`.
 */
final class UnitAddressesTest extends TestCase
{
    /** @param array<string, string> $values */
    private function settings(array $values): SettingService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(static fn(string $key): ?string => $values[$key] ?? null);

        return $settings;
    }

    private function unit(): UnitAddresses
    {
        return new UnitAddresses(
            $this->settings([
                MailIdentity::SETTING_FROM_ADDRESS => 'site@unite.example',
                MailIdentity::SETTING_REPLY_ADDRESS => 'reponses@webmail.example',
                'contact_email' => 'contact@gmail.com',
            ]),
            static fn(): array => ['camps@gmail.com']
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'the sending address' => ['site@unite.example', true],
            'the reply address' => ['reponses@webmail.example', true],
            'the contact address, case and spaces aside' => ['  Contact@Gmail.com ', true],
            'a box the module reads, tagged' => ['camps+sejour-12@gmail.com', true],
            'a colleague on the domain the site sends from' => ['tresorier@unite.example', true],
            'a stranger on the reply address\'s domain' => ['quelquun@webmail.example', false],
            'a stranger on a shared webmail' => ['fermier@gmail.com', false],
            'nothing' => ['', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addresses')]
    public function testWhichAddressesAreTheUnits(string $address, bool $expected): void
    {
        $this->assertSame($expected, $this->unit()->contains($address));
    }

    public function testASiteSendingFromAWebmailOwnsOnlyItsExactAddresses(): void
    {
        $unit = new UnitAddresses($this->settings([MailIdentity::SETTING_FROM_ADDRESS => 'unite@gmail.com']));

        $this->assertTrue($unit->contains('unite@gmail.com'));
        $this->assertFalse($unit->contains('fermier@gmail.com'));
    }

    public function testTheBoxesAreAskedOnceWhateverTheNumberOfQuestions(): void
    {
        $asked = 0;
        $unit = new UnitAddresses(null, static function () use (&$asked): array {
            $asked++;

            return ['camps@unite.example'];
        });

        $this->assertTrue($unit->contains('camps@unite.example'));
        $this->assertFalse($unit->contains('autre@unite.example'), 'a box is no domain of the unit');
        $this->assertSame(1, $asked);
    }
}
