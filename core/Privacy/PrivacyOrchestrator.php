<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Config\SettingService;
use Core\Privacy\Erasure\ErasureOutcome;
use Core\Privacy\Erasure\ErasureRefusedException;
use Core\Privacy\Erasure\ErasureServices;

/**
 * The core's side of the RGPD contract: it asks the providers and assembles
 * their answers (roadmap IT-02). The only caller a provider ever answers.
 *
 * - {@see processings()} — what the site does, for the notice and the
 *   register: the core and the ENABLED modules. Carries no person's data,
 *   so the public `/rgpd` page may read it without a session.
 * - {@see export()} — what the site holds on one person: EVERY module on
 *   disk. A `superadmin` route or a task only (IT-11).
 * - {@see erasurePreview()} — what erasing one person would do: every
 *   module on disk, in rounds until the business references settle (D4).
 *   A `superadmin` route or a task only (IT-04, IT-11).
 *
 * - {@see erase()} — executes it (IT-04): one transaction, the preview
 *   asked again inside it, every module's `erase()` with an
 *   {@see ErasurePlan}, the core's last, then the files once committed.
 *
 * A provider that throws does not stop the others: its module becomes a
 * {@see ProviderFailure} (the exception's class, never its message), and
 * the report says it is incomplete. Every call into a provider is inside
 * that boundary: the module id comes from the registry's key, checked
 * once when the provider was built, never from asking the provider again.
 */
final class PrivacyOrchestrator
{
    /**
     * A safety stop, not a sufficiency argument: far beyond any chain of
     * records the modules hold (a booking, its mail, its attachments), and
     * low enough that a provider looping on new references costs a moment.
     */
    public const MAX_ROUNDS = 64;

    /** @var array<string, true> modules whose activity check failed, journaled once */
    private array $activityFailuresJournaled = [];

    public function __construct(
        private readonly PrivacyProviderRegistry $registry,
        private readonly SettingService $settings,
        private readonly ?ErasureServices $erasure = null
    ) {
    }

    public function processings(): ProcessingOverview
    {
        $modules = [];
        $failures = $this->registry->declarationFailures();
        foreach ($this->registry->declarationProviders() as $key => $provider) {
            $moduleId = self::moduleIdOf($key);
            try {
                $declarations = self::checkedDeclarations($provider->processingDeclarations());
                $document = $provider->privacyDocument();
            } catch (\Throwable $e) {
                $failures[] = $this->failure($moduleId, $e);
                continue;
            }
            $modules[] = new ModuleProcessings(
                $moduleId,
                $this->registry->moduleName($moduleId),
                $document,
                $declarations
            );
        }

        return new ProcessingOverview($modules, $failures);
    }

    /**
     * $declaration's retention sentence with the duration in force: the
     * value of its setting, read in its module's scope, or the declared
     * default when the setting is empty or unreadable.
     */
    public function retentionText(string $moduleId, ProcessingDeclaration $declaration): string
    {
        $rule = $declaration->retention;
        if ($rule->settingKey === null) {
            return $rule->describe();
        }
        $value = $this->settings->get(
            $rule->settingKey,
            $moduleId === PrivacyProviderRegistry::CORE_MODULE_ID ? null : $moduleId
        );

        return $rule->describe(is_scalar($value) ? (string) $value : null);
    }

    /**
     * Every version of the privacy policy a module's rows cite
     * ({@see CitesPolicyVersions}) — or null when a module could not be
     * asked: a provider that failed to build, or one that threw. Null
     * means « do not know », and a caller deleting the versions nothing
     * cites then deletes none.
     *
     * @return list<string>|null
     */
    public function citedPolicyVersions(): ?array
    {
        $providers = $this->registry->dataProviders();
        if ($this->registry->dataFailures() !== []) {
            return null;
        }

        $cited = [];
        foreach ($providers as $provider) {
            if (!$provider instanceof CitesPolicyVersions) {
                continue;
            }
            try {
                array_push($cited, ...$provider->citedPolicyVersions());
            } catch (\Throwable) {
                return null;
            }
        }

        return array_values(array_unique($cited));
    }

