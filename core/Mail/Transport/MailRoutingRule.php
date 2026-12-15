<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * One row of `mail_routing_rules` (issue #1831): a target, an origin, and
 * the relay each lane tries first — null being the lane's usual order.
 */
final class MailRoutingRule
{
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_SEED = 'seed';

    /**
     * @param array<string, ?int> $providers lane value => relay id or null
     */
    public function __construct(
        public readonly int $id,
        public readonly MailRoutingTarget $target,
        public readonly string $origin,
        private array $providers,
        public readonly \DateTimeImmutable $updatedAt,
        public readonly ?int $updatedBy
    ) {
    }

    /** The relay this lane tries first, or null for the lane's usual order. */
    public function providerFor(MailLane $lane): ?int
    {
        return $this->providers[$lane->value] ?? null;
    }

    public function isManual(): bool
    {
        return $this->origin === self::ORIGIN_MANUAL;
    }
}
