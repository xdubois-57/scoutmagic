<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Value;

/**
 * Why a certificate is not ticked in advance although the site knows whose it
 * is (issue #2036): the cut may have swallowed a page that is somebody
 * else's, and only a person opening the PDF can tell.
 *
 * A line with a check keeps its member and stays tickable by hand.
 */
enum LineCheck: string
{
    /** Several pages, and nothing on them shows where a second certificate would start. */
    case SingleDocument = 'single_document';

    /** A page whose text cannot be read: a scan, or a damaged page. */
    case UnreadablePage = 'unreadable_page';

    /**
     * A page that names no member, the first one included; not one every
     * certificate carries (issue #2126), nor one between two pages naming the
     * line's own member (issue #2157).
     */
    case UnnamedPage = 'unnamed_page';

    /** A following page that carries more than one name. */
    case SeveralNames = 'several_names';

    /** What the verification screen says on the line. */
    public function message(?int $page): string
    {
        $subject = $page === null ? 'Une page' : 'La page ' . $page . ' du PDF découpé';

        return match ($this) {
            self::SingleDocument => 'Tout le fichier forme une seule attestation : la première page ne ressemble '
                . 'peut-être pas aux suivantes (une lettre d\'accompagnement, par exemple).',
            self::UnreadablePage => $subject . ' n\'a pas de texte lisible : elle appartient peut-être à '
                . 'quelqu\'un d\'autre.',
            self::UnnamedPage => $subject . ' ne nomme aucun membre : elle appartient peut-être à '
                . 'quelqu\'un d\'autre.',
            self::SeveralNames => $subject . ' porte plusieurs noms : vérifiez qu\'elle concerne bien ce membre.',
        };
    }
}
