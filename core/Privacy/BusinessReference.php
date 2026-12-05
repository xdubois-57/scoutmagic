<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * A business record an erasure deletes, named so that ANOTHER module can
 * delete what hangs off it — a rental booking, and the mail filed under it.
 *
 * Same two halves as inbound mail's filing (`consumer_id`,
 * `business_reference`, `Modules\InboundMail\Api\InboundMailInterface::
 * purgeReference()`): the module that owns the record, and its reference
 * there. Neither is a person's data — an id, a booking number.
 *
 * This is what lets the erasure reach mail filed under a booking even when
 * inbound mail is DISABLED (D4): the reference travels through the core's
 * {@see ErasureContext}, not through a module API that answers null while
 * its module is off.
 */
final class BusinessReference
{
    public function __construct(
        public readonly string $consumerId,
        public readonly string $reference
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $consumerId) !== 1) {
            throw new \InvalidArgumentException('A business reference consumer is a module-style id.');
        }
        if (trim($reference) === '') {
            throw new \InvalidArgumentException('A business reference is not empty.');
        }
    }

    /** One string per reference, for de-duplication. */
    public function key(): string
    {
        return $this->consumerId . "\0" . $this->reference;
    }
}
