<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Mail\Feedback\Bounce\BounceState;

/**
 * What a page says about one address that has bounced (roadmap IT-05) —
 * the one reading of a {@see BounceState} shared by the member's own page
 * ({@see MemberPageService}) and the Staff d'Unité's page of that member
 * ({@see AdminMemberPageService}, issue #1497), so the two never disagree
 * on the date or on the reason.
 *
 * **Only the category's words, never the remote server's sentence.** It
 * quotes the address back and means nothing to a reader (SECURITY.md
 * §11); `BounceState` carries the code, and nothing here exposes it.
 *
 * It carries no address either: each page already holds the row it is
 * describing, and a value object that does not hold one cannot be logged
 * with one by mistake (ARCHITECTURE.md §8.6).
 */
final class MemberEmailBounceNotice
{
    private function __construct(
        public readonly bool $blocked,
        /**
         * « Suspendue depuis le … » — see {@see self::fromState()} for why
         * this is not simply `lastSeenAt`.
         */
        public readonly \DateTimeImmutable $since,
        /** The reason in plain French (« Boîte pleine », …). */
        public readonly string $label,
        /** What the OWNER of the address should do — written to them. */
        public readonly string $guidance,
        /**
         * The invitation to reactivate, written for the page that carries
         * the button; null where nothing the member does would help.
         */
        public readonly ?string $reactivationHint
    ) {
    }

    public static function fromState(BounceState $state): self
    {
        return new self(
            blocked: $state->isBlocked(),
            // **`blockedAt` when there is one, and that is not the same
            // date.** `last_seen_at` moves with every bounce the address
            // goes on producing — including after it was blocked, since
            // the module's list path can still reach one — while
            // `blocked_at` is written once. Read from `last_seen_at`,
            // « Suspendue depuis le … » would show today to somebody
            // blocked months ago. The super-admin page falls back the
            // same way.
            since: $state->blockedAt ?? $state->lastSeenAt,
            label: $state->category->label(),
            guidance: $state->category->guidance(),
            reactivationHint: $state->category->reactivationHint(),
        );
    }

    /**
     * The shape the member's own template has always read.
     *
     * @return array{
     *     blocked: bool, label: string, guidance: string, reactivation_hint: ?string, since: \DateTimeImmutable
     * }
     */
    public function toArray(): array
    {
        return [
            'blocked' => $this->blocked,
            'label' => $this->label,
            'guidance' => $this->guidance,
            'reactivation_hint' => $this->reactivationHint,
            'since' => $this->since,
        ];
    }
}
