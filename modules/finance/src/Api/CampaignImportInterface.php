<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * Public contract for the data migration module (ARCHITECTURE.md §7.5,
 * issue #2273): **take over the payment campaigns a former site was still
 * running**, whose communications the families already have.
 *
 * An imported campaign is open, has no source workbook and was notified to
 * nobody. No e-mail, no notification. What was received is not taken from
 * the former site: the bank movements already on file say it, so they are
 * imported first.
 */
interface CampaignImportInterface extends ImportTargetsInterface
{
    /** The most one line may ask, a workbook's or a migration's. */
    public const MAX_AMOUNT_CENTS = 500000;

    /** The longest name of a campaign, in characters. */
    public const MAX_LABEL_LENGTH = 150;

    /**
     * The most a campaign's column names, or one line's merge fields, may
     * weigh as JSON: a TEXT and a BLOB hold 65 535 bytes, encryption
     * included.
     */
    public const MAX_MERGE_BYTES = 60000;

    /**
     * Whether a receivable of $accountId can carry this communication, and
     * the movements that would pay for it. Writes and reserves nothing.
     */
    public function communicationStanding(string $communication, int $accountId): CommunicationStanding;

    /** The account a campaign is paid on, or null when it does not exist. */
    public function accountIdOf(int $campaignId): ?int;

    /**
     * Creates the open campaign, without its lines, and returns its id.
     *
     * @throws FinanceException when its label is empty or too long, or its
     *         account does not exist
     */
    public function createCampaign(ImportedCampaign $campaign): int;

    /**
     * Adds one line and returns its id: the receivable is raised under the
     * communication the family has, the movements that carry it are
     * attached from the line's `reconcileFrom` on, and the earlier ones
     * recorded as paying nothing here, for good. All of it or nothing, in
     * the caller's transaction or in one of its own.
     *
     * A line refused leaves the others alone: the caller counts it and
     * goes on, where a workbook dropped on the campaigns page is refused
     * whole.
     *
     * @throws FinanceException when the campaign, the member or the
     *         category does not exist, when the amount or the date is not
     *         usable, or when the communication is invalid or already given
     */
    public function addRow(int $campaignId, ImportedCampaignRow $row): int;
}
