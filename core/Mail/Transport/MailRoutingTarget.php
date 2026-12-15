<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * Who a routing rule is about: a family of mailboxes, or one exact domain
 * (issue #1831). Never a suffix, never an address.
 */
final class MailRoutingTarget
{
    public const KIND_FAMILY = 'family';
    public const KIND_DOMAIN = 'domain';

    private function __construct(
        public readonly string $kind,
        public readonly ?MailFamily $family,
        public readonly ?string $domain
    ) {
    }

    public static function family(MailFamily $family): self
    {
        return new self(self::KIND_FAMILY, $family, null);
    }

    /**
     * @throws \InvalidArgumentException when the text is not a plausible
     *         domain once normalised — a rule written under a key nothing
     *         can match would be a rule that silently does nothing
     */
    public static function domain(string $domain): self
    {
        $normalized = MailDomainName::normalize($domain);
        if (!MailDomainName::isPlausible($normalized)) {
            throw new \InvalidArgumentException('Not a plausible domain.');
        }

        return new self(self::KIND_DOMAIN, null, $normalized);
    }

    /**
     * The target the seed boxes mean by one of their keys: a family's
     * provider key (`outlook.com`) is that family, anything else is the
     * domain itself — the column a box's results are counted under.
     */
    public static function fromSeedKey(string $key): self
    {
        $family = MailFamily::fromProviderKey(MailDomainName::normalize($key));

        return $family !== null ? self::family($family) : self::domain($key);
    }

    /** The key a seed reading uses for this target — the inverse of fromSeedKey(). */
    public function seedKey(): string
    {
        return $this->family?->providerKey() ?? (string) $this->domain;
    }

    public function isFamily(): bool
    {
        return $this->kind === self::KIND_FAMILY;
    }

    /**
     * What a journal line or a support archive may say about this target:
     * a family by name, an exact domain never (SECURITY.md §11).
     */
    public function publicLabel(): string
    {
        return $this->family !== null ? 'famille ' . $this->family->label() : 'domaine exact';
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind
            && $this->family === $other->family
            && $this->domain === $other->domain;
    }
}
