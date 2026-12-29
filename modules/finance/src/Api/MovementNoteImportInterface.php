<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * Public contract for the data migration module (ARCHITECTURE.md §7.5,
 * issue #2074): **give movements already on this site the category and the
 * comment a former site had given them.**
 *
 * It creates no movement and no account — only a category the former site
 * used and this site lacks, when asked (createCategory()). It finds the
 * movements a line of the former site's export may be, and writes the two
 * fields a treasurer may edit on the movements page, the same way that page
 * does: the comment encrypted, a category set as a manual choice, a journal
 * line per movement. No e-mail, no notification, no automatic
 * recategorisation.
 *
 * Every account is in scope: the data migration module is the
 * superadministrator's alone, and the superadministrator reaches every
 * account (specifications.md §28.2).
 */
interface MovementNoteImportInterface
{
    /**
     * The ids of every account carrying this IBAN, whatever its status — an
     * archived account keeps the movements it had. Empty when none does.
     *
     * @return list<int>
     */
    public function accountIdsForIban(string $iban): array;

    /**
     * The movements of these accounts of exactly this signed amount, in
     * cents, dated from `$fromDate` to `$toDate` inclusive (`Y-m-d`), oldest
     * first.
     *
     * @param list<int> $accountIds
     * @return list<NotedMovement>
     */
    public function movementsOf(array $accountIds, int $amountCents, string $fromDate, string $toDate): array;

    /**
     * The reference BNP Paribas Fortis wrote in this « Détails »
     * (`REFERENCE BANQUE : …`), read exactly as the BNP statement import
     * reads it to key the movement (issues #2038, #2073): the bank's last
     * marker, never the payer's, its digits kept as written. Null when the
     * bank wrote none, or when the digits a spreadsheet may have rounded
     * (`2,61201E+12`) cannot be trusted whole.
     */
    public function bankReferenceIn(string $details, string $communication): ?string;

    /**
     * Whether this text names a bank reference at all — `REFERENCE BANQUE`,
     * readable or not —, so that a « Détails » carrying one that
     * bankReferenceIn() cannot read is told from one carrying none.
     */
    public function mentionsBankReference(string $details): bool;

    /**
     * The movements of these accounts keyed by one of these bank
     * references, whatever their date, amount or fiscal year, with
     * NotedMovement::$bankReference and NotedMovement::$amountCents read.
     * A reference no movement carries is simply absent.
     *
     * @param list<int> $accountIds
     * @param list<string> $bankReferences
     * @return list<NotedMovement>
     */
    public function movementsWithBankReferences(array $accountIds, array $bankReferences): array;

    /**
     * The active category of this name — case, accents, punctuation and
     * spacing do not count — or null when there is none, or more than one.
     */
    public function categoryIdByName(string $name): ?int;

    /**
     * True when no category, active or not, bears this name — folded as
     * categoryIdByName() folds it — so that createCategory() would create
     * one. False for a disabled category of this name, or several: the
     * caller then leaves the movement's category as it is.
     */
    public function canCreateCategory(string $name): bool;

    /**
     * Creates an active category of this name, journaled as the
     * configuration page journals one, and returns its id. The check and the
     * insert are one step: when an active category of this name exists —
     * another caller created it meanwhile — its id is returned and nothing
     * is created twice. Null when another category bears the name (a
     * disabled one, or several), or the name is empty or too long.
     *
     * @throws \RuntimeException when another creation holds the step too long
     */
    public function createCategory(string $name, ?int $actorUserAccountId): ?int;

    /**
     * Writes what is given, keeps what is null: `$categoryId` becomes the
     * movement's category as a manual choice, `$comment` replaces its comment
     * whole. False when the movement no longer exists — nothing was written,
     * and the caller must not count it as done.
     *
     * @throws FinanceException when the category no longer exists
     */
    public function applyNotes(int $movementId, ?int $categoryId, ?string $comment, ?int $actorUserAccountId): bool;
}
