<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Repository\RentalBookingRepository;

/**
 * Takes every booking out of « Informations demandées », once per
 * installation, from the composition root (#1966, D2).
 *
 * « Demander une précision » is gone: a question goes through the
 * booking's messages, and the status no longer moves for it. A booking
 * left in it goes back to « Demande reçue », the request waiting on the
 * unit's decision it always was — **its status only**: its hold, its
 * documents, its price and its signed copy stay exactly as they were. Each
 * one gets a line in its history, as any change of status does, and the
 * journal one line per booking (its reference, never the renter).
 *
 * The shape of `IncidentDecisionMigration`: `MigrationRunner` applies DDL
 * only, so a change of meaning lives behind a `settings` flag registered
 * `editable: false`. Each move is a compare-and-set on the old status, so
 * a run interrupted half-way, or two requests racing, move each booking at
 * most once — the flag is an optimisation, not the guard.
 */
final class InfoRequestedMigration
{
    public const SETTING = 'rental_info_requested_migrated';

    public function __construct(
        private RentalBookingRepository $bookingRepository,
        private BookingAudit $bookingAudit,
        private SettingService $settingService,
        private JournalService $journalService
    ) {
    }

    /** @return int bookings moved by THIS call — 0 once it has run. */
    public function runOnce(?\DateTimeImmutable $now = null): int
    {
        $this->settingService->register(
            self::SETTING,
            '0',
            'boolean',
            'Sortie des réservations « Informations demandées » effectuée',
            'Marque interne : indique que les réservations « Informations demandées » sont revenues à '
                . '« Demande reçue ». Jamais modifié à la main.',
            'rental',
            null,
            null,
            false
        );

        if ((string) $this->settingService->get(self::SETTING, 'rental', '0') === '1') {
            return 0;
        }

        $now ??= new \DateTimeImmutable();
        $moved = 0;
        foreach ($this->bookingRepository->idsInStatus(BookingStatus::INFO_REQUESTED) as $id) {
            if ($this->move($id, $now)) {
                $moved++;
            }
        }
        $this->settingService->setInternal(self::SETTING, '1', 'rental');

        return $moved;
    }

    /**
     * One booking, in one transaction under its row lock: the move, its
     * history line and its journal line commit together or not at all. A
     * failure half-way leaves the booking « Informations demandées », and
     * the next run — the flag is not set while one throws — moves it whole.
     */
    private function move(int $id, \DateTimeImmutable $now): bool
    {
        return $this->bookingRepository->withBookingLocked($id, function () use ($id, $now): bool {
            $booking = $this->bookingRepository->findById($id);
            if ($booking === null || !$this->bookingRepository->compareAndSetStatus(
                $id,
                BookingStatus::INFO_REQUESTED,
                BookingStatus::RECEIVED,
                $now
            )) {
                return false;
            }

            $this->bookingAudit->record(
                $id,
                BookingAudit::STATUS_CHANGED,
                BookingStatus::INFO_REQUESTED->label(),
                BookingStatus::RECEIVED->label(),
                'Remise en attente automatique : « Demander une précision » passe désormais par les messages '
                    . 'de la réservation.'
            );
            $this->journalService->log(
                'rental',
                'rental_info_requested_migrated',
                'info',
                $booking->reference . ' : info_requested → received (#1966)',
                ['booking_id' => $id, 'asset_id' => $booking->assetId]
            );

            return true;
        });
    }
}
