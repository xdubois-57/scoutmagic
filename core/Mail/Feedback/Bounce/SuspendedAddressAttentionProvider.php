<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Bounce;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;
use Core\Member\MemberService;

/**
 * Tells the Staff d'U whom the site has stopped writing to (issue #1920).
 *
 * The member is notified and their page shows it (issue #1497), but a parent
 * who never signs in reads neither, and nobody opens three hundred pages to
 * find the one that says it.
 *
 * Names and no address: the page this leads to holds the address, the reason
 * and the date.
 */
class SuspendedAddressAttentionProvider implements AttentionPointProvider
{
    /** How many members are named; the rest are counted. */
    public const NAMED = 5;

    public function __construct(private BounceStateRepository $states, private MemberService $members)
    {
    }

    public function sourceLabel(): string
    {
        return 'Cœur';
    }

    public function collect(int $scoutYearId): array
    {
        $members = $this->states->membersWithBlockedAddress($scoutYearId);
        $count = count($members);
        if ($count === 0) {
            return [];
        }

        $names = array_values($this->members->findNamesForMembers(
            array_slice(array_keys($members), 0, self::NAMED)
        ));
        $who = $names === [] ? '' : 'Concerné' . ($count > 1 ? 's' : '') . ' : ' . implode(', ', $names)
            . ($count > count($names) ? ' et ' . ($count - count($names)) . ' de plus' : '') . '. ';

        return [new AttentionPoint(
            title: $count . ' membre' . ($count > 1 ? 's ont' : ' a') . ' une adresse e-mail suspendue',
            why: $who . "Cette adresse a refusé plusieurs messages, et le site n'y écrit plus : ni "
                . 'publipostages, ni notifications, ni documents. La fiche du membre en donne la raison.',
            actionLabel: $count > 1 ? 'Voir les membres' : 'Voir la fiche',
            actionUrl: $count > 1 ? '/admin/members' : '/admin/members/' . reset($members),
            severity: AttentionPoint::SEVERITY_ATTENTION
        )];
    }
}
