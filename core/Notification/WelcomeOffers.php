<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * The proposals the welcome dialog may carry on one page
 * (Core\Notification\WelcomeDialogService, ARCHITECTURE.md §8.111).
 * Read by `base.html.twig` as `welcome_dialog.push` /
 * `welcome_dialog.passkey`, so the properties are public.
 */
final class WelcomeOffers
{
    public function __construct(
        public readonly bool $push,
        public readonly bool $passkey,
    ) {
    }

    public static function none(): self
    {
        return new self(push: false, passkey: false);
    }

    /** Whether the dialog's markup ships at all. */
    public function any(): bool
    {
        return $this->push || $this->passkey;
    }
}
