<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;
use Core\Config\AppClock;
use Core\Journal\JournalRepository;
use Core\Service\DateInput;

/**
 * « Les coordonnées bancaires d'un compte ont changé » on the attention
 * page (issue #1544), for thirty days after the change.
 *
 * Changing an account's IBAN or holder is the site's lever for diverting
 * payments: every QR code of a payment request is drawn from the account
 * as it is when displayed, so the requests already in families' mailboxes
 * follow the new IBAN. Only a superadmin can make the change; the page
 * (`admin`) shows it to the other superadmins and to the Staff d'U, who
 * can tell a change they expected from one they did not.
 *
 * Read from the journal line the change writes
 * (Controller\ConfigAccountController): no table, no state to acknowledge,
 * and the point goes by itself after WINDOW_DAYS — or sooner, if the
 * journal's own retention is shorter.
 */
class PaymentDetailsChangeAttentionProvider implements AttentionPointProvider
{
    public const WINDOW_DAYS = 30;

    /** At most this many changes listed, the latest first: the page stays bounded. */
    private const MAX_POINTS = 10;

    public function __construct(private JournalRepository $journal)
    {
    }

    public function sourceLabel(): string
    {
        return 'Finances';
    }

    public function collect(int $scoutYearId): array
    {
        $since = AppClock::now()->modify('-' . self::WINDOW_DAYS . ' days')->format('Y-m-d');
        $rows = $this->journal->search(
            category: 'finance',
            dateFrom: $since,
            limit: self::MAX_POINTS,
            eventType: FinanceAttentionProvider::PAYMENT_DETAILS_CHANGED
        );

        $points = [];
        foreach ($rows as $row) {
            $context = json_decode((string) ($row['context'] ?? ''), true);
            $iban = (bool) ($context['iban_changed'] ?? false);
            $holder = (bool) ($context['holder_changed'] ?? false);
            $what = match (true) {
                $iban && $holder => "L'IBAN et le titulaire",
                $iban => "L'IBAN",
                default => 'Le titulaire',
            };
            $at = DateInput::fromStorage(isset($row['logged_at']) ? (string) $row['logged_at'] : null);
            $points[] = new AttentionPoint(
                title: sprintf(
                    "%s d'un compte de finances %s modifié%s%s",
                    $what,
                    $what === "L'IBAN et le titulaire" ? 'ont été' : 'a été',
                    $what === "L'IBAN et le titulaire" ? 's' : '',
                    $at !== null ? ' le ' . $at->format('d/m/Y') : ''
                ),
                why: 'Les codes QR des demandes de paiement suivent ce compte, y compris dans les e-mails déjà '
                    . 'envoyés aux familles. Vérifiez que ce changement était voulu ; le journal du site dit qui '
                    . "l'a fait. Ce point disparaît après " . self::WINDOW_DAYS . ' jours.',
                actionLabel: 'Voir les comptes',
                actionUrl: '/config/finance/accounts',
                severity: AttentionPoint::SEVERITY_ATTENTION
            );
        }

        return $points;
    }
}
