<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Import;

use Core\Config\ScoutYearService;
use Core\File\EncryptedFileStorageService;
use Core\Member\Duplicate\DuplicateMemberDetector;
use Core\Journal\JournalService;
use Core\Member\AddressNormalizer;
use Core\Member\StaleDeskEmailCleanup;
use Core\Member\SectionMembershipService;
use Core\Member\UnitStaffSectionService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\Service\DateInput;
use Core\Service\DeskDateParser;

class DeskImportService
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption,
        private DeskCsvParser $parser,
        private MappingResolver $mappingResolver,
        private MemberRepository $memberRepository,
        private MemberYearRepository $memberYearRepository,
        private ImportJournalRepository $importJournalRepository,
        private UserAccountRepository $userAccountRepository,
        private UnitStaffSectionService $unitStaffSectionService,
        private SectionMembershipService $sectionMembershipService,
        private RosterReplacementGuard $replacementGuard,
        private JournalService $journal,
        private RosterSnapshotRepository $rosterSnapshotRepository,
        private EncryptedFileStorageService $encryptedFileStorage,
        private ImportDiffCalculator $diffCalculator,
        /**
         * Where the targeted scout year's end date comes from: no function
         * in the file may start after it (DeskImportValidator, rule 13).
         */
        private ScoutYearService $scoutYears,
        /**
         * Which scout years an import may target today
         * ({@see DeskImportYearPolicy}). Required, so a caller that means
         * « any year » — the reference-dataset replay, a test — says so
         * with DeskImportYearPolicy::unrestricted() rather than by
         * leaving something out.
         */
        private DeskImportYearPolicy $yearPolicy,
        /**
         * Duplicate detection runs AFTER the commit — it decrypts names
         * and birth dates in bulk, and nothing that slow belongs inside a
         * transaction holding the whole roster's locks. Nullable so a
         * caller that has no use for it (a fixture replay) can leave it
         * out.
         */
        private ?DuplicateMemberDetector $duplicateDetector = null,
        /**
         * Modules reconciling their own member-referencing data at the end
         * of an import (ARCHITECTURE.md §7.4). A mutable registry rather
         * than an array, read at import time: a module block registers its
         * listener wherever it sits in `public/index.php`, long after this
         * service was constructed. Core never depends on any module —
         * empty registry (or none, for a fixture replay) means no
         * reconciliation.
         */
        private ?DeskImportListenerRegistry $importListeners = null,
        /**
         * Where the status-override rows of a former Desk address are
         * deleted once Desk gives the member another one (issue #1100).
         * Nullable for a fixture replay; those rows grant nothing either
         * way, since no login or access lookup reads a 'desk' row — this
         * keeps them from piling up out of sight.
         */
        private ?StaleDeskEmailCleanup $staleDeskEmails = null
    ) {
    }

    /**
     * Import a Desk CSV file for a given scout year.
     *
     * $replacementConfirmed carries the typed confirmation word an admin
     * gave on the barrier screen ({@see RosterReplacementGuard}). It is
     * never enough on its own: the guard has verdicts it does not lift.
     *
     * $confirmedYearId is the year the importer confirmed in the import
     * page's dialog (`confirmed_year`). The year policy demands it for a
     * year that needs confirmation and ignores it otherwise; it is a
     * different thing from the barrier's typed word, and neither stands
     * in for the other.
     *
     * @throws DeskImportYearRefusedException when the year policy refuses $scoutYearId — nothing is read or written
     * @throws ImportException when the file cannot be read or its headers do not match
     * @throws DeskImportRejectedException when a line breaks a rule of DeskImportValidator — nothing is written
     * @throws RosterReplacementRefusedException when the file would replace the roster with something it should not
     */
    public function import(
        string $filePath,
        int $scoutYearId,
        int $importedBy,
        bool $replacementConfirmed = false,
        ?int $confirmedYearId = null
    ): ImportResult
    {
        // First of all, before the file is even read: a year the policy
        // refuses gets nothing — no parse, no kept copy, no barrier.
        $this->assertYearImportable($scoutYearId, $confirmedYearId, $importedBy);

        try {
            $parsed = $this->parser->parse($filePath);
            $asOf = new \DateTimeImmutable();

            // Every line checked, every error listed, before anything else
            // happens: no barrier assessment, no kept file, no transaction.
            // A refused file leaves the site exactly as it found it.
            $this->assertFileIsValid($parsed, $scoutYearId, $importedBy, $asOf);
        } catch (DeskImportRejectedException $e) {
            // Journaled by assertFileIsValid() itself, rule by rule.
            throw $e;
        } catch (ImportException $e) {
            // The file was never read as an import: a wrong header line, an
            // empty file, a year that does not exist. The screen shows the
            // message; the journal is what the support finds a day later
            // when « I imported yesterday and nothing changed » (issue
            // #1501). A code and a year — never the file's name, a cell or
            // the exception's own words, which may quote the file.
            $this->journal->log(
                'core',
                'desk_import_refused',
                'warning',
                "Import Desk refusé : le fichier n'a pas pu être lu comme un import",
                ['scout_year_id' => $scoutYearId, 'reason' => $e->refusalKind],
                $importedBy > 0 ? $importedBy : null
            );

            throw $e;
        }

        $this->mappingResolver->resetImportState();
        $this->memberRepository->resetCreatedMemberIds();

        // The barrier sits exactly where header validation already sits:
        // after the file is read, before a single write. Refusing here
        // leaves the roster untouched; refusing after the transaction
        // would mean repairing what is already broken, from pages the
        // import may just have locked the admin out of.
        $this->assertReplacementAllowed($parsed, $scoutYearId, $importedBy, $replacementConfirmed);

        $warnings = [];

        // The CSV is kept, encrypted, so a doubtful import can later be
        // investigated by replaying its report against the exact file that
        // produced it. Stored before the transaction because a `files` row
        // written inside it would vanish on a rollback while its blob
        // stayed on disk; a rollback below deletes it explicitly instead.
        //
        // This is where the rule "Desk CSV: deleted immediately after
        // import" was revoked — deliberately, and documented at the seven
        // places that stated or relied on it. What is NOT revoked is that
        // the plaintext never lingers: `ImportController` deletes the
        // deposited file in a `finally`, success or failure alike.
        $fileId = $this->storeSourceFile($filePath, $asOf, $importedBy);

        $this->pdo->beginTransaction();

        try {
            // Mark all existing member_years for this year as inactive
            $this->memberYearRepository->deactivateAllForYear($scoutYearId);

            // Which sections are active is recomputed once the roster is
            // written, below — from every roster from the public year on,
            // never from this file alone (issue #1460).
            $sectionsActiveBefore = $this->mappingResolver->activeSectionIds();

            // "Staff d'U" is never referenced by a CSV "Section" column;
            // created here if it is missing, and always kept active.
            $this->unitStaffSectionService->ensureSection();

            $closedByRollover = 0;
            foreach ($parsed->members as $member) {
                $closedByRollover += $this->importMember($member, $scoutYearId, $warnings, $asOf);
            }

            // Recompute Staff d'U from stored roles, including defaults just
            // assigned to newly encountered standard functions.
            $this->unitStaffSectionService->syncMembership($scoutYearId);

            // A section is active when somebody holds a function in it in
            // the public year or a later one (Staff d'U always). Importing
            // next year's file, or replaying a past one, therefore changes
            // nothing the public year shows, and a section that only exists
            // next year stays visible to the staff preparing it. One flag,
            // read by every list of sections, none of which has a year in
            // hand: ImportSectionRepository::recomputeActive().
            $importedYear = $this->scoutYears->findById($scoutYearId);
            $this->mappingResolver->recomputeSectionActivity(
                $this->yearPolicy->sectionActivityFrom($importedYear['start_date'] ?? '0000-01-01')
            );
            $sectionsActiveAfter = $this->mappingResolver->activeSectionIds();

            // A member whose Desk address just changed keeps the status
            // row a mailing wrote for the former one; it goes now, inside
            // the transaction, on the addresses the passes above just wrote
            // (issue #1100).
            $this->staleDeskEmails?->run($asOf, [$scoutYearId]);

            // Freeze what Desk contained. member_years is overwritten
            // wholesale above, so without this the only roster the site
            // could ever describe is the current one — and an invoice, a
            // report or a diff describing "the day it happened" would have
            // nothing to describe it against.
            //
            // Taken here, by the core itself, rather than by a module
            // listening for the end of an import: it has to be present
            // whatever the module configuration, and everything built on
            // top of it (the import report, the diff between two imports)
            // is core's. Inside the transaction and before the listeners,
            // on the same roster the passes above just wrote.
            // The parent row first, so the snapshot can point at it: one
            // object, one lifecycle, one purge.
            $newFunctions = $this->mappingResolver->getNewFunctionsCount();
            $importId = $this->importJournalRepository->create(
                $scoutYearId,
                $importedBy,
                $parsed->lineCount,
                count($parsed->members),
                $newFunctions,
                $fileId
            );

            // The previous import and its snapshot, resolved BEFORE the
            // new snapshot is written so "the one before this one" cannot
            // accidentally mean this one.
            $previousImport = $this->importJournalRepository->findPreviousInYear($scoutYearId, $importId);
            $previousSnapshot = $previousImport !== null
                ? $this->rosterSnapshotRepository->findByImport($previousImport->id)
                : null;

            $snapshot = $this->rosterSnapshotRepository->capture($scoutYearId, $asOf, $importId);

            // Two consecutive snapshots ARE the diff — nothing to capture
            // before or after, everything is already in the database.
            // Computed once, here, and stored: it describes this day and
            // will never describe another one.
            $this->importJournalRepository->storeDiff(
                $importId,
                $this->diffCalculator->calculate(
                    $snapshot,
                    $previousSnapshot,
                    $previousImport?->id,
                    $this->mappingResolver->getNewMappings(),
                    ImportQuality::fromParsedImport($parsed)
                )
            );

            // Modules with their own references to members.id reconcile
            // here, on the same roster and inside the same transaction as
            // core's own deactivate-then-reactivate passes above. Before
            // the commit deliberately: derived state half-applied to core
            // but not to a module is worse than an import that failed and
            // can simply be retried (see DeskImportListener's docblock).
            $listeners = $this->importListeners?->all() ?? [];
            if ($listeners !== []) {
                $activeMemberIds = $this->memberYearRepository->findActiveMemberIdsForYear($scoutYearId);
                foreach ($listeners as $listener) {
                    $listener->onDeskImportCompleted($scoutYearId, $activeMemberIds);
                }
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            // The encrypted copy was written before the transaction, so
            // the rollback does not take it with it. An import that never
            // happened must leave no copy of the unit's personal data —
            // and that comes FIRST, before anything that can itself fail.
            if ($fileId !== null) {
                // tryDelete(): a copy that cannot be removed must neither
                // replace the failure nor skip the journal line below
                // (issue #1705); its record is kept.
                $this->encryptedFileStorage->tryDelete($fileId);
            }
            // Everything above is undone, and nothing said so: the import
            // that « did nothing » had no line at all (issue #1501). The
            // class of the failure, never its message, which can quote a
            // row of the file. A journal that cannot be written must
            // neither replace the failure being reported nor stand in the
            // way of the cleanup above.
            try {
                $this->journal->log(
                    'core',
                    'desk_import_rolled_back',
                    'warning',
                    "Import Desk annulé : une erreur est survenue en cours d'import, rien n'a été modifié",
                    ['scout_year_id' => $scoutYearId, 'error_class' => $e::class],
                    $importedBy > 0 ? $importedBy : null
                );
            } catch (\Throwable) {
                // The original failure is what the caller must see.
            }
            throw $e;
        }

        if ($fileId !== null) {
            // Only now: FileAccessGuard denies any owner_type without a
            // registered checker, and the checker for this one keys on the
            // import id that only exists once the transaction committed.
            $this->encryptedFileStorage->assignOwner($fileId, DeskImportFileOwnershipChecker::OWNER_TYPE, $importId);
        }

        // A count and two ids, and nothing else: who was on the roster is
        // exactly what must not become readable in the journal
        // (SECURITY.md §11).
        $this->journal->log(
            'core',
            'roster_snapshot_taken',
            'info',
            'Composition du roster figée après un import Desk : ' . $snapshot->memberCount . ' membre(s)',
            [
                'snapshot_id' => $snapshot->id,
                'scout_year_id' => $scoutYearId,
                'count' => $snapshot->memberCount,
                'sections_activated' => count(array_diff($sectionsActiveAfter, $sectionsActiveBefore)),
                'sections_deactivated' => count(array_diff($sectionsActiveBefore, $sectionsActiveAfter)),
            ],
            $importedBy > 0 ? $importedBy : null
        );

        // Section periods an earlier scout year left open, closed at that
        // year's end by this import (SectionMembershipService). Written
        // only when there were some: a count and a year, nobody's name.
        if ($closedByRollover > 0) {
            $this->journal->log(
                'core',
                'section_periods_closed_by_import',
                'info',
                'Périodes de section d\'une année antérieure clôturées par un import Desk : ' . $closedByRollover,
                ['scout_year_id' => $scoutYearId, 'closed' => $closedByRollover],
                $importedBy > 0 ? $importedBy : null
            );
        }

        // Members this import CREATED, compared with earlier scout years:
        // somebody who left and came back was re-created in Desk under a
        // new code instead of having their old record reopened (§8.80).
        // After the commit, deliberately — a bulk decryption has no place
        // inside the import's transaction — and failing here must never
        // undo an import that has already succeeded.
        if ($this->duplicateDetector !== null) {
            try {
                $this->duplicateDetector->detect($this->memberRepository->getCreatedMemberIds(), $scoutYearId);
            } catch (\Throwable) {
                // The next import will propose the same pairs: a missed
                // detection costs a delay, never data.
            }
        }

        return new ImportResult(
            memberCount: count($parsed->members),
            lineCount: $parsed->lineCount,
            newFunctionsCount: $newFunctions,
            warnings: $warnings
        );
    }

    /**
     * Refuse, and journal, an import into a year the policy does not allow
     * today ({@see DeskImportYearPolicy}).
     *
     * Public so ImportController can ask before it even moves the
     * deposited file — the same check import() makes first, against the
     * same policy, so the two can never disagree. The journal entry holds
     * ids and the reason, nothing else.
     *
     * @throws DeskImportYearRefusedException
     */
    public function assertYearImportable(int $scoutYearId, ?int $confirmedYearId, int $importedBy): void
    {
        try {
            $this->yearPolicy->assertImportable($scoutYearId, $confirmedYearId);
        } catch (DeskImportYearRefusedException $e) {
            $this->journal->log(
                'core',
                'desk_import_year_refused',
                'warning',
                $e->reason === DeskImportYearRefusedException::REASON_CONFIRMATION_MISSING
                    ? "Import Desk refusé : l'année choisie demande une confirmation qui n'a pas été donnée"
                    : "Import Desk refusé : l'année choisie n'est pas importable aujourd'hui",
                [
                    'scout_year_id' => $scoutYearId,
                    'confirmed_year_id' => $confirmedYearId,
                    'reason' => $e->reason,
                ],
                $importedBy > 0 ? $importedBy : null
            );

            throw $e;
        }
    }

    /**
     * Encrypt the deposited CSV and register it as a `FileRecord`.
     *
     * `role_min: 'admin'` and nothing else: the file is the whole unit's
     * personal data in clear, in one document, and it is served only by
     * `/files/{id}` under `FileAccessGuard`. No second storage path, no
     * dedicated route, no exception (SECURITY.md §13).
     *
     * Returns null when the file cannot be read — which the parser above
     * has already ruled out in practice, and which must in any case never
     * be the reason an otherwise valid import fails.
     */
    private function storeSourceFile(string $filePath, \DateTimeImmutable $asOf, int $importedBy): ?int
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            return null;
        }

        return $this->encryptedFileStorage->store(
            $content,
            'text/csv',
            'desk_export_' . $asOf->format('Ymd_His') . '.csv',
            'imports',
            'admin',
            null,
            $importedBy > 0 ? $importedBy : null
        );
    }

    /**
     * Refuse the whole file when any line breaks a rule of
     * {@see DeskImportValidator} (issue #854).
     *
     * The journal entry carries how many errors each rule found and the
     * scout year — never a value, never a Tiers, never a line number that
     * would let somebody holding the file find the person (SECURITY.md
     * §13). The sentences naming them are for the administrator's screen
     * only, carried by the exception.
     *
     * @throws ImportException when the targeted scout year does not exist
     * @throws DeskImportRejectedException
     */
    private function assertFileIsValid(
        ParsedImport $parsed,
        int $scoutYearId,
        int $importedBy,
        \DateTimeImmutable $today
    ): void {
        $year = $this->scoutYears->findById($scoutYearId);
        if ($year === null) {
            throw new ImportException("L'année scoute choisie pour l'import n'existe pas.");
        }

        $codes = [];
        foreach ($parsed->rows as $row) {
            if (!$row->hasHeaderShape($parsed->headerCount)) {
                // Shifted cells may contain personal data under a code header.
                continue;
            }
            foreach (['FONCTION', 'Branche', 'Section'] as $column) {
                $codes[] = $row->value($column);
            }
        }
        $codeIdentities = (new DeskCodeIdentityRepository($this->pdo))->identify($codes);

        $errors = (new DeskImportValidator())->validate(
            $parsed,
            DateInput::requireFromStorage($year['end_date'], 'scout_years.end_date'),
            $today,
            $codeIdentities
        );
        if ($errors === []) {
            return;
        }

        $exception = new DeskImportRejectedException($errors);

        $this->journal->log(
            'core',
            'desk_import_rejected',
            'warning',
            'Import Desk refusé : ' . count($errors) . ' erreur(s) dans le fichier, rien n\'a été écrit',
            [
                'scout_year_id' => $scoutYearId,
                'error_count' => count($errors),
                'errors_by_rule' => $exception->countsByRule(),
            ],
            $importedBy > 0 ? $importedBy : null
        );

        throw $exception;
    }

    /**
     * Run the roster-replacement barrier and journal any refusal.
     *
     * The journal entry is `security` level and carries counters only —
     * how many members would go, how many sections the file names, how
     * many admins would remain. Never a name, never a Desk identifier,
     * never a line of CSV (SECURITY.md §11 and §13).
     *
     * @throws RosterReplacementRefusedException
     */
    private function assertReplacementAllowed(
        ParsedImport $parsed,
        int $scoutYearId,
        int $importedBy,
        bool $confirmed
    ): void
    {
        $assessment = $this->replacementGuard->assess($parsed, $scoutYearId, $importedBy);
        if ($assessment->isClear()) {
            return;
        }

        $overridden = $confirmed && $assessment->verdict->allowsOverride();

        $this->journal->log(
            'core',
            $overridden ? 'desk_import_barrier_overridden' : 'desk_import_barrier_triggered',
            'security',
            $overridden
                ? "Barrière d'import Desk franchie après confirmation typée"
                : "Import Desk refusé par la barrière de remplacement du roster",
            ['scout_year_id' => $scoutYearId] + $assessment->journalContext(),
            $importedBy > 0 ? $importedBy : null
        );

        if (!$overridden) {
            throw new RosterReplacementRefusedException($assessment);
        }
    }

    /**
     * Returns how many periods of an earlier scout year the section sync
     * closed for this member ({@see SectionMembershipService::syncForMember()}).
     *
     * @param string[] $warnings
     */
    private function importMember(
        ParsedMember $member,
        int $scoutYearId,
        array &$warnings,
        \DateTimeImmutable $asOf
    ): int
    {
        // Upsert member
        $memberId = $this->memberRepository->upsertByDeskId($member->deskId);

        // Resolve fee category
        $feeCategoryId = null;
        if ($member->feeCode !== null) {
            $feeCategoryId = $this->mappingResolver->resolveFee($member->feeCode);
        }

        // Encrypt personal data
        $emailBlindIndex = null;
        $emailEncrypted = null;
        if ($member->email !== null) {
            $normalizedEmail = strtolower($member->email);
            $emailBlindIndex = $this->encryption->blindIndex($normalizedEmail, 'email');
            $emailEncrypted = $this->encryption->encrypt($normalizedEmail, 'member_years.email');

            // Auto-create user account
            $this->ensureUserAccount($normalizedEmail, $emailBlindIndex);
        }

        $encryptedData = [
            'first_name_encrypted' => $this->encryption->encrypt($member->firstName, 'member_years.first_name'),
            'last_name_encrypted' => $this->encryption->encrypt($member->lastName, 'member_years.last_name'),
            'gender_encrypted' => $member->gender !== null
                ? $this->encryption->encrypt($member->gender, 'member_years.gender')
                : null,
            // Stored as `Y-m-d` whatever shape Desk used (rule 2): every
            // reader — the member pages' `date_fr`, the health sheet,
            // MemberService::isAtLeast() — reads that shape, and a
            // `15/03/2012` stored verbatim displayed as nothing. The
            // validator has already refused a date this cannot read.
            'birth_date_encrypted' => $member->birthDate !== null
                ? $this->encryption->encrypt(
                    DeskDateParser::toIso($member->birthDate) ?? $member->birthDate,
                    'member_years.birth_date'
                )
                : null,
            'phone_encrypted' => $member->phone !== null
                ? $this->encryption->encrypt($member->phone, 'member_years.phone')
                : null,
            'mobile_encrypted' => $member->mobile !== null
                ? $this->encryption->encrypt($member->mobile, 'member_years.mobile')
                : null,
            'email_encrypted' => $emailEncrypted,
            'email_blind_index' => $emailBlindIndex,
            'totem_encrypted' => $member->totem !== null
                ? $this->encryption->encrypt($member->totem, 'member_years.totem')
                : null,
            'quali_encrypted' => $member->quali !== null
                ? $this->encryption->encrypt($member->quali, 'member_years.quali')
                : null,
            'patrol_encrypted' => $member->patrol !== null
                ? $this->encryption->encrypt($member->patrol, 'member_years.patrol')
                : null,
            'formation_level' => $member->formationLevel,
            'federation_mail_consent' => $member->federationMailConsent,
            'unit_mail_consent' => $member->unitMailConsent,
            'fee_category_id' => $feeCategoryId,
            'unit_code' => $member->unitCode,
            // Handicap is health data (GDPR special category) → encrypted at rest.
            'handicap_encrypted' => $member->handicap !== null
                ? $this->encryption->encrypt($member->handicap, 'member_years.handicap')
                : null,
            'supplementary_insurance' => $member->supplementaryInsurance,
        ];

        // Upsert member_year
        $memberYearId = $this->memberYearRepository->upsert($memberId, $scoutYearId, $encryptedData);

        // Replace addresses
        $addresses = [];
        foreach ($member->addresses as $addr) {
            // Blind index of the comparison-normalized address (Core\
            // Member\AddressNormalizer, §8) — never stores the address in
            // clear, exact-match only, feeds Core\Member\
            // FeeEstimationService's household count.
            $normalized = AddressNormalizer::normalize($addr->street, $addr->number, $addr->box, $addr->postalCode);

            $addresses[] = [
                'address_type' => $addr->type,
                'street_encrypted' => $addr->street !== null
                    ? $this->encryption->encrypt($addr->street, 'member_addresses.street')
                    : null,
                'number_encrypted' => $addr->number !== null
                    ? $this->encryption->encrypt($addr->number, 'member_addresses.number')
                    : null,
                'box_encrypted' => $addr->box !== null
                    ? $this->encryption->encrypt($addr->box, 'member_addresses.box')
                    : null,
                'complement_encrypted' => $addr->complement !== null
                    ? $this->encryption->encrypt($addr->complement, 'member_addresses.complement')
                    : null,
                'postal_code_encrypted' => $addr->postalCode !== null
                    ? $this->encryption->encrypt($addr->postalCode, 'member_addresses.postal_code')
                    : null,
                'city_encrypted' => $addr->city !== null
                    ? $this->encryption->encrypt($addr->city, 'member_addresses.city')
                    : null,
                'country_encrypted' => $addr->country !== null
                    ? $this->encryption->encrypt($addr->country, 'member_addresses.country')
                    : null,
                'address_normalized_blind_index' => $normalized !== ''
                    ? $this->encryption->blindIndex($normalized, 'address')
                    : null,
            ];
        }
        $this->memberYearRepository->replaceAddresses($memberYearId, $addresses);

        // Replace functions.
        //
        // A Desk export carries ONE ROW PER (function × address), so a
        // member with two addresses and one function arrives here with
        // that function twice — identical in every field. Written through
        // as-is, that became two strictly identical `member_functions`
        // rows, and every reader without a DISTINCT counted the person
        // twice (section headcounts, the leadership ratio, member
        // statistics). Deduplicating here rather than at each of the
        // forty-odd read sites is the only place the two rows are still
        // known to come from one fact.
        //
        // The key is the WHOLE row: two entries differing on any field
        // are two real functions — « Animateur / Louveteaux » and
        // « Animateur / Baladins » is the ordinary case, and collapsing
        // those would lose information rather than restore it. First
        // occurrence wins, so the main function keeps its place at the
        // head of the list (Core\Member\MemberProfile::getMainFunction()
        // falls back to the first entry when nothing is flagged).
        $functions = [];
        $seenFunctions = [];
        foreach ($member->functions as $fn) {
            $functionId = $this->mappingResolver->resolveFunction($fn->functionCode);

            $branchId = null;
            if ($fn->branchCode !== null) {
                $branchId = $this->mappingResolver->resolveBranch($fn->branchCode);
            }

            $sectionId = null;
            if ($fn->sectionCode !== null && $branchId !== null) {
                $sectionId = $this->mappingResolver->resolveSection($fn->sectionCode, $branchId, $fn->sectionName);
            }

            $row = [
                'function_id' => $functionId,
                'section_id' => $sectionId,
                'age_branch_id' => $branchId,
                // The one Desk date reader (rule 11). The hand-rolled split
                // on « / » it replaces turned `28/11/20` into `20-11-28` and
                // `11/28/2020` into `2020-28-11` — an absurd date, or an
                // SQL error halfway through the import.
                'start_date' => DeskDateParser::toIso($fn->startDate),
                'end_date' => DeskDateParser::toIso($fn->endDate),
                'mandate_end' => DeskDateParser::toIso($fn->mandateEnd),
                'is_main_function' => $fn->isMainFunction,
            ];

            // serialize() rather than json_encode(): it always returns a
            // string, and the row is built literally so its key order is
            // fixed.
            $key = serialize($row);
            if (isset($seenFunctions[$key])) {
                continue;
            }
            $seenFunctions[$key] = true;

            $functions[] = $row;
        }
        // Count functions after collapsing their address copies. With no
        // competing function, Desk's false/empty flag has no ambiguity;
        // persist the main flag for readers that filter on it directly.
        if (count($functions) === 1) {
            $functions[0]['is_main_function'] = true;
        }
        $this->memberYearRepository->replaceFunctions($memberYearId, $functions);

        return $this->sectionMembershipService->syncForMember($memberId, $memberYearId, $scoutYearId, $asOf);
    }

    private function ensureUserAccount(string $email, string $blindIndex): void
    {
        $existing = $this->userAccountRepository->findByBlindIndex($blindIndex);
        if ($existing === null) {
            $this->userAccountRepository->create($email, false);
        }
    }
}
