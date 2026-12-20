<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

use Modules\Rental\Service\RentalException;

/**
 * What a booking's invoice and contract are made out to (§22.6): the rules
 * every form that writes it shares — the public request, the renter's
 * tracking page and the manager's « Facture » page.
 *
 * One place for them since #1944, when the public request started asking
 * for the address too: three forms with three copies of the limits would
 * be three answers to the same paste.
 *
 * - **Fits** applies everywhere: a value no encrypted column could hold is
 *   refused, whoever typed it.
 * - **Complete** applies to the renter only (the public request and the
 *   tracking page): the address and a country, which the contract cannot
 *   be drawn up without. A manager keeps the right to correct or clear
 *   anything on any file, so their page asks only that it fits — the
 *   maintainer's decision on #1944.
 *
 * The values are what the repository stores: a blank field is null, and
 * the country is upper-cased, as RentalBookingRepository::encryptCountry()
 * reads it.
 */
final class BillingIdentity
{
    /** The fields, in the order the forms show them. */
    public const FIELDS = ['address', 'country', 'name', 'email', 'vat_number', 'enterprise_number', 'reference'];

    /**
     * The longest value each field takes, in characters.
     *
     * **Every field but the country is an encrypted `BLOB`**, and AES-GCM
     * adds a nonce and a tag to what it is given — so a value near the
     * column's ceiling comes back over it, and MySQL either refuses the
     * whole update or truncates it into ciphertext that will never decrypt.
     * The ceiling is far above any real invoice address; it is a guard
     * against a paste, not a formatting rule. The country has none here:
     * {@see assertComplete()} checks its form, and on the manager's page a
     * value that is not two letters is not stored, as before.
     */
    public const LIMITS = [
        'name' => 200,
        'address' => 500,
        'vat_number' => 32,
        'enterprise_number' => 32,
        'email' => 254,
        'reference' => 100,
    ];

    /** The French name of each, for a refusal. */
    private const LABELS = [
        'name' => 'Raison sociale',
        'address' => 'Adresse',
        'country' => 'Pays',
        'vat_number' => 'Numéro de TVA',
        'enterprise_number' => "Numéro d'entreprise",
        'email' => 'Email de facturation',
        'reference' => 'Votre référence',
    ];

    /** The country a new request starts with: most renters are Belgian. */
    public const DEFAULT_COUNTRY = 'BE';

    /**
     * The identity a form posted, keyed by field: trimmed, a blank field
     * null, the country upper-cased.
     *
     * @param callable(string): mixed $posted reads one posted field by its
     *     form name (`billing_address`, …)
     * @return array<string, ?string>
     */
    public static function fromPosted(callable $posted): array
    {
        $identity = [];
        foreach (self::FIELDS as $field) {
            $value = $posted('billing_' . $field);
            $value = is_string($value) ? trim($value) : '';
            $identity[$field] = $value === '' ? null : $value;
        }
        if ($identity['country'] !== null) {
            $identity['country'] = strtoupper($identity['country']);
        }

        return $identity;
    }

    /**
     * Refuses a value no column could hold.
     *
     * @param array<string, ?string> $identity
     * @throws RentalException
     */
    public static function assertFits(array $identity): void
    {
        foreach (self::LIMITS as $field => $limit) {
            $value = $identity[$field] ?? null;
            if (is_string($value) && mb_strlen($value) > $limit) {
                throw new RentalException(sprintf(
                    'Le champ « %s » dépasse %d caractères.',
                    self::LABELS[$field],
                    $limit
                ));
            }
        }
    }

    /**
     * Refuses what a renter may not leave the identity as: without an
     * address or a country, or with either one malformed.
     *
     * The country is the two-letter code the repository stores, and was
     * already the only form it kept — anything else used to be dropped
     * without a word, which is a silent loss on a form that now requires it.
     *
     * @param array<string, ?string> $identity
     * @throws RentalException
     */
    public static function assertComplete(array $identity): void
    {
        self::assertFits($identity);

        if (trim((string) ($identity['address'] ?? '')) === '') {
            throw new RentalException('L\'adresse de facturation est obligatoire.');
        }

        $country = strtoupper(trim((string) ($identity['country'] ?? '')));
        if ($country === '') {
            throw new RentalException('Le pays de facturation est obligatoire.');
        }
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new RentalException('Le pays s\'écrit en deux lettres, par exemple BE.');
        }

        $email = $identity['email'] ?? null;
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RentalException('L\'email de facturation n\'est pas une adresse valide.');
        }
    }
}
