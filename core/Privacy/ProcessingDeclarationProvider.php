<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Capability 1 of the RGPD contract (chantier #1672, IT-02; decision D4 of
 * docs/privacy/inventory.md): a module says what it processes.
 *
 * **Declared, never wired by hand.** A module names its class in its
 * `module.json`:
 *
 *     "privacy": { "declarations": "Modules\\X\\Privacy\\XProcessingDeclarations" }
 *
 * and the core instantiates it, with the scheduler's
 * {@see \Core\Scheduler\TaskContext} as sole constructor argument, in every
 * composition root alike ({@see PrivacyProviderRegistry}). There is no line
 * to add to `public/index.php` and so no line to forget in `public/cron.php`.
 *
 * **Read for the ENABLED modules only**: the notice and the register
 * describe what the site does, and a disabled module does nothing. Copy and
 * erasure are the other interface, {@see PersonalDataProvider}, which asks
 * every module on disk.
 *
 * **Static.** The answer depends on the code, not on the configuration nor
 * on anybody's data: it is read by the public `/rgpd` page without a
 * session. What depends on the configuration — the sub-processors — stays
 * with `Core\Module\SubProcessorProvider`.
 *
 * A module that describes without holding anything (`llm_connector`, which
 * forwards text and keeps none; `usage_stats`, which counts pages) declares
 * this interface alone.
 */
interface ProcessingDeclarationProvider
{
    /** The module id, as its manifest gives it — `core` for the core. */
    public function moduleId(): string;

    /**
     * Every processing this module performs, in the order a reader should
     * meet them. At least one: a module with nothing to declare does not
     * declare this interface.
     *
     * @return list<ProcessingDeclaration>
     */
    public function processingDeclarations(): array;

    /**
     * Where the narrative of this module's processing lives, relative to
     * the repository root (`modules/rental/PRIVACY.md`, `docs/privacy/core.md`)
     * — the « pourquoi et comment » the declarations leave out. Null until
     * IT-05 has moved the text there.
     */
    public function privacyDocument(): ?string;
}
