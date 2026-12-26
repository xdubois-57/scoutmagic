<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Api;

/**
 * Why the site shows a message it did not read (issue #2102).
 *
 * Such a message keeps a line in the box — sender, subject, date, size —
 * because one that silently never appears is worse than one that says it
 * must be opened elsewhere. It has no body and no attachment, and no module
 * is asked about it.
 */
enum UnreadReason: string
{
    /** Over the site's ceiling, or over what this server's memory can parse. */
    case TOO_LARGE = 'too_large';

    /** Built in a way that would exhaust or stall the server. */
    case TOO_COMPLEX = 'too_complex';

    /** The server never said how large it is, so the ceiling cannot be checked. */
    case SIZE_UNKNOWN = 'size_unknown';

    /** Every pass that tried to read it was cut short. */
    case INTERRUPTED = 'interrupted';

    public function label(): string
    {
        return match ($this) {
            self::TOO_LARGE => 'Non lu : trop volumineux',
            self::TOO_COMPLEX => 'Non lu : trop complexe',
            self::SIZE_UNKNOWN => 'Non lu : taille inconnue',
            self::INTERRUPTED => 'Non lu : lecture interrompue',
        };
    }

    public function explanation(): string
    {
        $why = match ($this) {
            self::TOO_LARGE => 'Ce message est trop volumineux pour être lu par le site.',
            self::TOO_COMPLEX => 'Ce message est construit de façon trop complexe pour être lu par le site sans '
                . 'risquer de bloquer la relève.',
            self::SIZE_UNKNOWN => 'La messagerie n\'a pas donné la taille de ce message : le site ne l\'a pas lu.',
            self::INTERRUPTED => 'La lecture de ce message a interrompu la relève plusieurs fois : le site ne '
                . 'l\'essaie plus.',
        };

        return $why . ' Son contenu et ses pièces jointes restent dans la boîte d\'origine : ouvrez-le depuis la '
            . 'messagerie.';
    }
}
