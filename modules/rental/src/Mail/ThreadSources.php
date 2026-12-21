<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Modules\InboundMail\Api\InboundMessage;

/**
 * Everything a booking's thread is assembled from (#1966), read once by
 * `Service\RentalThreadService` and handed to `BookingMailTimeline`, which
 * stays pure: what inbound mail filed under the booking, what the site
 * sent, what the renter wrote on their page, and what tells them apart —
 * the renter's addresses, the messages nobody has read, who wrote what.
 */
final class ThreadSources
{
    /** @var list<string> */
    public readonly array $renterAddresses;

    /**
     * @param InboundMessage[] $received the messages filed under the booking,
     *     received or read in the box's « Envoyés »
     * @param SentEmail[] $sent what the site sent the renter about it
     * @param array<int, string> $documentNames the booking's documents, by id
     * @param RenterMessage[] $renterMessages written on the tracking page
     * @param list<string> $renterAddresses the renter's own address and the
     *     booking's « Autres adresses du locataire », in any case
     * @param list<string> $unreadKeys `source:id` of the unread messages
     * @param array<int, string> $authorNames who wrote each « Écrire au
     *     locataire » e-mail, by sent e-mail id
     */
    public function __construct(
        public readonly array $received = [],
        public readonly array $sent = [],
        public readonly array $documentNames = [],
        public readonly array $renterMessages = [],
        array $renterAddresses = [],
        public readonly array $unreadKeys = [],
        public readonly array $authorNames = []
    ) {
        $this->renterAddresses = array_values(array_filter(array_map(
            static fn(string $address): string => \Core\Security\EncryptionService::normalizeEmailForIndex($address),
            $renterAddresses
        ), static fn(string $address): bool => $address !== ''));
    }

    public function isRenterAddress(string $address): bool
    {
        $normalized = \Core\Security\EncryptionService::normalizeEmailForIndex($address);

        return $normalized !== '' && in_array($normalized, $this->renterAddresses, true);
    }
}
