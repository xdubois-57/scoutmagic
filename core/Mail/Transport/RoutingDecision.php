<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * What the resolver decided for one recipient on one lane, and why
 * (issue #1831) — what the send path applies, what the journal of an
 * account-access message records, and what « Tester une adresse » shows.
 */
final class RoutingDecision
{
    public const SOURCE_NONE = 'none';
    public const SOURCE_MANUAL_DOMAIN = 'manual_domain';
    public const SOURCE_MANUAL_FAMILY = 'manual_family';
    public const SOURCE_SEED = 'seed';

    /** The family was recognised by its public aliases. */
    public const FAMILY_VIA_ALIAS = 'alias';
    /** The family was recognised by the MX cache. */
    public const FAMILY_VIA_MX = 'mx';

    public function __construct(
        public readonly string $source,
        public readonly ?MailRoutingRule $rule,
        /** The relay to try first, or null for the lane's usual order. */
        public readonly ?int $providerId,
        public readonly ?MailFamily $family,
        public readonly ?string $familyVia
    ) {
    }

    public static function none(?MailFamily $family = null, ?string $familyVia = null): self
    {
        return new self(self::SOURCE_NONE, null, null, $family, $familyVia);
    }

    /**
     * The rule in words a journal may carry: the kind and the id, a family
     * by name, an exact domain never (SECURITY.md §11).
     */
    public function describe(): string
    {
        if ($this->rule === null) {
            return 'ordre habituel';
        }

        $what = match ($this->source) {
            self::SOURCE_MANUAL_DOMAIN => 'exception sur un domaine exact',
            self::SOURCE_MANUAL_FAMILY => 'exception sur la ' . $this->rule->target->publicLabel(),
            default => 'proposition des boîtes témoins (' . $this->rule->target->publicLabel() . ')',
        };

        return $what . ' nº ' . $this->rule->id
            . ($this->providerId === null ? ', ordre habituel pour cette voie' : '');
    }
}
