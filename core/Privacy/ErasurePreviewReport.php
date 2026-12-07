<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * The whole erasure preview for one subject: every module that holds
 * something, the context the last round ran with (the business references
 * it carries are those the execution hands on), and the modules that could
 * not answer.
 *
 * **An incomplete report is never executed** (IT-04): a module that did not
 * answer is a module where the person would stay.
 */
final class ErasurePreviewReport
{
    /**
     * @param list<ModuleErasurePreview> $modules
     * @param list<ProviderFailure> $failures
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $failures,
        public readonly ErasureContext $context
    ) {
    }

    public function isComplete(): bool
    {
        return $this->failures === [];
    }

    public function previewOf(string $moduleId): ?ErasurePreview
    {
        foreach ($this->modules as $module) {
            if ($module->moduleId === $moduleId) {
                return $module->preview;
            }
        }

        return null;
    }

    /** Rows counted under $action across every module (unknown counts left out). */
    public function countOf(ErasureAction $action): int
    {
        $total = 0;
        foreach ($this->modules as $module) {
            $total += $module->preview->countOf($action);
        }

        return $total;
    }

    /**
     * What an erasure of this report would do, line by line — `module/key`
     * => `action:count` —, sorted: two reports with the same fingerprint
     * erase the same rows the same way. What
     * {@see PrivacyOrchestrator::erase()} compares an approved preview
     * with, and what a confirmation form carries (IT-11).
     *
     * @return array<string, string>
     */
    public function fingerprint(): array
    {
        $lines = [];
        foreach ($this->modules as $module) {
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
}
