<?php

/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Booking;

use Modules\Rental\Booking\BillingIdentity;
use Modules\Rental\Service\RentalException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The billing coordinates' two rules (#1944): what fits the columns,
 * everywhere, and what the contract needs, on the renter's side only.
 */
class BillingIdentityTest extends TestCase
{
    public function testWhatIsPostedIsTrimmedBlankBecomesNullAndTheCountryUpperCased(): void
    {
        $posted = [
            'billing_address' => "  Rue Haute 12\n1000 Bruxelles  ",
            'billing_country' => ' be ',
            'billing_name' => '   ',
            'billing_email' => null,
        ];

        $identity = BillingIdentity::fromPosted(static fn(string $field): mixed => $posted[$field] ?? null);

        $this->assertSame("Rue Haute 12\n1000 Bruxelles", $identity['address']);
        $this->assertSame('BE', $identity['country']);
        $this->assertNull($identity['name']);
        $this->assertNull($identity['email']);
        $this->assertSame(BillingIdentity::FIELDS, array_keys($identity));
    }

    public function testAnAddressAndACountryAreEnoughForTheRenter(): void
    {
        BillingIdentity::assertComplete(['address' => 'Rue Haute 12', 'country' => 'BE']);
        // In lower case too: the repository upper-cases it on the way in.
        BillingIdentity::assertComplete(['address' => 'Rue Haute 12', 'country' => 'fr']);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{array<string, ?string>, string}>
     */
    public static function incomplete(): iterable
    {
        yield 'no address' => [['address' => null, 'country' => 'BE'], 'adresse de facturation est obligatoire'];
        yield 'a blank address' => [['address' => '  ', 'country' => 'BE'], 'adresse de facturation est obligatoire'];
        yield 'no country' => [['address' => 'Rue Haute 12', 'country' => null], 'pays de facturation est obligatoire'];
        yield 'a country in full' => [['address' => 'Rue Haute 12', 'country' => 'Belgique'], 'deux lettres'];
        yield 'a country of one letter' => [['address' => 'Rue Haute 12', 'country' => 'B'], 'deux lettres'];
        yield 'an invalid email' => [
            ['address' => 'Rue Haute 12', 'country' => 'BE', 'email' => 'nobody'],
            "n'est pas une adresse valide",
        ];
        yield 'an address over 500' => [['address' => str_repeat('a', 501), 'country' => 'BE'], 'dépasse 500'];
    }

    /**
     * @param array<string, ?string> $identity
     */
    #[DataProvider('incomplete')]
    public function testTheRenterIsRefusedWhatTheContractCannotUse(array $identity, string $message): void
    {
        $this->expectException(RentalException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/');

        BillingIdentity::assertComplete($identity);
    }

    /** The manager's side: only the lengths, every field optional. */
    public function testTheLengthsAloneAllowAnEmptyIdentity(): void
    {
        BillingIdentity::assertFits(['address' => null, 'country' => null, 'name' => 'ASBL']);
        $this->addToAssertionCount(1);

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('Le champ « Votre référence » dépasse 100 caractères.');
        BillingIdentity::assertFits(['reference' => str_repeat('r', 101)]);
    }

    public function testTheLengthIsCountedInCharactersNotBytes(): void
    {
        BillingIdentity::assertFits(['address' => str_repeat('é', 500)]);
        $this->addToAssertionCount(1);
    }
}
