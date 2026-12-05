<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Capabilities 2 and 3 of the RGPD contract (chantier #1672, IT-02;
 * decision D4 of docs/privacy/inventory.md): hand over what a module holds
 * about a person, and erase it.
 *
 * Declared in `module.json`, instantiated by the core with the scheduler's
 * {@see \Core\Scheduler\TaskContext} as sole constructor argument:
 *
 *     "privacy": { "data_provider": "Modules\\X\\Privacy\\XPersonalDataProvider" }
 *
 * **Asked of EVERY module on disk, enabled or not** ({@see
 * PrivacyProviderRegistry::dataProviders()}): a disabled module keeps its
 * tables, and a person erased must not stay in a module that happens to be
 * switched off. So an implementation never depends on its module being
 * enabled, nor on another module's `Api\` (which answers null while that
 * module is off) — the only cross-module input is {@see ErasureContext}.
 *
 * Copy and erasure together, because they read the same tables through the
 * same keys: a module able to show a datum must be able to erase it, and
 * two interfaces would let one half be written and the other forgotten.
 *
 * **Who calls it.** The core's orchestrator, and nothing else: a provider
 * hands a person's data to no other caller, and the orchestrator is only
 * reached from a `superadmin` route or a task (`Tests\Architecture\
 * PrivacyContractIsKeptTest`).
 *
 * Rules every implementation keeps:
 *
 * - look the subject up by what {@see PrivacySubject} carries — every
 *   member id, absorbed ones included; never resolve an identity yourself;
 * - no personal data in an exception message, a log or the journal;
 * - `erasurePreview()` writes nothing; `erase()` runs inside the core's
 *   transaction (the engine opens it, IT-04), does what the plan approves
 *   and nothing else, sends no mail, calls nothing over the network, and
 *   never deletes a file — it returns it.
 */
interface PersonalDataProvider
{
    /** The module id, as its manifest gives it — `core` for the core. */
    public function moduleId(): string;

    /**
     * What this module holds about $subject, decrypted and readable.
     * {@see PersonalDataExport::none()} when it holds nothing.
     */
    public function export(PrivacySubject $subject): PersonalDataExport;

    /**
     * What erasing $subject would delete, anonymise and keep here, counted,
     * with the business references it would delete and the files it would
     * leave to remove after the commit. Writes nothing.
     */
    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview;

    /**
     * Do what $plan approves for $subject, and nothing more: a kind of row
     * whose key {@see ErasurePlan::covers()} does not answer true is left
     * alone. Throwing rolls the whole erasure back.
     */
    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult;
}