    /**
     * Whether a module records an activity of $subject, still in progress
     * or since $since, that keeps them out of the retention purge
     * ({@see RetentionActivity}, issue #2103). A module that cannot answer
     * keeps them: the doubt is resolved by not erasing, never by erasing.
     */
    public function isActiveSince(PrivacySubject $subject, \DateTimeImmutable $since): bool
    {
        foreach ($this->registry->dataProviders() as $key => $provider) {
            if (!$provider instanceof RetentionActivity) {
                continue;
            }
            try {
                if ($provider->isActiveSince($subject, $since)) {
                    return true;
                }
            } catch (\Throwable $e) {
                $this->journalActivityFailure(self::moduleIdOf($key), $e::class);
                return true;
            }
        }

        return false;
    }

    /**
     * A module that cannot answer keeps everyone it is asked about, and
     * nothing else would tell its crash from real activity (PR #2107
     * review): journaled once per module for this orchestrator, a purge
     * pass, with no subject and no message — only which module and what
     * kind of failure.
     */
    private function journalActivityFailure(string $moduleId, string $errorClass): void
    {
        if ($this->erasure === null || isset($this->activityFailuresJournaled[$moduleId])) {
            return;
        }
        $this->activityFailuresJournaled[$moduleId] = true;
        try {
            $this->erasure->journal->log(
                'core',
                'privacy_retention_activity_failed',
                'warning',
                'Un module n\'a pas pu dire si une personne a une activité récente : '
                    . 'elle est gardée, la purge de conservation ne l\'efface pas.',
                ['module_id' => $moduleId, 'error_class' => $errorClass]
            );
        } catch (\Throwable) {
            // Keeping the person is what matters; the journal is the extra.
        }
    }

    public function export(PrivacySubject $subject): PersonalDataReport
    {
        self::assertSubject($subject);

        $modules = [];
        $failures = [...$this->registry->dataFailures(), ...$this->subjectFailures($subject)];
        foreach ($this->registry->dataProviders() as $key => $provider) {
            $moduleId = self::moduleIdOf($key);
            try {
                $export = $provider->export($subject);
            } catch (\Throwable $e) {
                $failures[] = $this->failure($moduleId, $e);
                continue;
            }
            if (!$export->isEmpty()) {
                $modules[] = new ModulePersonalData($moduleId, $this->registry->moduleName($moduleId), $export);
            }
        }

        return new PersonalDataReport($modules, $failures);
    }

    /**
     * Ask every provider what erasing $subject would do, writing nothing.
     *
     * In rounds (D4): the first with the context as given, each next one
     * with the business references the previous round's previews delete,
     * until a round adds none. A module whose rows hang off another module's
     * record (inbound mail's messages under a booking) thus counts them
     * whether or not the module owning the record is enabled.
     *
     * The rounds run until one adds no reference. The number of providers
     * is NOT a bound: each round follows one more link of a chain, and a
     * chain may pass through the same provider several times (a record
     * found through a record found through a record). {@see MAX_ROUNDS} is
     * only a safety stop against a provider that invents a new reference on
     * every round; reaching it while the references still grow makes the
     * report say it is incomplete.
     */
    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreviewReport
    {
        self::assertSubject($subject);

        $providers = $this->registry->dataProviders();
        $registryFailures = [...$this->registry->dataFailures(), ...$this->subjectFailures($subject)];
        $modules = [];
        $failures = $registryFailures;

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            $modules = [];
            $failures = $registryFailures;
            $references = [];
            foreach ($providers as $key => $provider) {
                $moduleId = self::moduleIdOf($key);
                try {
                    $preview = $provider->erasurePreview($subject, $context);
                } catch (\Throwable $e) {
                    $failures[] = $this->failure($moduleId, $e);
                    continue;
                }
                array_push($references, ...$preview->deletedReferences);
                if (!$preview->isNothing()) {
                    $modules[] = new ModuleErasurePreview($moduleId, $this->registry->moduleName($moduleId), $preview);
                }
            }

            $next = $context->withDeletedReferences($references);
            if (count($next->deletedReferences()) === count($context->deletedReferences())) {
                return new ErasurePreviewReport($modules, $failures, $context);
            }
            $context = $next;
        }

