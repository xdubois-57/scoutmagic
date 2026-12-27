<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

final class Account
{
    public const TYPE_BANK = 'bank';
    public const TYPE_CASH = 'cash';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';

    /**
     * Reversible, like a category's is_active — an admin toggles an
     * account between active/inactive (Controller\ConfigAccountController's
     * "activate"/"deactivate" actions), never a one-way archive. The
     * stored value stays 'archived' (unchanged schema.sql ENUM — nothing
     * to gain from a data migration just to rename it) even though
     * nothing in the app calls it that anymore.
     */
    public const STATUS_INACTIVE = 'archived';

    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $accountType,
        public readonly ?int $sectionId,
        public readonly ?string $iban,
        public readonly ?string $holderName,
        public readonly string $roleMinView,
        public readonly string $status,
        public readonly bool $isDefault = false,
        public readonly ?string $sectionName = null
    ) {
    }

    /**
     * What a page shows for this account: a section's default account
     * carries the name its section has NOW (issue #2159) — its stored
     * name was the section's name or Desk code on the day it was created
     * and is never renamed, since the transfer category and the journal
     * are keyed to it. Any other account, a section with no name, or a
     * section that no longer resolves, keeps the stored name — and so
     * does an account named by hand ({@see FinanceService::withSectionNames()}).
     */
    public function label(): string
    {
        $sectionName = trim((string) $this->sectionName);

        return $this->isDefault && $this->sectionId !== null && $sectionName !== '' ? $sectionName : $this->name;
    }

    /** The same account, with the current name of its section for {@see label()}. */
    public function withSectionName(?string $sectionName): self
    {
        return new self(
            $this->id,
            $this->name,
            $this->accountType,
            $this->sectionId,
            $this->iban,
            $this->holderName,
            $this->roleMinView,
            $this->status,
            $this->isDefault,
            $sectionName
        );
    }
}
