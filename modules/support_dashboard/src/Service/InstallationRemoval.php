<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Service;

use Core\File\EncryptedFileStorageService;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportTicketRepository;

/**
 * A superadmin deleting one installation record by hand, ahead of what
 * retention would do.
 *
 * The tickets hang from the installation row and leave with it
 * (`ON DELETE CASCADE`), but their diagnostic archives are encrypted files
 * on the receiver's disk that the cascade never reaches: with the ticket
 * gone nothing points at them, the ticket purge never finds them and the
 * archive quota stops counting them (#1467). So the archives go first, in
 * the order `PurgeTicketsHandler` already follows — the file, then the
 * reference — and only then the row.
 */
class InstallationRemoval
{
    public function __construct(
        private SupportInstallationRepository $installations,
        private SupportTicketRepository $tickets,
        private EncryptedFileStorageService $storage
    ) {
    }

    /**
     * @return array{deleted: bool, tickets: int, archives: int} `deleted` is
     *         false when the installation was already gone, so the caller
     *         can say so rather than claim a deletion that did not happen
     */
    public function remove(int $installationRowId): array
    {
        $archives = 0;
        foreach ($this->tickets->archivesOfInstallation($installationRowId) as $entry) {
            // The file first, the reference second: the reverse would leave
            // an orphaned archive on disk if this threw between the two.
            $this->storage->delete($entry['archive_file_id']);
            $this->tickets->detachArchive($entry['id']);
            $archives++;
        }

        $tickets = $this->tickets->countForInstallation($installationRowId);

        return [
            'deleted' => $this->installations->delete($installationRowId),
            'tickets' => $tickets,
            'archives' => $archives,
        ];
    }
}