        $failures[] = new ProviderFailure('*', 'Modules', ProviderFailure::REFERENCES_NOT_SETTLED);

        return new ErasurePreviewReport($modules, $failures, $context);
    }

    /**
     * Erases $subject (roadmap IT-04), all or nothing.
     *
     * 1. One SERIALIZABLE transaction, and **the preview asked again inside
     *    it**: what is executed is what the rows say now, never a list read
     *    earlier. SERIALIZABLE because the preview's reads must hold until
     *    the deletes: on InnoDB every read of the transaction then locks
     *    the rows and the gaps it scanned, so a row another connection
     *    would add to what the preview counted (a note written meanwhile)
     *    waits for the commit instead of being deleted unseen — and lands
     *    on a record that is gone, or refers to nobody. $stillEligible,
     *    when given, is asked first, under the same locks: the retention
     *    purge's own rule, checked again where it cannot change before
     *    the commit.
     * 2. **An incomplete report is refused** — a module that could not
     *    answer is a module where the person would stay — and so is one
     *    that differs from $approved, the preview a superadmin saw, when
     *    one is given: a row added or gone since is a decision nobody took.
     * 3. The erasure list (D7) and the statistics kept (D3) are written
     *    before any row goes, since they read those rows. A subject whose
     *    record no longer exists is refused: its entry would have no
     *    creation stamp to tell it from a later record under the same id.
     * 4. Every module's `erase()`, with the plan its preview approves and
     *    the business references of the last round (D4), **the core's
     *    provider last**: its rows are what the modules' keys point at.
     * 5. The files the modules handed back, and their derivatives, are
     *    queued in `privacy_pending_file_deletions` — in the transaction,
     *    so the obligation commits with the rows. Commit; then, and only
     *    then, the files are deleted, each row going with its file. One
     *    that cannot be stays queued, and the retention task retries it;
     *    so does every file of a process stopped right after the commit.
     *
     * Nothing after the commit escapes: the erasure is done, and a file
     * deletion or a journal line that throws must neither be reported as
     * a refusal nor stop a purge pass — what was not deleted stays queued.
     *
     * Journals `privacy_erasure_done` (security) on success,
     * `privacy_erasure_failed` (error) per module that stopped it, both with
     * the `request_id` of the context when the erasure answers a request
     * (IT-11). Internal ids only: never a name, an address or an exception's
     * message.
     *
     * @param (\Closure(): bool)|null $stillEligible asked inside the
     *        transaction, before anything; false refuses the erasure
     * @param (\Closure(array<string, array{deleted: int, anonymised: int, kept: int}>): void)|null $alongside
     *        called inside the transaction once every module has erased,
     *        before the commit, with what each did — what the caller records
     *        in the same transaction (a request's follow-up, IT-11). Throwing
     *        rolls the whole erasure back.
     * @throws ErasureRefusedException nothing was erased
     */
    public function erase(
        PrivacySubject $subject,
        ErasureContext $context,
        ?ErasurePreviewReport $approved = null,
        ?int $actorUserId = null,
        ?\Closure $stillEligible = null,
        ?\Closure $alongside = null
    ): ErasureOutcome {
        self::assertSubject($subject);
        $services = $this->erasure
            ?? throw new \LogicException('This orchestrator was built without what executing an erasure needs.');
        $pdo = $services->pdo;
        $subjectIds = self::subjectIds($subject);
        if ($context->requestId !== null) {
            $subjectIds['request_id'] = $context->requestId;
        }

        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // The next transaction only — this one.
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        }
        $pdo->beginTransaction();
        try {
            if ($stillEligible !== null && !$stillEligible()) {
                $pdo->rollBack();
                throw ErasureRefusedException::noLongerEligible();
            }
            $report = $this->erasurePreview($subject, $context);
            if (!$report->isComplete()) {
                $pdo->rollBack();
                foreach ($report->failures as $failure) {
                    $this->journalFailure(
                        $services,
                        $subjectIds,
                        $failure->moduleId,
                        $failure->errorClass ?? $failure->reason
                    );
                }
                throw ErasureRefusedException::incomplete();
            }
            if ($approved !== null && !self::sameErasure($approved, $report)) {
                $pdo->rollBack();
                $this->journalFailure($services, $subjectIds, '*', ErasureRefusedException::PREVIEW_CHANGED);
                throw ErasureRefusedException::previewChanged();
            }

            try {
                $services->log->record(
                    $subject->memberIds(),
                    $subject->userAccountIds(),
                    $context->origin,
                    $context->now
                );
            } catch (ErasureRefusedException $e) {
                $pdo->rollBack();
                $this->journalFailure($services, $subjectIds, PrivacyProviderRegistry::CORE_MODULE_ID, $e->reason);
                throw $e;
            }
            $services->statistics->record($subject->memberIds());

            $modules = [];
            $files = [];
            foreach (self::coreLast($this->registry->dataProviders()) as [$moduleId, $provider]) {
                $preview = $report->previewOf($moduleId);
                if ($preview === null) {
                    continue;
                }
                try {
                    $result = $provider->erase($subject, ErasurePlan::approve($moduleId, $preview), $report->context);
                } catch (\Throwable $e) {
                    $pdo->rollBack();
                    $this->journalFailure($services, $subjectIds, $moduleId, $e::class);
                    throw ErasureRefusedException::providerFailed($e);
                }
                $modules[$moduleId] = [
                    'deleted' => $result->deleted,
                    'anonymised' => $result->anonymised,
                    'kept' => $preview->countOf(ErasureAction::Keep),
                ];
                array_push($files, ...$result->filesToDelete);
            }
            if ($alongside !== null) {
                $alongside($modules);
            }
            $queued = $services->files->queue($files, $context->now);
            $pdo->commit();
        } catch (ErasureRefusedException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->journalFailure($services, $subjectIds, PrivacyProviderRegistry::CORE_MODULE_ID, $e::class);
            throw ErasureRefusedException::providerFailed($e);
        }

        // Committed: from here on, nothing may undo the erasure or escape.
        $pending = count($queued);
        try {
            $pending = $services->files->deleteQueued($queued, $context->now);
        } catch (\Throwable) {
            // The rows stay queued: the next pass of the retention task
            // deletes the files.
        }
        try {
            $services->journal->log(
                'core',
                'privacy_erasure_done',
                'security',
                'Données personnelles effacées.',
                [
                    ...$subjectIds,
                    'origin' => $context->origin->value,
                    'modules' => $modules,
                    'files_pending' => $pending,
                ],
                $actorUserId
            );
            if ($pending > 0) {
                $services->journal->log(
                    'core',
                    'privacy_erasure_files_pending',
                    'warning',
                    sprintf(
                        '%d fichier(s) d\'une personne effacée n\'ont pas pu être supprimés : ils seront réessayés.',
                        $pending
                    ),
                    [...$subjectIds, 'files_pending' => $pending]
                );
            }
        } catch (\Throwable) {
            // The erasure stands; the erasure list (D7) records it.
        }

        return new ErasureOutcome($modules, count($queued) - $pending, $pending);
    }

    /**
     * The providers with the core's moved to the end, each under the module
     * id the registry checked it answers to — never asked of the provider
     * again. The core's rows are what the modules' keys point at.
     *
     * A list of pairs rather than a keyed array: a module id of digits
     * would come back out of an array key as an int.
     *
     * @param array<int|string, PersonalDataProvider> $providers
     * @return list<array{string, PersonalDataProvider}>
     */
    private static function coreLast(array $providers): array
    {
        $ordered = [];
        $core = null;
        foreach ($providers as $key => $provider) {
            $moduleId = self::moduleIdOf($key);
            if ($moduleId === PrivacyProviderRegistry::CORE_MODULE_ID) {
                $core = $provider;
                continue;
            }
            $ordered[] = [$moduleId, $provider];
        }
        if ($core !== null) {
            $ordered[] = [PrivacyProviderRegistry::CORE_MODULE_ID, $core];
        }

        return $ordered;
    }

    /**
     * Whether the preview asked again inside the transaction erases what
     * the approved one showed: the same lines, the same actions, the same
     * counts, in every module. A line kept is compared too — a row « à
     * vérifier à la main » that appeared is something to see.
     */
    private static function sameErasure(ErasurePreviewReport $approved, ErasurePreviewReport $fresh): bool
    {
        return $approved->fingerprint() === $fresh->fingerprint();
    }

    /**
     * The ids the journal names the subject by. A member who absorbed
     * duplicates is journaled as `member_ids`, all of them: the subject
     * carries its ids sorted, not root first, so naming one of them « the »
     * member could point the audit trail at the absorbed duplicate.
     *
     * @return array{member_id?: int, member_ids?: list<int>, user_account_id?: int, request_id?: int}
     */
    private static function subjectIds(PrivacySubject $subject): array
    {
        $ids = [];
        $members = $subject->memberIds();
        if (count($members) === 1) {
            $ids['member_id'] = $members[0];
        } elseif ($members !== []) {
            $ids['member_ids'] = $members;
        }
        $accounts = $subject->userAccountIds();
        if ($accounts !== []) {
            $ids['user_account_id'] = $accounts[0];
        }

        return $ids;
    }

    /** @param array<string, int|list<int>> $subjectIds */
    private function journalFailure(
        ErasureServices $services,
        array $subjectIds,
        string $moduleId,
        string $errorClass
    ): void {
        try {
            $services->journal->log(
                'core',
                'privacy_erasure_failed',
                'error',
                'Un effacement de données personnelles a échoué : rien n\'a été effacé.',
                [...$subjectIds, 'module_id' => $moduleId, 'error_class' => $errorClass]
            );
        } catch (\Throwable) {
            // The refusal itself is what the caller must see.
        }
    }

    /**
     * What the subject itself lacks, said like a provider's failure so the
     * report reads as incomplete: a year whose name and birth date did not
     * decrypt, or an account whose address did not, leaves a key no module
     * can look up.
     *
     * @return list<ProviderFailure>
     */
    private function subjectFailures(PrivacySubject $subject): array
    {
        if ($subject->isComplete()) {
            return [];
        }
        $core = PrivacyProviderRegistry::CORE_MODULE_ID;

        return [new ProviderFailure($core, $this->registry->moduleName($core), ProviderFailure::SUBJECT_INCOMPLETE)];
    }

    /**
     * A registry key back to the module id it is: PHP turns a numeric string
     * key into an int, and an id of digits must still read as a string.
     */
    private static function moduleIdOf(int|string $key): string
    {
        return (string) $key;
    }

    private function failure(string $moduleId, \Throwable $e): ProviderFailure
    {
        return new ProviderFailure(
            $moduleId,
            $this->registry->moduleName($moduleId),
            ProviderFailure::PROVIDER_FAILED,
            $e::class
        );
    }

    /**
     * The interface's promise, checked: a non-empty list of
     * {@see ProcessingDeclaration}. PHP's `array` return type lets anything
     * through, and an empty or foreign list would read as a complete
     * overview that describes nothing. Thrown inside the provider's boundary,
     * so it becomes that module's {@see ProviderFailure}.
     *
     * @param array<mixed> $declarations
     * @return list<ProcessingDeclaration>
     */
    private static function checkedDeclarations(array $declarations): array
    {
        if ($declarations === [] || !array_is_list($declarations)) {
            throw new \UnexpectedValueException('A processing declaration provider declares a non-empty list.');
        }
        foreach ($declarations as $declaration) {
            if (!$declaration instanceof ProcessingDeclaration) {
                throw new \UnexpectedValueException('Processing declarations are ProcessingDeclaration values only.');
            }
        }

        return $declarations;
    }

    private static function assertSubject(PrivacySubject $subject): void
    {
        if ($subject->isEmpty()) {
            throw new \InvalidArgumentException('A privacy subject with no key designates nobody.');
        }
    }
}
