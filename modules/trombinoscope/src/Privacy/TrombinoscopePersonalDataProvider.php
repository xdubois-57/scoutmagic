<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Trombinoscope\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PersonalFile;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Trombinoscope\Service\TrombinoscopePdfService;

/**
 * What the staff wall holds on a person (docs/privacy/inventory.md,
 * « trombinoscope »): no row of its own — it reads the members' records —
 * but the printable sheets it keeps on disk for up to seven days, with
 * names, totems, portraits and, when the setting is on, the cadres'
 * contacts.
 *
 * A sheet's name is a hash of its inputs: which people a sheet shows
 * cannot be told from outside. So erasing any member empties the whole
 * cache — the next request renders afresh, without them. The files go
 * once the erasure is committed; nothing is copied out, a sheet being a
 * print of what the core's copy already holds.
 *
 * The cache directory is the composition root's `storage/temp`
 * (public/index.php), with {@see TrombinoscopePdfService::CACHE_SUBDIRECTORY}.
 */
final class TrombinoscopePersonalDataProvider implements PersonalDataProvider
{
    private const SHEETS = 'printable_sheets';

    /** Relative to the storage root. */
    private const CACHE_PATH = 'temp/' . TrombinoscopePdfService::CACHE_SUBDIRECTORY;

    public function __construct(private readonly TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'trombinoscope';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->memberIds() === []) {
            return ErasurePreview::none();
        }
        $files = $this->cachedSheets();

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::SHEETS,
                'Trombinoscopes imprimables gardés sur le serveur, qui peuvent montrer votre photo',
                ErasureAction::Delete,
                count($files)
            ),
        ], [], $files);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        if (!$plan->covers(self::SHEETS) || $subject->memberIds() === []) {
            return new ErasureResult(0, 0);
        }
        $files = $this->cachedSheets();

        return new ErasureResult(count($files), 0, $files);
    }

    /** @return list<PersonalFile> */
    private function cachedSheets(): array
    {
        $files = [];
        foreach (glob($this->context->storagePath . '/' . self::CACHE_PATH . '/*.pdf') ?: [] as $path) {
            $files[] = new PersonalFile(
                'Trombinoscope imprimable',
                self::CACHE_PATH . '/' . basename($path),
                false,
                'application/pdf'
            );
        }

        return $files;
    }
}
