<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Pdf;

use Dompdf\Options;

/**
 * The one configuration of dompdf, for every PDF the site produces.
 *
 * Nothing is fetched (`isRemoteEnabled`), no PHP is run, and **no
 * JavaScript is written into the file** (issue #2041): dompdf's own default
 * copies a `<script>` of the HTML into the document, where Acrobat runs it
 * — in a contract the unit signs and sends.
 */
final class DompdfOptions
{
    private function __construct()
    {
    }

    public static function restricted(): Options
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        return $options;
    }
}
