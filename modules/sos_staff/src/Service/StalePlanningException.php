<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Service;

/**
 * A planning save prepared from a month that has changed since (issue
 * #1520) — another tab, another chef, a merge of members. Nothing was
 * written; the page must be reloaded to see the month as it now is.
 */
class StalePlanningException extends SosException
{
    public function __construct()
    {
        parent::__construct(
            'Le planning de ce mois a été modifié ailleurs entre-temps : rechargez la page '
                . 'pour voir la version à jour. Votre dernière modification n\'a pas été enregistrée.'
        );
    }
}
