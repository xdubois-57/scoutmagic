<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

use Core\Privacy\PersonalDataReport;

/**
 * The SHA-256 of a copy's data as the review screen showed it (chantier
 * RGPD, IT-11): every module, block, title, note, line, label and value,
 * every file and every module that could not answer, in order — and the
 * request it is for.
 *
 * The review names its decisions by position; a position means something
 * only for this exact data. So the page carries the fingerprint, and the
 * posted review is applied only to data whose fingerprint is the same: a
 * line added since the page was drawn is never sent unreviewed, and a
 * discarded position never lands on another line. A hash rather than the
 * data itself in the page: nothing of the person travels in the form. (The
 * reviewed copy is then kept as it is until the build — see
 * {@see ReviewedCopy}.)
 */
final class PersonalDataFingerprint
{
    public static function of(int $requestId, PersonalDataReport $report): string
    {
        $modules = [];
        foreach ($report->modules as $module) {
            $blocks = [];
            foreach ($module->export->blocks as $block) {
                $blocks[] = [$block->title, $block->note, $block->records];
            }
            $files = [];
            foreach ($module->export->files as $file) {
                $files[] = [$file->label, $file->relativePath, $file->encrypted, $file->mimeType];
            }
            $modules[] = [$module->moduleId, $module->moduleName, $blocks, $files];
        }
        $failures = [];
        foreach ($report->failures as $failure) {
            $failures[] = [$failure->moduleId, $failure->reason];
        }

        return hash('sha256', json_encode(
            [$requestId, $modules, $failures],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }
}
