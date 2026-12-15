<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Help\Discovery;

/**
 * A module's answer to « does this account belong to that audience? » for
 * the « Le saviez-vous ? » tips (ARCHITECTURE.md §8.95, #1813).
 *
 * The names are the module's own, declared in its module.json under
 * `help.audiences`; a help topic names one as `<module>.<name>` on its
 * `audience:` line. The core knows no module and no audience: it asks the
 * provider the module registered in Core\Help\Discovery\HelpAudienceRegistry.
 *
 * **It is called on the tips' hot path** — on a page load, for an account
 * the dialog may open for — so an implementation stays to a bounded
 * indexed query or two. HelpAudienceRegistry already asks each audience
 * at most once per account and request, and only when a topic of that
 * audience is still on offer.
 *
 * **An audience is never a permission.** It decides whom a tip is pushed
 * to; the topic itself stays readable by its whole `role_min`, and every
 * page it leads to checks its own rights.
 */
interface HelpAudienceProvider
{
    /**
     * Whether $accountId belongs to $audience — a short name this module
     * declares. A name it does not know is answered false, never guessed.
     */
    public function includes(string $audience, int $accountId): bool;
}
