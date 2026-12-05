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
 * the report says it is incomplete.
 */
final class PrivacyOrchestrator
{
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
        foreach ($this->registry->declarationProviders() as $provider) {
            $moduleId = $provider->moduleId();
            try {
                $declarations = $provider->processingDeclarations();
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

    public function export(PrivacySubject $subject): PersonalDataReport
    {
        self::assertSubject($subject);

        $modules = [];
        $failures = $this->registry->dataFailures();
        foreach ($this->registry->dataProviders() as $provider) {
            $moduleId = $provider->moduleId();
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
     * whether or not the module owning the record is enabled. The rounds
     * are bounded by the number of providers plus one — the references only
     * grow, so a provider set that has not settled by then never will, and
     * the report says so.
     */
    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreviewReport
    {
        self::assertSubject($subject);

        $providers = $this->registry->dataProviders();
        $registryFailures = $this->registry->dataFailures();
        $rounds = count($providers) + 1;
        $modules = [];
        $failures = $registryFailures;

        for ($round = 1; $round <= $rounds; $round++) {
            $modules = [];
            $failures = $registryFailures;
            $references = [];
            foreach ($providers as $provider) {
                $moduleId = $provider->moduleId();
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
     * 1. One transaction, and **the preview asked again inside it**: what is
     *    executed is what the rows say now, never a list read earlier.
     * 2. **An incomplete report is refused** — a module that could not
     *    answer is a module where the person would stay — and so is one
     *    that differs from $approved, the preview a superadmin saw, when
     *    one is given: a row added or gone since is a decision nobody took.
     * 3. The erasure list (D7) and the statistics kept (D3) are written
     *    before any row goes, since they read those rows.
     * 4. Every module's `erase()`, with the plan its preview approves and
     *    the business references of the last round (D4), **the core's
     *    provider last**: its rows are what the modules' keys point at.
     * 5. Commit; then, and only then, the files are deleted. One that
     *    cannot be is noted and retried by the retention task.
     *
     * Journals `privacy_erasure_done` (security) on success,
     * `privacy_erasure_failed` (error) per module that stopped it. Internal
     * ids only: never a name, an address or an exception's message.
     *
     * @throws ErasureRefusedException nothing was erased
     */
    public function erase(
        PrivacySubject $subject,
        ErasureContext $context,
        ?ErasurePreviewReport $approved = null,
        ?int $actorUserId = null
    ): ErasureOutcome {
        self::assertSubject($subject);
        $services = $this->erasure
            ?? throw new \LogicException('This orchestrator was built without what executing an erasure needs.');
        $pdo = $services->pdo;
        $subjectIds = self::subjectIds($subject);

        $pdo->beginTransaction();
        try {
            $report = $this->erasurePreview($subject, $context);
            if (!$report->isComplete()) {
                $pdo->rollBack();
                foreach ($report->failures as $failure) {
                    $this->journalFailure($services, $subjectIds, $failure->moduleId, $failure->errorClass ?? $failure->reason);
                }
                throw ErasureRefusedException::incomplete();
            }
            if ($approved !== null && !self::sameErasure($approved, $report)) {
                $pdo->rollBack();
                $this->journalFailure($services, $subjectIds, '*', ErasureRefusedException::PREVIEW_CHANGED);
                throw ErasureRefusedException::previewChanged();
            }

            $services->log->record($subject->memberIds(), $subject->userAccountIds(), $context->origin, $context->now);
            $services->statistics->record($subject->memberIds());

            $providers = $this->registry->dataProviders();
            $core = array_shift($providers);
            $modules = [];
            $files = [];
            foreach ($core !== null ? [...$providers, $core] : $providers as $provider) {
                $moduleId = $provider->moduleId();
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
            $pdo->commit();
        } catch (ErasureRefusedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->journalFailure($services, $subjectIds, PrivacyProviderRegistry::CORE_MODULE_ID, $e::class);
            throw ErasureRefusedException::providerFailed($e);
        }

        $pending = $services->files->delete($files, $context->now);
        $services->journal->log(
            'core',
            'privacy_erasure_done',
            'security',
            'Données personnelles effacées.',
            [...$subjectIds, 'origin' => $context->origin->value, 'modules' => $modules, 'files_pending' => $pending],
            $actorUserId
        );
        if ($pending > 0) {
            $services->journal->log(
                'core',
                'privacy_erasure_files_pending',
                'warning',
                sprintf('%d fichier(s) d\'une personne effacée n\'ont pas pu être supprimés : ils seront réessayés.', $pending),
                [...$subjectIds, 'files_pending' => $pending]
            );
        }

        return new ErasureOutcome($modules, count($files) - $pending, $pending);
    }

    /**
     * Whether the preview asked again inside the transaction erases what
     * the approved one showed: the same lines, the same actions, the same
     * counts, in every module. A line kept is compared too — a row « à
     * vérifier à la main » that appeared is something to see.
     */
    private static function sameErasure(ErasurePreviewReport $approved, ErasurePreviewReport $fresh): bool
    {
        return self::fingerprint($approved) === self::fingerprint($fresh);
    }

    /** @return array<string, string> */
    private static function fingerprint(ErasurePreviewReport $report): array
    {
        $lines = [];
        foreach ($report->modules as $module) {
            foreach ($module->preview->lines as $line) {
                if ($line->isNothing()) {
                    continue;
                }
                $lines[$module->moduleId . '/' . $line->key] = $line->action->value . ':' . ($line->count ?? '?');
            }
        }
        ksort($lines);

        return $lines;
    }

    /** @return array{member_id?: int, absorbed_member_ids?: list<int>, user_account_id?: int} */
    private static function subjectIds(PrivacySubject $subject): array
    {
        $ids = [];
        $members = $subject->memberIds();
        if ($members !== []) {
            $ids['member_id'] = $members[0];
            if (count($members) > 1) {
                $ids['absorbed_member_ids'] = array_slice($members, 1);
            }
        }
        $accounts = $subject->userAccountIds();
        if ($accounts !== []) {
            $ids['user_account_id'] = $accounts[0];
        }

        return $ids;
    }

    /** @param array<string, int|list<int>> $subjectIds */
    private function journalFailure(ErasureServices $services, array $subjectIds, string $moduleId, string $errorClass): void
    {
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

    private function failure(string $moduleId, \Throwable $e): ProviderFailure
    {
        return new ProviderFailure(
            $moduleId,
            $this->registry->moduleName($moduleId),
            ProviderFailure::PROVIDER_FAILED,
            $e::class
        );
    }

    private static function assertSubject(PrivacySubject $subject): void
    {
        if ($subject->isEmpty()) {
            throw new \InvalidArgumentException('A privacy subject with no key designates nobody.');
        }
    }
}
